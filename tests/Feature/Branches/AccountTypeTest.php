<?php

namespace Tests\Feature\Branches;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\PaymentAccount\Enums\AccountType;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * UX-81 (client request 2026-12-15): an account is Only Bank, Only UPI or
 * Both, chosen when it is added and locked afterwards. "Both" accounts keep
 * their Bank and UPI switches.
 */
class AccountTypeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['deposit_min_amount' => 50000, 'deposit_max_amount' => 5000000]);
        $this->owner = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'label' => 'HDFC current 1',
            'account_type' => 'both',
            'account_holder_name' => 'Ashan Ali Shaik',
            'is_bank_enabled' => true,
            'bank_name' => 'HDFC Bank',
            'ifsc' => 'HDFC0001203',
            'account_number' => '50100482716640',
            'is_upi_enabled' => true,
            'upi_id' => 'ashanali@hdfcbank',
            'upi_display_name' => 'Ashan Ali',
            'min_amount' => '500',
            'max_amount' => '50000',
            'daily_amount_limit' => '200000',
            'daily_count_limit' => '-1',
            'max_open_sessions' => 5,
            ...$overrides,
        ];
    }

    private function add(array $overrides = []): PaymentAccount
    {
        $this->actingAs($this->owner)->post(route('branch.accounts.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return PaymentAccount::query()->where('label', $overrides['label'] ?? 'HDFC current 1')->sole();
    }

    public function test_a_type_must_be_chosen_when_adding()
    {
        $this->actingAs($this->owner)->post(route('branch.accounts.store'), $this->payload(['account_type' => '']))
            ->assertSessionHasErrors('account_type');
        $this->actingAs($this->owner)->post(route('branch.accounts.store'), $this->payload(['account_type' => 'cash']))
            ->assertSessionHasErrors('account_type');

        $this->assertSame(0, PaymentAccount::count());
    }

    public function test_the_type_decides_which_methods_a_new_account_has()
    {
        // Only Bank: UPI details sent by mistake are not saved.
        $bank = $this->add(['label' => 'Bank', 'account_type' => 'bank', 'is_upi_enabled' => true]);
        $this->assertSame(AccountType::Bank, $bank->account_type);
        $this->assertTrue($bank->is_bank_enabled);
        $this->assertFalse($bank->is_upi_enabled);
        $this->assertFalse($bank->is_qr_enabled);
        $this->assertNull($bank->upi_id_hash);

        // Only UPI: bank fields are not needed.
        $upi = $this->add([
            'label' => 'UPI', 'account_type' => 'upi', 'is_bank_enabled' => true,
            'account_holder_name' => '', 'bank_name' => '', 'ifsc' => '', 'account_number' => '', 'upi_id' => 'shop@okaxis',
        ]);
        $this->assertSame(AccountType::Upi, $upi->account_type);
        $this->assertFalse($upi->is_bank_enabled);
        $this->assertTrue($upi->is_upi_enabled);
        $this->assertNull($upi->account_number_hash);

        // Both: both methods on, even if a switch was sent off.
        $both = $this->add(['label' => 'Both', 'account_type' => 'both', 'is_upi_enabled' => false, 'account_number' => '777788889999', 'upi_id' => 'both@okaxis']);
        $this->assertSame(AccountType::Both, $both->account_type);
        $this->assertTrue($both->is_bank_enabled && $both->is_upi_enabled);

        // Both needs the details of both.
        $this->actingAs($this->owner)->post(route('branch.accounts.store'), $this->payload(['label' => 'Half', 'account_number' => '111122223333', 'upi_id' => '']))
            ->assertSessionHasErrors('upi_id');
    }

    public function test_the_type_is_locked_and_only_both_keeps_its_switches()
    {
        $bank = $this->add(['label' => 'Bank', 'account_type' => 'bank']);
        $both = $this->add(['label' => 'Both', 'account_number' => '777788889999', 'upi_id' => 'both@okaxis']);
        $admin = User::factory()->admin()->withTwoFactor()->create();

        // Changing the type on edit is ignored, by the branch and by Admin.
        $this->actingAs($this->owner)->put(route('branch.accounts.update', $bank), $this->payload([
            'label' => 'Bank', 'account_type' => 'both', 'account_number' => '', 'is_upi_enabled' => true, 'upi_id' => 'new@okaxis',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('admin.accounts.update', $bank), $this->payload([
            'label' => 'Bank', 'account_type' => 'upi', 'account_number' => '', 'is_upi_enabled' => true, 'upi_id' => 'new@okaxis',
        ]))->assertSessionHasNoErrors();
        $bank->refresh();
        $this->assertSame(AccountType::Bank, $bank->account_type);
        $this->assertTrue($bank->is_bank_enabled);
        $this->assertFalse($bank->is_upi_enabled);
        $this->assertNull($bank->upi_id_hash);

        // A "Both" account can switch UPI off and on again, keeping its type and UPI ID.
        $edit = fn (bool $upi) => $this->actingAs($this->owner)->put(route('branch.accounts.update', $both), $this->payload([
            'label' => 'Both', 'account_number' => '', 'upi_id' => '', 'is_upi_enabled' => $upi,
        ]))->assertSessionHasNoErrors();
        $edit(false);
        $this->assertFalse($both->refresh()->is_upi_enabled);
        $this->assertSame(AccountType::Both, $both->account_type);
        $this->assertNotNull($both->upi_id_hash);
        $edit(true);
        $this->assertTrue($both->refresh()->is_upi_enabled);
    }

    public function test_every_panel_gets_the_type()
    {
        $account = $this->add(['account_type' => 'bank']);

        $this->actingAs($this->owner)->get(route('branch.accounts.index'))
            ->assertInertia(fn ($page) => $page->where('accounts.0.account_type', 'bank'));

        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->actingAs($admin)->get(route('admin.accounts.index'))
            ->assertInertia(fn ($page) => $page->where('accounts.data.0.account_type', 'bank')->etc());

        $this->assertSame(AccountType::Bank, $account->account_type);
    }

    public function test_the_database_refuses_a_method_outside_the_type()
    {
        $insert = fn (array $attributes) => DB::table('payment_accounts')->insert([
            'id' => (string) Str::uuid7(), 'branch_id' => $this->branch->id, 'label' => 'Acc', 'account_holder_name' => 'Demo',
            'is_bank_enabled' => true, 'bank_name' => 'SBI', 'ifsc' => 'SBIN0000001', 'account_number_encrypted' => 'x', 'account_number_hash' => Str::random(10),
            'is_upi_enabled' => true, 'upi_id_encrypted' => 'y', 'upi_id_hash' => Str::random(10),
            ...$attributes,
        ]);

        foreach (['bank', 'upi'] as $type) {
            try {
                DB::transaction(fn () => $insert(['account_type' => $type]));
                $this->fail("A {$type}-only account with both methods on was saved.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('payment_accounts_type_methods', $e->getMessage());
            }
        }

        $insert(['account_type' => 'both']);
        $this->assertSame(1, PaymentAccount::count());
    }

    public function test_old_accounts_get_their_type_from_the_saved_details()
    {
        $both = $this->add(['label' => 'Both']);
        $upiOff = $this->add(['label' => 'UPI off', 'account_number' => '777788889999', 'upi_id' => 'off@okaxis']);
        $bank = $this->add(['label' => 'Bank', 'account_type' => 'bank', 'account_number' => '555566667777']);
        $upi = $this->add(['label' => 'UPI', 'account_type' => 'upi', 'account_holder_name' => '', 'bank_name' => '', 'ifsc' => '', 'account_number' => '', 'upi_id' => 'upi@okaxis']);

        // UPI switched off for a while: still "Both".
        DB::table('payment_accounts')->where('id', $upiOff->id)->update(['is_upi_enabled' => false, 'is_qr_enabled' => false]);

        // Run the migration again, as on data that had no type.
        $migration = require database_path('migrations/2026_12_15_100001_add_account_type_to_payment_accounts.php');
        $migration->down();
        $migration->up();

        $this->assertSame(AccountType::Both, $both->refresh()->account_type);
        $this->assertSame(AccountType::Both, $upiOff->refresh()->account_type);
        $this->assertSame(AccountType::Bank, $bank->refresh()->account_type);
        $this->assertSame(AccountType::Upi, $upi->refresh()->account_type);
    }
}
