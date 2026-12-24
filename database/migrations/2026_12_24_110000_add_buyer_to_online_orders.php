<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MEMBER-03 (additive): who ordered (Pemesan), apart from who receives it (Penerima, `customer_*`). Both columns stay
 * null while they are the same person, so existing orders keep their meaning. `member_phone_proof` is a keyed hash of the
 * number that was proven to be the buyer's; a number that changes afterwards no longer matches it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('buyer_name', 100)->nullable()->after('customer_phone');
            $table->string('buyer_phone', 20)->nullable()->after('buyer_name');
            $table->string('member_phone_proof', 64)->nullable()->after('buyer_phone');
        });
    }

    public function down(): void
    {
        // MariaDB instant ADD/DROP COLUMN keeps dropped columns as hidden metadata (see 2026_10_09_300001).
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE online_orders FORCE');
        }
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn(['buyer_name', 'buyer_phone', 'member_phone_proof']);
        });
    }
};
