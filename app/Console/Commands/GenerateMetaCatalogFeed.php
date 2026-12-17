<?php

namespace App\Console\Commands;

use App\Support\MetaCatalogFeed;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * CAT-META-01: writes the WhatsApp catalog CSV that `/feeds/meta-catalog.csv` serves. Runs every 10 minutes from the
 * scheduler, so no web request does storage checks. When the build fails, lists nothing, or lists fewer than half the
 * products of the previous file, the previous file stays (Meta replaces the whole catalog with each fetch); `--force`
 * writes it anyway after a real, large change.
 */
class GenerateMetaCatalogFeed extends Command
{
    public const DISK = 'local';

    public const PATH = 'feeds/meta-catalog.csv';

    protected $signature = 'qammaris:catalog-feed {--force : Write even when the feed shrinks to less than half of the previous file}';

    private const MIN_KEPT_SHARE = 0.5;

    protected $description = 'Write the WhatsApp (Meta) catalog feed file';

    public function handle(MetaCatalogFeed $feed): int
    {
        try {
            $rows = $feed->rows();
            $csv = $feed->csv($rows);
        } catch (Throwable $error) {
            report($error);
            $this->error('Catalog feed not written; the previous file stays.');

            return self::FAILURE;
        }
        $disk = Storage::disk(self::DISK);
        $previous = $this->previousCount($disk);
        if ($rows === [] || (! $this->option('force') && $previous > 0 && count($rows) < $previous * self::MIN_KEPT_SHARE)) {
            report(new \RuntimeException(sprintf('Meta catalog feed: %d products instead of %d; previous file kept.', count($rows), $previous)));
            $this->error(sprintf('Catalog feed not written: %d products instead of %d; the previous file stays (use --force after a real change).', count($rows), $previous));

            return self::FAILURE;
        }
        $temporary = self::PATH.'.tmp-'.Str::random(8);
        // Written aside, verified, then renamed: Meta never fetches a half-written file.
        if (! $disk->put($temporary, $csv) || $disk->get($temporary) !== $csv || ! $disk->move($temporary, self::PATH)) {
            $disk->delete($temporary);
            $this->error('Catalog feed could not be stored; the previous file stays.');

            return self::FAILURE;
        }
        $this->info(sprintf('Catalog feed: %d products.', count($rows)));

        return self::SUCCESS;
    }

    /** Products in the file served now (0 when there is none). */
    private function previousCount(FilesystemAdapter $disk): int
    {
        if (! $disk->exists(self::PATH)) {
            return 0;
        }
        $handle = $disk->readStream(self::PATH);
        if (! is_resource($handle)) {
            return 0;
        }
        try {
            $count = -1;
            while (fgetcsv($handle, null, ',', '"', '') !== false) {
                $count++;
            }

            return max(0, $count);
        } finally {
            fclose($handle);
        }
    }
}
