<?php

namespace Tests\Feature\Reconciliation;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Organisation\Enums\OrganisationStatus;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Models\ExtensionLine;
use App\Domain\Reconciliation\Models\ExtensionToken;
use App\Domain\Reconciliation\Models\StatementEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * The statement Chrome extension (UX-82): branch token, lines read from the
 * bank page wait in "to check", the branch approves & adds or skips each.
 */
class StatementExtensionTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private const API = 'http://api.paygate.local/extension/v1';

    private User $operator;

    private PaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->buildNetwork();
        $this->account = $this->activeAccount();
        $this->rate('partner', $this->partner->id, 'deposit', '6');
        $this->rate('branch', $this->branch->id, 'deposit', '4');
        $this->operator = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create();
    }

    private function makeToken(?User $as = null): string
    {
        $this->actingAs($as ?? $this->operator)->post(route('branch.statement-extension.token.store'))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        // Shown once, as Inertia flash data.
        $plain = collect(session()->all())->flatten()->first(fn ($value) => is_string($value) && str_starts_with($value, ExtensionToken::PREFIX));
        $this->assertIsString($plain);

        return $plain;
    }

    /**
     * @param  list<list<string>>|null  $rows
     * @param  list<string>  $numbers
     */
    private function send(string $token, ?array $rows = null, array $numbers = ['XXXXXXXXXX0001'], ?string $bring = null): TestResponse
    {
        $today = now(config('app.business_timezone'))->format('d/m/Y');

        return $this->withToken($token)->postJson(self::API.'/lines', [
            'account_id' => $this->account->id,
            'page_host' => 'netbanking.example.com',
            'page_numbers' => $numbers,
            ...($bring === null ? [] : ['bring' => $bring]),
            'rows' => $rows ?? [
                ['Date', 'Narration', 'Chq./Ref.No.', 'Withdrawal Amt.', 'Deposit Amt.', 'Closing Balance'],
                [$today, 'UPI/626812820491/Payment from Ravi', '0000626812820491', '', '5,000.00', '15,000.00'],
                [$today, 'IMPS/P2A/636912345678/Rent', '636912345678', '1,200.00', '', '13,800.00'],
                [$today, 'Opening balance', '', '', '', '10,000.00'],
            ],
        ]);
    }

    /** The page read twice: credits only, then debits only. */
    private function sendBoth(string $token): void
    {
        $this->send($token, bring: 'credit')->assertOk();
        $this->send($token, bring: 'debit')->assertOk();
    }

    public function test_the_branch_makes_one_token_and_a_new_one_stops_the_old()
    {
        $first = $this->makeToken();
        $second = $this->makeToken();

        $this->assertNotSame($first, $second);
        $this->withToken($first)->getJson(self::API.'/hello')->assertStatus(401)->assertJsonPath('error.code', 'invalid_token');
        $this->withToken($second)->getJson(self::API.'/hello')
            ->assertOk()
            ->assertJsonPath('branch', $this->branch->name)
            ->assertJsonPath('accounts.0.id', $this->account->id);

        $this->assertSame(1, ExtensionToken::query()->usable()->count());
        $this->assertDatabaseMissing('extension_tokens', ['token_hash' => $second]);
    }

    public function test_lines_wait_to_be_checked_and_are_not_added_twice()
    {
        $token = $this->makeToken();

        // Credits only (the default): the debit on the page is left out.
        $this->send($token)->assertOk()
            ->assertJsonPath('found', 2)
            ->assertJsonPath('added', 1)
            ->assertJsonPath('ignored', 1)
            ->assertJsonPath('account_checked', true);
        $this->assertSame('credit', ExtensionLine::sole()->entry_direction);

        // Nothing reaches the statement before the branch checks it.
        $this->assertSame(0, StatementEntry::count());

        // Sent again (the extension sends every few minutes): nothing new.
        $this->send($token)->assertOk()->assertJsonPath('added', 0)->assertJsonPath('already', 1);

        // Debits only: just the debit comes.
        $this->send($token, bring: 'debit')->assertOk()->assertJsonPath('added', 1)->assertJsonPath('ignored', 1);
        $this->assertSame(1, ExtensionLine::where('entry_direction', 'debit')->count());
        $this->assertSame(2, ExtensionLine::where('status', 'pending')->count());
    }

    public function test_approve_and_add_makes_a_manual_entry_line_and_approves_the_matching_deposit()
    {
        $payin = $this->submittedPayin(['amount' => 500000]);
        $token = $this->makeToken();
        $this->sendBoth($token);

        $line = ExtensionLine::where('utr_normalized', '626812820491')->sole();
        $this->actingAs($this->operator)->post(route('branch.statement-extension.approve', $line))->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame('added', $line->status);
        $this->assertSame($this->operator->id, $line->decided_by);
        $entry = StatementEntry::where('utr_normalized', '626812820491')->sole();
        $this->assertSame($entry->id, $line->statement_entry_id);
        $this->assertSame('success', $payin->refresh()->status);

        // A debit line is added as a debit.
        $debit = ExtensionLine::where('utr_normalized', '636912345678')->sole();
        $this->actingAs($this->operator)->post(route('branch.statement-extension.approve', $debit))->assertSessionHasNoErrors();
        $this->assertSame('debit', StatementEntry::where('utr_normalized', '636912345678')->sole()->entry_direction);
    }

    public function test_skip_never_adds_the_line_and_it_does_not_come_back()
    {
        $token = $this->makeToken();
        $this->sendBoth($token);

        $line = ExtensionLine::where('utr_normalized', '636912345678')->sole();
        $this->actingAs($this->operator)->post(route('branch.statement-extension.skip', $line))->assertSessionHasNoErrors();

        $this->assertSame('skipped', $line->refresh()->status);
        $this->assertSame(0, StatementEntry::count());

        $this->send($token, bring: 'debit')->assertJsonPath('added', 0);
        $this->assertSame(1, ExtensionLine::where('status', 'pending')->count());

        // Checked once only.
        $this->actingAs($this->operator)->post(route('branch.statement-extension.approve', $line))->assertSessionHasErrors('line');
    }

    public function test_another_branch_cannot_see_or_decide_the_lines()
    {
        $token = $this->makeToken();
        $this->send($token);
        $line = ExtensionLine::firstOrFail();

        $other = Branch::factory()->create();
        $stranger = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $other)->withTwoFactor()->create();

        $this->actingAs($stranger)->post(route('branch.statement-extension.approve', $line))->assertNotFound();
        $this->assertSame('pending', $line->refresh()->status);

        // Its token can't send for this branch's account either.
        $otherToken = $this->makeToken($stranger);
        $this->send($otherToken)->assertStatus(422);
    }

    public function test_a_stopped_token_or_a_suspended_branch_cannot_send()
    {
        $token = $this->makeToken();

        $this->actingAs($this->operator)->delete(route('branch.statement-extension.token.destroy'))->assertSessionHasNoErrors();
        $this->send($token)->assertStatus(401);

        $token = $this->makeToken();
        $this->branch->update(['status' => OrganisationStatus::Suspended]);
        $this->send($token)->assertStatus(401);

        $this->withToken('a27x_wrong')->getJson(self::API.'/hello')->assertStatus(401);
        $this->getJson(self::API.'/hello')->assertStatus(401);
    }

    public function test_a_bank_page_layout_with_text_dates_and_separate_debit_credit_is_read()
    {
        $token = $this->makeToken();
        $day = now(config('app.business_timezone'))->format('d M Y');

        // As the reader sends it from a net-banking page (checked in Chrome).
        $this->send($token, [
            ['Txn Date', 'Value Date', 'Description', 'Ref No./Cheque No.', 'Debit', 'Credit', 'Balance'],
            [$day, $day, 'UPI/626812820491/Payment from Ravi', '626812820491', '', '5,000.00', '15,000.00'],
            [$day, $day, 'IMPS/P2A/636912345678/Rent', '636912345678', '1,200.00', '', '13,800.00'],
        ], bring: 'credit')->assertOk()->assertJsonPath('added', 1);
        $this->send($token, [
            ['Txn Date', 'Value Date', 'Description', 'Ref No./Cheque No.', 'Debit', 'Credit', 'Balance'],
            [$day, $day, 'UPI/626812820491/Payment from Ravi', '626812820491', '', '5,000.00', '15,000.00'],
            [$day, $day, 'IMPS/P2A/636912345678/Rent', '636912345678', '1,200.00', '', '13,800.00'],
        ], bring: 'debit')->assertOk()->assertJsonPath('added', 1);

        $this->assertSame(500000, ExtensionLine::where('entry_direction', 'credit')->sole()->amount);
        $this->assertSame(120000, ExtensionLine::where('entry_direction', 'debit')->sole()->amount);
    }

    public function test_a_page_of_another_account_or_with_no_account_number_is_refused()
    {
        $token = $this->makeToken();

        $this->send($token, numbers: ['XXXXXXXX9999'])
            ->assertStatus(422)
            ->assertJsonFragment([$this->account->label.' (account ending 0001) is not shown on this page, so nothing was added. Open the statement of this account, or choose the right account in the extension.']);

        // Many numbers on the page (account card, customer ID, phone…): one ending 0001 is enough.
        $this->send($token, numbers: ['98765432', 'XXXXXX4813', '501004827100001'])->assertOk()->assertJsonPath('added', 1);
        ExtensionLine::query()->delete();

        $this->send($token, numbers: [])->assertStatus(422);
        $this->assertSame(0, ExtensionLine::count());

        $this->send($token)->assertOk()->assertJsonPath('added', 1);
        $this->assertTrue(ExtensionLine::firstOrFail()->account_checked);
    }

    public function test_skipped_lines_are_listed_and_can_be_deleted_one_by_one()
    {
        $token = $this->makeToken();
        $this->sendBoth($token);
        [$first, $second] = ExtensionLine::orderBy('amount')->get()->all();

        // Only a skipped line can be deleted.
        $this->actingAs($this->operator)->delete(route('branch.statement-extension.destroy', $first))->assertSessionHasErrors('line');

        $this->actingAs($this->operator)->post(route('branch.statement-extension.skip', $first))->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->get(route('branch.statements.index'))
            ->assertInertia(fn ($page) => $page
                ->where('extension.skipped_count', 1)
                ->where('extension.skipped.0.id', $first->id)
                ->where('extension.skipped.0.skipped_by', $this->operator->name));

        // Another branch can't delete it.
        $stranger = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, Branch::factory()->create())->withTwoFactor()->create();
        $this->actingAs($stranger)->delete(route('branch.statement-extension.destroy', $first))->assertNotFound();

        $this->actingAs($this->operator)->delete(route('branch.statement-extension.destroy', $first))->assertSessionHasNoErrors();
        $this->assertModelMissing($first);
        $this->assertModelExists($second);
    }

    public function test_a_page_without_a_statement_table_is_refused()
    {
        $token = $this->makeToken();

        $this->send($token, [['Welcome', 'Logout'], ['Your last login', 'today']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_the_manual_entry_page_lists_the_lines_to_check()
    {
        $token = $this->makeToken();
        $this->sendBoth($token);

        $this->actingAs($this->operator)->get(route('branch.statements.index'))
            ->assertInertia(fn ($page) => $page
                ->where('extension.waiting', 2)
                ->has('extension.lines', 2)
                ->where('extension.token.ending', substr($token, -4))
                ->where('hub.counts.statement', 2));
    }
}
