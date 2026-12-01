<?php

namespace Tests\Feature\Payins;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Platform\Models\StoredFile;
use App\Domain\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

class TransactionScreensTest extends TestCase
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

    private function partial(User $user, string $url, string $component, string $props)
    {
        return $this->actingAs($user)->get($url, [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => $component,
            'X-Inertia-Partial-Data' => $props,
            'X-Inertia-Version' => Inertia::getVersion(),
        ]);
    }

    public function test_the_queue_shows_submitted_pay_ins_to_their_branch_only()
    {
        $payin = $this->submittedPayin();
        $owner = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();
        $other = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();

        $this->actingAs($owner)->get(route('branch.deposits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('deposits/index')
                ->where('tab', 'pending')
                ->where('tabs.pending.count', 1)
                ->where('items.data.0.reference', $payin->reference)
                ->where('items.data.0.can.decide', true)
                ->has('reasons.payment_not_found'));

        $this->actingAs($other)->get(route('branch.deposits.index'))
            ->assertInertia(fn (Assert $page) => $page->where('tabs.pending.count', 0)->has('items.data', 0));
    }

    public function test_each_portal_sees_only_what_it_may()
    {
        $payin = $this->submittedPayin();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())
            ->post(route('admin.deposits.approve', $payin), ['bank_utr' => '626812820491']);

        $admin = User::factory()->admin()->withTwoFactor()->create();
        $partnerUser = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create();
        $branchUser = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();

        $adminDetail = $this->partial($admin, route('admin.transactions.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail');
        $this->assertNotEmpty($adminDetail['audit']);

        $partnerPage = $this->partial($partnerUser, route('partner.payins.index', ['txn' => $payin->id]), 'transactions/index', 'transactions,detail')->json('props');
        $this->assertNull($partnerPage['transactions']['data'][0]['branch']);
        $this->assertNull($partnerPage['transactions']['data'][0]['account']);
        $this->assertSame([], $partnerPage['detail']['proofs']);

        $branchPage = $this->partial($branchUser, route('branch.payins.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail');
        $this->assertNull($branchPage['webhooks']);

        // Only the actual amount, in every portal: screenshots of these pages
        // are shared (client request 2026-12-01).
        foreach ([[$admin, 'admin.transactions.index'], [$partnerUser, 'partner.payins.index'], [$branchUser, 'branch.payins.index']] as [$viewer, $route]) {
            $response = $this->partial($viewer, route($route, ['txn' => $payin->id]), 'transactions/index', 'transactions,detail');
            $this->assertSame($payin->amount, $response->json('props.transactions.data.0.amount'));
            $this->assertNotEmpty($response->json('props.detail.timeline'));

            foreach (['"net"', 'commission', 'margin', '"ledger"', '"reservation"'] as $hidden) {
                $this->assertStringNotContainsString($hidden, (string) $response->getContent());
            }
        }

        // Another partner can't open it.
        $stranger = User::factory()->partner(SystemRoles::PARTNER_OWNER)->create();
        $this->assertNull($this->partial($stranger, route('partner.payins.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail'));
    }

    public function test_the_timeline_names_who_did_each_step_as_far_as_the_viewer_may_see()
    {
        $payin = $this->submittedPayin();
        $approver = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create(['name' => 'Ravi Approver']);
        $this->actingAs($approver)->post(route('branch.deposits.approve', $payin), ['bank_utr' => '626812820491'])->assertSessionHasNoErrors();

        $by = fn (array $detail, string $event) => collect($detail['timeline'])->firstWhere('event', $event)['by'];

        // Admin: name, role and branch; the API call names the partner and key.
        $admin = $this->partial(User::factory()->admin()->withTwoFactor()->create(), route('admin.transactions.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail');
        $this->assertSame('Ravi Approver', $by($admin, 'approved')['name']);
        $this->assertSame($this->branch->name, $by($admin, 'approved')['org']);
        $this->assertNotNull($by($admin, 'approved')['role']);
        $this->assertSame($this->partner->name, $by($admin, 'created')['name']);
        $this->assertStringStartsWith('API key', (string) $by($admin, 'created')['role']);
        $this->assertSame('Customer', $by($admin, 'proof_submitted')['name']);
        $this->assertSame('PayGate (automatic)', $by($admin, 'allocation_confirmed')['name']);
        $this->assertStringStartsWith('to '.$this->branch->name, (string) collect($admin['timeline'])->firstWhere('event', 'allocated')['detail']);

        // The same branch sees its own person; the partner sees "PayGate".
        $branch = $this->partial(User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create(), route('branch.payins.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail');
        $this->assertSame('Ravi Approver', $by($branch, 'approved')['name']);
        $this->assertSame('Partner', $by($branch, 'created')['name']);

        $partner = $this->partial(User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create(), route('partner.payins.index', ['txn' => $payin->id]), 'transactions/index', 'detail')->json('props.detail');
        $this->assertSame(['name' => 'PayGate', 'role' => null, 'org' => null, 'auto' => false], $by($partner, 'approved'));
        $this->assertSame('Your server', $by($partner, 'created')['name']);
        $this->assertNull(collect($partner['timeline'])->firstWhere('event', 'allocated')['detail']);
    }

    public function test_search_finds_by_reference_order_id_and_utr()
    {
        $payin = $this->submittedPayin(['order_id' => 'ORD-FIND-ME', 'customer' => ['id' => 'cust-1', 'name' => 'Ravi Kumar']], '777766665555');
        $admin = User::factory()->admin()->withTwoFactor()->create();

        foreach ([$payin->reference, 'ORD-FIND-ME', '7777 6666 5555', 'cust-1'] as $term) {
            $this->actingAs($admin)->get(route('admin.transactions.index', ['search' => $term]))
                ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1));
        }
    }

    public function test_three_or_more_digits_find_every_utr_containing_them()
    {
        $this->submittedPayin(['order_id' => 'ORD-A'], '007498149746');
        $this->submittedPayin(['order_id' => 'ORD-B'], '554981000123');
        $this->submittedPayin(['order_id' => 'ORD-C'], '111122223333');
        $admin = User::factory()->admin()->withTwoFactor()->create();

        // Client request 2026-11-29: part of a UTR is enough, more digits narrow it.
        foreach (['498' => 2, '4981' => 2, '49814' => 1, '007498149746' => 1, '49' => 0, '999' => 0] as $term => $count) {
            $this->actingAs($admin)->get(route('admin.transactions.index', ['search' => (string) $term]))
                ->assertInertia(fn (Assert $page) => $page->has('transactions.data', $count));
            $this->actingAs($admin)->get(route('admin.deposits.index', ['search' => (string) $term, 'range' => 'this_month']))
                ->assertInertia(fn (Assert $page) => $page->has('items.data', $count));
        }
    }

    public function test_expired_deposits_are_only_in_the_expired_tab_but_search_still_finds_them()
    {
        $waiting = $this->submittedPayin(['order_id' => 'ORD-WAITING'], '777766665551');
        $expired = $this->submittedPayin(['order_id' => 'ORD-EXPIRED'], '777766665552');
        $expired->forceFill(['status' => 'expired'])->save();
        $admin = User::factory()->admin()->withTwoFactor()->create();

        $this->actingAs($admin)->get(route('admin.transactions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('transactions.data', 1)
                ->where('transactions.data.0.reference', $waiting->reference)
                ->where('summary.closed.count', 1));

        $this->actingAs($admin)->get(route('admin.transactions.index', ['status' => 'closed']))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1)->where('transactions.data.0.reference', $expired->reference));

        $this->actingAs($admin)->get(route('admin.transactions.index', ['search' => 'ORD-EXPIRED']))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1)->where('transactions.data.0.reference', $expired->reference));
    }

    public function test_payment_proofs_are_shown_only_to_admin_and_the_receiving_branch()
    {
        Storage::fake('local');
        [$reference, $token] = $this->createPayin();
        $this->post("http://pay.paygate.local/p/{$token}/method", ['method' => 'upi']);
        $this->post("http://pay.paygate.local/p/{$token}/proof", ['utr' => '626812820491', 'photo' => UploadedFile::fake()->image('paid.png')]);
        $file = StoredFile::firstOrFail();

        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->get(route('files.show', $file))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs(User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create())->get(route('files.show', $file))->assertOk();

        $this->actingAs(User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create())->get(route('files.show', $file))->assertNotFound();
        $this->actingAs(User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create())->get(route('files.show', $file))->assertNotFound();
        auth()->logout();
        $this->get(route('files.show', $file))->assertRedirect(route('login'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'file.viewed']);
        $this->assertNotNull($reference);
    }

    public function test_rows_show_who_decided_the_proof_link_and_how_it_was_created()
    {
        Storage::fake('local');
        [$reference, $token] = $this->createPayin();
        $this->get("http://pay.paygate.local/p/{$token}");
        $this->post("http://pay.paygate.local/p/{$token}/method", ['method' => 'upi']);
        $this->post("http://pay.paygate.local/p/{$token}/proof", ['utr' => '626812820491', 'photo' => UploadedFile::fake()->image('paid.png')]);
        $payin = Transaction::where('reference', $reference)->firstOrFail();

        $admin = User::factory()->admin()->withTwoFactor()->create(['name' => 'Asha Admin']);
        $this->actingAs($admin)->post(route('admin.deposits.approve', $payin), ['bank_utr' => '626812820491'])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('admin.deposits.index', ['tab' => 'approved']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.data.0.decided_by', 'Asha Admin')
                ->where('items.data.0.origin', 'api')
                ->where('items.data.0.proof_file_id', StoredFile::firstOrFail()->id)
                ->where('items.data.0.link_opened_at', fn ($at) => is_string($at))
                ->where('items.data.0.branch.code', $this->branch->code));

        $partnerUser = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create();
        $this->actingAs($partnerUser)->get(route('partner.payins.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transactions.data.0.decided_by', null)
                ->where('transactions.data.0.proof_file_id', null));
    }

    public function test_lists_filter_by_partner_branch_and_date()
    {
        $payin = $this->submittedPayin();
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $other = Branch::factory()->create();
        $today = now(config('app.business_timezone'))->toDateString();
        $tomorrow = now(config('app.business_timezone'))->addDay()->toDateString();

        $count = fn (string $route, array $query, string $key) => count($this->actingAs($admin)->get(route($route, $query))->viewData('page')['props'][$key]['data']);

        foreach ([['admin.transactions.index', 'transactions'], ['admin.deposits.index', 'items']] as [$route, $key]) {
            $this->assertSame(1, $count($route, [], $key));
            $this->assertSame(1, $count($route, ['branches' => [$this->branch->id]], $key));
            $this->assertSame(0, $count($route, ['branches' => [$other->id]], $key));
            $this->assertSame(1, $count($route, ['partner' => $this->partner->id], $key));
            $this->assertSame(1, $count($route, ['range' => 'custom', 'from' => $today, 'to' => $today], $key));
        }

        // The period is strict (client request 2026-11-18): a deposit still
        // waiting is listed only in its period…
        $this->assertSame(0, $count('admin.transactions.index', ['range' => 'custom', 'from' => $tomorrow, 'to' => $tomorrow], 'transactions'));
        $this->assertSame(0, $count('admin.transactions.index', ['range' => 'yesterday'], 'transactions'));
        $this->assertSame(0, $count('admin.deposits.index', ['range' => 'yesterday'], 'items'));
        $this->actingAs($admin)->get(route('admin.transactions.index', ['range' => 'yesterday']))
            ->assertInertia(fn (Assert $page) => $page->where('summary.pending.count', 0)->where('older', null));
        $this->actingAs($admin)->get(route('admin.transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('period.range', 'today')->where('older', null));

        // …and from a later day it is counted in the "older, still waiting"
        // banner, whose range shows it.
        $this->travel(2)->days();
        $this->assertSame(0, $count('admin.deposits.index', [], 'items'));
        $older = $this->actingAs($admin)->get(route('admin.deposits.index'))->viewData('page')['props']['older'];
        $this->assertSame(1, $older['count']);
        $this->assertSame(1, $count('admin.deposits.index', ['range' => 'custom', 'from' => $older['from'], 'to' => $older['to']], 'items'));
        $this->actingAs($admin)->get(route('admin.transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('older.count', 1));
        $this->travelBack();

        $this->actingAs($admin)->get(route('admin.transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->has('branch_options', 2)->has('partners', 1));

        // Approved means decided today by default; a period widens it.
        $this->actingAs($admin)->post(route('admin.deposits.approve', $payin), ['bank_utr' => '626812820491']);
        $this->travel(2)->days();
        $this->assertSame(0, $count('admin.deposits.index', ['tab' => 'approved'], 'items'));
        $this->assertSame(1, $count('admin.deposits.index', ['tab' => 'approved', 'range' => '7d'], 'items'));
        // Once decided it follows the period again (by creation date).
        $this->assertSame(0, $count('admin.transactions.index', [], 'transactions'));
        $this->assertSame(1, $count('admin.transactions.index', ['range' => '7d'], 'transactions'));
    }
}
