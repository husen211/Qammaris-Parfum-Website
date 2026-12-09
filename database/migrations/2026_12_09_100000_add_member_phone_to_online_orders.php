<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MEMBER-01 step 2: the number an order counts for as a member in Qammaris App (digits, 62…). It is the first
     * number the order got; a recipient number the customer changes later does not move it. Null for every existing
     * order: the Order API falls back to the order's own number, so nothing is rewritten here.
     */
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('member_phone', 20)->nullable()->after('customer_phone');
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn('member_phone');
        });
    }
};
