<?php

namespace App\Console\Commands;

use App\Support\MetaCatalogFeed;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * CAT-META-01: writes the WhatsApp catalog CSV that `/feeds/meta-catalog.csv` serves, and from the same rows the Google
 * Merchant Center file behind `/feeds/google-merchant.txt` (CAT-GOOGLE-01) and the in-store availability file behind
 * `/feeds/google-local-inventory.txt` (CAT-GOOGLE-02). Runs every 10 minutes from the scheduler,
 * so no web request does storage checks. When the build fails, lists nothing, or lists fewer than half the products of
 * the previous file, all previous files stay (Meta and Google replace the whole catalog with each fetch); the local
 * inventory file has the same guard on its own rows. `--force` writes them anyway after a real, large change.
 */
class GenerateMetaCatalogFeed extends Command
{
    public const DISK = 'local';

    public const PATH = 'feeds/meta-catalog.csv';

    public const GOOGLE_PATH = 'feeds/google-merchant.txt';

    public const GOOGLE_LOCAL_PATH = 'feeds/google-local-inventory.txt';

    protected $signature = 'qammaris:catalog-feed {--force : Write even when the feed shrinks to less than half of the previous file}';

    private const MIN_KEPT_SHARE = 0.5;

    protected $description = 'Write the WhatsApp (Meta) and Google Merchant Center catalog and local inventory feed files';

    public function handle(MetaCatalogFeed $feed): int
    {
        $disk = Storage::disk(self::DISK);
        $storeCode = trim((string) config('services.google_merchant.store_code'));
        if ($storeCode === '' && $disk->exists(self::GOOGLE_LOCAL_PATH) && ! $disk->delete(self::GOOGLE_LOCAL_PATH)) {
            // No store code any more: an old file would keep claiming stale in-store stock on Google Maps.
            report(new \RuntimeException('Local inventory file could not be deleted after the store code was cleared.'));
            $this->error('The local inventory file could not be deleted after the store code was cleared.');

            return self::FAILURE;
        }
        try {
            $rows = $feed->rows();
            $csv = $feed->csv($rows);
            $tsv = $feed->googleTsv($rows);
            $local = $storeCode !== '' ? $feed->googleLocalTsv($rows, $storeCode) : null;
        } catch (Throwable $error) {
            report($error);
            $this->error('Catalog feed not written; the previous file stays.');

            return self::FAILURE;
        }
        $previous = $this->previousCount($disk, self::PATH, ',');
        if ($rows === [] || (! $this->option('force') && $previous > 0 && count($rows) < $previous * self::MIN_KEPT_SHARE)) {
            report(new \RuntimeException(sprintf('Meta catalog feed: %d products instead of %d; previous file kept.', count($rows), $previous)));
            $this->error(sprintf('Catalog feed not written: %d products instead of %d; the previous file stays (use --force after a real change).', count($rows), $previous));

            return self::FAILURE;
        }
        $files = [self::PATH => $csv, self::GOOGLE_PATH => $tsv];
        if ($local !== null) {
            // No own shrink guard on purpose: fewer lines only shows fewer products "in store" on Maps, while a kept old
            // file would keep claiming stock that has since sold out.
            $files[self::GOOGLE_LOCAL_PATH] = $local;
        }
        if (! $this->store($disk, $files)) {
            $this->error('Catalog feed could not be stored; the previous files stay.');

            return self::FAILURE;
        }
        $this->info(sprintf('Catalog feed: %d products.', count($rows)));

        return self::SUCCESS;
    }

    /**
     * Every file is written aside and verified before any is renamed, so Meta and Google never fetch a half-written
     * file and a failed write leaves all previous files. Only a failing rename itself (after all checks) can leave
     * the first file new and the second old.
     *
     * @param  array<string, string>  $files  path => contents
     */
    private function store(FilesystemAdapter $disk, array $files): bool
    {
        $temporary = [];
        foreach ($files as $path => $contents) {
            $temporary[$path] = $path.'.tmp-'.Str::random(8);
            if (! $disk->put($temporary[$path], $contents) || $disk->get($temporary[$path]) !== $contents) {
                $disk->delete(array_values($temporary));

                return false;
            }
        }
        foreach ($temporary as $path => $aside) {
            if (! $disk->move($aside, $path)) {
                $disk->delete(array_values($temporary));

                return false;
            }
        }

        return true;
    }

    /** Products in the file served now (0 when there is none). */
    private function previousCount(FilesystemAdapter $disk, string $path, string $separator): int
    {
        if (! $disk->exists($path)) {
            return 0;
        }
        $handle = $disk->readStream($path);
        if (! is_resource($handle)) {
            return 0;
        }
        try {
            $count = -1;
            while (fgetcsv($handle, null, $separator, '"', '') !== false) {
                $count++;
            }

            return max(0, $count);
        } finally {
            fclose($handle);
        }
    }
}
