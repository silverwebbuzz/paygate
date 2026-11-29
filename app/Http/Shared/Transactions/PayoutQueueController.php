<?php

namespace App\Http\Shared\Transactions;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Payout\Actions\ProcessPayout;
use App\Domain\Payout\PayoutAvailability;
use App\Domain\Payout\PayoutReservation;
use App\Domain\Platform\Models\ReasonCode;
use App\Domain\Reporting\Period;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Controller;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manual Payout: withdrawals waiting for a branch to pay. The branch sees
 * the customer's full bank / UPI details while the payout is open (it has
 * to make the transfer), then records each transfer (amount, UTR, date,
 * proof; a payout may be paid in parts) or marks it failed. Admin
 * sees every branch's queue and can move a waiting payout elsewhere.
 */
class PayoutQueueController extends Controller
{
    // "To pay" keeps payouts the operator has started, so they stay in view
    // until marked paid or failed; "Being paid" narrows to those.
    public const TABS = [
        'to_pay' => ['assigned', 'processing'],
        'paying' => ['processing'],
        'paid' => ['success'],
        'failed' => ['failed'],
    ];

    public function __construct(private TransactionPresenter $presenter) {}

    public function index(Request $request, PayoutAvailability $availability): Response
    {
        Gate::authorize('payouts.view');

        /** @var User $actor */
        $actor = $request->user();
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'to_pay';
        $search = trim((string) $request->query('search'));
        $filters = TransactionController::filters($request, $actor);
        $period = Period::fromRequest($request);

        // The period (Today by default) applies to every tab: Paid / Failed
        // by decision time, the open tabs by creation time (client request
        // 2026-11-18). Open payouts from before it are counted in a banner.
        $decided = fn (string $key) => in_array($key, ['paid', 'failed'], true);
        // Partner / branch filters as on Deposit (client request 2026-11-29).
        $open = fn (string $key) => TransactionController::filtered(TransactionController::scoped($actor), $filters)
            ->where('direction', 'payout')
            ->whereIn('status', self::TABS[$key]);
        $inTab = fn (string $key) => $open($key)
            ->where(fn (Builder $query) => $period->apply($query, $decided($key) ? 'decided_at' : 'created_at'));
        $older = $decided($tab) ? null : $period->olderOpen(
            $open($tab)->when($search !== '', fn (Builder $query) => TransactionController::search($query, $search)),
            'transactions.created_at',
        );

        $items = $inTab($tab)
            ->with(['partner', 'branch', 'customer', 'beneficiary', 'statementEntry', 'payoutPayments.proof', 'payoutPayments.creator', 'payoutPayments.statementEntry', 'payoutPayments.approvedReturn'])
            ->when($search !== '', fn (Builder $query) => TransactionController::search($query, $search))
            ->when(in_array($tab, ['paid', 'failed'], true), fn (Builder $query) => $query->orderByDesc('decided_at'))
            ->orderByDesc('created_at')
            ->paginate(30)
            ->withQueryString();

        $rows = [];

        foreach ($items->items() as $payout) {
            /** @var Transaction $payout */
            $rows[] = [
                ...$this->presenter->row($payout, $actor),
                // Full details only while the viewer has to pay it.
                'pay_to' => in_array($payout->status, ['assigned', 'processing'], true) && $actor->can('process', $payout) && $payout->beneficiary ? [
                    'type' => $payout->beneficiary->type,
                    'name' => $payout->beneficiary->account_holder_name,
                    'account_number' => $payout->beneficiary->account_number_encrypted,
                    'ifsc' => $payout->beneficiary->ifsc,
                    'bank_name' => $payout->beneficiary->bank_name,
                    'upi_id' => $payout->beneficiary->upi_id_encrypted,
                ] : null,
            ];
        }

        $selected = $request->query('txn');

        return Inertia::render('payouts/index', [
            'portal' => $actor->type->value,
            'hub' => fn () => PaymentHub::props($actor, PaymentHub::WITHDRAWAL),
            'tab' => $tab,
            'tabs' => collect(array_keys(self::TABS))->mapWithKeys(fn (string $key) => [$key => [
                'count' => $inTab($key)->count(),
                'amount' => (int) $inTab($key)->sum('amount'),
            ]]),
            'items' => [...$items->toArray(), 'data' => $rows],
            'filters' => ['search' => $search, ...$filters],
            ...TransactionController::filterOptions($actor),
            'period' => $period->toArray(),
            'older' => $older,
            'reasons' => ReasonCode::options('payout_reject'),
            'selected' => is_string($selected) ? $selected : null,
            'detail' => Inertia::optional(function () use ($selected, $actor) {
                $txn = is_string($selected) ? Transaction::query()->find($selected) : null;

                return $txn !== null && $actor->can('view', $txn) ? $this->presenter->detail($txn, $actor) : null;
            }),
            // Admin's "Move" dialog, loaded when it opens (?move=<id>): every
            // branch, and why each one can't take this payout, if it can't.
            'move_options' => Inertia::optional(function () use ($request, $actor, $availability) {
                $payout = $actor->isType(UserType::Admin) && is_string($request->query('move'))
                    ? Transaction::query()->with('partner')->where('direction', 'payout')->find($request->query('move'))
                    : null;

                if ($payout === null) {
                    return [];
                }

                $moving = PayoutReservation::current($payout) === null ? 0 : $payout->amount;

                return array_values(array_filter(
                    $availability->branches($payout->partner, $payout->amount, $moving),
                    fn (array $branch) => $branch['id'] !== $payout->branch_id,
                ));
            }),
        ]);
    }

    public function start(Request $request, Transaction $transaction, ProcessPayout $process): RedirectResponse
    {
        $process->start($this->authorizeProcess($request, $transaction), $transaction);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':reference: you are paying it now.', ['reference' => $transaction->reference])]);

        return back();
    }

    /**
     * Record one bank transfer (all or part of the payout): amount, UTR,
     * when it left the bank (India time) and the proof.
     */
    public function complete(Request $request, Transaction $transaction, ProcessPayout $process): RedirectResponse
    {
        $actor = $this->authorizeProcess($request, $transaction);
        $data = $request->validate([
            'amount' => ['required', 'string', Money::RUPEES_RULE],
            'bank_utr' => ['required', 'string', 'max:50'],
            'paid_at' => ['required', 'date'],
            'proof' => ['required', 'file', 'mimes:'.implode(',', (array) config('paygate.payin.proof_mimes')), 'max:'.config('paygate.payin.proof_max_kb')],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var UploadedFile $proof */
        $proof = $request->file('proof');
        $amount = Money::toPaise((string) $data['amount']);
        $paidAt = CarbonImmutable::parse((string) $data['paid_at'], (string) config('app.business_timezone'))->utc();
        $paid = $process->pay($actor, $transaction, $amount, (string) $data['bank_utr'], $paidAt, $proof, $data['note'] ?? null);

        $left = $paid->amount - ProcessPayout::paidSoFar($paid);
        Inertia::flash('toast', ['type' => 'success', 'message' => $left === 0
            ? __(':reference paid in full · ₹:amount.', ['reference' => $paid->reference, 'amount' => number_format($paid->amount / 100, 2)])
            : __('₹:part recorded on :reference; ₹:left left to pay.', ['part' => number_format($amount / 100, 2), 'reference' => $paid->reference, 'left' => number_format($left / 100, 2)])]);

        return back();
    }

    public function fail(Request $request, Transaction $transaction, ProcessPayout $process): RedirectResponse
    {
        $actor = $this->authorizeProcess($request, $transaction);
        $data = $request->validate([
            'reason_code' => ['required', Rule::in(array_keys(ReasonCode::options('payout_reject')))],
            'note' => ['nullable', 'required_if:reason_code,other', 'string', 'max:500'],
        ]);

        $process->fail($actor, $transaction, $data['reason_code'], $data['note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':reference marked failed; the partner is notified and the balance released.', ['reference' => $transaction->reference])]);

        return back();
    }

    public function reassign(Request $request, Transaction $transaction, ProcessPayout $process): RedirectResponse
    {
        $actor = $this->authorizeProcess($request, $transaction);
        abort_unless($actor->isType(UserType::Admin), 403);

        $data = $request->validate([
            'branch_id' => ['required', 'uuid', Rule::exists('partner_branch_mappings', 'branch_id')->where('partner_id', $transaction->partner_id)],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $branch = Branch::query()->findOrFail((string) $data['branch_id']);
        $process->reassign($actor, $transaction, $branch, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':reference moved to :branch.', ['reference' => $transaction->reference, 'branch' => $branch->name])]);

        return back();
    }

    private function authorizeProcess(Request $request, Transaction $transaction): User
    {
        /** @var User $actor */
        $actor = $request->user();

        Gate::authorize('process', $transaction);

        return $actor;
    }
}
