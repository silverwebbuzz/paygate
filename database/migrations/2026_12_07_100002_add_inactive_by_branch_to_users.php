<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Branch Suspend / Offboard switches its users off (client request
 * 2026-12-07, UX-74). inactive_by_branch marks the users the branch switched
 * off, so reactivating a suspended branch switches back on only those, not a
 * user who was already inactive before.
 *
 * Branches already suspended or offboarded before this change get the same
 * rule now: their active users are switched off (they are logged out on
 * their next request).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('inactive_by_branch')->default(false);
        });

        DB::table('users')
            ->where('type', 'branch')
            ->where('status', 'active')
            ->whereIn('branch_id', DB::table('branches')->whereIn('status', ['suspended', 'offboarded'])->select('id'))
            ->update(['status' => 'suspended', 'inactive_by_branch' => true, 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('inactive_by_branch');
        });
    }
};
