<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client request 2026-12-07 (UX-76):
 *
 * - inactive_since: when an active account was switched off. Partners see
 *   accounts switched off in the last 7 days with a "Disabled" tag, so a
 *   customer's slip for an account switched off meanwhile makes sense.
 * - inactive_by_branch: accounts switched off by a branch Suspend /
 *   Offboard, so Reactivate switches back on only those (as users, UX-74).
 *
 * Accounts already off get the time of their last switch-off from the audit
 * log. Active accounts of branches already suspended / offboarded are
 * switched off now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->timestampTz('inactive_since')->nullable();
            $table->boolean('inactive_by_branch')->default(false);
        });

        // audit_logs.created_at is stored in UTC without a time zone.
        DB::statement(<<<'SQL'
            UPDATE payment_accounts a
            SET inactive_since = (
                SELECT MAX(l.created_at) AT TIME ZONE 'UTC'
                FROM audit_logs l
                WHERE l.subject_type = 'payment_account'
                  AND l.subject_id = a.id
                  AND l.old_values->>'status' = 'active'
                  AND l.new_values->>'status' = 'inactive'
            )
            WHERE a.status = 'inactive'
        SQL);

        DB::table('payment_accounts')
            ->where('status', 'active')
            ->whereIn('branch_id', DB::table('branches')->whereIn('status', ['suspended', 'offboarded'])->select('id'))
            ->update(['status' => 'inactive', 'inactive_by_branch' => true, 'inactive_since' => now(), 'paused_until' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn(['inactive_since', 'inactive_by_branch']);
        });
    }
};
