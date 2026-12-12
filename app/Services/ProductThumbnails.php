<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * POS-PHOTO-01 (issue #208): small compressed copies of product photos for the Qammaris POS product grid.
 *
 * One WebP per stored photo, at most 320 px on the longest side, in its own flat directory on the product disk and
 * named after the original path (a nested path also gets a short hash so it cannot meet a flat name), so a replaced
 * photo gets a new file and a thumbnail URL never changes content. A thumbnail only appears under its final name once
 * it is complete and verified.
 * Originals are only read. Generation runs from the scheduler (`qammaris:product-thumbnails`), never in a request.
 */
class ProductThumbnails
{
    public const MAX_SIDE = 320;

    public const CREATED = 'created';

    public const EXISTS = 'exists';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    private const QUALITY = 78;

    private const MAX_SOURCE_BYTES = 12 * 1024 * 1024;

    private const MAX_SOURCE_PIXELS = 25_000_000;

    /** A failed or interrupted photo is not tried again for a day, so one bad file cannot stall every run. */
    private const RETRY_AFTER_SECONDS = 86_400;

    private bool $directoryChecked = false;

    public function __construct(private ProductMediaStorage $media) {}

    public function available(): bool
    {
        return extension_loaded('gd') && function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0;
    }

    /** Public URL of an existing thumbnail, or null (no photo, foreign path, not generated yet). */
    public function url(?string $imagePath): ?string
    {
        // A bad thumbnail setting only drops the thumbnail; the product-links rows around it stay intact.
        try {
            $target = $this->pathFor($imagePath);

            return $target !== null && $this->disk()->exists($target) ? $this->disk()->url($target) : null;
        } catch (Throwable $error) {
            report($error);

            return null;
        }
    }

    public function pathFor(?string $imagePath): ?string
    {
        $source = $this->media->normalizeProductPath($imagePath);
        if ($source === null) {
            return null;
        }
        // Trimmed exactly like ProductMediaStorage, which produced $source.
        $prefix = trim((string) config('media.product_directory', 'products'), " /\\\t\n\r\0\x0B").'/';
        if (! str_starts_with($source, $prefix)) {
            return null;
        }
        $relative = substr($source, strlen($prefix));
        $name = str_contains($relative, '/') ? str_replace('/', '__', $relative).'-'.substr(sha1($relative), 0, 8) : $relative;

        return $this->directory().'/'.$name.'.webp';
    }

    /** Creates the thumbnail when it is missing. Returns one of the status constants; never throws for a bad photo. */
    public function generate(string $imagePath): string
    {
        $source = $this->media->normalizeProductPath($imagePath);
        $target = $this->pathFor($source);
        if ($source === null || $target === null) {
            return self::SKIPPED;
        }
        $disk = $this->disk();
        if ($disk->exists($target)) {
            return self::EXISTS;
        }
        if (! $this->available()) {
            throw new RuntimeException('GD WebP encoding is not available.');
        }
        $attempt = 'product-thumbnail-attempt:'.sha1($source);
        if (Cache::has($attempt)) {
            return self::SKIPPED;
        }
        // Set before decoding: a photo that kills the process stays marked and is skipped by the next runs.
        Cache::put($attempt, true, self::RETRY_AFTER_SECONDS);
        $temporary = $target.'.tmp-'.Str::random(8);

        try {
            if (! $disk->exists($source) || $disk->size($source) > self::MAX_SOURCE_BYTES) {
                return self::FAILED;
            }
            $encoded = $this->encode((string) $disk->get($source));
            if ($encoded === null) {
                return self::FAILED;
            }
            // Written aside, verified, then renamed: an interrupted write never leaves a broken file under the real name.
            if (! $disk->put($temporary, $encoded, ['visibility' => 'public']) || $disk->get($temporary) !== $encoded || ! $disk->move($temporary, $target)) {
                return self::FAILED;
            }
            $this->ensurePublicDirectory($disk);
            Cache::forget($attempt);

            return self::CREATED;
        } catch (Throwable $error) {
            report($error);

            return self::FAILED;
        } finally {
            try {
                if ($disk->exists($temporary)) {
                    $disk->delete($temporary);
                }
            } catch (Throwable $error) {
                report($error);
            }
        }
    }

    private function encode(string $bytes): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if (! $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS || ! $this->fitsMemory($size[0], $size[1])) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        $output = null;

        try {
            $source = $this->orient($source, $bytes, $size[2] ?? null);
            $width = imagesx($source);
            $height = imagesy($source);
            $scale = min(1, self::MAX_SIDE / max($width, $height));
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $output = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($output, false);
            imagesavealpha($output, true);
            imagefill($output, 0, 0, imagecolorallocatealpha($output, 255, 255, 255, 127));
            if (! imagecopyresampled($output, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                return null;
            }
            ob_start();
            try {
                $ok = imagewebp($output, null, self::QUALITY);
                $encoded = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            return $ok && is_string($encoded) && $encoded !== '' && @getimagesizefromstring($encoded) ? $encoded : null;
        } finally {
            imagedestroy($source);
            if ($output !== null) {
                imagedestroy($output);
            }
        }
    }

    /** Phone JPEGs can carry a rotation flag that browsers apply; apply it too when PHP can read it. */
    private function orient(\GdImage $image, string $bytes, ?int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }
        // A memory stream, not a data: URL, which needs allow_url_fopen.
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return $image;
        }
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
        } finally {
            fclose($stream);
        }
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }

    private function fitsMemory(int $width, int $height): bool
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return true;
        }
        $bytes = (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };

        return memory_get_usage(true) + $width * $height * 10 + 32 * 1024 * 1024 <= $bytes;
    }

    /**
     * The production scheduler runs with umask 077, which would leave a newly created directory unreadable for the web
     * server. Files get their public mode from the disk visibility; the one thumbnail directory is set here.
     */
    private function ensurePublicDirectory(FilesystemAdapter $disk): void
    {
        if ($this->directoryChecked) {
            return;
        }
        $this->directoryChecked = true;
        try {
            $disk->setVisibility($this->directory(), 'public');
        } catch (Throwable) {
            // Object storage has no directory permissions.
        }
    }

    private function directory(): string
    {
        $directory = trim((string) config('media.product_thumbnail_directory', 'product-thumbs'), " /\\\t\n\r\0\x0B");
        if ($directory === '' || $this->media->normalizeLocalPath($directory) !== $directory) {
            throw new RuntimeException('Product thumbnail directory is not configured safely.');
        }

        return $directory;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk($this->media->diskName());
    }
}
