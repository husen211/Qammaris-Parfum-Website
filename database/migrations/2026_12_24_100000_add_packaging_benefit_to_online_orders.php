<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** PAPERBAG-01: the member tier that made this order's paperbag free ("gold"); null = the usual price. */
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('packaging_benefit', 20)->nullable()->after('packaging_fee');
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn('packaging_benefit');
        });
    }
};
