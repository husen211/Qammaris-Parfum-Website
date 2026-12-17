<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Re-encoded copies of stored product photos (POS-PHOTO-01 thumbnails, CAT-META-01 catalog JPEGs).
 *
 * One copy per stored photo, in its own flat directory on the product disk and named after the original path (a nested
 * path also gets a short hash so it cannot meet a flat name), so a replaced photo gets a new file and a copy URL never
 * changes content. A copy only appears under its final name once it is complete and verified.
 * Originals are only read. Generation runs from the scheduler, never in a request.
 */
abstract class ProductPhotoCopies
{
    public const CREATED = 'created';

    public const EXISTS = 'exists';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    private const MAX_SOURCE_BYTES = 12 * 1024 * 1024;

    private const MAX_SOURCE_PIXELS = 25_000_000;

    /** A failed or interrupted photo is not tried again for a day, so one bad file cannot stall every run. */
    private const RETRY_AFTER_SECONDS = 86_400;

    private bool $directoryChecked = false;

    public function __construct(protected ProductMediaStorage $media) {}

    /** Whether this PHP can write the copy format. */
    abstract public function available(): bool;

    /** File extension of the copies, without the dot. */
    abstract protected function extension(): string;

    /** `media.*` config key naming the copies' directory, and its default. @return array{0: string, 1: string} */
    abstract protected function directorySetting(): array;

    /** Cache key prefix that marks a photo whose copy failed. */
    abstract protected function attemptPrefix(): string;

    /** Encodes the copy from the decoded, upright photo; null when it cannot be encoded. Must not destroy $source. */
    abstract protected function render(\GdImage $source): ?string;

    /** Public URL of an existing copy, or null (no photo, foreign path, not generated yet). */
    public function url(?string $imagePath): ?string
    {
        // A bad copy setting only drops the copy; whatever is built around it stays intact.
        try {
            return $this->existingUrl($imagePath);
        } catch (Throwable $error) {
            report($error);

            return null;
        }
    }

    /** Like url(), but a storage or setting failure throws instead of reading as "no copy". */
    public function existingUrl(?string $imagePath): ?string
    {
        $target = $this->pathFor($imagePath);

        return $target !== null && $this->disk()->exists($target) ? $this->disk()->url($target) : null;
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

        return $this->directory().'/'.$name.'.'.$this->extension();
    }

    /**
     * Whether a copy that does not exist yet can still be made: a local product photo whose original is stored and
     * whose last attempt did not fail. Storage failures throw.
     */
    public function pending(string $imagePath): bool
    {
        $source = $this->media->normalizeProductPath($imagePath);
        if ($source === null || $this->pathFor($source) === null || Cache::has($this->attemptPrefix().sha1($source))) {
            return false;
        }

        return $this->disk()->exists($source);
    }

    /** Creates the copy when it is missing. Returns one of the status constants; never throws for a bad photo. */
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
            throw new RuntimeException(sprintf('GD %s encoding is not available.', strtoupper($this->extension())));
        }
        $attempt = $this->attemptPrefix().sha1($source);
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

    /** Runs an image writer such as imagewebp() into a string; null when it fails or writes nothing. */
    protected function capture(callable $write): ?string
    {
        ob_start();
        try {
            $ok = $write();
            $encoded = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $ok && is_string($encoded) && $encoded !== '' ? $encoded : null;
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

        try {
            $source = $this->orient($source, $bytes, $size[2] ?? null);
            $encoded = $this->render($source);

            return $encoded !== null && @getimagesizefromstring($encoded) ? $encoded : null;
        } finally {
            imagedestroy($source);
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
     * server. Files get their public mode from the disk visibility; the one copy directory is set here.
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
        [$key, $default] = $this->directorySetting();
        $directory = trim((string) config('media.'.$key, $default), " /\\\t\n\r\0\x0B");
        if ($directory === '' || $this->media->normalizeLocalPath($directory) !== $directory) {
            throw new RuntimeException('Product photo copy directory is not configured safely.');
        }

        return $directory;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk($this->media->diskName());
    }
}
