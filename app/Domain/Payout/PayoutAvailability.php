<?php

namespace App\Domain\Payout;

use App\Domain\Allocation\UsageCounters;
use App\Domain\Commission\CommissionCalculator;
use App\Domain\Commission\Enums\Direction;
use App\Domain\Network\Models\PartnerBranchMapping;
use App\Domain\Partner\Models\Partner;
use App\Support\Money;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Which branches can take a payout of a partner right now, and in plain
 * words why the others can't (client request 2026-11-29: the Move dialog
 * said only "not mapped, no rate, outside range or over today's limits").
 * The same rules as PayoutRouter::assign(), read without holding anything.
 *
 * `$moving`: the amount of a payout that is being moved. Its own share of
 * the partner's daily withdrawal limit is given back first, as the move
 * does, so it isn't counted twice.
 */
class PayoutAvailability
{
    public function __construct(
        private UsageCounters $usage,
        private CommissionCalculator $commissions,
    ) {}

    /**
     * Every active branch, mapped to the partner or not.
     *
     * @return list<array{id: string, code: string, name: string, mapped: bool, blockers: list<string>}>
     */
    public function branches(Partner $partner, int $amount, int $moving = 0): array
    {
        $rows = DB::table('branches as b')
            ->leftJoin('partner_branch_mappings as m', fn (JoinClause $join) => $join->on('m.branch_id', '=', 'b.id')->where('m.partner_id', '=', $partner->id))
            ->where(fn ($query) => $query->where('b.status', 'active')->orWhereNotNull('m.id'))
            ->orderBy('b.name')
            ->select([
                'b.id', 'b.code', 'b.name', 'b.status', 'b.is_withdrawal_enabled',
                'b.withdrawal_min_amount', 'b.withdrawal_max_amount', 'b.withdrawal_daily_limit',
                'm.id as mapping_id', 'm.status as mapping_status', 'm.is_withdrawal_enabled as mapping_withdrawals', 'm.withdrawal_daily_limit as mapping_daily_limit',
            ])
            ->get();

        $branchUse = $this->usage->today('branch', $rows->pluck('id')->all(), Direction::Withdrawal);
        $mappingUse = $this->usage->today('mapping', $rows->pluck('mapping_id')->filter()->values()->all(), Direction::Withdrawal);
        $partnerUsed = max(0, ($this->usage->today('partner', [$partner->id], Direction::Withdrawal)[$partner->id]['amount'] ?? 0) - $moving);

        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'id' => (string) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'mapped' => $row->mapping_id !== null,
                'blockers' => $this->blockers($row, $partner, $amount, $branchUse[$row->id]['amount'] ?? 0, $row->mapping_id === null ? 0 : ($mappingUse[$row->mapping_id]['amount'] ?? 0), $partnerUsed),
            ];
        }

        return $result;
    }

    /**
     * Admin's Move dialog (2026-12-03): every active branch, mapped to the
     * partner or not. Limits, amount range and "withdrawals off" don't
     * apply to Admin's move; only a missing withdrawal rate blocks one.
     *
     * @return list<array{id: string, code: string, name: string, mapped: bool, blockers: list<string>}>
     */
    public function moveOptions(Partner $partner, int $amount): array
    {
        $mappings = PartnerBranchMapping::query()->where('partner_id', $partner->id)->get()->keyBy('branch_id');
        $result = [];

        foreach (DB::table('branches')->where('status', 'active')->orderBy('name')->get(['id', 'code', 'name']) as $row) {
            $mapping = $mappings->get($row->id);
            $blockers = [];

            try {
                $this->commissions->calculate($mapping ?? new PartnerBranchMapping(['partner_id' => $partner->id, 'branch_id' => $row->id]), Direction::Withdrawal, $amount);
            } catch (ValidationException $exception) {
                $blockers[] = 'no withdrawal commission rate is set for the '.(str_contains($exception->getMessage(), 'partner') ? 'partner' : 'branch');
            }

            $result[] = [
                'id' => (string) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'mapped' => $mapping?->status === 'active',
                'blockers' => $blockers,
            ];
        }

        // Mapped branches first, then the rest (each by name).
        usort($result, fn (array $a, array $b) => [$b['mapped'], $a['name']] <=> [$a['mapped'], $b['name']]);

        return $result;
    }

    /**
     * Why one branch can't take it (empty = it can).
     *
     * @return list<string>
     */
    public function blockersFor(Partner $partner, int $amount, string $branchId, int $moving = 0): array
    {
        foreach ($this->branches($partner, $amount, $moving) as $branch) {
            if ($branch['id'] === $branchId) {
                return $branch['blockers'];
            }
        }

        return ['the branch is not active'];
    }

    /**
     * @return list<string>
     */
    private function blockers(stdClass $row, Partner $partner, int $amount, int $branchUsed, int $mappingUsed, int $partnerUsed): array
    {
        if ($row->mapping_id === null) {
            return ["it is not mapped to {$partner->name}"];
        }

        $blockers = [];

        if ($row->mapping_status !== 'active') {
            $blockers[] = "its mapping to {$partner->name} is {$row->mapping_status}";
        }

        if (! $row->mapping_withdrawals) {
            $blockers[] = "withdrawals are off in its mapping to {$partner->name}";
        }

        if ($row->status !== 'active') {
            $blockers[] = "the branch is {$row->status}";
        }

        if (! $row->is_withdrawal_enabled) {
            $blockers[] = 'withdrawals are off for the branch';
        }

        if ($amount < (int) ($row->withdrawal_min_amount ?? 0) || ($row->withdrawal_max_amount !== null && $amount > (int) $row->withdrawal_max_amount)) {
            $blockers[] = $this->rupees($amount).' is outside its withdrawal range '.$this->range($row->withdrawal_min_amount, $row->withdrawal_max_amount);
        }

        $mapping = PartnerBranchMapping::query()->find((string) $row->mapping_id);

        try {
            if ($mapping !== null) {
                $this->commissions->calculate($mapping, Direction::Withdrawal, $amount);
            }
        } catch (ValidationException $exception) {
            $blockers[] = 'no withdrawal commission rate is set for the '.(str_contains($exception->getMessage(), 'partner') ? 'partner' : 'branch');
        }

        if ($row->withdrawal_daily_limit !== null && $branchUsed + $amount > (int) $row->withdrawal_daily_limit) {
            $blockers[] = 'the branch daily withdrawal limit is reached ('.$this->rupees($branchUsed).' of '.$this->rupees((int) $row->withdrawal_daily_limit).' used today)';
        }

        if ($row->mapping_daily_limit !== null && $mappingUsed + $amount > (int) $row->mapping_daily_limit) {
            $blockers[] = "the daily withdrawal limit of its mapping to {$partner->name} is reached (".$this->rupees($mappingUsed).' of '.$this->rupees((int) $row->mapping_daily_limit).' used today)';
        }

        if ($partner->withdrawal_daily_limit !== null && $partnerUsed + $amount > $partner->withdrawal_daily_limit) {
            $blockers[] = "{$partner->name}'s daily withdrawal limit is reached (".$this->rupees($partnerUsed).' of '.$this->rupees($partner->withdrawal_daily_limit).' used today)';
        }

        return $blockers;
    }

    private function range(mixed $min, mixed $max): string
    {
        return ($min === null ? '₹0' : $this->rupees((int) $min)).'–'.($max === null ? 'no max' : $this->rupees((int) $max));
    }

    private function rupees(int $paise): string
    {
        return '₹'.Money::format($paise);
    }
}
