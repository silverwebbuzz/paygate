<?php

use App\Support\Database\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client request 2026-12-18 (UX-82): the statement Chrome extension.
 *
 * extension_tokens: one active token per branch, made in Manual Entry. Only
 * the SHA-256 of the token is stored; the branch sees it once.
 *
 * extension_lines: bank lines the extension read from the branch's open
 * net-banking page. They wait ("pending") until a branch user checks each
 * one: "Approve & add" makes it a normal Manual Entry line, "Skip" (a
 * personal entry) closes it for good. The fingerprint stops the same line
 * coming back on every send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extension_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->constrained();
            $table->string('token_hash', 64)->unique();
            $table->string('last4', 4);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users');
            $table->timestampTz('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestampsTz();

            $table->index(['branch_id', 'revoked_at']);
        });

        Schema::create('extension_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->constrained();
            $table->foreignUuid('payment_account_id')->constrained();
            $table->foreignUuid('token_id')->constrained('extension_tokens');
            $table->date('value_date');
            $table->string('entry_direction', 10);
            $table->bigInteger('amount');
            $table->string('utr_normalized', 50);
            $table->text('description')->nullable();
            $table->string('balance', 40)->nullable();
            $table->string('fingerprint', 64);
            $table->boolean('account_checked')->default(false);
            $table->string('page_host', 255)->nullable();
            $table->string('status', 10)->default('pending');
            $table->foreignUuid('statement_entry_id')->nullable()->constrained();
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['payment_account_id', 'fingerprint']);
            $table->index(['branch_id', 'status', 'created_at']);
        });

        Pg::check('extension_lines', 'extension_lines_direction_check', Pg::in('entry_direction', ['credit', 'debit']));
        Pg::check('extension_lines', 'extension_lines_status_check', Pg::in('status', ['pending', 'added', 'skipped']));
        Pg::check('extension_lines', 'extension_lines_amount_positive', 'amount > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_lines');
        Schema::dropIfExists('extension_tokens');
    }
};
