<?php

namespace App\Services;

/**
 * POS-PHOTO-01 (issue #208): small compressed copies of product photos for the Qammaris POS product grid.
 *
 * One WebP per stored photo, at most `MAX_SIDE` px on the longest side (never enlarged), in
 * `media.product_thumbnail_directory`. Naming, atomic writes and retry rules are shared with the other photo copies
 * (ProductPhotoCopies). Generation runs from the scheduler (`qammaris:product-thumbnails`), never in a request.
 * ProductListThumbnails is the same copy at a smaller size.
 */
class ProductThumbnails extends ProductPhotoCopies
{
    public const MAX_SIDE = 320;

    private const QUALITY = 78;

    public function available(): bool
    {
        return extension_loaded('gd') && function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0;
    }

    protected function extension(): string
    {
        return 'webp';
    }

    protected function directorySetting(): array
    {
        return ['product_thumbnail_directory', 'product-thumbs'];
    }

    protected function attemptPrefix(): string
    {
        return 'product-thumbnail-attempt:';
    }

    protected function render(\GdImage $source): ?string
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, static::MAX_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $output = imagecreatetruecolor($targetWidth, $targetHeight);

        try {
            imagealphablending($output, false);
            imagesavealpha($output, true);
            imagefill($output, 0, 0, imagecolorallocatealpha($output, 255, 255, 255, 127));
            if (! imagecopyresampled($output, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                return null;
            }

            return $this->capture(fn () => imagewebp($output, null, self::QUALITY));
        } finally {
            imagedestroy($output);
        }
    }
}
