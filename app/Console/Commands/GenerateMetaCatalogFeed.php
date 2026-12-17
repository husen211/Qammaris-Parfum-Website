<?php

namespace App\Console\Commands;

use App\Support\MetaCatalogFeed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * CAT-META-01: writes the WhatsApp catalog CSV that `/feeds/meta-catalog.csv` serves. Runs every 10 minutes from the
 * scheduler, so no web request does storage checks. When the build fails or would drop most products, the previous
 * file stays: Meta replaces the whole catalog with each fetch.
 */
class GenerateMetaCatalogFeed extends Command
{
    public const DISK = 'local';

    public const PATH = 'feeds/meta-catalog.csv';

    protected $signature = 'qammaris:catalog-feed';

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
}
