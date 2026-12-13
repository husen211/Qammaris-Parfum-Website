<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MEMBER-02 step 4 (additive): points and App vouchers used on an order staff made. The App's answer is kept as one
 * locked adjustment (`kind` = member_redemption, `details` = what the App applied), so every total that counts approved
 * adjustments counts it too. `member_redemption_pending` holds what staff asked the App while its answer is not known
 * (a timeout): payment waits until it is resolved. Nullable everywhere; existing rows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_order_adjustments', function (Blueprint $table) {
            $table->string('kind', 20)->nullable()->after('amount');
            $table->json('details')->nullable()->after('kind');
        });
        Schema::table('online_orders', function (Blueprint $table) {
            $table->json('member_redemption_pending')->nullable()->after('keep_stock_confirmed_by');
        });
    }

    public function down(): void
    {
        // MariaDB instant ADD/DROP COLUMN keeps dropped columns as hidden metadata (see 2026_10_09_300001).
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE online_orders FORCE');
            DB::statement('ALTER TABLE online_order_adjustments FORCE');
        }
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn('member_redemption_pending');
        });
        Schema::table('online_order_adjustments', function (Blueprint $table) {
            $table->dropColumn(['kind', 'details']);
        });
    }
};
