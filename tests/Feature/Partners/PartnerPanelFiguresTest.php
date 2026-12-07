<?php

namespace Tests\Feature\Partners;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Transaction\Models\Chargeback;
use App\Domain\Transaction\Models\PayoutReturn;
use App\Domain\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * Every figure the partner panel shows, against one known set of data
 * (client request 2026-12-07: a partner must never see a wrong amount).
 */
class PartnerPanelFiguresTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $admin;

    private User $operator;

    private User $partnerUser;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        $this->buildNetwork();
        $this->manualApproval();
        $this->partner->update(['is_payout_enabled' => true]);
        $this->activeAccount();
        $this->rate('partner', $this->partner->id, 'deposit', '6');
        $this->rate('branch', $this->branch->id, 'deposit', '4');
        $this->rate('partner', $this->partner->id, 'withdrawal', '5');
        $this->rate('branch', $this->branch->id, 'withdrawal', '3');
        $this->admin = User::factory()->admin()->withTwoFactor()->create();
        $this->operator = User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create();
        $this->partnerUser = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->withTwoFactor()->create();
    }

    private function deposit(int $amount, string $utr, ?string $decision): Transaction
    {
        $payin = $this->submittedPayin(['amount' => $amount, 'order_id' => 'ORD-'.$utr], $utr);
        if ($decision === 'approve') {
            $this->actingAs($this->operator)->post(route('branch.deposits.approve', $payin), ['bank_utr' => $utr])->assertSessionHasNoErrors();
        } elseif ($decision === 'decline') {
            $this->actingAs($this->operator)->post(route('branch.deposits.decline', $payin), ['reason_code' => 'payment_not_found'])->assertSessionHasNoErrors();
        }

        return $payin->refresh();
    }

    private function payout(int $amount, string $order, bool $pay): Transaction
    {
        $this->api('POST', '/v1/payouts', [
            'order_id' => $order, 'amount' => $amount, 'customer' => ['id' => 'c-'.$order],
            'beneficiary' => ['type' => 'bank', 'name' => 'Ravi', 'account_number' => '50100482716640', 'ifsc' => 'HDFC0001203'],
        ])->assertCreated();
        $payout = Transaction::where(['direction' => 'payout', 'partner_transaction_id' => $order])->sole();
        if ($pay) {
            $this->actingAs($this->operator)->post(route('branch.payouts.complete', $payout), $this->transfer($amount, '6012'.random_int(10000000, 99999999)))->assertSessionHasNoErrors();
        }

        return $payout->refresh();
    }

    private function raiseChargeback(Transaction $payin, string $rupees): void
    {
        $this->actingAs($this->operator)->post(route('branch.payins.chargeback', $payin), [
            'amount' => $rupees,
            'debited_at' => now()->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i'),
            'reason' => 'UPI complaint',
            'proof' => UploadedFile::fake()->create('notice.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();
    }

    private function props(string $route, array $query = []): array
    {
        return $this->actingAs($this->partnerUser)->get(route($route, $query))->assertOk()->original->getData()['page']['props'];
    }

    public function test_every_figure_matches_the_data()
    {
        // Deposits: 3 approved (₹10,000 + ₹4,000 + ₹2,500), 1 declined ₹1,000, 1 waiting ₹3,000.
        $d1 = $this->deposit(1000000, '626812820491', 'approve');
        $d2 = $this->deposit(400000, '626812820492', 'approve');
        $this->deposit(250000, '626812820493', 'approve');
        $this->deposit(100000, '626812820494', 'decline');
        $this->deposit(300000, '626812820495', null);

        // Chargebacks: ₹10,000 on D1 approved; ₹4,000 on D2 only raised.
        $this->raiseChargeback($d1, '10000');
        $this->actingAs($this->admin)->post(route('admin.chargebacks.approve', Chargeback::where('transaction_id', $d1->id)->sole()))->assertSessionHasNoErrors();
        $this->raiseChargeback($d2, '4000');

        // Payouts: ₹5,000 and ₹2,000 paid, ₹1,000 waiting.
        $p1 = $this->payout(500000, 'WD-1', true);
        $p2 = $this->payout(200000, 'WD-2', true);
        $this->payout(100000, 'WD-3', false);

        // Returns: ₹2,500 of P1 confirmed; P2 raised only.
        $this->actingAs($this->partnerUser)->post(route('partner.payouts.return', $p1), ['reason' => 'not received'])->assertSessionHasNoErrors();
        $this->actingAs($this->operator)->post(route('branch.payout-returns.confirm', PayoutReturn::where('transaction_id', $p1->id)->sole()), [
            'amount' => '2500', 'utr' => '77310455', 'note' => 'bounced',
            'returned_at' => now()->setTimezone('Asia/Kolkata')->subMinute()->format('Y-m-d\TH:i'),
            'proof' => UploadedFile::fake()->create('s.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->partnerUser)->post(route('partner.payouts.return', $p2), ['reason' => 'not received'])->assertSessionHasNoErrors();

        // Pages opened a moment later (the ledger is read up to the second).
        $this->travel(5)->seconds();
        $fig = fn (int $count, int $amount) => ['count' => $count, 'amount' => $amount];

        // Dashboard: deposits and payouts today.
        $overview = $this->props('partner.dashboard')['overview'];
        $this->assertSame(['total_count' => 5, 'total_amount' => 2050000, 'success_count' => 3, 'success_amount' => 1650000, 'failed_count' => 1, 'failed_amount' => 100000], $overview['payin']['summary']);
        $this->assertSame($fig(1, 300000), $overview['payin']['pending']);
        $this->assertSame(['total_count' => 3, 'total_amount' => 800000, 'success_count' => 2, 'success_amount' => 700000, 'failed_count' => 0, 'failed_amount' => 0], $overview['payout']['summary']);
        $this->assertSame($fig(1, 100000), $overview['payout']['pending']);

        // Deposit page: the partner sees only the approved chargeback.
        $payins = $this->props('partner.payins.index');
        $this->assertSame(5, $payins['transactions']['total']);
        $this->assertSame($fig(3, 1650000), $payins['summary']['success']);
        $this->assertSame($fig(1, 300000), $payins['summary']['pending']);
        $this->assertSame($fig(1, 100000), $payins['summary']['rejected']);
        $this->assertSame(['count' => 1, 'amount' => 1000000, 'pending' => 0, 'approved' => 1], $payins['summary']['chargeback']);

        // Withdrawal page: two returns (tab), one confirmed for ₹2,500 (box).
        $payouts = $this->props('partner.payouts.index');
        $this->assertSame(3, $payouts['transactions']['total']);
        $this->assertSame($fig(2, 700000), $payouts['summary']['success']);
        $this->assertSame($fig(1, 100000), $payouts['summary']['pending']);
        $this->assertSame(['count' => 2, 'amount' => 250000, 'pending' => 1, 'approved' => 1], $payouts['summary']['return']);

        // Chargebacks page: only D1 (approved), never the one only raised.
        $chargebacks = $this->props('partner.chargebacks.index');
        $this->assertSame([$d1->id], array_column($chargebacks['transactions']['data'], 'id'));

        // Payout returns page: both payouts the partner raised a return on.
        $returns = $this->props('partner.payout-returns.index');
        $this->assertEqualsCanonicalizing([$p1->id, $p2->id], array_column($returns['transactions']['data'], 'id'));

        // Settlement Dashboard: 16,500 − 990 − (7,000 + 350) − 10,000 + 2,500 = ₹660.
        $total = $this->props('partner.settlement-dashboard')['figures']['total'];
        $this->assertSame(['count' => 3, 'amount' => 1650000, 'commission' => 99000, 'rate' => 6.0], $total['deposit']);
        $this->assertSame(['count' => 2, 'amount' => 700000, 'commission' => 35000, 'rate' => 5.0], $total['withdraw']);
        $this->assertSame($fig(1, -1000000), $total['chargeback']);
        $this->assertSame($fig(1, 250000), $total['return']);
        $this->assertSame(66000, $total['net']);
        // PayGate's margin never reaches a partner page.
        $this->assertArrayNotHasKey('margin', $total);
    }
}
