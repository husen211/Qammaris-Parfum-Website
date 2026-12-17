<?php

namespace App\Console\Commands;

use App\Models\ProductImage;
use App\Services\ProductCatalogImages;
use App\Support\MetaCatalogFeed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * CAT-META-01: creates missing catalog JPEGs for the primary photo of every product the WhatsApp catalog feed lists
 * (published, not a tester). Runs every minute from the scheduler; existing copies cost one file check, so the first
 * runs do the backfill. Each run continues after the last photo the previous run checked (back to the start after the
 * end), so slow storage cannot keep the later products from ever being reached.
 */
class GenerateCatalogImages extends Command
{
    protected $signature = 'qammaris:catalog-images {--limit=100 : Most photos to create in this run} {--seconds=20 : Stop starting new photos after this many seconds}';

    protected $description = 'Create missing JPEG catalog photos for the WhatsApp catalog feed';

    public const CURSOR_KEY = 'catalog-images:after-id';

    public function handle(ProductCatalogImages $images): int
    {
        if (! $images->available()) {
            $this->error('GD JPEG encoding is not available; no catalog photos created.');

            return self::FAILURE;
        }
        $limit = max(1, (int) $this->option('limit'));
        $seconds = max(1, (int) $this->option('seconds'));
        $deadline = microtime(true) + $seconds;
        $counts = [ProductCatalogImages::CREATED => 0, ProductCatalogImages::EXISTS => 0, ProductCatalogImages::SKIPPED => 0, ProductCatalogImages::FAILED => 0];
        // A photo that hangs the decoder ends this run instead of holding the scheduler lock. Skipped where the host
        // disables the function; the previous limit is restored for whatever runs next in the same process.
        $canLimit = function_exists('set_time_limit');
        $previousLimit = (int) ini_get('max_execution_time');
        if ($canLimit) {
            set_time_limit($seconds + 40);
        }

        $after = (int) Cache::get(self::CURSOR_KEY, 0);
        $last = $after;
        // Only a pass that reaches the end starts over; a limit, deadline or error resumes after $last.
        $finished = false;

        try {
            $primaries = ProductImage::query()
                ->select(['id', 'product_id', 'image_path'])
                ->where('is_primary', true)
                ->where('id', '>', $after)
                ->whereHas('product', fn ($query) => $query->published())
                ->with('product:id,name')
                ->lazyById(200);

            $stopped = false;
            foreach ($primaries as $image) {
                if ($limit <= $counts[ProductCatalogImages::CREATED] + $counts[ProductCatalogImages::FAILED] || microtime(true) >= $deadline) {
                    $stopped = true;
                    break;
                }
                $last = $image->id;
                if (MetaCatalogFeed::isTester((string) $image->product?->name)) {
                    continue;
                }
                $status = $images->generate((string) $image->image_path);
                $counts[$status]++;
                if ($status === ProductCatalogImages::FAILED) {
                    Log::warning('product.catalog_image_failed', ['product_image_id' => $image->id]);
                }
            }
            $finished = ! $stopped;
        } finally {
            if ($canLimit) {
                set_time_limit($previousLimit);
            }
            Cache::forever(self::CURSOR_KEY, $finished ? 0 : $last);
        }

        $this->info(sprintf('Catalog photos: %d created, %d already there, %d skipped, %d failed.',
            $counts[ProductCatalogImages::CREATED], $counts[ProductCatalogImages::EXISTS], $counts[ProductCatalogImages::SKIPPED], $counts[ProductCatalogImages::FAILED]));

        return self::SUCCESS;
    }
}
