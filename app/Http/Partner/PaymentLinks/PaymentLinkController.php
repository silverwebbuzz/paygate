<?php

namespace App\Http\Partner\PaymentLinks;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Partner\Models\Partner;
use App\Domain\PaymentLink\Actions\CancelPaymentLink;
use App\Domain\PaymentLink\Actions\CreatePaymentLink;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Http\Controller;
use App\Support\ListPage;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Partner portal › Payments › Payment Links, for offline partners only
 * (client request 2026-12-02): make a deposit or withdrawal link for a
 * customer, copy it, see "My links" and cancel one not used yet.
 */
class PaymentLinkController extends Controller
{
    private const STATES = ['open', 'submitted', 'paid', 'expired', 'cancelled'];

    public function index(Request $request): Response
    {
        $partner = $this->partner($request);
        $actor = $this->actor($request);
        $canPayins = $actor->can('payins.view');
        $canPayouts = $actor->can('payouts.view') && $partner->is_payout_enabled;

        abort_unless($canPayins || $canPayouts, 403);

        $direction = $request->query('direction') === 'payout' && $canPayouts ? 'payout' : ($canPayins ? 'payin' : 'payout');
        $search = trim((string) $request->query('search'));
        $state = in_array($request->query('state'), self::STATES, true) ? (string) $request->query('state') : null;

        $links = PaymentLink::query()
            ->with(['transaction.session', 'creator'])
            ->where(['partner_id' => $partner->id, 'direction' => $direction])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('customer_name', "%{$search}%")
                ->orWhereLike('customer_mobile', "%{$search}%")
                ->orWhereLike('reference', "%{$search}%")))
            ->when($state !== null, fn (Builder $query) => $this->whereState($query, $state))
            ->latest()
            ->paginate(ListPage::SIZE)
            ->withQueryString();

        return Inertia::render('partner/payment-links', [
            'direction' => $direction,
            'filters' => ['search' => $search, 'state' => $state],
            'links' => $links->through(fn (PaymentLink $link) => [
                'id' => $link->id,
                'reference' => $link->reference,
                'customer_name' => $link->customer_name,
                'customer_mobile' => $link->customer_mobile,
                'amount' => $link->amount,
                'state' => $link->state(),
                // Copy is offered while the customer can still use the link.
                'url' => $link->state() === 'open' ? $link->url() : null,
                'transaction' => $link->transaction?->reference,
                'expires_at' => ($link->direction === 'payin' ? $link->transaction?->expires_at : $link->expires_at)?->toIso8601String(),
                'created_at' => $link->created_at->toIso8601String(),
                'created_by' => $link->creator->name ?? $link->creator->username ?? null,
            ]),
            'tabs' => array_values(array_filter([$canPayins ? 'payin' : null, $canPayouts ? 'payout' : null])),
            'limits' => [
                'payin' => ['min' => $partner->deposit_min_amount, 'max' => $partner->deposit_max_amount, 'enabled' => $partner->is_payin_enabled],
                'payout' => ['min' => $partner->withdrawal_min_amount, 'max' => $partner->withdrawal_max_amount, 'enabled' => $partner->is_payout_enabled],
            ],
            'link_minutes' => $partner->link_ttl_minutes,
            'pay_minutes' => $partner->session_ttl_minutes,
            'can' => [
                'payin' => $actor->can('payins.create') && $partner->is_payin_enabled,
                'payout' => $actor->can('payouts.create') && $partner->is_payout_enabled,
            ],
        ]);
    }

    public function store(Request $request, CreatePaymentLink $create): RedirectResponse
    {
        $data = $request->validate([
            'direction' => ['required', 'in:payin,payout'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_mobile' => ['nullable', 'string', 'regex:/^\+?[0-9][0-9 -]{8,16}[0-9]$/'],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
        ], [
            'customer_mobile.regex' => __('Enter a valid mobile number (10 to 15 digits).'),
            'amount.regex' => __('Enter the amount in rupees, like 500 or 500.50.'),
        ]);

        Gate::authorize($data['direction'] === 'payin' ? 'payins.create' : 'payouts.create');

        $amount = Money::toPaise($data['amount']);

        if ($amount < 100) {
            return back()->withErrors(['amount' => __('The amount must be at least ₹1.')]);
        }

        $link = $create->handle($this->actor($request), $this->partner($request), [
            'direction' => $data['direction'],
            'customer_name' => $data['customer_name'],
            'customer_mobile' => $data['customer_mobile'] ?? null,
            'amount' => $amount,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Link made. Copy it and send it to the customer.')]);
        // The link just made, shown on top with its Copy button.
        Inertia::flash('created_link', ['reference' => $link->reference, 'url' => $link->load('transaction.session')->url(), 'customer_name' => $link->customer_name, 'amount' => $link->amount]);

        return to_route('partner.payment-links.index', ['direction' => $link->direction]);
    }

    public function cancel(Request $request, PaymentLink $link, CancelPaymentLink $cancel): RedirectResponse
    {
        abort_unless($link->partner_id === $this->partner($request)->id, 404);
        Gate::authorize($link->direction === 'payin' ? 'payins.create' : 'payouts.create');

        $cancel->handle($this->actor($request), $link);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Link :reference cancelled.', ['reference' => $link->reference])]);

        return back();
    }

    /**
     * @param  Builder<PaymentLink>  $query
     */
    private function whereState(Builder $query, string $state): void
    {
        $payin = fn (array $statuses) => fn (Builder $query) => $query->where('direction', 'payin')->whereHas('transaction', fn (Builder $query) => $query->whereIn('status', $statuses));

        match ($state) {
            'open' => $query->where('status', 'open')->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('direction', 'payout')->whereNull('transaction_id')->where('expires_at', '>', now()))
                ->orWhere(fn (Builder $query) => $query->where('direction', 'payin')->whereHas('transaction', fn (Builder $query) => $query->whereIn('status', ['created', 'awaiting_payment'])->where('expires_at', '>', now())))),
            'submitted' => $query->where(fn (Builder $query) => $query
                ->where($payin(['payment_submitted', 'payment_detected', 'under_review']))
                ->orWhere(fn (Builder $query) => $query->where('direction', 'payout')->whereHas('transaction', fn (Builder $query) => $query->whereIn('status', ['assigned', 'processing'])))),
            'paid' => $query->whereHas('transaction', fn (Builder $query) => $query->where('status', 'success')),
            'expired' => $query->where('status', 'open')->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('direction', 'payout')->whereNull('transaction_id')->where('expires_at', '<=', now()))
                ->orWhere(fn (Builder $query) => $query->where('direction', 'payin')->whereHas('transaction', fn (Builder $query) => $query->where('status', 'expired')->orWhere(fn (Builder $query) => $query->whereIn('status', ['created', 'awaiting_payment'])->where('expires_at', '<=', now()))))),
            'cancelled' => $query->where('status', 'cancelled'),
            default => null,
        };
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function partner(Request $request): Partner
    {
        $partner = Partner::query()->findOrFail($this->actor($request)->partner_id);

        // Website partners use the API; this page is for offline partners.
        abort_unless($partner->isOffline(), 404);

        return $partner;
    }
}
