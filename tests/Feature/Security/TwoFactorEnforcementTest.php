<?php

namespace Tests\Feature\Security;

use App\Domain\Core\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['paygate.auth.enforce_two_factor' => true]);
    }

    public function test_admins_without_two_factor_are_sent_to_set_it_up()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('two-factor-setup.show'));
    }

    public function test_branch_users_without_two_factor_are_sent_to_set_it_up()
    {
        $branch = User::factory()->branch()->create();

        $this->actingAs($branch)
            ->get(route('branch.dashboard'))
            ->assertRedirect(route('two-factor-setup.show'));
    }

    public function test_users_with_two_factor_can_use_their_portal()
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
    }

    public function test_partners_without_two_factor_are_sent_to_set_it_up()
    {
        $partner = User::factory()->partner()->withoutTwoFactor()->create();

        $this->actingAs($partner)
            ->get(route('partner.dashboard'))
            ->assertRedirect(route('two-factor-setup.show'));
    }

    public function test_login_opens_the_setup_page_without_asking_the_password_again_and_ends_on_the_dashboard()
    {
        $user = User::factory()->branch()->create();

        $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->get(route('branch.dashboard'))->assertRedirect(route('two-factor-setup.show'));
        $this->get(route('two-factor-setup.show'))
            ->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-setup')->where('done', false)->where('portal', 'branch'));

        $this->from(route('two-factor-setup.show'))->post(route('two-factor.enable'))->assertRedirect(route('two-factor-setup.show'));
        $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg']);
        $secret = (string) $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');

        // Not done until a code is accepted; coming back keeps the same QR code.
        $this->get(route('branch.dashboard'))->assertRedirect(route('two-factor-setup.show'));
        $this->post(route('two-factor.enable'));
        $this->assertSame($secret, $this->getJson(route('two-factor.secret-key'))->json('secretKey'));
        $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        $this->assertFalse($user->refresh()->hasEnabledTwoFactorAuthentication());

        $this->from(route('two-factor-setup.show'))
            ->post(route('two-factor.confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect(route('two-factor-setup.show'));
        $this->get(route('two-factor-setup.show'))->assertInertia(fn (Assert $page) => $page->where('done', true));
        $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertJsonCount(8);

        $this->get(route('branch.dashboard'))->assertOk();
        $this->get(route('two-factor-setup.show'))->assertRedirect(route('dashboard'));
    }

    public function test_someone_already_signed_in_confirms_their_password_first()
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('two-factor-setup.show'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_a_login_with_two_factor_done_or_off_does_not_confirm_the_password()
    {
        config(['paygate.auth.two_factor' => false]);
        $user = User::factory()->branch()->create();

        $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password'])
            ->assertSessionMissing('auth.password_confirmed_at');
        $this->get(route('branch.dashboard'))->assertOk();
    }

    public function test_enforcement_can_be_switched_off_for_local_development()
    {
        config(['paygate.auth.enforce_two_factor' => false]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
    }
}
