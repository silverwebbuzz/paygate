<?php

namespace Tests\Feature\Payouts;

use App\Domain\Allocation\UsageCounters;
use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Customer\Models\PartnerCustomer;
use App\Domain\Ledger\Ledger;
use App\Domain\Notification\Enums\Alert;
use App\Domain\Notification\Notifications\PortalAlert;
use App\Domain\Payout\Models\PayoutBeneficiary;
use App\Domain\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

class PayoutTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        $this->buildNetwork();
        $this->partner->update(['is_payout_enabled' => true, 'payout_webhook_url' => 'https://atoz.example/hooks/payout']);
        $this->rate('partner', $this->partner->id, 'withdrawal', '5');
        $this->rate('branch', $this->branch->id, 'withdrawal', '3');
        $this->operator = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create();
    }

    /**
     * Gives the partner a balance at a branch (as deposits would).
     */
    private function fund(Branch $branch, int $amount): void
    {
        DB::transaction(function () use ($branch, $amount) {
            $ledger = app(Ledger::class);
            $ledger->post('adjustment', [
                $ledger->account(Ledger::PARTNER_POSITION, $this->partner->id, $branch->id) => $amount,
                $ledger->account(Ledger::SETTLEMENT_CLEARING) => -$amount,
            ], null, 'Test funding');
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return [
            'order_id' => 'WD-'.bin2hex(random_bytes(4)),
            'amount' => 9000,
            'customer' => ['id' => 'cust-9'],
            'beneficiary' => ['type' => 'bank', 'name' => 'Ravi Kumar', 'account_number' => '5010 0482 7166 40', 'ifsc' => 'hdfc0001203', 'bank_name' => 'HDFC Bank'],
            ...$overrides,
        ];
    }

    private function position(?Branch $branch = null): array
    {
        return app(Ledger::class)->partnerPositions($this->partner->id)[($branch ?? $this->branch)->id] ?? ['balance' => 0, 'reserved' => 0];
    }

    public function test_a_payout_holds_amount_plus_fee_and_goes_to_the_branch_queue()
    {
        $this->fund($this->branch, 9400); // ₹94.00

        $data = $this->api('POST', '/v1/payouts', $this->body(['amount' => 8000]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.fee', 400)
            ->assertJsonPath('data.beneficiary.account', 'XXXX6640')
            ->assertJsonMissingPath('data.branch')
            ->json('data');

        $this->assertMatchesRegularExpression('/^PO\d{6}[A-Z2-9]{8}$/', $data['id']);
        $this->assertSame(['balance' => 9400, 'reserved' => 8400], $this->position());

        $payout = Transaction::where('reference', $data['id'])->firstOrFail();
        $this->assertSame($this->branch->id, $payout->branch_id);
        $beneficiary = PayoutBeneficiary::findOrFail($payout->id);
        $this->assertSame('50100482716640', $beneficiary->account_number_encrypted);
        $this->assertStringNotContainsString('50100482716640', (string) json_encode(DB::table('payout_beneficiaries')->first()));
    }

    /**
     * Client request 2026-11-18: the partner's balance isn't checked; only
     * the daily withdrawal limit.
     */
    public function test_the_balance_is_not_checked_only_the_daily_withdrawal_limit()
    {
        $this->fund($this->branch, 1000);

        // ₹90 + fee is more than the ₹10 balance: created anyway.
        $this->api('POST', '/v1/payouts', $this->body(['amount' => 9000]))->assertCreated();
        $this->assertSame(1, Transaction::where('direction', 'payout')->count());

        // The daily withdrawal limit still refuses.
        $this->partner->update(['withdrawal_daily_limit' => 15000]);
        $this->api('POST', '/v1/payouts', $this->body(['order_id' => 'WD-2', 'amount' => 9000]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'daily_limit_reached');
        $this->assertSame(1, Transaction::where('direction', 'payout')->count());
    }

    public function test_branches_take_turns_whatever_balance_each_holds()
    {
        $empty = Branch::factory()->create();
        $this->mapPair($this->partner, $empty);
        $this->rate('branch', $empty->id, 'withdrawal', '3');
        $this->fund($this->branch, 100000);

        $first = $this->api('POST', '/v1/payouts', $this->body())->assertCreated()->json('data.id');
        $second = $this->api('POST', '/v1/payouts', $this->body())->assertCreated()->json('data.id');

        $this->assertEqualsCanonicalizing(
            [$this->branch->id, $empty->id],
            Transaction::whereIn('reference', [$first, $second])->pluck('branch_id')->all(),
        );
        $this->assertSame(9450, $this->position($empty)['reserved']);
        $this->assertSame(9450, $this->position()['reserved']);

        $this->api('GET', '/v1/balance')->assertOk()->assertJsonPath('data.available', 100000 - 18900);
        // More than the available balance: created anyway (balance not checked).
        $this->api('POST', '/v1/payouts', $this->body(['amount' => 80000]))->assertCreated();
    }

    public function test_admin_is_alerted_about_short_branches_and_refused_payouts()
    {
        Notification::fake();
        $admin = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();
        $empty = Branch::factory()->create();
        $this->mapPair($this->partner, $empty);
        $this->rate('branch', $empty->id, 'withdrawal', '3');
        $this->fund($this->branch, 100000);
        $sent = fn (Alert $type) => Notification::sent($admin, PortalAlert::class, fn (PortalAlert $alert) => $alert->alert === $type);

        $this->api('POST', '/v1/payouts', $this->body())->assertCreated();
        $this->api('POST', '/v1/payouts', $this->body())->assertCreated();

        $this->assertCount(1, $sent(Alert::PayoutShortBranch));
        $this->assertStringContainsString($empty->name, $sent(Alert::PayoutShortBranch)->first()->body);

        $this->branch->update(['withdrawal_max_amount' => 5000]);
        $empty->update(['withdrawal_max_amount' => 5000]);
        $this->api('POST', '/v1/payouts', $this->body())->assertJsonPath('error.code', 'no_branch_available');
        $this->api('POST', '/v1/payouts', $this->body())->assertJsonPath('error.code', 'no_branch_available');

        $this->assertCount(1, $sent(Alert::PayoutNoBranch));
    }

    public function test_branches_without_a_rate_or_with_withdrawals_off_are_skipped_and_blocked_customers_refused()
    {
        $this->fund($this->branch, 500000);
        $this->mapPair($this->partner, Branch::factory()->create());
        $off = Branch::factory()->create(['is_withdrawal_enabled' => false]);
        $this->mapPair($this->partner, $off);
        $this->rate('branch', $off->id, 'withdrawal', '3');
        $pairOff = Branch::factory()->create();
        $this->mapPair($this->partner, $pairOff)->update(['is_withdrawal_enabled' => false]);
        $this->rate('branch', $pairOff->id, 'withdrawal', '3');

        foreach (range(1, 3) as $i) {
            $id = $this->api('POST', '/v1/payouts', $this->body())->assertCreated()->json('data.id');
            $this->assertSame($this->branch->id, Transaction::where('reference', $id)->value('branch_id'));
        }

        PartnerCustomer::query()->where(['partner_id' => $this->partner->id, 'external_id' => 'cust-9'])->update(['is_blocked' => true]);
        $this->api('POST', '/v1/payouts', $this->body())->assertForbidden()->assertJsonPath('error.code', 'customer_blocked');
    }

    public function test_no_branch_available_is_reported_separately()
    {
        $this->fund($this->branch, 500000);
        $this->branch->update(['withdrawal_max_amount' => 5000]);

        $this->api('POST', '/v1/payouts', $this->body(['amount' => 9000]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'no_branch_available');
        $this->assertSame(0, Transaction::where('direction', 'payout')->count());
        $this->assertSame(0, $this->position()['reserved']);
    }

    public function test_repeats_are_safe_and_changed_details_are_refused()
    {
        $this->fund($this->branch, 50000);
        $body = $this->body(['order_id' => 'WD-1']);

        $first = $this->api('POST', '/v1/payouts', $body)->assertCreated()->json('data.id');
        $this->api('POST', '/v1/payouts', $body)->assertOk()->assertJsonPath('data.id', $first);
        $this->api('POST', '/v1/payouts', [...$body, 'amount' => 100])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_order_id');

        $this->assertSame(9450, $this->position()['reserved']);
    }

    public function test_paying_books_the_ledger_and_releases_the_hold()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body(['amount' => 9000]))->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();

        $this->actingAs($this->operator)->post(route('branch.payouts.start', $payout))->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '5268 1282 0491'))->assertSessionHasNoErrors();

        $payout->refresh();
        $this->assertSame('success', $payout->status);
        $this->assertSame(450, $payout->partner_commission);   // 5% of ₹90
        $this->assertSame(270, $payout->branch_commission);    // 3% of ₹90
        $this->assertSame(180, $payout->platform_margin);

        // Option W-A: partner −94.50, branch +92.70, margin +1.80 (Database.md §3.2).
        $ledger = app(Ledger::class);
        $this->assertSame(['balance' => 50000 - 9450, 'reserved' => 0], $this->position());
        $this->assertSame(9270, $ledger->balance(Ledger::BRANCH_POSITION, $this->partner->id, $this->branch->id));
        $this->assertSame(180, $ledger->balance(Ledger::PLATFORM_MARGIN));
        $this->assertDatabaseHas('webhook_events', ['transaction_id' => $payout->id, 'event_type' => 'payout.success']);

        $this->api('GET', "/v1/payouts/{$id}")->assertJsonPath('data.status', 'success')->assertJsonPath('data.utr', '526812820491')->assertJsonPath('data.fee', 450);
    }

    public function test_a_failed_payout_releases_the_hold_and_the_partner_can_retry()
    {
        $this->fund($this->branch, 9450);
        $id = $this->api('POST', '/v1/payouts', $this->body(['amount' => 9000]))->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();

        $this->actingAs($this->operator)->post(route('branch.payouts.fail', $payout), ['reason_code' => 'other'])->assertSessionHasErrors('note');
        $this->actingAs($this->operator)->post(route('branch.payouts.fail', $payout), ['reason_code' => 'invalid_beneficiary'])->assertSessionHasNoErrors();

        $this->assertSame('failed', $payout->fresh()?->status);
        $this->assertSame(['balance' => 9450, 'reserved' => 0], $this->position());
        $this->assertDatabaseHas('webhook_events', ['transaction_id' => $payout->id, 'event_type' => 'payout.failed']);
        $this->assertSame(0, (int) DB::table('ledger_journals')->where('transaction_id', $payout->id)->count());

        $this->api('POST', '/v1/payouts', $this->body(['amount' => 9000]))->assertCreated();
    }

    /** Client request 2026-11-18: a payout can't be cancelled. */
    public function test_payouts_cannot_be_cancelled()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');

        $this->api('POST', "/v1/payouts/{$id}/cancel")->assertNotFound();
        $this->assertSame('assigned', Transaction::where('reference', $id)->sole()->status);
        $this->assertSame(9450, $this->position()['reserved']);
    }

    public function test_admin_can_move_a_waiting_or_started_payout_and_its_hold_to_another_branch()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();
        $this->assertSame($this->branch->id, $payout->branch_id);

        $empty = Branch::factory()->create();
        $this->mapPair($this->partner, $empty);
        $this->rate('branch', $empty->id, 'withdrawal', '2');
        $off = Branch::factory()->create();
        $this->mapPair($this->partner, $off)->update(['is_withdrawal_enabled' => false]);
        $this->rate('branch', $off->id, 'withdrawal', '2');
        $admin = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();

        $this->actingAs($this->operator)->post(route('branch.payouts.start', $payout))->assertSessionHasNoErrors();
        $this->assertSame('processing', $payout->fresh()?->status);

        // The Move dialog lists every branch with why it can't take it (client request 2026-11-29).
        $options = collect($this->actingAs($admin)->get(route('admin.payouts.index', ['move' => $payout->id]), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'payouts/index',
            'X-Inertia-Partial-Data' => 'move_options',
            'X-Inertia-Version' => Inertia::getVersion(),
        ])->json('props.move_options'))->keyBy('id');
        $this->assertFalse($options->has($this->branch->id));
        $this->assertSame([], $options[$empty->id]['blockers']);
        // Admin's move skips "withdrawals off" and limits (client request 2026-12-03).
        $this->assertSame([], $options[$off->id]['blockers']);

        $this->actingAs($admin)->post(route('admin.payouts.reassign', $payout), ['branch_id' => $empty->id, 'reason' => 'Branch has no money'])->assertSessionHasNoErrors();

        $payout->refresh();
        $this->assertSame($empty->id, $payout->branch_id);
        $this->assertSame('assigned', $payout->status);
        $this->assertSame(0, $this->position()['reserved']);
        $this->assertSame(9450, $this->position($empty)['reserved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payout.reassigned', 'subject_id' => $payout->id]);

        $this->actingAs($this->operator)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '526812820491'))->assertForbidden();
    }

    public function test_admin_moves_a_payout_to_any_active_branch_without_limits()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();
        $admin = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();

        // Not mapped, withdrawals off, a tiny daily limit and amount range: Admin can still move it.
        $other = Branch::factory()->create(['is_withdrawal_enabled' => false, 'withdrawal_daily_limit' => 100, 'withdrawal_max_amount' => 100]);
        $this->rate('branch', $other->id, 'withdrawal', '2');
        $noRate = Branch::factory()->create();
        $closed = Branch::factory()->create(['status' => 'suspended']);
        $this->rate('branch', $closed->id, 'withdrawal', '2');

        $this->actingAs($admin)->get(route('admin.payouts.index'))->assertOk();
        $options = collect($this->actingAs($admin)->get(route('admin.payouts.index', ['move' => $payout->id]), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'payouts/index',
            'X-Inertia-Partial-Data' => 'move_options',
            'X-Inertia-Version' => Inertia::getVersion(),
        ])->json('props.move_options'))->keyBy('id');
        $this->assertSame([], $options[$other->id]['blockers']);
        $this->assertFalse($options[$other->id]['mapped']);
        $this->assertSame(['no withdrawal commission rate is set for the branch'], $options[$noRate->id]['blockers']);
        $this->assertFalse($options->has($closed->id));

        $this->actingAs($admin)->post(route('admin.payouts.reassign', $payout), ['branch_id' => $closed->id, 'reason' => 'x'])
            ->assertSessionHasErrors(['branch_id' => $closed->name.' is not active.']);
        $this->actingAs($admin)->post(route('admin.payouts.reassign', $payout), ['branch_id' => $noRate->id, 'reason' => 'x'])
            ->assertSessionHasErrors('branch_id');

        $this->actingAs($admin)->post(route('admin.payouts.reassign', $payout), ['branch_id' => $other->id, 'reason' => 'All branches closed'])->assertSessionHasNoErrors();

        $payout->refresh();
        $this->assertSame($other->id, $payout->branch_id);
        $this->assertSame(9000 + 450, $this->position($other)['reserved']);
        // The pair is recorded but inactive, so normal routing never picks it.
        $this->assertDatabaseHas('partner_branch_mappings', ['partner_id' => $this->partner->id, 'branch_id' => $other->id, 'status' => 'inactive', 'is_withdrawal_enabled' => false, 'is_deposit_enabled' => false]);
        $this->assertSame(9000, (int) DB::table('usage_counters')->where(['scope_type' => 'branch', 'scope_id' => $other->id, 'direction' => 'withdrawal'])->value('reserved_amount'));

        // The new branch pays it as normal.
        $operator = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $other)->withTwoFactor()->create();
        $this->actingAs($operator)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '526812820492'))->assertSessionHasNoErrors();
        $payout->refresh();
        $this->assertSame('success', $payout->status);
        $this->assertSame(450, $payout->partner_commission);
        $this->assertSame(180, $payout->branch_commission);
    }

    public function test_admin_filters_the_payout_queue_by_partner_and_branch()
    {
        $this->fund($this->branch, 50000);
        $this->api('POST', '/v1/payouts', $this->body())->assertCreated();
        $other = Branch::factory()->create();
        $admin = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();

        $this->actingAs($admin)->get(route('admin.payouts.index', ['branches' => [$this->branch->id]]))
            ->assertInertia(fn (Assert $page) => $page->where('items.total', 1)->where('filters.branches', [$this->branch->id])->has('partners')->has('branch_options'));
        $this->actingAs($admin)->get(route('admin.payouts.index', ['branches' => [$other->id]]))
            ->assertInertia(fn (Assert $page) => $page->where('items.total', 0));
        $this->actingAs($admin)->get(route('admin.payouts.index', ['partners' => [$this->partner->id]]))
            ->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
    }

    public function test_the_partner_routing_check_says_why_a_branch_gets_nothing()
    {
        $this->activeAccount();
        $paused = Branch::factory()->create();
        $this->mapPair($this->partner, $paused)->update(['is_deposit_enabled' => false, 'is_withdrawal_enabled' => false]);
        $this->activeAccount($paused);
        $admin = User::factory()->admin(SystemRoles::ADMIN_SUPER)->withTwoFactor()->create();

        $this->actingAs($admin)->get(route('admin.partners.index'))->assertOk(); // sets the asset version
        $routing = $this->actingAs($admin)->get(route('admin.partners.index', ['partner' => $this->partner->id, 'routing_amount' => '1000']), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'admin/partners/index',
            'X-Inertia-Partial-Data' => 'routing',
            'X-Inertia-Version' => Inertia::getVersion(),
        ])->assertOk()->json('props.routing');

        $this->assertSame(100000, $routing['amount']);
        $deposit = collect($routing['deposit'])->keyBy('branch');
        $this->assertSame([], $deposit[$this->branch->code]['blockers']);
        $this->assertContains('deposits are off in the partner mapping', $deposit[$paused->code]['blockers']);
        $withdrawal = collect($routing['withdrawal'])->keyBy('id');
        $this->assertSame([], $withdrawal[$this->branch->id]['blockers']);
        $this->assertContains('withdrawals are off in its mapping to '.$this->partner->name, $withdrawal[$paused->id]['blockers']);
        $this->assertCount(2, $routing['today']);
    }

    public function test_only_the_assigned_branch_or_admin_can_process_and_sees_the_full_details()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();
        $stranger = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();

        $this->actingAs($stranger)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '526812820491'))->assertForbidden();

        $this->actingAs($this->operator)->get(route('branch.payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->component('payouts/index')->where('items.data.0.pay_to.account_number', '50100482716640'));
        $this->actingAs($stranger)->get(route('branch.payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 0));

        // After it's paid: no pay form, but Admin and the branch still see the
        // full account number; the partner sees only the last 4 digits.
        $this->actingAs($this->operator)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '526812820491'))->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->get(route('branch.payouts.index', ['tab' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.pay_to', null)
                ->where('items.data.0.beneficiary.masked', fn (string $value) => str_contains($value, '50100482716640')));
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->get(route('admin.payouts.index', ['tab' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.beneficiary.masked', fn (string $value) => str_contains($value, '50100482716640')));
        $this->actingAs(User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->withTwoFactor()->create())->get(route('partner.payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('transactions.data.0.beneficiary.masked', fn (string $value) => str_contains($value, 'XXXX 6640') && ! str_contains($value, '50100482716640')));
    }

    public function test_a_payout_approved_after_midnight_counts_on_the_new_day()
    {
        $this->fund($this->branch, 50000);
        $this->travelTo(now(config('app.business_timezone'))->setTime(23, 50));
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');
        $payout = Transaction::where('reference', $id)->firstOrFail();
        $created = UsageCounters::businessDate();

        $this->travel(20)->minutes();
        $this->actingAs($this->operator)->post(route('branch.payouts.complete', $payout), $this->transfer(9000, '526812820491'))->assertSessionHasNoErrors();
        $today = UsageCounters::businessDate();
        $this->assertNotSame($created, $today);

        $row = fn (string $date) => DB::table('usage_counters')->where(['scope_type' => 'branch', 'scope_id' => $this->branch->id, 'direction' => 'withdrawal', 'business_date' => $date])->first();
        $this->assertSame(0, (int) $row($created)->reserved_amount);
        $this->assertSame(0, (int) $row($created)->confirmed_amount);
        $this->assertSame(9000, (int) $row($today)->confirmed_amount);
    }

    public function test_a_payout_from_yesterday_still_waiting_shows_as_pending_today()
    {
        $this->fund($this->branch, 50000);
        $this->travelTo(now(config('app.business_timezone'))->setTime(23, 50));
        $this->api('POST', '/v1/payouts', $this->body())->assertCreated();
        $this->travel(20)->minutes();

        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->actingAs($admin)->get(route('admin.branches.index'))
            ->assertInertia(fn (Assert $page) => $page->where('branches.data', fn ($rows) => collect($rows)->firstWhere('id', $this->branch->id)['today']['withdrawal_pending'] === 9000
                && collect($rows)->firstWhere('id', $this->branch->id)['today']['withdrawal'] === 0));
    }

    public function test_payouts_need_them_enabled_and_respect_limits()
    {
        $this->fund($this->branch, 500000);
        $this->partner->update(['withdrawal_max_amount' => 20000, 'withdrawal_daily_limit' => 25000]);

        $this->api('POST', '/v1/payouts', $this->body(['amount' => 30000]))->assertStatus(422)->assertJsonPath('error.code', 'amount_out_of_range');
        $this->api('POST', '/v1/payouts', $this->body(['amount' => 20000]))->assertCreated();
        $this->api('POST', '/v1/payouts', $this->body(['amount' => 10000]))->assertStatus(422)->assertJsonPath('error.code', 'daily_limit_reached');

        $this->partner->update(['is_payout_enabled' => false]);
        $this->api('POST', '/v1/payouts', $this->body(['amount' => 100]))->assertForbidden()->assertJsonPath('error.code', 'payout_disabled');

        $this->api('POST', '/v1/payouts', ['order_id' => 'x', 'amount' => 1000, 'customer' => ['id' => 'c'], 'beneficiary' => ['type' => 'bank', 'name' => 'A']])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['beneficiary.account_number', 'beneficiary.ifsc']]]);
    }

    public function test_a_started_payout_stays_in_the_to_pay_list()
    {
        $this->fund($this->branch, 50000);
        $id = $this->api('POST', '/v1/payouts', $this->body())->json('data.id');
        $this->actingAs($this->operator)->post(route('branch.payouts.start', Transaction::where('reference', $id)->firstOrFail()));

        $this->actingAs($this->operator)->get(route('branch.payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.status', 'processing')->where('tabs.to_pay.count', 1)->where('tabs.paying.count', 1));
    }
}
