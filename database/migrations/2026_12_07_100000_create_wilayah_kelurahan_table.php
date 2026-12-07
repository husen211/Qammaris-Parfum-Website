<?php

use App\Support\Wilayah;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ORD-30 (ADR-064): reference list of Indonesian desa/kelurahan with kecamatan, kota, provinsi and kode pos for the
 * checkout's destination search. Additive; no existing table changes. The rows come from the committed
 * database/data/wilayah_kelurahan.tsv.gz (MIT, see its NOTICE) and are loaded here, so a deploy that runs
 * `migrate --force` also fills the table. Loading is idempotent (`php artisan qammaris:wilayah-import` repeats it).
 * Tests start with an empty table and add the rows they need.
 *
 * MySQL commits CREATE TABLE at once, so a load that stops halfway (memory, timeout) leaves the table without this
 * migration recorded. The table is therefore created only when missing, and the load commits in chunks of 500 rows
 * and upserts on `kode`: running `migrate` again finishes the job (docs/runbooks/WILAYAH_KELURAHAN.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Wilayah::TABLE)) {
            Schema::create(Wilayah::TABLE, function (Blueprint $table) {
                $table->string('kode', 13)->primary();
                $table->string('kelurahan', 100);
                $table->string('kecamatan', 100);
                $table->string('kota', 100);
                $table->string('provinsi', 60);
                $table->char('kodepos', 5)->nullable()->index();
                // Lower-case "kelurahan kecamatan kota provinsi kodepos" without punctuation, for the search.
                $table->string('search', 320);
            });
        }

        if (! app()->runningUnitTests()) {
            Wilayah::import();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Wilayah::TABLE);
    }
};
