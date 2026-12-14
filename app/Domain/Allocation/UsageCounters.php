<?php

namespace App\Domain\Allocation;

use App\Domain\Commission\Enums\Direction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Daily usage per account / branch / partner / pair (business day in India
 * time): what is confirmed plus what is reserved by open payment sessions
 * and assigned payouts.
 *
 * Reservations use conditional UPDATEs, so a limit can never be exceeded
 * even when many customers are allocated at the same moment (Database.md §4).
 */
class UsageCounters
{
    public static function businessDate(): string
    {
        return CarbonImmutable::now(config('app.business_timezone'))->toDateString();
    }

    /**
     * @param  array<mixed>  $scopeIds
     * @return array<string, array{amount: int, count: int, confirmed: int, reserved: int, sessions: int}> scope id => usage today
     *                                                                                                     amount = confirmed + reserved (for limits); confirmed = approved only (for display)
     */
    public function today(string $scopeType, array $scopeIds, Direction $direction): array
    {
        if ($scopeIds === []) {
            return [];
        }

        return DB::table('usage_counters')
            ->where(['scope_type' => $scopeType, 'business_date' => self::businessDate(), 'direction' => $direction->value])
            ->whereIn('scope_id', $scopeIds)
            ->get(['scope_id', 'reserved_amount', 'confirmed_amount', 'reserved_count', 'confirmed_count', 'open_sessions'])
            ->mapWithKeys(fn (object $row) => [(string) $row->scope_id => [
                'amount' => (int) $row->reserved_amount + (int) $row->confirmed_amount,
                'count' => (int) $row->reserved_count + (int) $row->confirmed_count,
                'confirmed' => (int) $row->confirmed_amount,
                'reserved' => (int) $row->reserved_amount,
                'sessions' => (int) $row->open_sessions,
            ]])
            ->all();
    }

    /**
     * What is still waiting (reserved) per scope, from every business day: a
     * payout or deposit started yesterday and not yet decided is still
     * pending today. Each hold is released or confirmed when it's decided.
     *
     * @param  array<mixed>  $scopeIds
     * @return array<string, int> scope id => reserved amount
     */
    public function pending(string $scopeType, array $scopeIds, Direction $direction): array
    {
        if ($scopeIds === []) {
            return [];
        }

        return DB::table('usage_counters')
            ->where(['scope_type' => $scopeType, 'direction' => $direction->value])
            ->where('reserved_amount', '>', 0)
            ->whereIn('scope_id', $scopeIds)
            ->groupBy('scope_id')
            ->selectRaw('scope_id, SUM(reserved_amount) as total')
            ->pluck('total', 'scope_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Reserves `$amount` (and one payment) on a scope for the business day,
     * only if it stays within the limits given (null = no limit). Returns
     * false, changing nothing, when a limit would be exceeded.
     */
    public function reserve(string $scopeType, string $scopeId, string $date, Direction $direction, int $amount, ?int $amountLimit = null, ?int $countLimit = null, ?int $sessionLimit = null, bool $countConfirmed = true): bool
    {
        $key = ['scope_type' => $scopeType, 'scope_id' => $scopeId, 'business_date' => $date, 'direction' => $direction->value];

        DB::table('usage_counters')->insertOrIgnore($key);

        $sessions = $sessionLimit === null ? 0 : 1;
        $used = $countConfirmed ? 'reserved_amount + confirmed_amount' : 'reserved_amount';

        return DB::table('usage_counters')
            ->where($key)
            ->when($amountLimit !== null, fn ($query) => $query->whereRaw("{$used} + ? <= ?", [$amount, $amountLimit]))
            ->when($countLimit !== null, fn ($query) => $query->whereRaw('reserved_count + confirmed_count + 1 <= ?', [$countLimit]))
            ->when($sessionLimit !== null, fn ($query) => $query->whereRaw('open_sessions + 1 <= ?', [$sessionLimit]))
            ->incrementEach(
                ['reserved_amount' => $amount, 'reserved_count' => 1, 'open_sessions' => $sessions],
                ['updated_at' => now()],
            ) === 1;
    }

    /**
     * Gives back a reservation (session expired, cancelled, rejected, or the
     * customer switched to another account). Never goes below zero.
     */
    public function release(string $scopeType, string $scopeId, string $date, Direction $direction, int $amount, bool $hadSession = false): void
    {
        DB::update(
            'UPDATE usage_counters
             SET reserved_amount = GREATEST(reserved_amount - ?, 0),
                 reserved_count = GREATEST(reserved_count - 1, 0),
                 open_sessions = GREATEST(open_sessions - ?, 0),
                 updated_at = now()
             WHERE scope_type = ? AND scope_id = ? AND business_date = ? AND direction = ?',
            [$amount, $hadSession ? 1 : 0, $scopeType, $scopeId, $date, $direction->value],
        );
    }

    /**
     * Turns a reservation into confirmed usage (the payment succeeded),
     * counted on today's business date.
     */
    public function confirm(string $scopeType, string $scopeId, string $date, Direction $direction, int $amount, bool $hadSession = false, ?int $received = null): void
    {
        // Approved on a later day (e.g. after midnight): the hold ends on the
        // day it was made, the money counts on the day it was approved
        // (UX-64: figures by decided time).
        $today = self::businessDate();

        if ($date !== $today) {
            $this->release($scopeType, $scopeId, $date, $direction, $amount, $hadSession);
            $this->addConfirmed($scopeType, $scopeId, $today, $direction, $received ?? $amount);

            return;
        }

        DB::update(
            'UPDATE usage_counters
             SET reserved_amount = GREATEST(reserved_amount - ?, 0),
                 reserved_count = GREATEST(reserved_count - 1, 0),
                 confirmed_amount = confirmed_amount + ?,
                 confirmed_count = confirmed_count + 1,
                 open_sessions = GREATEST(open_sessions - ?, 0),
                 updated_at = now()
             WHERE scope_type = ? AND scope_id = ? AND business_date = ? AND direction = ?',
            [$amount, $received ?? $amount, $hadSession ? 1 : 0, $scopeType, $scopeId, $date, $direction->value],
        );
    }

    /**
     * Adds confirmed usage without a reservation: a late payment approved
     * after its reservation was released. Limits aren't checked; the money
     * has already arrived.
     */
    public function addConfirmed(string $scopeType, string $scopeId, string $date, Direction $direction, int $amount): void
    {
        $key = ['scope_type' => $scopeType, 'scope_id' => $scopeId, 'business_date' => $date, 'direction' => $direction->value];

        DB::table('usage_counters')->insertOrIgnore($key);
        DB::table('usage_counters')->where($key)->incrementEach(['confirmed_amount' => $amount, 'confirmed_count' => 1], ['updated_at' => now()]);
    }

    /**
     * Frees one "customer on the payment page" slot of an account (the
     * customer submitted their proof; the amount stays reserved).
     */
    public function closeSession(string $scopeId, string $date, Direction $direction): void
    {
        DB::update(
            "UPDATE usage_counters SET open_sessions = GREATEST(open_sessions - 1, 0), updated_at = now()
             WHERE scope_type = 'account' AND scope_id = ? AND business_date = ? AND direction = ?",
            [$scopeId, $date, $direction->value],
        );
    }
}
