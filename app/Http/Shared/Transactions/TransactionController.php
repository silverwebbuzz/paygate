<?php

namespace App\Http\Shared\Transactions;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Partner\Models\Partner;
use App\Domain\Platform\SectionRollout;
use App\Domain\Reporting\Period;
use App\Domain\Reporting\ReversalCaseFigures;
use App\Domain\Transaction\Models\Transaction;
use App\Domain\Webhook\Actions\ResendWebhook;
use App\Domain\Webhook\Models\WebhookEvent;
use App\Http\Controller;
use App\Support\ListPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pay-in lists: Admin › Transactions (all), Partner › Pay-in (own),
 * Branch › Pay-in history (paid into its accounts). Same page, scoped and
 * trimmed per portal by TransactionPresenter.
 */
class TransactionController extends Controller
{
    /**
     * What TransactionPresenter::row() reads, loaded up front.
     */
    public const ROW_RELATIONS = ['partner', 'branch', 'paymentAccount', 'customer', 'beneficiary', 'statementEntry', 'decider', 'session', 'latestProof', 'currentChargeback.requester', 'currentReturn.requester', 'currentReturn.decider', 'payoutPayments.proof', 'payoutPayments.creator', 'payoutPayments.statementEntry', 'payoutPayments.approvedReturn'];

    public const STATUS_GROUPS = [
        'payin' => [
            'open' => ['created', 'awaiting_payment'],
            'pending' => ['payment_submitted', 'payment_detected'],
            'hold' => ['under_review'],
            'success' => ['success'],
            'rejected' => ['rejected'],
            'closed' => ['expired'],
        ],
        'payout' => [
            'pending' => ['assigned'],
            'hold' => ['processing'],
            'success' => ['success'],
            'rejected' => ['failed', 'rejected', 'returned'],
        ],
    ];

    /**
     * Not in the "All" tab, only in their own tab (client request
     * 2026-11-19: expired deposits got in the way). A search still finds them.
     */
    public const ONLY_IN_OWN_TAB = [
        'payin' => ['expired'],
        'payout' => [],
    ];

    /**
     * Still waiting for someone. The period applies to these too ("Today"
     * is today only, client request 2026-11-18, superseding 2026-11-09);
     * older ones are counted in a banner that shows them in one click.
     */
    public const WAITING = [
        'payin' => ['created', 'awaiting_payment', 'payment_submitted', 'payment_detected', 'under_review'],
        'payout' => ['assigned', 'processing'],
    ];

    /**
     * The Section rollout item that owns each extra tab (under the portal).
     */
    public const SECTION_PATHS = ['chargeback' => 'chargebacks', 'return' => 'payout-returns'];

    public function __construct(private TransactionPresenter $presenter) {}

    public function index(Request $request): Response
    {
        $direction = $request->route()?->defaults['direction'] ?? 'payin';
        $direction = $direction === 'payout' ? 'payout' : 'payin';
        Gate::authorize($direction === 'payout' ? 'payouts.view' : 'payins.view');

        $actor = $this->actor($request);
        $groups = self::STATUS_GROUPS[$direction];
        $chargebacks = $direction === 'payin';
        // The extra tab beside the statuses: chargebacks (pay-ins) or returns
        // (payouts), while its section is open (Section rollout). The
        // Chargebacks / Payout returns pages are this list fixed on that tab.
        $page = $request->route()?->defaults['group'] ?? null;
        $extra = $chargebacks ? 'chargeback' : 'return';
        $extra = app(SectionRollout::class)->allows($actor, $actor->type->value.'/'.self::SECTION_PATHS[$extra]) ? $extra : null;
        $status = $page ?? (string) $request->query('status');
        $group = array_key_exists($status, $groups) || ($extra !== null && $status === $extra) ? $status : null;
        $search = trim((string) $request->query('search'));
        $selected = $request->query('txn');

        $filters = self::filters($request, $actor);
        // In the period (Today by default), strictly: waiting ones by when
        // they were created, finished ones by when they finished (paid,
        // approved, failed, declined, expired), the day the money moved, as
        // the dashboard and settlement (client decision 2026-12-04). The
        // Chargebacks and Payout returns pages are work queues: every open
        // case, any date.
        // Those pages have their own date filter instead: which date, and
        // All by default (client request 2026-11-24).
        $period = $page === null ? Period::fromRequest($request) : null;
        $dates = $page === null ? null : ReversalDates::fromRequest($request);

        $unfiltered = fn () => self::filtered(self::scoped($actor)->where('direction', $direction), $filters);
        $base = fn () => $unfiltered()
            ->when($period !== null, fn (Builder $query) => self::inPeriod($query, $period, self::WAITING[$direction]))
            ->when($dates !== null, fn (Builder $query) => $dates->applyToTransactions(
                $query,
                $chargebacks ? 'chargeback' : 'return',
                $chargebacks && $actor->isType(UserType::Partner) ? fn (Builder $cases) => $cases->where('status', 'approved') : null,
            ));

        // Open ones created before the period, in the tab shown.
        $openStatuses = $group === null ? self::WAITING[$direction] : array_values(array_intersect(self::WAITING[$direction], $groups[$group] ?? []));
        $older = $period === null || $openStatuses === [] ? null : $period->olderOpen(
            $unfiltered()->whereIn('status', $openStatuses)->when($search !== '', fn (Builder $query) => self::search($query, $search)),
            'transactions.created_at',
        );

        $transactions = $base()
            ->with(self::ROW_RELATIONS)
            ->tap(fn (Builder $query) => self::inTab($query, $direction, $group, $search, $actor))
            ->paginate(ListPage::SIZE)
            ->withQueryString();

        $counts = $base()->toBase()->selectRaw('status, count(*) as total, sum(amount) as amount')->groupBy('status')->get();

        return Inertia::render('transactions/index', [
            'portal' => $actor->type->value,
            'direction' => $direction,
            'transactions' => [
                ...$transactions->toArray(),
                'data' => $transactions->getCollection()->map(fn (Transaction $txn) => $this->presenter->row($txn, $actor))->values(),
            ],
            'filters' => ['status' => $group, 'search' => $search, ...$filters],
            'period' => $period?->toArray(),
            'dates' => $dates?->toArray(),
            'older' => $older,
            ...self::filterOptions($actor),
            'summary' => collect($groups)->map(fn (array $statuses) => [
                'count' => (int) $counts->whereIn('status', $statuses)->sum('total'),
                'amount' => (int) $counts->whereIn('status', $statuses)->sum('amount'),
            ])->when($extra !== null, fn ($summary) => $summary->put((string) $extra, $chargebacks ? self::chargebackSummary(self::withChargeback($base(), $actor)) : self::returnSummary($base()->whereNotNull('return_status')))),
            'page' => $page,
            // Chargebacks / Payout returns pages (Admin, branch): boxes of the
            // cases only, not of every payout (client request 2026-12-14).
            'cases' => $page === null || $actor->isType(UserType::Partner) ? null : ReversalCaseFigures::for($base(), $page),
            // All deposits / All withdrawals tab (Chargebacks and Payout returns stay pages of their own).
            'hub' => $page === null ? fn () => PaymentHub::props($actor, $direction === 'payout' ? PaymentHub::WITHDRAWAL : PaymentHub::DEPOSIT) : null,
            'selected' => is_string($selected) ? $selected : null,
            'detail' => Inertia::optional(function () use ($selected, $actor) {
                $txn = is_string($selected) ? Transaction::query()->find($selected) : null;

                return $txn !== null && $actor->can('view', $txn) ? $this->presenter->detail($txn, $actor) : null;
            }),
        ]);
    }

    /**
     * Download on All deposits / All withdrawals (client request 2026-12-29):
     * the whole list as filtered on the screen (tab, period, search, partner,
     * branch), every page of it, as Excel or CSV. For roles that may export.
     */
    public function export(Request $request, TransactionExport $export): BinaryFileResponse
    {
        $direction = ($request->route()?->defaults['direction'] ?? 'payin') === 'payout' ? 'payout' : 'payin';
        Gate::authorize($direction === 'payout' ? 'payouts.view' : 'payins.view');
        Gate::authorize('reports.export');

        $actor = $this->actor($request);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $extra = $direction === 'payin' ? 'chargeback' : 'return';
        $extra = app(SectionRollout::class)->allows($actor, $actor->type->value.'/'.self::SECTION_PATHS[$extra]) ? $extra : null;
        $status = $request->string('status')->toString();
        $group = array_key_exists($status, self::STATUS_GROUPS[$direction]) || ($extra !== null && $status === $extra) ? $status : null;
        $search = trim($request->string('search')->toString());
        $filters = self::filters($request, $actor);
        $period = Period::fromRequest($request);

        $query = self::filtered(self::scoped($actor)->where('direction', $direction), $filters);
        self::inPeriod($query, $period, self::WAITING[$direction]);
        self::inTab($query, $direction, $group, $search, $actor);

        [$path, $rows] = $export->write($query, $direction, $actor, $extra !== null, $format);

        AuditLog::record('transactions.exported', $actor, [], [
            'list' => $direction === 'payout' ? 'withdrawals' : 'deposits',
            'format' => $format,
            'rows' => $rows,
            'period' => [$period->from->toIso8601String(), $period->to->toIso8601String()],
            'filters' => ['status' => $group, 'search' => $search, ...$filters],
        ], $actor);

        $name = ($direction === 'payout' ? 'withdrawals-' : 'deposits-').implode('-to-', array_unique($period->dates())).'.'.$format;

        return response()->download($path, $name, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }

    public function resendWebhook(Request $request, WebhookEvent $event, ResendWebhook $resend): RedirectResponse
    {
        Gate::authorize('webhooks.update');

        $actor = $this->actor($request);
        abort_unless($actor->isType(UserType::Admin) || $event->partner_id === $actor->partner_id, 404);

        $resend->handle($actor, $event);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Webhook :type queued to send again.', ['type' => $event->event_type])]);

        return back();
    }

    /**
     * The rows of one tab (none = All) matching the search, latest activity
     * first: finished ones by when they finished. List and Download alike.
     *
     * @param  Builder<Transaction>  $query
     */
    private static function inTab(Builder $query, string $direction, ?string $group, string $search, User $actor): void
    {
        $query
            ->when($group === 'chargeback', fn (Builder $query) => self::withChargeback($query, $actor))
            ->when($group === 'return', fn (Builder $query) => $query->whereNotNull('return_status'))
            ->when($group !== null && $group !== 'chargeback' && $group !== 'return', fn (Builder $query) => $query->whereIn('status', self::STATUS_GROUPS[$direction][(string) $group] ?? []))
            ->when($group === null && $search === '' && self::ONLY_IN_OWN_TAB[$direction] !== [], fn (Builder $query) => $query->whereNotIn('status', self::ONLY_IN_OWN_TAB[$direction]))
            ->when($search !== '', fn (Builder $query) => self::search($query, $search))
            ->orderByRaw('COALESCE(decided_at, created_at) DESC');
    }

    /**
     * Waiting rows created in the period, finished rows decided in it (a
     * finished row without a decision time falls back to its creation).
     *
     * @param  Builder<Transaction>  $query
     * @param  list<string>  $waiting
     * @return Builder<Transaction>
     */
    public static function inPeriod(Builder $query, Period $period, array $waiting): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->whereIn('status', $waiting)->where(fn (Builder $query) => $period->apply($query, 'created_at')))
            ->orWhere(fn (Builder $query) => $query->whereNotIn('status', $waiting)->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $period->apply($query, 'decided_at'))
                ->orWhere(fn (Builder $query) => $query->whereNull('decided_at')->where(fn (Builder $query) => $period->apply($query, 'created_at'))))));
    }

    /**
     * Partners (Admin and branches) and branches (Admin only), one or more
     * of each (client request 2026-11-24). ?partner= (one) still works for
     * older links. The period is separate (Period).
     *
     * @return array{partners: list<string>, branches: list<string>}
     */
    public static function filters(Request $request, User $actor): array
    {
        $list = fn (string $key) => array_values(array_unique(array_filter((array) $request->query($key, []), fn ($id) => is_string($id) && $id !== '')));
        $partners = $actor->isType(UserType::Partner) ? [] : array_values(array_unique([...$list('partners'), ...$list('partner')]));

        return [
            'partners' => $partners,
            'branches' => $actor->isType(UserType::Admin) ? $list('branches') : [],
        ];
    }

    /**
     * @param  Builder<Transaction>  $query
     *                                       Works on transactions, chargebacks and payout returns alike.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{partners: list<string>, branches: list<string>}  $filters
     * @return Builder<TModel>
     */
    public static function filtered(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['partners'] !== [], fn (Builder $query) => $query->whereIn('partner_id', $filters['partners']))
            ->when($filters['branches'] !== [], fn (Builder $query) => $query->whereIn('branch_id', $filters['branches']));
    }

    /**
     * The partner and branch choices for the filters.
     *
     * @return array{partners: mixed, branch_options: mixed}
     */
    public static function filterOptions(User $actor): array
    {
        return [
            'partners' => match ($actor->type) {
                UserType::Admin => Partner::query()->orderBy('name')->get(['id', 'code', 'name']),
                UserType::Branch => Partner::query()->whereIn('id', self::scoped($actor)->select('partner_id'))->orderBy('name')->get(['id', 'code', 'name']),
                UserType::Partner => [],
            },
            'branch_options' => $actor->isType(UserType::Admin) ? Branch::query()->orderBy('name')->get(['id', 'code', 'name']) : [],
        ];
    }

    /**
     * Deposits with a chargeback (partners: approved ones only).
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    private static function withChargeback(Builder $query, User $actor): Builder
    {
        return $actor->isType(UserType::Partner)
            ? $query->where('chargeback_status', 'approved')
            : $query->whereNotNull('chargeback_status');
    }

    /**
     * Count of deposits with a chargeback (the tab); approved = those with
     * an approved one and amount = what was approved (the box).
     *
     * @param  Builder<Transaction>  $query
     * @return array{count: int, amount: int, pending: int, approved: int}
     */
    private static function chargebackSummary(Builder $query): array
    {
        $row = $query->toBase()->first([
            DB::raw('COUNT(*) AS total'),
            DB::raw("COALESCE(SUM((SELECT SUM(cb.amount) FROM chargebacks cb WHERE cb.transaction_id = transactions.id AND cb.status = 'approved')), 0) AS amount"),
            DB::raw("COUNT(*) FILTER (WHERE chargeback_status = 'requested') AS pending"),
            DB::raw("COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM chargebacks cb WHERE cb.transaction_id = transactions.id AND cb.status = 'approved')) AS approved"),
        ]);

        return ['count' => (int) ($row->total ?? 0), 'amount' => (int) ($row->amount ?? 0), 'pending' => (int) ($row->pending ?? 0), 'approved' => (int) ($row->approved ?? 0)];
    }

    /**
     * Count of payouts with a return (the tab); approved = those with a
     * confirmed one and amount = what came back (the box). A payout paid in
     * parts may have one confirmed return per transfer.
     *
     * @param  Builder<Transaction>  $query
     * @return array{count: int, amount: int, pending: int, approved: int}
     */
    private static function returnSummary(Builder $query): array
    {
        $row = $query->toBase()->first([
            DB::raw('COUNT(*) AS total'),
            DB::raw("COALESCE(SUM((SELECT SUM(pr.amount) FROM payout_returns pr WHERE pr.transaction_id = transactions.id AND pr.status = 'approved')), 0) AS amount"),
            DB::raw("COUNT(*) FILTER (WHERE return_status = 'requested') AS pending"),
            DB::raw("COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM payout_returns pr WHERE pr.transaction_id = transactions.id AND pr.status = 'approved')) AS approved"),
        ]);

        return ['count' => (int) ($row->total ?? 0), 'amount' => (int) ($row->amount ?? 0), 'pending' => (int) ($row->pending ?? 0), 'approved' => (int) ($row->approved ?? 0)];
    }

    /**
     * @return Builder<Transaction>
     */
    public static function scoped(User $actor): Builder
    {
        return match ($actor->type) {
            UserType::Admin => Transaction::query(),
            UserType::Partner => Transaction::query()->where('partner_id', $actor->partner_id),
            UserType::Branch => Transaction::query()->where('branch_id', $actor->branch_id),
        };
    }

    /**
     * Our id, the partner's order id, either UTR, or the customer id/mobile.
     *
     * @param  Builder<Transaction>  $query
     */
    public static function search(Builder $query, string $search): void
    {
        $query->where(function (Builder $query) use ($search) {
            $query->where('reference', strtoupper($search))
                ->orWhere('partner_transaction_id', $search);
            // Part of a UTR is enough (3+ characters), the customer's or the bank's.
            Transaction::orWhereUtrContains($query, 'customer_utr_normalized', $search);
            Transaction::orWhereUtrContains($query, 'bank_utr_normalized', $search);
            $query->orWhereHas('customer', fn (Builder $query) => $query->where('external_id', $search)->orWhere('mobile', $search));
        });
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
