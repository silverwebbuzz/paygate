<?php

namespace App\Http\Checkout;

use App\Domain\PaymentLink\Actions\SubmitWithdrawalDetails;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\Platform\Models\Page;
use App\Domain\Platform\Settings;
use App\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The customer's withdrawal page (pay.paygate.local/w/{token}): an offline
 * partner sent them this link; they enter the bank account or UPI ID to be
 * paid to. No login: the unguessable token is the key, as for payment pages.
 */
class WithdrawalLinkController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $link = $this->link($token);

        if ($link->opened_at === null && $link->isOpen()) {
            $link->forceFill([
                'opened_at' => now(),
                'expires_at' => PaymentLink::shortenOnOpen($link->expires_at, $link->partner->session_ttl_minutes),
            ])->save();
        }

        $payout = $link->transaction;

        return Inertia::render('checkout/withdraw', [
            'token' => $token,
            'partner' => ['name' => $link->partner->name],
            'support' => app(Settings::class)->checkoutSupport(),
            'pages' => Page::query()->where('status', 'published')->orderBy('title')->get(['slug', 'title'])->map(fn (Page $page) => ['title' => $page->title, 'url' => route('pay.legal.show', $page->slug)]),
            'link' => [
                'reference' => $link->reference,
                'customer_name' => $link->customer_name,
                'amount' => $link->amount,
                'state' => $link->state(),
                'expires_at' => $link->expires_at->toIso8601String(),
                'opened_at' => $link->opened_at?->toIso8601String(),
                'sent_at' => $link->used_at?->toIso8601String(),
                'paid_at' => $payout?->succeeded_at?->toIso8601String(),
            ],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function submit(Request $request, string $token, SubmitWithdrawalDetails $submit): RedirectResponse
    {
        $link = $this->link($token);

        $details = $request->validate([
            'type' => ['required', 'in:bank,upi'],
            'name' => ['required', 'string', 'max:255'],
            'account_number' => ['required_if:type,bank', 'nullable', 'string', 'regex:/^[0-9][0-9 -]{7,24}$/', 'same:account_number_confirmation'],
            'account_number_confirmation' => ['required_if:type,bank', 'nullable', 'string'],
            'ifsc' => ['required_if:type,bank', 'nullable', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'upi_id' => ['required_if:type,upi', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]{2,256}@[A-Za-z][A-Za-z0-9.-]{1,63}$/'],
        ], [
            'name.required' => __('Enter the account holder’s name.'),
            'account_number.required_if' => __('Enter the bank account number.'),
            'account_number.regex' => __('Enter a valid bank account number (digits only).'),
            'account_number.same' => __('The two account numbers don’t match.'),
            'account_number_confirmation.required_if' => __('Enter the account number again.'),
            'ifsc.required_if' => __('Enter the IFSC code.'),
            'ifsc.regex' => __('Enter a valid IFSC code, like SBIN0001234.'),
            'upi_id.required_if' => __('Enter the UPI ID.'),
            'upi_id.regex' => __('Enter a valid UPI ID, like name@bank.'),
        ]);

        /** @var array{type: string, name: string, account_number?: string|null, ifsc?: string|null, bank_name?: string|null, upi_id?: string|null} $details */
        $submit->handle($link, $details);

        return to_route('pay.withdraw.show', ['token' => $token]);
    }

    private function link(string $token): PaymentLink
    {
        $link = strlen($token) <= 64 ? PaymentLink::findByToken($token) : null;

        abort_if($link === null || $link->direction !== 'payout', 404);

        $link->load('partner', 'transaction');

        return $link;
    }
}
