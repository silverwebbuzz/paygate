<?php

use App\Support\Database\Pg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offline partners (client request 2026-12-02): partners with no website.
 * They make a payment link in the partner portal and send it to their
 * customer themselves.
 *
 * - partners.partner_type: online (website / API, as before) or offline.
 * - partners.link_ttl_minutes: how long a new link stays open (the customer
 *   then has session_ttl_minutes from opening it).
 * - payment_links: one row per link. A deposit link has its pay-in from
 *   the start (the link is the pay-in's payment page); a withdrawal link
 *   gets its payout when the customer sends their bank or UPI details.
 * - transactions.origin 'link': pay-ins and payouts made from a link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->string('partner_type', 10)->default('online');
            $table->unsignedSmallInteger('link_ttl_minutes')->default(15);
        });

        Pg::check('partners', 'partners_partner_type_check', Pg::in('partner_type', ['online', 'offline']));
        Pg::check('partners', 'partners_link_ttl_check', 'link_ttl_minutes BETWEEN 1 AND 1440');

        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_origin_check');
        Pg::check('transactions', 'transactions_origin_check', Pg::in('origin', ['api', 'admin', 'link']));

        Schema::create('payment_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference', 30)->unique();
            $table->foreignUuid('partner_id')->constrained();
            $table->string('direction', 10);
            $table->string('customer_name');
            $table->string('customer_mobile', 20)->nullable();
            $table->bigInteger('amount');
            // Withdrawal links only: open → used (details sent) / cancelled.
            // A deposit link's state is its pay-in's status.
            $table->string('status', 20)->default('open');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->foreignUuid('transaction_id')->nullable()->unique()->constrained();
            $table->timestampTz('expires_at');
            $table->timestampTz('opened_at')->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->timestampsTz();

            $table->index(['partner_id', 'created_at']);
        });

        Pg::check('payment_links', 'payment_links_direction_check', Pg::in('direction', ['payin', 'payout']));
        Pg::check('payment_links', 'payment_links_status_check', Pg::in('status', ['open', 'used', 'cancelled']));
        Pg::check('payment_links', 'payment_links_amount_positive', 'amount > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_links');

        DB::statement("UPDATE transactions SET origin = 'api' WHERE origin = 'link'");
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_origin_check');
        Pg::check('transactions', 'transactions_origin_check', Pg::in('origin', ['api', 'admin']));

        DB::statement('ALTER TABLE partners DROP CONSTRAINT partners_partner_type_check');
        DB::statement('ALTER TABLE partners DROP CONSTRAINT partners_link_ttl_check');

        Schema::table('partners', function (Blueprint $table) {
            $table->dropColumn(['partner_type', 'link_ttl_minutes']);
        });
    }
};
