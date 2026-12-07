<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pause an account for a short time (client request 2026-12-07, UX-73).
 * While paused_until is in the future, new customers are not sent to the
 * account, but it stays active, so Manual Entry still lists it. When the
 * time passes the account takes customers again by itself: no job needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->timestampTz('paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('paused_until');
        });
    }
};
