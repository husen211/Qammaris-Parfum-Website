<?php

namespace App\Console\Commands;

use App\Models\ProductImage;
use App\Services\ProductListThumbnails;
use App\Services\ProductPhotoCopies;
use App\Services\ProductThumbnails;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POS-PHOTO-01: creates missing POS thumbnails (320 px) for the primary photo of every product linked to Qammaris App.
 * POS-PHOTO-02: the same run creates the 128 px copy for the App product rows next to each one.
 * Runs every minute from the scheduler; existing thumbnails cost one file check, so the first runs do the backfill.
 */
class GenerateProductThumbnails extends Command
{
    protected $signature = 'qammaris:product-thumbnails {--limit=100 : Most thumbnails to create in this run, both sizes together} {--seconds=20 : Stop starting new thumbnails after this many seconds}';

    protected $description = 'Create missing Qammaris POS and App thumbnails for primary product photos';

    public function handle(ProductThumbnails $thumbnails, ProductListThumbnails $listThumbnails): int
    {
        if (! $thumbnails->available()) {
            $this->error('GD WebP encoding is not available; no thumbnails created.');

            return self::FAILURE;
        }
        $limit = max(1, (int) $this->option('limit'));
        $seconds = max(1, (int) $this->option('seconds'));
        $deadline = microtime(true) + $seconds;
        $sizes = ['320 px' => $thumbnails, '128 px' => $listThumbnails];
        $empty = [ProductPhotoCopies::CREATED => 0, ProductPhotoCopies::EXISTS => 0, ProductPhotoCopies::SKIPPED => 0, ProductPhotoCopies::FAILED => 0];
        $counts = array_map(fn () => $empty, $sizes);
        $spent = 0;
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
                if ($sizes === []) {
                    break;
                }
                foreach ($sizes as $size => $copies) {
                    if ($limit <= $spent || microtime(true) >= $deadline) {
                        break 2;
                    }
                    try {
                        $status = $copies->generate((string) $image->image_path);
                    } catch (Throwable $exception) {
                        // A size that cannot work at all (for example a bad directory setting) stops for this run only,
                        // so the other size keeps being made.
                        report($exception);
                        $counts[$size][ProductPhotoCopies::FAILED]++;
                        unset($sizes[$size]);

                        continue;
                    }
                    $counts[$size][$status]++;
                    if ($status === ProductPhotoCopies::CREATED || $status === ProductPhotoCopies::FAILED) {
                        $spent++;
                    }
                    if ($status === ProductPhotoCopies::FAILED) {
                        Log::warning('product.thumbnail_failed', ['product_image_id' => $image->id, 'size' => $size]);
                    }
                }
            }
        } finally {
            if ($canLimit) {
                set_time_limit($previousLimit);
            }
        }

        foreach ($counts as $size => $count) {
            $this->info(sprintf('Thumbnails %s: %d created, %d already there, %d skipped, %d failed.', $size,
                $count[ProductPhotoCopies::CREATED], $count[ProductPhotoCopies::EXISTS], $count[ProductPhotoCopies::SKIPPED], $count[ProductPhotoCopies::FAILED]));
        }

        return self::SUCCESS;
    }
}
