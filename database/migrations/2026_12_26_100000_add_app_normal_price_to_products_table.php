<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** APP-DISCOUNT-01: the App's normal price while it discounts a product; the Owner's own compare price stays apart. */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('app_normal_price', 10, 2)->nullable()->after('compare_at_price');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('app_normal_price');
        });
    }
};
