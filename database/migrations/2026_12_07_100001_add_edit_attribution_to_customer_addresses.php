<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ORD-31 (additive): staff can edit a saved address, so who last edited it and when are kept on the row. `updated_at`
 * cannot say this: reusing an address for an order or saving it again at handover also moves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->unsignedBigInteger('edited_by')->nullable()->after('confirmed_by');
            $table->timestamp('edited_at')->nullable()->after('edited_by');
        });
    }

    public function down(): void
    {
        // See 2026_10_09_200001: a MariaDB rebuild first, so dropping after an earlier rollback passes the row-size check.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE customer_addresses FORCE');
        }
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->dropColumn(['edited_by', 'edited_at']);
        });
    }
};
