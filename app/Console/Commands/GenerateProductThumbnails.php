<?php

namespace App\Console\Commands;

use App\Models\ProductImage;
use App\Services\ProductThumbnails;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * POS-PHOTO-01: creates missing POS thumbnails for the primary photo of every product linked to Qammaris App.
 * Runs every minute from the scheduler; existing thumbnails cost one file check, so the first runs do the backfill.
 */
class GenerateProductThumbnails extends Command
{
    protected $signature = 'qammaris:product-thumbnails {--limit=100 : Most thumbnails to create in this run} {--seconds=20 : Stop starting new thumbnails after this many seconds}';

    protected $description = 'Create missing Qammaris POS thumbnails for primary product photos';

    public function handle(ProductThumbnails $thumbnails): int
    {
        if (! $thumbnails->available()) {
            $this->error('GD WebP encoding is not available; no thumbnails created.');

            return self::FAILURE;
        }
        $limit = max(1, (int) $this->option('limit'));
        $seconds = max(1, (int) $this->option('seconds'));
        $deadline = microtime(true) + $seconds;
        $counts = [ProductThumbnails::CREATED => 0, ProductThumbnails::EXISTS => 0, ProductThumbnails::SKIPPED => 0, ProductThumbnails::FAILED => 0];
        // A photo that hangs the decoder ends this run instead of holding the scheduler lock. Skipped where the host
        // disables the function; the previous limit is restored for whatever runs next in the same process.
        $canLimit = function_exists('set_time_limit');
        $previousLimit = (int) ini_get('max_execution_time');
        if ($canLimit) {
            set_time_limit($seconds + 40);
        }

        try {
            $images = ProductImage::query()
                ->select(['id', 'product_id', 'image_path'])
                ->where('is_primary', true)
                ->whereHas('product', fn ($query) => $query->whereHas('qammarisAppIdentity'))
                ->lazyById(200);

            foreach ($images as $image) {
                if ($limit <= $counts[ProductThumbnails::CREATED] + $counts[ProductThumbnails::FAILED] || microtime(true) >= $deadline) {
                    break;
                }
                $status = $thumbnails->generate((string) $image->image_path);
                $counts[$status]++;
                if ($status === ProductThumbnails::FAILED) {
                    Log::warning('product.thumbnail_failed', ['product_image_id' => $image->id]);
                }
            }
        } finally {
            if ($canLimit) {
                set_time_limit($previousLimit);
            }
        }

        $this->info(sprintf('Thumbnails: %d created, %d already there, %d skipped, %d failed.',
            $counts[ProductThumbnails::CREATED], $counts[ProductThumbnails::EXISTS], $counts[ProductThumbnails::SKIPPED], $counts[ProductThumbnails::FAILED]));

        return self::SUCCESS;
    }
}
