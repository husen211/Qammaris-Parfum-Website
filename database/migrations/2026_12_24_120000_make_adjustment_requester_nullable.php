<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MEMBER-03 (additive): a customer who uses their own points at the checkout is no user, so the requester may be empty. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_order_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('requested_by')->nullable()->change();
        });
    }

    /** Stays nullable: requiring it again could fail on rows saved since. */
    public function down(): void {}
};
