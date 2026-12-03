<?php

namespace App\Domain\Payout\Actions;

use App\Domain\Allocation\UsageCounters;
use App\Domain\Commission\Enums\Direction;
use App\Domain\Customer\Models\PartnerCustomer;
use App\Domain\Notification\AlertDispatcher;
use App\Domain\Partner\Models\Partner;
use App\Domain\PartnerApi\Exceptions\ApiException;
use App\Domain\Payout\Enums\PayoutStatus;
use App\Domain\Payout\Models\PayoutBeneficiary;
use App\Domain\Payout\PayoutRouter;
use App\Domain\Transaction\Models\Transaction;
use App\Domain\Transaction\Models\TransactionEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A partner asks us to pay its customer (Req §7.2, G-15). If the partner's
 * total balance covers amount + fee, the money is held and the payout goes
 * into the next mapped branch's queue by round robin (`assigned`). Otherwise
 * it is refused ("balance is low" or no branch available) and nothing is stored.
 *
 * Same order id + same details returns the original (safe retries); with
 * different details → 409, as for pay-ins.
 */
class CreatePayout
{
    public function __construct(private PayoutRouter $router) {}

    /**
     * @param  array{order_id: string, amount: int, customer: array{id: string, name?: string|null, mobile?: string|null}, beneficiary: array{type: string, name: string, account_number?: string|null, ifsc?: string|null, bank_name?: string|null, upi_id?: string|null, phone?: string|null}, metadata?: array<string, mixed>|null}  $data
     * @param  array{origin?: string, actor_type?: string}  $options  a withdrawal link (offline partners): origin 'link', details sent by the customer
     * @return array{payout: Transaction, created: bool}
     */
    public function handle(Partner $partner, array $data, ?string $apiKeyId = null, array $options = []): array
    {
        $hash = self::requestHash($data);

        if (($existing = $this->existing($partner, $data['order_id'])) !== null) {
            return $this->replay($existing, $hash);
        }

        $this->ensureAllowed($partner, (int) $data['amount']);

        try {
            return DB::transaction(function () use ($partner, $data, $hash, $apiKeyId, $options) {
                $customer = PartnerCustomer::remember($partner, $data['customer']);

                if ($customer->is_blocked) {
                    throw new ApiException('customer_blocked', 'This customer is blocked from withdrawals.', 403);
                }

                // Client request 2026-11-18: the partner's balance is not
                // checked; only the daily withdrawal limits (partner, above;
                // branch and partner-branch pair, reserved by the router).
                $reservation = $this->router->assign($partner, (int) $data['amount'], checkBalance: false);

                if ($reservation === null) {
                    throw new ApiException('no_branch_available', 'No branch can take this payout right now: none is set up for this amount, or all have reached today’s withdrawal limit.', 422);
                }

                $payout = Transaction::create([
                    'reference' => Transaction::newPayoutReference(),
                    'direction' => 'payout',
                    'origin' => $options['origin'] ?? 'api',
                    'partner_id' => $partner->id,
                    'partner_transaction_id' => $data['order_id'],
                    'request_hash' => $hash,
                    'partner_customer_id' => $customer->id,
                    'branch_id' => $reservation['branch_id'],
                    'method' => $data['beneficiary']['type'] === 'upi' ? 'upi' : 'bank_transfer',
                    'amount' => $data['amount'],
                    'currency' => 'INR',
                    'status' => PayoutStatus::Assigned->value,
                    'metadata' => $data['metadata'] ?? null,
                ]);

                $beneficiary = $data['beneficiary'];
                $number = isset($beneficiary['account_number']) ? preg_replace('/\D/', '', $beneficiary['account_number']) : null;

                PayoutBeneficiary::create([
                    'transaction_id' => $payout->id,
                    'type' => $beneficiary['type'],
                    'account_holder_name' => $beneficiary['name'],
                    'account_number_encrypted' => $beneficiary['type'] === 'bank' ? $number : null,
                    'account_number_last4' => $beneficiary['type'] === 'bank' && $number !== null ? substr($number, -4) : null,
                    'ifsc' => $beneficiary['type'] === 'bank' ? strtoupper((string) ($beneficiary['ifsc'] ?? '')) : null,
                    'bank_name' => $beneficiary['bank_name'] ?? null,
                    'upi_id_encrypted' => $beneficiary['type'] === 'upi' ? strtolower(trim((string) ($beneficiary['upi_id'] ?? ''))) : null,
                    'phone' => $beneficiary['phone'] ?? null,
                ]);

                TransactionEvent::record($payout, 'assigned', null, $payout->status, $options['actor_type'] ?? 'partner_api', $apiKeyId, null, [
                    'branch_id' => $reservation['branch_id'],
                    'reservation' => $reservation,
                ]);
                app(AlertDispatcher::class)->payoutAssigned($payout);
                app(AlertDispatcher::class)->payoutOnShortBranch($payout, $reservation);

                return ['payout' => $payout, 'created' => true];
            });
        } catch (ApiException $exception) {
            if ($exception->errorCode === 'no_branch_available') {
                app(AlertDispatcher::class)->payoutNoBranch($partner, (int) $data['amount']);
            }

            throw $exception;
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23505' && ($existing = $this->existing($partner, $data['order_id'])) !== null) {
                return $this->replay($existing, $hash);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function requestHash(array $data): string
    {
        $beneficiary = $data['beneficiary'] ?? [];

        return hash('sha256', (string) json_encode([
            'order_id' => $data['order_id'],
            'amount' => $data['amount'],
            'customer_id' => $data['customer']['id'] ?? null,
            'type' => $beneficiary['type'] ?? null,
            'account' => $beneficiary['account_number'] ?? $beneficiary['upi_id'] ?? null,
            'ifsc' => $beneficiary['ifsc'] ?? null,
        ]));
    }

    private function existing(Partner $partner, string $orderId): ?Transaction
    {
        return Transaction::query()->where(['partner_id' => $partner->id, 'direction' => 'payout', 'partner_transaction_id' => $orderId])->first();
    }

    /**
     * @return array{payout: Transaction, created: bool}
     */
    private function replay(Transaction $existing, string $hash): array
    {
        if ($existing->request_hash !== $hash) {
            throw new ApiException('duplicate_order_id', 'A payout with this order_id already exists with different details.', 409, ['id' => $existing->reference]);
        }

        return ['payout' => $existing, 'created' => false];
    }

    public function ensureAllowed(Partner $partner, int $amount): void
    {
        if (! $partner->is_payout_enabled) {
            throw new ApiException('payout_disabled', 'Payouts are not enabled for this partner.', 403);
        }

        if (($partner->withdrawal_min_amount !== null && $amount < $partner->withdrawal_min_amount)
            || ($partner->withdrawal_max_amount !== null && $amount > $partner->withdrawal_max_amount)) {
            throw new ApiException('amount_out_of_range', 'The amount is outside the allowed range for this partner.', 422, [
                'min_amount' => $partner->withdrawal_min_amount,
                'max_amount' => $partner->withdrawal_max_amount,
            ]);
        }

        if ($partner->withdrawal_daily_limit !== null) {
            $used = app(UsageCounters::class)->today('partner', [$partner->id], Direction::Withdrawal)[$partner->id]['amount'] ?? 0;

            if ($used + $amount > $partner->withdrawal_daily_limit) {
                throw new ApiException('daily_limit_reached', 'This payout would exceed your daily withdrawal limit.', 422, [
                    'daily_limit' => $partner->withdrawal_daily_limit,
                    'used_today' => $used,
                ]);
            }
        }
    }
}
