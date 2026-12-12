<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ORD-34 (additive): the SHA-256 of the customer link a browser actually opened, kept on its "Pesanan Saya" entry, so a
 * link made again by staff never reaches a browser that only held the old one. Nullable: entries saved before this
 * column are never shown (they cannot prove which link they opened) and disappear when that list is next viewed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_order_history_entries', function (Blueprint $table) {
            $table->char('token_hash', 64)->nullable()->after('online_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('guest_order_history_entries', function (Blueprint $table) {
            $table->dropColumn('token_hash');
        });
    }
};
