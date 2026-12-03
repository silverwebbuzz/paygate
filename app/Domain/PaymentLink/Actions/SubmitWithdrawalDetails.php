<?php

namespace App\Domain\PaymentLink\Actions;

use App\Domain\PartnerApi\Exceptions\ApiException;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\Payout\Actions\CreatePayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The customer sends their bank or UPI details on a withdrawal link: the
 * payout is made (origin `link`) exactly as a partner's API request would
 * make it, and goes to a branch's Manual Payout queue. The link can be
 * used once. If the payout is refused (for example no branch can take it
 * now), nothing is stored and the link stays open to try again.
 */
class SubmitWithdrawalDetails
{
    public function __construct(private CreatePayout $payouts) {}

    /**
     * @param  array{type: string, name: string, account_number?: string|null, ifsc?: string|null, bank_name?: string|null, upi_id?: string|null}  $details
     */
    public function handle(PaymentLink $link, array $details): PaymentLink
    {
        try {
            return DB::transaction(function () use ($link, $details) {
                /** @var PaymentLink $locked */
                $locked = PaymentLink::query()->whereKey($link->id)->with('partner')->lockForUpdate()->firstOrFail();

                if (! $locked->isOpen()) {
                    throw ValidationException::withMessages(['link' => __('This link is no longer open.')]);
                }

                $result = $this->payouts->handle($locked->partner, [
                    'order_id' => $locked->reference,
                    'amount' => $locked->amount,
                    'customer' => ['id' => CreatePaymentLink::customerId($locked), 'name' => $locked->customer_name, 'mobile' => $locked->customer_mobile],
                    'beneficiary' => [
                        'type' => $details['type'],
                        'name' => $details['name'],
                        'account_number' => $details['type'] === 'bank' ? ($details['account_number'] ?? null) : null,
                        'ifsc' => $details['type'] === 'bank' ? ($details['ifsc'] ?? null) : null,
                        'bank_name' => $details['type'] === 'bank' ? ($details['bank_name'] ?? null) : null,
                        'upi_id' => $details['type'] === 'upi' ? ($details['upi_id'] ?? null) : null,
                        'phone' => $locked->customer_mobile,
                    ],
                ], null, ['origin' => 'link', 'actor_type' => 'customer']);

                $locked->forceFill(['status' => 'used', 'used_at' => now(), 'transaction_id' => $result['payout']->id])->save();

                return $locked;
            });
        } catch (ApiException $exception) {
            throw ValidationException::withMessages(['link' => CreatePaymentLink::message($exception)]);
        }
    }
}
