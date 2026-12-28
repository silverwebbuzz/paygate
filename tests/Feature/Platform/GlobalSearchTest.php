<?php

namespace Tests\Feature\Platform;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Platform\SectionRollout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->buildNetwork();
        $this->activeAccount();
        $this->rate('partner', $this->partner->id, 'deposit', '6');
        $this->rate('branch', $this->branch->id, 'deposit', '4');
    }

    /** @return list<array<string, mixed>> */
    private function find(User $user, string $search): array
    {
        return $this->actingAs($user)->getJson(route('search', ['q' => $search]))->assertOk()->json('results');
    }

    public function test_admin_finds_a_deposit_by_id_order_id_and_utr_and_a_partner_by_name()
    {
        $payin = $this->submittedPayin();
        $admin = User::factory()->admin()->withTwoFactor()->create();

        foreach ([$payin->reference, strtolower($payin->reference), substr($payin->reference, 0, -2), $payin->partner_transaction_id, substr($payin->partner_transaction_id, 0, -1), '626812820491', '820491'] as $search) {
            $this->assertContains($payin->id, array_column($this->find($admin, $search), 'id'), $search);
        }

        $partner = collect($this->find($admin, $this->partner->name))->firstWhere('kind', 'partner');
        $this->assertSame($this->partner->id, $partner['id']);

        // Too short, and % is not a wildcard.
        $this->assertSame([], $this->find($admin, '62'));
        $this->assertSame([], $this->find($admin, '%%%'));
    }

    public function test_a_result_opens_the_list_on_that_deposit_whatever_its_date()
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $payin = $this->submittedPayin();
        $payin->forceFill(['created_at' => now()->subDays(40)])->save();

        $opens = fn () => $this->actingAs($admin)->get($this->find($admin, $payin->reference)[0]['url'])
            ->assertInertia(fn (Assert $page) => $page
                ->component('transactions/index')
                ->where('selected', $payin->id)
                ->where('transactions.data.0.id', $payin->id));

        $opens();
        $payin->forceFill(['status' => 'expired', 'decided_at' => now()->subDays(20)])->save();
        $opens();
    }

    public function test_each_portal_finds_only_its_own()
    {
        $payin = $this->submittedPayin();
        $owner = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create();
        $branch = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();

        $this->assertNull($this->find($owner, $payin->reference)[0]['partner']);
        $this->assertCount(1, $this->find($branch, $payin->reference));
        $this->assertSame([], $this->find($owner, $this->partner->name));

        $this->assertSame([], $this->find(User::factory()->partner(SystemRoles::PARTNER_OWNER)->create(), $payin->reference));
        $this->assertSame([], $this->find(User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create(), $payin->reference));
    }

    public function test_closed_sections_are_not_searched_and_guests_are_refused()
    {
        $payin = $this->submittedPayin();
        $this->getJson(route('search', ['q' => $payin->reference]))->assertUnauthorized();

        $super = User::factory()->admin()->withTwoFactor()->create();
        $ops = User::factory()->admin(SystemRoles::ADMIN_OPS)->withTwoFactor()->create();
        $this->assertCount(1, $this->find($ops, $payin->reference));

        app(SectionRollout::class)->save(true, ['admin' => ['partners']], $super);
        $this->assertSame([], $this->find($ops, $payin->reference));
    }
}
