<?php

namespace App\Console\Commands;

use App\Support\Wilayah;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** ORD-30 (ADR-064): (re)loads the desa/kelurahan reference from the committed data file; idempotent. */
class ImportWilayah extends Command
{
    protected $signature = 'qammaris:wilayah-import';

    protected $description = 'Load the desa/kelurahan reference (database/data/wilayah_kelurahan.tsv.gz) used by the checkout destination search';

    public function handle(): int
    {
        $count = Wilayah::import();
        $this->info("{$count} desa/kelurahan loaded; ".DB::table(Wilayah::TABLE)->count().' rows in '.Wilayah::TABLE.'.');

        return self::SUCCESS;
    }
}
