<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ORD-33 (additive): the kelurahan (wilayah_kelurahan.kode) a delivery goes to, on the order and on a saved address,
 * so J&T is priced again later from the Biteship area of that kelurahan instead of a postcode alone. Nullable: older
 * rows keep working with their postcode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('wilayah_kode', 13)->nullable()->after('subdistrict');
        });
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->string('wilayah_kode', 13)->nullable()->after('postcode');
        });
    }

    public function down(): void
    {
        // See 2026_10_09_200001: a MariaDB rebuild first, so dropping after an earlier rollback passes the row-size check.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE customer_addresses FORCE');
        }
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->dropColumn('wilayah_kode');
        });
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn('wilayah_kode');
        });
    }
};
