<?php

namespace App\Http\Shared\Reconciliation;

use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Reporting\Period;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Controller;
use App\Http\Shared\Transactions\PaymentHub;
use App\Http\Shared\Transactions\TransactionController;
use App\Http\Shared\Transactions\TransactionPresenter;
use App\Support\ListPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UTR Reconciliation: the transaction side of matching. Every approved
 * deposit and paid payout, and whether a bank statement line confirms it.
 * "Not in a statement" lists approvals with no bank line yet: either the
 * statement isn't entered, or the approval needs a second look.
 */
class ReconciliationController extends Controller
{
    public function __construct(private TransactionPresenter $presenter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('reconciliation.view');

        /** @var User $actor */
        $actor = $request->user();
        $direction = $request->query('direction') === 'payout' ? 'payout' : 'payin';
        $tab = $request->query('tab') === 'matched' ? 'matched' : 'missing';
        // Partner / branch filters as on Deposit (client request 2026-11-29);
        // the old single ?branch= link still works.
        $filters = TransactionController::filters($request, $actor);
        $branch = $request->query('branch');

        if (is_string($branch) && $branch !== '' && $actor->isType(UserType::Admin) && ! in_array($branch, $filters['branches'], true)) {
            $filters['branches'][] = $branch;
        }

        $search = trim((string) $request->query('search'));
        // Succeeded in the period (Today by default).
        $period = Period::fromRequest($request);

        $base = fn () => TransactionController::filtered(TransactionController::scoped($actor), $filters)
            ->where(['direction' => $direction, 'status' => 'success'])
            ->where(fn (Builder $query) => $period->apply($query, 'succeeded_at'))
            ->when($search !== '', fn (Builder $query) => TransactionController::search($query, $search));
        $inTab = fn (string $key) => $key === 'matched' ? $base()->whereHas('statementEntry') : $base()->whereDoesntHave('statementEntry');

        $items = $inTab($tab)
            ->with(['partner', 'branch', 'paymentAccount', 'customer', 'beneficiary', 'statementEntry'])
            ->orderByDesc('succeeded_at')
            ->paginate(ListPage::SIZE)
            ->withQueryString();

        $rows = [];

        foreach ($items->items() as $txn) {
            /** @var Transaction $txn */
            $rows[] = $this->presenter->row($txn, $actor);
        }

        $selected = $request->query('txn');

        return Inertia::render('reconciliation/index', [
            'portal' => $actor->type->value,
            'direction' => $direction,
            'hub' => fn () => PaymentHub::props($actor, $direction === 'payout' ? PaymentHub::WITHDRAWAL : PaymentHub::DEPOSIT),
            'tab' => $tab,
            'items' => [...$items->toArray(), 'data' => $rows],
            'filters' => ['search' => $search, ...$filters],
            ...TransactionController::filterOptions($actor),
            'period' => $period->toArray(),
            'summary' => collect(['all' => $base(), 'matched' => $inTab('matched'), 'missing' => $inTab('missing')])
                ->map(fn (Builder $query) => ['count' => (clone $query)->count(), 'amount' => (int) $query->sum('amount')]),
            'open_cases' => ReconciliationScope::cases($actor)->where('status', '!=', 'resolved')->count(),
            'selected' => is_string($selected) ? $selected : null,
            'detail' => Inertia::optional(function () use ($selected, $actor) {
                $txn = is_string($selected) ? Transaction::query()->find($selected) : null;

                return $txn !== null && $actor->can('view', $txn) ? $this->presenter->detail($txn, $actor) : null;
            }),
        ]);
    }
}
