<?php

namespace App\Domain\Reporting;

use App\Domain\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The top of each dashboard (client's existing layout): total / successful /
 * failed / pending transactions for one direction, the first three per hour
 * or day, and successful volume per payment method. Admins can narrow it to
 * some partners and branches.
 *
 * Which time counts (client decision 2026-12-04, so the dashboard matches the
 * Withdrawal / Deposit pages and settlement):
 * - Total: requests created in the period;
 * - Successful / Failed: decided (paid, approved, failed, declined, expired)
 *   in the period, the day the money moved, whenever they were created;
 * - Pending: waiting for a branch right now, from any day (no period).
 *
 * Live queries, cached for 30 seconds.
 */
class DashboardOverview
{
    /** Count and amount of every request created in the period. */
    private const CREATED = 'COUNT(*) AS total_count, COALESCE(SUM(amount), 0) AS total_amount';

    /** Count and amount: successful, failed (rejected / expired / cancelled / failed); rows decided in the period. */
    private const DECIDED = "COUNT(*) FILTER (WHERE status = 'success') AS success_count, COALESCE(SUM(amount) FILTER (WHERE status = 'success'), 0) AS success_amount, "
        ."COUNT(*) FILTER (WHERE status IN ('rejected', 'expired', 'cancelled', 'failed')) AS failed_count, "
        ."COALESCE(SUM(amount) FILTER (WHERE status IN ('rejected', 'expired', 'cancelled', 'failed')), 0) AS failed_amount";

    /** Waiting for a branch: customer says paid / on hold (pay-in), in a branch's queue (payout). */
    private const PENDING = [
        'payin' => ['payment_submitted', 'payment_detected', 'under_review'],
        'payout' => ['assigned', 'processing'],
    ];

    /**
     * @param  'payin'|'payout'  $direction
     * @param  list<string>  $partnerIds  admin only; empty = all
     * @param  list<string>  $branchIds  admin only; empty = all
     * @return array<string, mixed>
     */
    public function for(Scope $scope, Period $period, string $direction, array $partnerIds = [], array $branchIds = []): array
    {
        if (! $scope->isAdmin()) {
            $partnerIds = $branchIds = [];
        }

        sort($partnerIds);
        sort($branchIds);

        return Cache::remember(
            'dashboard-overview:'.$scope->cacheKey().':'.$direction.':'.md5(implode(',', $partnerIds).'|'.implode(',', $branchIds)).':'.$period->from->timestamp.':'.$period->to->timestamp,
            30,
            fn () => $this->build($scope, $period, $direction, $partnerIds, $branchIds),
        );
    }

    /**
     * @param  list<string>  $partnerIds
     * @param  list<string>  $branchIds
     * @return array<string, mixed>
     */
    private function build(Scope $scope, Period $period, string $direction, array $partnerIds, array $branchIds): array
    {
        $zone = (string) config('app.business_timezone');
        $unit = $period->bucket();
        $all = fn (): Builder => $scope->apply(Transaction::query())
            ->where('direction', $direction)
            ->when($partnerIds !== [], fn (Builder $query) => $query->whereIn('partner_id', $partnerIds))
            ->when($branchIds !== [], fn (Builder $query) => $query->whereIn('branch_id', $branchIds));
        $created = fn (): Builder => $all()->where(fn (Builder $query) => $period->apply($query, 'created_at'));
        $decided = fn (): Builder => $all()->where(fn (Builder $query) => $period->apply($query, 'decided_at'));
        $createdRows = $created()->toBase()
            ->selectRaw($unit === 'hour'
                ? "to_char(date_trunc('hour', created_at AT TIME ZONE ?), 'YYYY-MM-DD\"T\"HH24:MI') AS slot, ".self::CREATED
                : "to_char(date_trunc('day', created_at AT TIME ZONE ?), 'YYYY-MM-DD\"T\"HH24:MI') AS slot, ".self::CREATED, [$zone])
            ->groupBy('slot')->get()->keyBy('slot');
        $decidedRows = $decided()->toBase()
            ->selectRaw($unit === 'hour'
                ? "to_char(date_trunc('hour', decided_at AT TIME ZONE ?), 'YYYY-MM-DD\"T\"HH24:MI') AS slot, ".self::DECIDED
                : "to_char(date_trunc('day', decided_at AT TIME ZONE ?), 'YYYY-MM-DD\"T\"HH24:MI') AS slot, ".self::DECIDED, [$zone])
            ->groupBy('slot')->get()->keyBy('slot');

        $points = [];
        $cursor = $period->from->setTimezone($zone);
        $cursor = $unit === 'hour' ? $cursor->startOfHour() : $cursor->startOfDay();
        $end = $period->to->setTimezone($zone);

        while ($cursor->lessThan($end) && count($points) < 400) {
            $at = $cursor->format('Y-m-d\TH:i');
            $points[] = ['at' => $at] + $this->figures($createdRows->get($at), $decidedRows->get($at));
            $cursor = $unit === 'hour' ? $cursor->addHour() : $cursor->addDay();
        }

        $methods = $decided()->where('status', 'success')->toBase()
            ->selectRaw("COALESCE(method, 'other') AS method, COUNT(*) AS count, SUM(amount) AS amount")
            ->groupBy('method')
            ->orderByDesc('amount')
            ->get()
            ->map(fn (object $row) => ['method' => (string) $row->method, 'count' => (int) $row->count, 'amount' => (int) $row->amount])
            ->values()
            ->all();

        $pending = $all()->whereIn('status', self::PENDING[$direction])->toBase()
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount), 0) AS amount')
            ->first();

        return [
            'direction' => $direction,
            'summary' => $this->figures(
                $created()->toBase()->selectRaw(self::CREATED)->first(),
                $decided()->toBase()->selectRaw(self::DECIDED)->first(),
            ),
            'pending' => ['count' => (int) ($pending->count ?? 0), 'amount' => (int) ($pending->amount ?? 0)],
            'bucket' => $unit,
            'points' => $points,
            'methods' => $methods,
        ];
    }

    /**
     * @return array{total_count: int, total_amount: int, success_count: int, success_amount: int, failed_count: int, failed_amount: int}
     */
    private function figures(?object $created, ?object $decided): array
    {
        $value = fn (?object $row, string $key): int => (int) ($row->{$key} ?? 0);

        return [
            'total_count' => $value($created, 'total_count'),
            'total_amount' => $value($created, 'total_amount'),
            'success_count' => $value($decided, 'success_count'),
            'success_amount' => $value($decided, 'success_amount'),
            'failed_count' => $value($decided, 'failed_count'),
            'failed_amount' => $value($decided, 'failed_amount'),
        ];
    }
}
