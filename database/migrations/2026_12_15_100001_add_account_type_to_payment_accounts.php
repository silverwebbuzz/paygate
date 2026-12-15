<?php

use App\Support\Database\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client request 2026-12-15 (UX-81): each bank / UPI account has a type,
 * chosen when it is added and locked afterwards: Only Bank, Only UPI, or
 * Both Bank and UPI. "Both" accounts keep their on/off switches.
 *
 * Existing accounts get their type from the details that are SAVED, not
 * from the switches: an account with a UPI ID switched off for a while is
 * still "Both", so it does not lose its UPI forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->string('account_type', 10)->default('both');
        });

        DB::statement(<<<'SQL'
            UPDATE payment_accounts
            SET account_type = CASE
                WHEN account_number_hash IS NOT NULL AND upi_id_hash IS NOT NULL THEN 'both'
                WHEN upi_id_hash IS NOT NULL THEN 'upi'
                ELSE 'bank'
            END
        SQL);

        Pg::check('payment_accounts', 'payment_accounts_type_check', Pg::in('account_type', ['bank', 'upi', 'both']));
        // An "Only Bank" account never has UPI on, and the other way round.
        Pg::check('payment_accounts', 'payment_accounts_type_methods', "(account_type <> 'bank' OR NOT is_upi_enabled) AND (account_type <> 'upi' OR NOT is_bank_enabled)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payment_accounts DROP CONSTRAINT IF EXISTS payment_accounts_type_methods');
        DB::statement('ALTER TABLE payment_accounts DROP CONSTRAINT IF EXISTS payment_accounts_type_check');

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('account_type');
        });
    }
};
