<?php

use App\Support\Database\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client request 2026-12-29 (UX-87): Daily Statements. The bank statement
 * file a branch uploads for one account and one date, for Admin to check.
 * Only a kept file: its lines are never read and no deposit changes.
 *
 * Replacing a file keeps the old row (replaced_at): one current row per
 * account and date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->constrained();
            $table->foreignUuid('payment_account_id')->constrained();
            $table->date('statement_date');
            $table->foreignUuid('file_id')->nullable()->constrained('files');
            $table->string('status', 10)->default('uploaded');
            $table->string('note', 500)->nullable();
            $table->foreignUuid('uploaded_by')->constrained('users');
            $table->foreignUuid('checked_by')->nullable()->constrained('users');
            $table->timestampTz('checked_at')->nullable();
            $table->string('wrong_reason', 500)->nullable();
            $table->timestampTz('replaced_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['payment_account_id', 'statement_date']);
            $table->index(['branch_id', 'statement_date']);
        });

        Pg::check('daily_statements', 'daily_statements_status_check', Pg::in('status', ['uploaded', 'checked', 'wrong']));
        DB::statement('CREATE UNIQUE INDEX daily_statements_one_current ON daily_statements (payment_account_id, statement_date) WHERE replaced_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_statements');
    }
};
