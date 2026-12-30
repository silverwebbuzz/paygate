<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client request 2026-12-30 (UX-88): whoever raises "Not received" (the
 * partner, or Admin for it) ticks which transfers of the payout didn't
 * arrive. Returns raised before this keep both columns empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_returns', function (Blueprint $table) {
            // payout_payments ids reported and still to be checked by the branch.
            $table->jsonb('reported_payment_ids')->nullable();
            // Their total, in paise.
            $table->bigInteger('reported_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payout_returns', function (Blueprint $table) {
            $table->dropColumn(['reported_payment_ids', 'reported_amount']);
        });
    }
};
