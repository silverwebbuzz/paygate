<?php

namespace Tests\Feature\Partners;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Organisation\Enums\OrganisationStatus;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Network\Models\PartnerBranchMapping;
use App\Domain\Partner\Models\Partner;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\Platform\SectionRollout;
use App\Domain\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * Offline partners (client request 2026-12-02): no website; they make
 * deposit and withdrawal links in the partner portal and send them to
 * their customers by hand.
 */
class OfflinePartnerTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->buildNetwork();
        $this->partner->update([
            'partner_type' => 'offline',
            'link_ttl_minutes' => 15,
            'session_ttl_minutes' => 5,
            'is_payout_enabled' => true,
            'withdrawal_min_amount' => 10000,
            'withdrawal_max_amount' => 5000000,
        ]);
        $this->rate('partner', $this->partner->id, 'withdrawal', '5');
        $this->rate('branch', $this->branch->id, 'withdrawal', '3');
        $this->owner = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create();
    }

    private function makeLink(array $data = []): PaymentLink
    {
        $this->actingAs($this->owner)
            ->post(route('partner.payment-links.store'), ['direction' => 'payin', 'customer_name' => 'Ravi Kumar', 'customer_mobile' => '', 'amount' => '500', ...$data])
            ->assertSessionHasNoErrors();

        return PaymentLink::query()->latest()->firstOrFail();
    }

    private function token(string $url): string
    {
        return basename((string) parse_url($url, PHP_URL_PATH));
    }

    public function test_admin_creates_an_offline_partner_without_urls_or_an_api_key()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.partners.store'), [
            'partner_type' => 'offline',
            'name' => 'Shop Counter',
            'code' => 'SHOP',
            'is_payin_enabled' => true,
            'allow_qr' => true,
            'allow_upi' => true,
            'allow_bank_transfer' => true,
            'session_ttl_minutes' => 5,
            'link_ttl_minutes' => 10,
            'deposit_min_amount' => '-1',
            'deposit_max_amount' => '-1',
            'deposit_daily_limit' => '-1',
            'deposit_rate' => '5',
            'payout_limit_type' => 'daily_reset',
            'withdrawal_min_amount' => '-1',
            'withdrawal_max_amount' => '-1',
            'withdrawal_daily_limit' => '-1',
            'activate' => true,
        ])->assertSessionHasNoErrors();

        $partner = Partner::where('code', 'SHOP')->firstOrFail();
        $this->assertSame('offline', $partner->partner_type);
        $this->assertSame(10, $partner->link_ttl_minutes);
        $this->assertNull($partner->return_url);
        $this->assertFalse($partner->apiKeys()->exists());
        // No API key needed to go live.
        $this->assertSame(OrganisationStatus::Active, $partner->status);
    }

    public function test_offline_partners_see_payment_links_and_no_api_pages_and_website_partners_the_opposite()
    {
        $this->actingAs($this->owner)->get(route('partner.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('rolloutHidden', fn ($hidden) => collect($hidden)->contains('/partner/developers')
                && collect($hidden)->contains('/partner/api-logs')
                && ! collect($hidden)->contains('/partner/payment-links')));
        $this->actingAs($this->owner)->get(route('partner.payment-links.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('partner.developers.show'))->assertRedirect(route('partner.dashboard'));

        $online = User::factory()->partner(SystemRoles::PARTNER_OWNER, Partner::factory()->create())->create();
        $this->actingAs($online)->get(route('partner.payment-links.index'))->assertRedirect(route('partner.dashboard'));
        $this->actingAs($online)->post(route('partner.payment-links.store'), ['direction' => 'payin', 'customer_name' => 'X', 'amount' => '500'])->assertForbidden();
        $this->assertContains('/partner/payment-links', app(SectionRollout::class)->hiddenLinks($online));
    }

    public function test_a_deposit_link_is_a_normal_payment_page_whose_time_starts_when_opened()
    {
        $this->activeAccount();
        $this->travelTo(now()->startOfMinute());

        $link = $this->makeLink(['customer_mobile' => '98765 43210']);
        $payin = $link->transaction;

        $this->assertSame('payin', $link->direction);
        $this->assertSame('link', $payin->origin);
        $this->assertSame($link->reference, $payin->partner_transaction_id);
        $this->assertSame(50000, $payin->amount);
        $this->assertSame('9876543210', $payin->customer->mobile);
        $this->assertSame('Ravi Kumar', $payin->customer->name);
        $this->assertEquals(now()->addMinutes(15), $payin->expires_at);

        // The customer opens it 3 minutes later: 5 minutes to pay from now.
        $this->travel(3)->minutes();
        $this->get($link->url())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('checkout/show')
                ->where('partner.name', $this->partner->name)
                ->where('via_link', true)
                ->where('payin.amount', 50000));
        $this->assertEquals(now()->addMinutes(5), $payin->refresh()->expires_at);

        // Opening again doesn't add time.
        $this->travel(1)->minutes();
        $this->get($link->url())->assertOk();
        $this->assertEquals(now()->addMinutes(4), $payin->refresh()->expires_at);

        // From here it is the usual flow: choose a method, send the proof.
        $token = $this->token((string) $link->url());
        $this->post("http://pay.paygate.local/p/{$token}/method", ['method' => 'upi'])->assertSessionHasNoErrors();
        $this->postProof($token, '626812820491')->assertSessionHasNoErrors();
        $this->assertSame('submitted', $link->refresh()->state());

        $this->actingAs($this->owner)->get(route('partner.payment-links.index'))
            ->assertInertia(fn (Assert $page) => $page->component('partner/payment-links')
                ->where('links.data.0.state', 'submitted')
                ->where('links.data.0.url', null));
    }

    public function test_a_link_not_opened_expires_after_the_link_time()
    {
        $link = $this->makeLink();

        $this->travel(16)->minutes();
        $this->assertSame('expired', $link->refresh()->state());

        $this->actingAs($this->owner)->get(route('partner.payment-links.index', ['state' => 'expired']))
            ->assertInertia(fn (Assert $page) => $page->has('links.data', 1));
        $this->actingAs($this->owner)->post(route('partner.payment-links.cancel', $link))->assertSessionHasErrors('link');
    }

    public function test_the_partner_cancels_an_unused_link()
    {
        $link = $this->makeLink();

        $this->actingAs($this->owner)->post(route('partner.payment-links.cancel', $link))->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $link->refresh()->state());
        $this->assertSame('cancelled', $link->transaction->status);
        $this->get((string) $link->transaction->session->url())
            ->assertInertia(fn (Assert $page) => $page->where('payin.status', 'cancelled'));

        // Another partner's user can't touch it.
        $other = User::factory()->partner(SystemRoles::PARTNER_OWNER, Partner::factory()->create(['partner_type' => 'offline']))->create();
        $this->actingAs($other)->post(route('partner.payment-links.cancel', $link))->assertNotFound();
    }

    public function test_amount_limits_and_permissions_are_checked()
    {
        $this->actingAs($this->owner)
            ->post(route('partner.payment-links.store'), ['direction' => 'payin', 'customer_name' => 'Ravi', 'amount' => '50'])
            ->assertSessionHasErrors('amount');
        $this->actingAs($this->owner)
            ->post(route('partner.payment-links.store'), ['direction' => 'payout', 'customer_name' => 'Ravi', 'amount' => '60000'])
            ->assertSessionHasErrors('amount');

        $viewer = User::factory()->partner(SystemRoles::PARTNER_VIEWER, $this->partner)->create();
        $this->actingAs($viewer)->get(route('partner.payment-links.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.payin', false));
        $this->actingAs($viewer)
            ->post(route('partner.payment-links.store'), ['direction' => 'payin', 'customer_name' => 'Ravi', 'amount' => '500'])
            ->assertForbidden();

        $this->partner->update(['is_payout_enabled' => false]);
        $this->actingAs($this->owner)
            ->post(route('partner.payment-links.store'), ['direction' => 'payout', 'customer_name' => 'Ravi', 'amount' => '500'])
            ->assertSessionHasErrors('amount');
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_a_withdrawal_link_makes_the_payout_when_the_customer_sends_details()
    {
        $link = $this->makeLink(['direction' => 'payout', 'amount' => '900']);

        $this->assertNull($link->transaction_id);
        $this->assertSame('open', $link->state());
        $url = (string) $link->url();
        $this->assertStringContainsString('/w/', $url);

        $this->travel(2)->minutes();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('checkout/withdraw')
            ->where('link.amount', 90000)
            ->where('link.state', 'open'));
        $this->assertEquals(now()->addMinutes(5)->startOfSecond(), $link->refresh()->expires_at->startOfSecond());

        // Wrong details are refused; nothing is made.
        $this->post($url, ['type' => 'bank', 'name' => 'Ravi Kumar', 'account_number' => '50100482716640', 'account_number_confirmation' => '50100482716641', 'ifsc' => 'HDFC0001203'])
            ->assertSessionHasErrors('account_number');
        $this->assertSame(0, Transaction::where('direction', 'payout')->count());

        $this->post($url, ['type' => 'bank', 'name' => 'Ravi Kumar', 'account_number' => '50100482716640', 'account_number_confirmation' => '50100482716640', 'ifsc' => 'hdfc0001203'])
            ->assertSessionHasNoErrors();

        $payout = Transaction::where('direction', 'payout')->sole();
        $this->assertSame('link', $payout->origin);
        $this->assertSame('assigned', $payout->status);
        $this->assertSame($this->branch->id, $payout->branch_id);
        $this->assertSame(90000, $payout->amount);
        $this->assertSame($link->reference, $payout->partner_transaction_id);
        $this->assertSame('HDFC0001203', $payout->beneficiary->ifsc);
        $this->assertSame('submitted', $link->refresh()->state());

        // Used once only.
        $this->post($url, ['type' => 'upi', 'name' => 'Ravi Kumar', 'upi_id' => 'ravi@okhdfc'])->assertSessionHasErrors('link');
        $this->assertSame(1, Transaction::where('direction', 'payout')->count());
    }

    public function test_a_withdrawal_link_is_refused_when_no_branch_can_pay_it()
    {
        // Staging 2026-12-11: the link was made, the customer got stuck.
        PartnerBranchMapping::query()->where('partner_id', $this->partner->id)->update(['is_withdrawal_enabled' => false]);

        $this->actingAs($this->owner)
            ->post(route('partner.payment-links.store'), ['direction' => 'payout', 'customer_name' => 'Ravi', 'amount' => '900'])
            ->assertSessionHasErrors(['amount' => 'No branch is set up to pay a withdrawal of this amount for your account. Contact the admin.']);
        $this->assertSame(0, PaymentLink::count());

        PartnerBranchMapping::query()->where('partner_id', $this->partner->id)->update(['is_withdrawal_enabled' => true]);
        $this->makeLink(['direction' => 'payout', 'amount' => '900']);
    }

    public function test_a_withdrawal_link_expires_and_unknown_tokens_404()
    {
        $link = $this->makeLink(['direction' => 'payout', 'amount' => '900']);
        $url = (string) $link->url();

        $this->travel(16)->minutes();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('link.state', 'expired'));
        $this->post($url, ['type' => 'upi', 'name' => 'Ravi Kumar', 'upi_id' => 'ravi@okhdfc'])->assertSessionHasErrors('link');

        $this->get('http://pay.paygate.local/w/not-a-real-token')->assertNotFound();
        // A deposit link's id is not a withdrawal page.
        $deposit = $this->makeLink();
        $this->get('http://pay.paygate.local/w/'.PaymentLink::tokenFor($deposit->id))->assertNotFound();
    }
}
