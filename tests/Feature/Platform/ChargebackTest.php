<?php

namespace Tests\Feature\Platform;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Ledger\Ledger;
use App\Domain\Settlement\Models\Settlement;
use App\Domain\Transaction\Models\Chargeback;
use App\Domain\Transaction\Models\Transaction;
use App\Domain\Transaction\PayinData;
use App\Domain\Webhook\Models\WebhookEvent;
use App\Http\Middleware\EnforceSectionRollout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * Chargebacks (decided 2026-10-21): the branch raises one with the bank's
 * notice and the deposit's UTR; Admin approves (booked that day, the
 * partner bears it) or rejects. The deposit stays Success.
 */
class ChargebackTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $admin;

    private User $operator;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        $this->buildNetwork();
        $this->partner->update(['payin_webhook_url' => 'https://atoz.example/hooks/payin']);
        $this->activeAccount();
        $this->rate('partner', $this->partner->id, 'deposit', '6');
        $this->rate('branch', $this->branch->id, 'deposit', '4');
        $this->admin = User::factory()->admin()->withTwoFactor()->create();
        $this->operator = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create();
        $this->ledger = app(Ledger::class);
    }

    private function approved(int $amount = 1000000, string $utr = '626812820491'): Transaction
    {
        $payin = $this->submittedPayin(['amount' => $amount], $utr);
        $this->actingAs($this->operator)->post(route('branch.deposits.approve', $payin), ['bank_utr' => $utr])->assertSessionHasNoErrors();

        return $payin->refresh();
    }

    private function raise(Transaction $payin, array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->operator)->post(route('branch.payins.chargeback', $payin), [
            'amount' => '10000',
            // The debit's own UTR: a new bank reference, not the deposit's.
            'utr' => '731904556120',
            'debited_at' => now()->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i'),
            'reason' => 'UPI complaint 4471',
            'proof' => UploadedFile::fake()->create('npci-notice.pdf', 120, 'application/pdf'),
            ...$overrides,
        ]);
    }

    private function positions(): array
    {
        return [
            $this->ledger->balance(Ledger::PARTNER_POSITION, $this->partner->id, $this->branch->id),
            $this->ledger->balance(Ledger::BRANCH_POSITION, $this->partner->id, $this->branch->id),
            $this->ledger->balance(Ledger::PLATFORM_MARGIN),
        ];
    }

    public function test_a_raised_chargeback_books_nothing_until_admin_approves_it()
    {
        $payin = $this->approved();
        $this->assertSame([940000, -960000, 20000], $this->positions());

        $this->raise($payin)->assertSessionHasNoErrors();

        $chargeback = Chargeback::sole();
        $this->assertSame('requested', $chargeback->status);
        // A PDF notice opens in the browser's viewer.
        $this->actingAs($this->operator)->get(route('files.show', $chargeback->proof_file_id))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'");
        $this->assertSame(1000000, $chargeback->amount);
        $this->assertSame($this->operator->id, $chargeback->requested_by);
        $this->assertNotNull($chargeback->proof_file_id);
        $this->assertSame(['success', 'requested'], [$payin->refresh()->status, $payin->chargeback_status]);
        $this->assertSame([940000, -960000, 20000], $this->positions());
        $this->assertTrue($payin->events()->where('event', 'chargeback_requested')->exists());

        $this->actingAs($this->admin)->post(route('admin.chargebacks.approve', $chargeback), ['note' => 'NPCI notice checked'])->assertSessionHasNoErrors();

        // The partner bears the full ₹10,000; the branch no longer owes it; fees stay earned.
        $this->assertSame([-60000, 40000, 20000], $this->positions());
        $this->assertSame(['success', 'approved'], [$payin->refresh()->status, $payin->chargeback_status]);
        $chargeback->refresh();
        $this->assertSame('approved', $chargeback->status);
        $this->assertSame($this->admin->id, $chargeback->decided_by);
        $this->assertSame('chargeback', DB::table('ledger_journals')->where('id', $chargeback->journal_id)->value('type'));
        $this->assertSame($this->ledger->journalId($payin->id, 'payin_success'), DB::table('ledger_journals')->where('id', $chargeback->journal_id)->value('reverses_journal_id'));
        $this->assertSame(0, (int) DB::table('ledger_entries')->sum('amount'));

        // The partner hears of it: status still success, with the chargeback beside it.
        $hook = WebhookEvent::where(['transaction_id' => $payin->id, 'event_type' => 'payin.chargeback'])->sole();
        $this->assertSame('success', $hook->payload['data']['status']);
        $this->assertSame(1000000, $hook->payload['data']['chargeback']['amount']);
        $this->assertSame(1000000, PayinData::forPartner($payin)['chargeback']['amount']);

        // Approved: no second chargeback.
        $this->raise($payin)->assertSessionHasErrors('transaction');
    }

    public function test_no_utr_is_needed_and_the_amount_is_at_most_the_deposit()
    {
        $payin = $this->approved();

        $this->raise($payin, ['amount' => '10000.01'])->assertSessionHasErrors('amount');
        $this->raise($payin, ['proof' => null])->assertSessionHasErrors('proof');
        $this->raise($payin, ['proof' => UploadedFile::fake()->create('notice.exe', 10)])->assertSessionHasErrors('proof');
        $this->assertSame(0, Chargeback::count());

        // The branch may lower the amount; no UTR is asked for (one sent is ignored).
        $this->raise($payin, ['amount' => '4000', 'utr' => 'AB-1'])->assertSessionHasNoErrors();
        $this->assertSame(400000, Chargeback::sole()->amount);
        $this->assertNull(Chargeback::sole()->utr);

        // One open chargeback per deposit.
        $this->raise($payin)->assertSessionHasErrors('transaction');
    }

    public function test_only_a_successful_deposit_can_be_charged_back()
    {
        $pending = $this->submittedPayin(['amount' => 500000], '626812820777');

        $this->raise($pending, ['utr' => '626812820777'])->assertSessionHasErrors('transaction');
        $this->assertNull($pending->refresh()->chargeback_status);
    }

    public function test_a_rejected_chargeback_books_nothing_and_can_be_raised_again()
    {
        $payin = $this->approved();
        $this->raise($payin)->assertSessionHasNoErrors();
        $first = Chargeback::sole();

        $this->actingAs($this->admin)->post(route('admin.chargebacks.reject', $first), [])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post(route('admin.chargebacks.reject', $first), ['note' => 'Notice is for another UTR'])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $first->refresh()->status);
        $this->assertSame(['success', 'rejected'], [$payin->refresh()->status, $payin->chargeback_status]);
        $this->assertSame([940000, -960000, 20000], $this->positions());
        $this->assertFalse(WebhookEvent::where(['transaction_id' => $payin->id, 'event_type' => 'payin.chargeback'])->exists());

        // Already decided.
        $this->actingAs($this->admin)->post(route('admin.chargebacks.approve', $first))->assertSessionHasErrors('chargeback');

        $this->raise($payin)->assertSessionHasNoErrors();
        $this->assertSame(2, Chargeback::count());
        $this->assertSame('requested', $payin->refresh()->chargeback_status);
    }

    public function test_who_may_raise_and_approve()
    {
        $payin = $this->approved();
        $partnerUser = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->withTwoFactor()->create();
        $otherBranch = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();
        $viewer = User::factory()->admin(SystemRoles::ADMIN_VIEWER)->withTwoFactor()->create();

        // Another branch can't see the deposit.
        $this->raise($payin, [], $otherBranch)->assertForbidden();
        $this->assertSame(0, Chargeback::count());

        // Admin may raise it for the branch, but someone else approves.
        $this->actingAs($this->admin)->post(route('admin.transactions.chargeback', $payin), [
            'amount' => '10000', 'utr' => '731904556120', 'debited_at' => now()->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i'), 'proof' => UploadedFile::fake()->image('notice.png'),
        ])->assertSessionHasNoErrors();
        $chargeback = Chargeback::sole();
        $this->actingAs($this->admin)->post(route('admin.chargebacks.approve', $chargeback))->assertSessionHasErrors('chargeback');
        $this->actingAs($viewer)->post(route('admin.chargebacks.approve', $chargeback))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.chargebacks.index'))->assertOk();

        // The partner sees no pending chargeback, nor its notice yet.
        $this->actingAs($partnerUser)->get(route('partner.payins.index'))
            ->assertInertia(fn ($page) => $page->where('transactions.data.0.chargeback', null)->where('transactions.data.0.can.chargeback', false));
        $this->actingAs($partnerUser)->get(route('files.show', $chargeback->proof_file_id))->assertNotFound();
        $this->actingAs($otherBranch)->get(route('files.show', $chargeback->proof_file_id))->assertNotFound();
        $this->actingAs($this->operator)->get(route('files.show', $chargeback->proof_file_id))->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename="notice.png"');
        $this->actingAs($this->operator)->get(route('files.show', [$chargeback->proof_file_id, 'download' => 1]))
            ->assertHeader('Content-Disposition', 'attachment; filename="notice.png"');

        $checker = User::factory()->admin(SystemRoles::ADMIN_FINANCE)->withTwoFactor()->create();
        $this->actingAs($checker)->post(route('admin.chargebacks.approve', $chargeback))->assertSessionHasNoErrors();

        $this->actingAs($partnerUser)->get(route('partner.payins.index', ['status' => 'chargeback']))
            ->assertInertia(fn ($page) => $page
                ->where('transactions.data.0.chargeback.status', 'approved')
                ->where('transactions.data.0.chargeback.amount', 1000000)
                ->where('transactions.data.0.chargeback.proof_file_id', $chargeback->proof_file_id)
                ->where('summary.chargeback.count', 1)
                ->where('summary.chargeback.amount', 1000000));
        // Once approved, the partner can preview and download the bank's notice (2026-12-11).
        $this->actingAs($partnerUser)->get(route('files.show', $chargeback->proof_file_id))->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename="notice.png"');
        $this->actingAs($partnerUser)->get(route('files.show', [$chargeback->proof_file_id, 'download' => 1]))
            ->assertHeader('Content-Disposition', 'attachment; filename="notice.png"');
        $this->actingAs($otherBranch)->get(route('files.show', $chargeback->proof_file_id))->assertNotFound();
    }

    public function test_the_bank_date_is_asked_for_and_checked()
    {
        $payin = $this->approved();
        $day = fn (int $days) => now()->setTimezone('Asia/Kolkata')->addDays($days)->format('Y-m-d\TH:i');

        $this->raise($payin, ['debited_at' => ''])->assertSessionHasErrors('debited_at');
        $this->raise($payin, ['debited_at' => $day(1)])->assertSessionHasErrors('debited_at');
        $this->raise($payin, ['debited_at' => $day(-2)])->assertSessionHasErrors('debited_at');
        $this->assertSame(0, Chargeback::count());

        $this->raise($payin, ['debited_at' => $day(0)])->assertSessionHasNoErrors();
        $this->assertNotNull(Chargeback::sole()->debited_at);
        $this->actingAs($this->admin)->get(route('admin.chargebacks.index'))
            ->assertInertia(fn ($page) => $page->where('items.data.0.debited_at', Chargeback::sole()->debited_at->toIso8601String()));
    }

    public function test_admin_filters_chargebacks_by_partners_branches_and_each_date()
    {
        // Day 0 deposit approved; day 1 the bank takes it back; day 3 it is
        // raised in PayGate; day 4 Admin approves it.
        $this->travelTo(now()->setTimezone('Asia/Kolkata')->setTime(11, 0));
        $day = fn (int $n) => now()->setTimezone('Asia/Kolkata')->startOfDay()->addDays($n);
        $start = $day(0);
        $payin = $this->approved();
        $this->travel(3)->days();
        $this->raise($payin, ['debited_at' => $start->addDay()->format('Y-m-d\T10:00')])->assertSessionHasNoErrors();
        $this->travel(25)->hours();
        $checker = User::factory()->admin(SystemRoles::ADMIN_FINANCE)->withTwoFactor()->create();
        $this->actingAs($checker)->post(route('admin.chargebacks.approve', Chargeback::sole()))->assertSessionHasNoErrors();
        $otherBranch = Branch::factory()->create();

        $count = function (array $query) {
            $props = $this->actingAs($this->admin)->get(route('admin.chargebacks.index', ['tab' => 'approved', ...$query]))->assertOk()->viewData('page')['props'];

            return [$props['items']['total'], $props['totals']['approved']['count']];
        };
        $on = fn (string $by, int $n) => ['date_by' => $by, 'range' => 'custom', 'from' => $start->addDays($n)->toDateString(), 'to' => $start->addDays($n)->toDateString()];

        // All (the default): any date.
        $this->assertSame([1, 1], $count([]));
        $this->assertSame([1, 1], $count(['range' => 'all', 'date_by' => 'bank']));
        foreach (['transaction' => 0, 'bank' => 1, 'entered' => 3, 'decided' => 4] as $by => $n) {
            $this->assertSame([1, 1], $count($on($by, $n)), "$by on day $n");
            $this->assertSame([0, 0], $count($on($by, $n === 0 ? 2 : $n - 1)), "$by on another day");
        }
        // The range buttons: approved today, raised yesterday.
        $this->assertSame([1, 1], $count(['date_by' => 'decided', 'range' => 'today']));
        $this->assertSame([0, 0], $count(['date_by' => 'entered', 'range' => '24h']));
        $this->assertSame([1, 1], $count(['date_by' => 'entered', 'range' => '7d']));
        $this->assertSame([0, 0], $count(['date_by' => 'transaction', 'range' => '1h']));

        // Partners and branches: one or more of each.
        $this->assertSame([1, 1], $count(['partners' => [$this->partner->id, Str::uuid()->toString()], 'branches' => [$this->branch->id, $otherBranch->id]]));
        $this->assertSame([0, 0], $count(['branches' => [$otherBranch->id]]));
        $this->assertSame([0, 0], $count(['partners' => [Str::uuid()->toString()]]));
        $this->assertSame([1, 1], $count(['partner' => $this->partner->id]));

        $this->actingAs($this->admin)->get(route('admin.chargebacks.index', ['partners' => [$this->partner->id], ...$on('bank', 1)]))
            ->assertInertia(fn ($page) => $page
                ->where('filters.partners', [$this->partner->id])
                ->where('dates.by', 'bank')
                ->where('dates.period.range', 'custom')
                ->has('partners')
                ->has('branch_options', 2));

        // The branch's own Chargebacks page has the same date filter.
        $this->actingAs($this->operator)->get(route('branch.chargebacks.index', $on('bank', 1)))
            ->assertInertia(fn ($page) => $page->where('transactions.total', 1)->where('dates.by', 'bank'));
        $this->actingAs($this->operator)->get(route('branch.chargebacks.index', $on('bank', 2)))
            ->assertInertia(fn ($page) => $page->where('transactions.total', 0)->where('summary.chargeback.count', 0));
    }

    public function test_the_branch_list_offers_the_button_on_successful_deposits_only()
    {
        $payin = $this->approved();
        $this->travel(1)->minutes();
        $this->submittedPayin(['amount' => 500000], '626812820777');

        $this->actingAs($this->operator)->get(route('branch.payins.index'))
            ->assertInertia(fn ($page) => $page
                ->where('transactions.data.0.can.chargeback', false)
                ->where('transactions.data.1.reference', $payin->reference)
                ->where('transactions.data.1.can.chargeback', true));

        $this->raise($payin)->assertSessionHasNoErrors();

        $this->actingAs($this->operator)->get(route('branch.payins.index', ['status' => 'chargeback']))
            ->assertInertia(fn ($page) => $page
                ->where('transactions.total', 1)
                ->where('transactions.data.0.chargeback.status', 'requested')
                ->where('transactions.data.0.chargeback.utr', null)
                ->where('transactions.data.0.can.chargeback', false)
                ->where('summary.chargeback.pending', 1));
    }

    public function test_it_lands_in_the_settlement_of_the_approval_day_not_the_deposits()
    {
        $payin = $this->approved();
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->post(route('admin.settlements.calculate'), ['party_type' => 'partner', 'party_id' => $this->partner->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.settlements.calculate'), ['party_type' => 'branch', 'party_id' => $this->branch->id])->assertSessionHasNoErrors();

        // Raised two days later, approved a week after the deposit.
        $this->travel(2)->days();
        $this->raise($payin)->assertSessionHasNoErrors();
        $this->travel(5)->days();
        $this->actingAs($this->admin)->post(route('admin.chargebacks.approve', Chargeback::sole()))->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        $this->actingAs($this->admin)->post(route('admin.settlements.calculate'), ['party_type' => 'partner', 'party_id' => $this->partner->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.settlements.calculate'), ['party_type' => 'branch', 'party_id' => $this->branch->id])->assertSessionHasNoErrors();

        $partner = Settlement::query()->where('party_type', 'partner')->orderByDesc('period_end')->firstOrFail();
        $branch = Settlement::query()->where('party_type', 'branch')->orderByDesc('period_end')->firstOrFail();

        $this->assertSame([0, -1000000, 0], [$partner->gross_payin, $partner->chargebacks_total, $partner->adjustments_total]);
        $this->assertSame([940000, -60000], [$partner->opening_balance, $partner->closing_balance]);
        $this->assertSame([0, 1000000], [$branch->gross_payin, $branch->chargebacks_total]);
        $this->assertSame([-960000, 40000], [$branch->opening_balance, $branch->closing_balance]);

        // The first settlements (the deposit's day) have no chargeback.
        $this->assertSame(0, (int) Settlement::query()->whereKeyNot([$partner->id, $branch->id])->sum('chargebacks_total'));

        $owner = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();
        // Retired from the branch / partner portals (SectionRollout::RETIRED); the page code is kept, so it stays tested.
        $this->withoutMiddleware(EnforceSectionRollout::class);
        $this->actingAs($owner)->get(route('branch.settlements.index'))
            ->assertInertia(fn ($page) => $page->where('items.data.0.figures.chargebacks', 1000000));
    }

    public function test_chargebacks_and_the_settlement_dashboard_are_their_own_section_rollout_items()
    {
        $payin = $this->approved();
        $partnerUser = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->withTwoFactor()->create();
        $ops = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();
        $finance = User::factory()->admin(SystemRoles::ADMIN_FINANCE)->withTwoFactor()->create();
        $rollout = fn (array $open) => $this->actingAs($this->admin)->put(route('admin.section-rollout.update'), [
            'active' => true, 'open' => ['admin' => [], 'branch' => [], 'partner' => [], ...$open],
        ])->assertSessionHasNoErrors();

        // Pay-in history open, Chargebacks closed: no tab, column or button, and raising is refused.
        $rollout(['branch' => ['payins'], 'partner' => ['payins'], 'admin' => ['transactions']]);
        $this->actingAs($this->operator)->get(route('branch.payins.index', ['status' => 'chargeback']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.status', null)
                ->missing('summary.chargeback')
                ->where('transactions.data.0.can.chargeback', false)
                ->where('rolloutHidden', fn ($hidden) => collect($hidden)->contains('/branch/chargebacks')));
        $this->actingAs($this->operator)->get(route('branch.chargebacks.index'))->assertRedirect(route('branch.dashboard'));
        $this->raise($payin)->assertForbidden();
        $this->actingAs($ops)->get(route('admin.transactions.index'))->assertInertia(fn ($page) => $page->missing('summary.chargeback'));
        $this->actingAs($ops)->post(route('admin.transactions.chargeback', $payin), [])->assertForbidden();
        $this->actingAs($partnerUser)->get(route('partner.payins.index'))->assertInertia(fn ($page) => $page->missing('summary.chargeback'));

        // The Settlement Dashboards are separate items too.
        $this->actingAs($this->operator)->get(route('branch.settlement-dashboard'))->assertRedirect(route('branch.dashboard'));
        $this->actingAs($finance)->get(route('admin.settlement-dashboard', 'branch'))->assertRedirect(route('admin.dashboard'));

        // Opened: the Chargebacks page lists what the branch raised; the Admin dashboard side opens alone.
        $rollout(['branch' => ['payins', 'chargebacks'], 'partner' => ['chargebacks'], 'admin' => ['settlement_dashboard_admin']]);
        $this->raise($payin)->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->get(route('branch.chargebacks.index'))
            ->assertInertia(fn ($page) => $page
                ->where('page', 'chargeback')
                ->where('filters.status', 'chargeback')
                ->where('transactions.total', 1)
                ->where('transactions.data.0.chargeback.status', 'requested'));
        $this->actingAs($partnerUser)->get(route('partner.chargebacks.index'))->assertOk();
        $this->actingAs($finance)->get(route('admin.settlement-dashboard'))->assertOk();
        $this->actingAs($finance)->get(route('admin.settlement-dashboard', 'admin'))->assertOk();
        $this->actingAs($finance)->get(route('admin.settlement-dashboard', 'partner'))->assertRedirect(route('admin.dashboard'));
    }
}
