<?php

namespace App\Http\Checkout;

use App\Domain\Allocation\AccountAvailability;
use App\Domain\Allocation\Actions\AllocateAccount;
use App\Domain\Allocation\Exceptions\NoAccountAvailable;
use App\Domain\Notification\AlertDispatcher;
use App\Domain\Partner\Models\Partner;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\PaymentSession\Models\PaymentSession;
use App\Domain\Platform\Models\Page;
use App\Domain\Platform\Settings;
use App\Domain\Reconciliation\Enums\CaseType;
use App\Domain\Reconciliation\Models\ReconciliationCase;
use App\Domain\Transaction\Actions\ClosePayin;
use App\Domain\Transaction\Actions\SubmitPayinProof;
use App\Domain\Transaction\Enums\PayinStatus;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The customer's payment page (pay.paygate.local/p/{token}). No login: the
 * unguessable token is the key. The customer sees the partner's name and
 * the one account allocated to them — never branch or commission details.
 */
class CheckoutController extends Controller
{
    public function show(Request $request, string $token, ClosePayin $close): Response
    {
        $session = $this->session($token);
        $payin = $session->transaction;

        // Don't show payment details a second past the deadline, even if the
        // expiry job hasn't run yet.
        if ($payin->payinStatus()->isOpen() && $payin->expires_at?->isPast()) {
            $close->handle($payin, PayinStatus::Expired, 'system', null, 'Payment time ran out.');
            $payin->refresh();
        }

        if ($session->opened_at === null) {
            $session->forceFill([
                'status' => $session->status === 'issued' ? 'opened' : $session->status,
                'opened_at' => now(),
                'client_ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            ])->save();

            // A payment link (offline partner): from opening it, the customer
            // has the partner's payment time, not the link's whole time.
            if ($payin->origin === 'link' && $payin->payinStatus()->isOpen() && $payin->expires_at !== null) {
                $payin->forceFill(['expires_at' => PaymentLink::shortenOnOpen($payin->expires_at, $payin->partner->session_ttl_minutes)])->save();
            }
        }

        $partner = $payin->partner;
        $account = $payin->paymentAccount;
        $showAccount = $account !== null && in_array($payin->payinStatus(), [PayinStatus::AwaitingPayment, PayinStatus::PaymentSubmitted], true);

        return Inertia::render('checkout/show', [
            'token' => $token,
            'partner' => ['name' => $partner->name, 'initials' => $this->initials($partner->name)],
            // Global Settings: support contact and published content pages (G-48).
            'support' => app(Settings::class)->checkoutSupport(),
            'pages' => Page::query()->where('status', 'published')->orderBy('title')->get(['slug', 'title'])->map(fn (Page $page) => ['title' => $page->title, 'url' => route('pay.legal.show', $page->slug)]),
            'payin' => [
                'reference' => $payin->reference,
                'order_id' => $payin->partner_transaction_id,
                'amount' => $payin->amount,
                'order_amount' => $payin->order_amount,
                'customer_name' => $payin->customer->name ?? $payin->customer->username ?? null,
                'status' => $payin->status,
                'method' => $payin->method,
                'utr' => $payin->customer_utr_normalized,
                // The timer bar starts when a payment link was opened.
                'created_at' => ($payin->origin === 'link' ? $session->opened_at : $payin->created_at)?->toIso8601String(),
                'expires_at' => $payin->expires_at?->toIso8601String(),
                'submitted_at' => $payin->submitted_at?->toIso8601String(),
                'completed_at' => ($payin->succeeded_at ?? $payin->decided_at)?->toIso8601String(),
                // The bank shows this UTR for another amount (the amount itself
                // is not shown: the UTR may not be this customer's).
                'amount_mismatch' => $payin->payinStatus() === PayinStatus::PaymentSubmitted && ReconciliationCase::query()
                    ->where(['transaction_id' => $payin->id, 'type' => CaseType::AmountMismatch->value, 'status' => 'open'])
                    ->exists(),
            ],
            'server_time' => now()->toIso8601String(),
            'methods' => $this->methods($payin, $partner, $showAccount ? $account : null),
            'account' => $showAccount ? [
                'holder' => $account->is_bank_enabled ? $account->account_holder_name : null,
                'bank_name' => $account->is_bank_enabled ? $account->bank_name : null,
                'account_number' => $account->is_bank_enabled ? $account->account_number_encrypted : null,
                'ifsc' => $account->is_bank_enabled ? $account->ifsc : null,
                'upi_id' => $account->is_upi_enabled ? $account->upi_id_encrypted : null,
                'upi_name' => $account->upi_display_name ?? $account->account_holder_name ?? '',
                'supports' => array_values(array_filter(AllocateAccount::METHODS, fn (string $method) => AllocateAccount::supports($account, $method))),
                'qr_svg' => $account->is_upi_enabled && $account->is_qr_enabled ? UpiLinks::qrSvg($account, $payin) : null,
                'apps' => $account->is_upi_enabled ? UpiLinks::apps($account, $payin) : [],
            ] : null,
            'return_url' => $this->returnUrl($payin, $partner),
            // Sent by the partner as a link (no website to go back to).
            'via_link' => $payin->origin === 'link',
            'proof' => [
                'max_kb' => (int) config('paygate.payin.proof_max_kb'),
                'types' => config('paygate.payin.proof_mimes'),
            ],
        ]);
    }

    /**
     * The customer picks how to pay: allocate an account for that method.
     */
    public function method(Request $request, string $token, AllocateAccount $allocate): RedirectResponse
    {
        $session = $this->session($token);
        $data = $request->validate(['method' => ['required', Rule::in(AllocateAccount::METHODS)]]);

        try {
            $allocate->handle($session->transaction, $data['method']);
        } catch (NoAccountAvailable $exception) {
            if ($exception->reason === 'no_account') {
                app(AlertDispatcher::class)->payinNoAccount($session->transaction, $session->transaction->partner, $data['method']);
            }

            throw ValidationException::withMessages(['method' => match ($exception->reason) {
                'method_not_offered' => __('This payment method isn’t available. Please choose another.'),
                'closed' => __('This payment is no longer open.'),
                default => __('This payment method is busy right now. Please try another method or try again in a few minutes.'),
            }]);
        }

        return to_route('pay.checkout.show', ['token' => $token]);
    }

    /**
     * "Try different payment details": the customer couldn't pay into the
     * account shown. Same pay-in and method, another account (possibly of
     * another branch); the old one's capacity is released.
     */
    public function changeAccount(string $token, AllocateAccount $allocate): RedirectResponse
    {
        $session = $this->session($token);

        try {
            $allocate->change($session->transaction);
        } catch (NoAccountAvailable $exception) {
            throw ValidationException::withMessages(['change' => match ($exception->reason) {
                'closed' => __('This payment is no longer open.'),
                'no_account' => __('Please choose how to pay first.'),
                default => __('No other payment details are available right now. Please use the details shown, or choose another method.'),
            }]);
        }

        return to_route('pay.checkout.show', ['token' => $token]);
    }

    /**
     * "I've made the payment": a screenshot (required on this page), with
     * the UTR if the customer has it.
     */
    public function proof(Request $request, string $token, SubmitPayinProof $submit): RedirectResponse
    {
        $session = $this->session($token);

        $request->validate([
            'utr' => ['required', 'string', 'max:50'],
            'photo' => ['required', 'file', 'mimes:'.implode(',', (array) config('paygate.payin.proof_mimes')), 'max:'.config('paygate.payin.proof_max_kb')],
        ], [
            'utr.required' => __('Enter the UTR / reference number from your bank or UPI app.'),
            'photo.required' => __('Upload a screenshot of the payment.'),
        ]);

        $submit->handle($session->transaction, $request->input('utr'), $request->file('photo'));

        return to_route('pay.checkout.show', ['token' => $token]);
    }

    private function session(string $token): PaymentSession
    {
        $session = strlen($token) <= 64 ? PaymentSession::findByToken($token) : null;

        abort_if($session === null, 404);

        $session->load('transaction.partner', 'transaction.paymentAccount', 'transaction.customer');

        return $session;
    }

    /**
     * @return list<string>
     */
    private function methods(Transaction $payin, Partner $partner, ?PaymentAccount $account): array
    {
        $offered = array_values(array_filter(
            AllocateAccount::METHODS,
            fn (string $method) => app(AllocateAccount::class)->partnerAllows($partner, $method),
        ));

        if ($offered === [] || ! $payin->payinStatus()->isOpen()) {
            return $offered;
        }

        $available = app(AccountAvailability::class)->methods($partner, $payin->amount);

        $methods = array_values(array_filter(
            $offered,
            fn (string $method) => in_array($method, $available, true) || ($account !== null && AllocateAccount::supports($account, $method)),
        ));

        if ($methods === []) {
            app(AlertDispatcher::class)->payinNoAccount($payin, $partner);
        }

        return $methods;
    }

    private function initials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];

        return mb_strtoupper(implode('', array_map(fn (string $word) => mb_substr($word, 0, 1), array_slice($words, 0, 2))));
    }

    /**
     * Where "Return to <partner>" goes: the per-request URL (already checked
     * to be on the partner's domain) or the partner's saved one, with the
     * order id and status. The partner must confirm the status via the API.
     */
    private function returnUrl(Transaction $payin, Partner $partner): ?string
    {
        $base = $payin->return_url ?? $partner->return_url;

        if ($base === null) {
            return null;
        }

        $query = http_build_query(['order_id' => $payin->partner_transaction_id, 'status' => $payin->status]);

        return $base.(str_contains($base, '?') ? '&' : '?').$query;
    }
}
