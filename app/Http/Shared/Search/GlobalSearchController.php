<?php

namespace App\Http\Shared\Search;

use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Partner\Models\Partner;
use App\Domain\Platform\SectionRollout;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Controller;
use App\Http\Shared\Transactions\TransactionController;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The top bar's search box (UX-83), every portal: deposits and withdrawals
 * of any date, and partners for Admin. Same scope, permissions and Section
 * rollout as the lists each result opens. See global-search.tsx.
 */
class GlobalSearchController extends Controller
{
    public const MIN_LENGTH = 3;

    private const PER_KIND = 6;

    /** direction => portal => list route */
    private const LISTS = [
        'payin' => ['admin' => 'admin.transactions.index', 'branch' => 'branch.payins.index', 'partner' => 'partner.payins.index'],
        'payout' => ['admin' => 'admin.transactions.payouts', 'branch' => 'branch.payouts.history', 'partner' => 'partner.payouts.index'],
    ];

    public function __construct(private SectionRollout $rollout) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $query = $request->query('q');
        $search = is_string($query) ? mb_substr(trim($query), 0, 100) : '';

        if (mb_strlen($search) < self::MIN_LENGTH) {
            return response()->json(['results' => []]);
        }

        return response()->json(['results' => [
            ...($actor->can('payins.view') ? $this->transactions($actor, 'payin', $search) : []),
            ...($actor->can('payouts.view') ? $this->transactions($actor, 'payout', $search) : []),
            ...($actor->isType(UserType::Admin) && $actor->can('partners.view') ? $this->partners($actor, $search) : []),
        ]]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function transactions(User $actor, string $direction, string $search): array
    {
        $route = self::LISTS[$direction][$actor->type->value];

        if (! $this->rollout->allows($actor, route($route, absolute: false))) {
            return [];
        }

        $start = addcslashes($search, '\\%_').'%';

        return array_values(TransactionController::scoped($actor)
            ->where('direction', $direction)
            // As the lists search, and also the start of our id or the order id.
            ->where(function (Builder $query) use ($search, $start) {
                TransactionController::search($query, $search);
                $query->orWhereLike('reference', $start)->orWhereLike('partner_transaction_id', $start);
            })
            ->with('partner')
            ->orderByRaw('COALESCE(decided_at, created_at) DESC')
            ->limit(self::PER_KIND)
            ->get()
            ->map(fn (Transaction $txn) => [
                'kind' => $direction === 'payout' ? 'withdrawal' : 'deposit',
                'id' => $txn->id,
                'title' => $txn->reference,
                'order_id' => $txn->partner_transaction_id,
                'utr' => $txn->bank_utr_normalized ?? $txn->customer_utr_normalized,
                'partner' => $actor->isType(UserType::Partner) ? null : $txn->partner->name,
                'amount' => $txn->amount,
                'status' => $txn->status,
                'at' => $txn->created_at?->toIso8601String(),
                'url' => route($route, ['search' => $txn->reference, 'txn' => $txn->id, ...$this->days($txn)], absolute: false),
            ])
            ->all());
    }

    /**
     * The lists show Today only, by the rule in TransactionController::inPeriod:
     * the dates that make this row show, whatever its age.
     *
     * @return array{range: string, from: string, to: string}
     */
    private function days(Transaction $txn): array
    {
        $day = fn ($at) => CarbonImmutable::parse($at)->setTimezone((string) config('app.business_timezone'))->toDateString();
        $waiting = in_array($txn->status, TransactionController::WAITING[$txn->direction], true);
        $from = $day($waiting ? $txn->created_at : ($txn->decided_at ?? $txn->created_at));

        // A waiting one may finish before the result is clicked: up to today.
        return ['range' => 'custom', 'from' => $from, 'to' => $waiting ? $day(now()) : $from];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function partners(User $actor, string $search): array
    {
        if (! $this->rollout->allows($actor, route('admin.partners.index', absolute: false))) {
            return [];
        }

        $part = '%'.addcslashes($search, '\\%_').'%';

        return array_values(Partner::query()
            ->where(fn (Builder $query) => $query->whereLike('name', $part)->orWhereLike('code', $part))
            ->orderBy('name')
            ->limit(self::PER_KIND)
            ->get()
            ->map(fn (Partner $partner) => [
                'kind' => 'partner',
                'id' => $partner->id,
                'title' => $partner->name,
                'order_id' => $partner->code,
                'utr' => null,
                'partner' => null,
                'amount' => null,
                'status' => $partner->status->value,
                'at' => null,
                'url' => route('admin.partners.index', ['search' => $partner->code, 'partner' => $partner->id], absolute: false),
            ])
            ->all());
    }
}
