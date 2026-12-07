<?php

namespace Tests\Feature\Branches;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Shared\Reconciliation\ReconciliationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * UX-73: Pause an account for a few minutes. New customers skip it, Manual
 * Entry still lists it, and it starts again by itself.
 */
class PauseAccountTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNetwork();
        $this->owner = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();
    }

    private function pause(string $action, ?int $minutes = null, ?User $as = null, ?string $accountId = null, string $portal = 'branch')
    {
        return $this->actingAs($as ?? $this->owner)->put(route("{$portal}.accounts.pause", $accountId), ['action' => $action, 'minutes' => $minutes]);
    }

    private function choose(string $token): void
    {
        $this->post("http://pay.paygate.local/p/{$token}/method", ['method' => 'bank_transfer']);
    }

    public function test_a_paused_account_gets_no_new_customers_but_stays_in_manual_entry_and_starts_again_by_itself()
    {
        $account = $this->activeAccount();

        $this->pause('pause', 10, accountId: $account->id)->assertSessionHasNoErrors();
        $account->refresh();
        $this->assertTrue($account->isPaused());
        $this->assertSame(AccountStatus::Active, $account->status);

        // Customers: no account to pay into while paused.
        [$reference, $token] = $this->createPayin(['amount' => 500000]);
        $this->get("http://pay.paygate.local/p/{$token}")->assertInertia(fn (Assert $page) => $page->where('methods', []));
        $this->choose($token);
        $this->assertNull(Transaction::where('reference', $reference)->value('payment_account_id'));

        // Manual Entry: still listed.
        $this->assertTrue(ReconciliationScope::entryAccounts($this->owner)->whereKey($account->id)->exists());

        // The list shows the Paused time.
        $this->actingAs($this->owner)->get(route('branch.accounts.index'))
            ->assertInertia(fn (Assert $page) => $page->whereNot('accounts.0.paused_until', null)->where('accounts.0.can.pause', true));

        // After 10 minutes it takes customers again, with nobody pressing anything.
        $this->travel(11)->minutes();
        $this->assertFalse($account->fresh()->isPaused());
        [$next, $nextToken] = $this->createPayin(['amount' => 500000]);
        $this->choose($nextToken);
        $this->assertSame($account->id, Transaction::where('reference', $next)->value('payment_account_id'));
    }

    public function test_a_payment_shown_before_the_pause_is_not_touched()
    {
        $account = $this->activeAccount();
        [$reference, $token] = $this->createPayin(['amount' => 500000]);
        $this->choose($token);

        $this->pause('pause', 5, accountId: $account->id)->assertSessionHasNoErrors();

        $payin = Transaction::where('reference', $reference)->firstOrFail();
        $this->assertSame($account->id, $payin->payment_account_id);
        $this->assertSame('awaiting_payment', $payin->status);
    }

    public function test_add_10_min_resume_now_and_the_limits()
    {
        $account = $this->activeAccount();

        $this->pause('pause', 7, accountId: $account->id)->assertInertiaFlash('toast.type', 'error');
        $this->pause('extend', accountId: $account->id);
        $this->assertNull($account->fresh()->paused_until);

        $this->pause('pause', 30, accountId: $account->id);
        $first = $account->fresh()->paused_until;
        $this->pause('pause', 10, accountId: $account->id);
        $this->assertEquals($first, $account->fresh()->paused_until, 'a second Pause does not restart the time');

        $this->pause('extend', accountId: $account->id);
        $this->assertEquals($first->copy()->addMinutes(10), $account->fresh()->paused_until);

        // 30 + 10 + 10 + 10 = 60 is the most; one more is refused.
        $this->pause('extend', accountId: $account->id);
        $this->pause('extend', accountId: $account->id);
        $atMost = $account->fresh()->paused_until;
        $this->pause('extend', accountId: $account->id)->assertInertiaFlash('toast.type', 'error');
        $this->assertEquals($atMost, $account->fresh()->paused_until);

        $this->pause('resume', accountId: $account->id)->assertInertiaFlash('toast.type', 'success');
        $this->assertFalse($account->fresh()->isPaused());

        $this->assertSame(
            ['payment_account.paused', 'payment_account.pause_extended', 'payment_account.pause_extended', 'payment_account.pause_extended', 'payment_account.resumed'],
            AuditLog::where('subject_id', $account->id)->where('action', 'like', 'payment_account.%pause%')->orWhere('action', 'payment_account.resumed')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_only_active_accounts_pause_and_turning_off_ends_the_pause()
    {
        $account = $this->activeAccount();
        $this->pause('pause', 10, accountId: $account->id);

        $this->actingAs($this->owner)->put(route('branch.accounts.status', $account), ['status' => 'inactive', 'reason' => 'Bank issue'])->assertSessionHasNoErrors();
        $this->assertNull($account->fresh()->paused_until);

        $this->pause('pause', 10, accountId: $account->id)->assertInertiaFlash('toast.type', 'error');
        $this->assertNull($account->fresh()->paused_until);
    }

    public function test_admin_can_pause_any_account_and_a_branch_only_its_own()
    {
        $account = $this->activeAccount();
        $other = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();

        $this->pause('pause', 10, as: $other, accountId: $account->id)->assertNotFound();
        $this->assertNull($account->fresh()->paused_until);

        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->pause('pause', 15, as: $admin, accountId: $account->id, portal: 'admin')->assertInertiaFlash('toast.type', 'success');
        $this->assertTrue($account->fresh()->isPaused());
    }
}
