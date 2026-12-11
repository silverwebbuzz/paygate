<?php

namespace App\Domain\PaymentLink\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Notification\AlertDispatcher;
use App\Domain\Partner\Models\Partner;
use App\Domain\PartnerApi\Exceptions\ApiException;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\Payout\Actions\CreatePayout;
use App\Domain\Payout\PayoutRouter;
use App\Domain\Transaction\Actions\CreatePayin;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An offline partner's user makes a payment link (client request
 * 2026-12-02): customer name, mobile (optional) and amount.
 *
 * Deposit: the pay-in is made now (origin `link`, open for the partner's
 * link time) and the link is its payment page, so everything after works
 * as for website partners. Withdrawal: only the link is made now, after
 * the partner's payout checks (enabled, min / max, daily limit) and a
 * check that some branch is set up to pay it; the
 * payout is made when the customer sends their details.
 *
 * The link reference is also the order id the pay-in or payout carries.
 */
class CreatePaymentLink
{
    public function __construct(
        private CreatePayin $payins,
        private CreatePayout $payouts,
        private PayoutRouter $router,
        private AlertDispatcher $alerts,
    ) {}

    /**
     * @param  array{direction: string, customer_name: string, customer_mobile?: string|null, amount: int}  $data
     */
    public function handle(User $actor, Partner $partner, array $data): PaymentLink
    {
        if (! $partner->isOffline()) {
            throw ValidationException::withMessages(['amount' => __('Payment links are for offline partners only.')]);
        }

        $mobile = self::cleanMobile($data['customer_mobile'] ?? null);

        try {
            return DB::transaction(function () use ($actor, $partner, $data, $mobile) {
                $link = new PaymentLink([
                    'reference' => PaymentLink::newReference(),
                    'partner_id' => $partner->id,
                    'direction' => $data['direction'],
                    'customer_name' => trim($data['customer_name']),
                    'customer_mobile' => $mobile,
                    'amount' => $data['amount'],
                    'status' => 'open',
                    'expires_at' => now()->addMinutes($partner->link_ttl_minutes),
                    'created_by' => $actor->id,
                ]);
                $link->id = $link->newUniqueId();

                if ($link->direction === 'payin') {
                    $result = $this->payins->handle($partner, [
                        'order_id' => $link->reference,
                        'amount' => $link->amount,
                        'customer' => ['id' => self::customerId($link), 'name' => $link->customer_name, 'mobile' => $mobile],
                    ], $actor->id, ['origin' => 'link', 'actor_type' => 'user', 'ttl_minutes' => $partner->link_ttl_minutes]);

                    $link->transaction_id = $result['payin']->id;
                    $link->expires_at = $result['payin']->expires_at ?? $link->expires_at;
                } else {
                    $this->payouts->ensureAllowed($partner, $link->amount);

                    // Found on staging 2026-12-11: with no branch set up for
                    // withdrawals the customer only learnt it after typing
                    // their details. Refuse the link now and tell the admin.
                    if (! $this->router->hasBranchFor($partner, $link->amount)) {
                        $this->alerts->payoutNoBranch($partner, $link->amount);

                        throw ValidationException::withMessages(['amount' => __('No branch is set up to pay a withdrawal of this amount for your account. Contact the admin.')]);
                    }

                    $link->token_hash = PaymentLink::hashToken(PaymentLink::tokenFor($link->id));
                }

                $link->save();

                AuditLog::record('payment_link.created', $link, [], $link->only(['reference', 'direction', 'customer_name', 'customer_mobile', 'amount']), $actor);

                return $link;
            });
        } catch (ApiException $exception) {
            throw ValidationException::withMessages(['amount' => self::message($exception)]);
        }
    }

    /**
     * The customer as the pay-in / payout records them: by mobile number
     * when given (so one customer's links are seen together), otherwise
     * one customer per link.
     */
    public static function customerId(PaymentLink $link): string
    {
        return $link->customer_mobile !== null ? 'mobile:'.$link->customer_mobile : 'link:'.$link->reference;
    }

    public static function cleanMobile(?string $mobile): ?string
    {
        $digits = preg_replace('/[^0-9+]/', '', (string) $mobile) ?? '';

        return $digits === '' ? null : $digits;
    }

    /**
     * The pay-in / payout refusal in plain words for the partner portal and
     * the customer's withdrawal page.
     */
    public static function message(ApiException $exception): string
    {
        $details = $exception->details;
        $rupees = fn (mixed $paise) => is_int($paise) ? '₹'.Money::format($paise) : null;

        return match ($exception->errorCode) {
            'payin_disabled' => __('Deposits are not enabled for your account. Contact the admin.'),
            'payout_disabled' => __('Withdrawals are not enabled for your account. Contact the admin.'),
            'amount_out_of_range' => __('The amount must be between :min and :max.', [
                'min' => $rupees($details['min_amount'] ?? null) ?? '₹1',
                'max' => $rupees($details['max_amount'] ?? null) ?? __('no limit'),
            ]),
            'daily_limit_reached' => __('This would go over your daily withdrawal limit.'),
            'customer_blocked' => __('This customer is blocked.'),
            'duplicate_request' => __('This customer already has an unpaid link for this amount, made a few seconds ago. Use that link, or wait a moment.'),
            'no_branch_available' => __('This withdrawal can’t be sent right now. Please try again in a few minutes.'),
            default => $exception->getMessage(),
        };
    }
}
