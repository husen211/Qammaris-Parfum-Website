<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DB-INDEX-01: the Order API change feed (OrderApiReadController::batch) reads V2 orders by updated_at, then id,
     * on every App poll. Without this index MySQL sorts every V2 order on each page as the table grows.
     */
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->index(['state_model', 'updated_at', 'id'], 'online_orders_change_feed_index');
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropIndex('online_orders_change_feed_index');
        });
    }
};
