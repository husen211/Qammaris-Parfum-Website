<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** W2: App products the feed sync skipped as invalid, kept until the App sends them again in a valid shape. */
    public function up(): void
    {
        Schema::table('qammaris_app_sync_states', function (Blueprint $table) {
            $table->json('skipped_products')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('qammaris_app_sync_states', function (Blueprint $table) {
            $table->dropColumn('skipped_products');
        });
    }
};
