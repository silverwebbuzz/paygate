<?php

namespace App\Domain\Payout;

use App\Domain\Allocation\Exceptions\LimitReached;
use App\Domain\Allocation\UsageCounters;
use App\Domain\Branch\Models\Branch;
use App\Domain\Commission\CommissionCalculator;
use App\Domain\Commission\Enums\Direction;
use App\Domain\Core\Organisation\Enums\OrganisationStatus;
use App\Domain\Ledger\Ledger;
use App\Domain\Network\Models\PartnerBranchMapping;
use App\Domain\Partner\Models\Partner;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chooses the branch that pays a payout and holds the money for it
 * (Req G-15/G-17, Database.md §3.3 and §4 "Payout create"):
 *
 * - candidates: the partner's active mappings with withdrawals on, at active
 *   branches with withdrawals on whose per-payout range fits the amount,
 *   in round-robin order (the pair used longest ago first);
 * - needed = amount + the partner's withdrawal fee at that pair's rate;
 * - the hold is placed on the chosen pair. The partner's balance is not
 *   checked for new payouts (client request 2026-11-18): only the daily
 *   withdrawal limits; `checkBalance` remains for callers that want it;
 * - the branch, pair and partner daily withdrawal limits are reserved too.
 *
 * No branch fits → null. Call inside a DB transaction.
 */
class PayoutRouter
{
    public function __construct(
        private Ledger $ledger,
        private UsageCounters $usage,
        private CommissionCalculator $commissions,
    ) {}

    /**
     * @param  list<string>  $excludeBranchIds
     * @return array{branch_id: string, mapping_id: string, ledger_account_id: string, needed: int, fee: int, date: string, amount: int}|null
     */
    public function assign(Partner $partner, int $amount, array $excludeBranchIds = [], ?string $onlyBranchId = null, bool $checkBalance = true): ?array
    {
        $available = $checkBalance ? $this->available($partner) : null;

        foreach ($this->candidates($partner, $amount, $excludeBranchIds, $onlyBranchId) as $mapping) {
            $fee = $this->fee($mapping, $amount);

            if ($fee === null || ($available !== null && $available < $amount + $fee)) {
                continue;
            }

            $reservation = $this->tryReserve($partner, $mapping, $amount, $amount + $fee, $fee);

            if ($reservation !== null) {
                return $reservation;
            }
        }

        return null;
    }

    /**
     * Admin moves a payout to one branch (client request 2026-12-03: when
     * the usual branches are closed, any active branch may pay). No daily
     * limit, amount range or "withdrawals off" check: the branch only has
     * to be active and have a withdrawal rate. The amount still counts in
     * the day's usage. A branch not mapped to the partner gets an inactive
     * mapping (deposits and withdrawals off), so the pair has its ledger
     * account, settlement and reports, and normal routing never uses it.
     *
     * @return array{branch_id: string, mapping_id: string, ledger_account_id: string, needed: int, fee: int, date: string, amount: int}
     */
    public function assignByAdmin(Partner $partner, int $amount, Branch $branch, ?string $actorId): array
    {
        if ($branch->status !== OrganisationStatus::Active) {
            throw ValidationException::withMessages(['branch_id' => __(':branch is not active.', ['branch' => $branch->name])]);
        }

        $mapping = PartnerBranchMapping::query()
            ->where(['partner_id' => $partner->id, 'branch_id' => $branch->id])
            ->lockForUpdate()
            ->first();

        $fee = $this->fee($mapping ?? new PartnerBranchMapping(['partner_id' => $partner->id, 'branch_id' => $branch->id]), $amount);

        if ($fee === null) {
            throw ValidationException::withMessages(['branch_id' => __(':branch can’t take it: no withdrawal commission rate is set for :partner or the branch.', ['branch' => $branch->name, 'partner' => $partner->name])]);
        }

        $mapping ??= PartnerBranchMapping::create([
            'partner_id' => $partner->id,
            'branch_id' => $branch->id,
            'status' => 'inactive',
            'is_deposit_enabled' => false,
            'is_withdrawal_enabled' => false,
            'created_by' => $actorId,
        ]);

        return $this->tryReserve($partner, $mapping, $amount, $amount + $fee, $fee, enforceLimits: false)
            ?? throw ValidationException::withMessages(['branch_id' => __('Try again.')]);
    }

    public function available(Partner $partner): int
    {
        Partner::query()->whereKey($partner->id)->lockForUpdate()->value('id');

        $positions = $this->ledger->partnerPositions($partner->id);

        return array_sum(array_column($positions, 'balance')) - array_sum(array_column($positions, 'reserved'));
    }

    /**
     * @param  list<string>  $excludeBranchIds
     * @return Collection<int, PartnerBranchMapping>
     */
    /**
     * Whether some branch is set up to pay this amount for the partner
     * (mapping and branch on for withdrawals, amount in the branch's range,
     * a withdrawal rate set). Daily limits are not checked: they free up.
     */
    public function hasBranchFor(Partner $partner, int $amount): bool
    {
        return $this->candidates($partner, $amount)->contains(fn (PartnerBranchMapping $mapping) => $this->fee($mapping, $amount) !== null);
    }

    /**
     * @param  array<int, string>  $excludeBranchIds
     * @return Collection<int, PartnerBranchMapping>
     */
    private function candidates(Partner $partner, int $amount, array $excludeBranchIds = [], ?string $onlyBranchId = null): Collection
    {
        return PartnerBranchMapping::query()
            ->join('branches as b', 'b.id', '=', 'partner_branch_mappings.branch_id')
            ->where('partner_branch_mappings.partner_id', $partner->id)
            ->where('partner_branch_mappings.status', 'active')
            ->where('partner_branch_mappings.is_withdrawal_enabled', true)
            ->where('b.status', 'active')
            ->where('b.is_withdrawal_enabled', true)
            ->whereRaw('? BETWEEN COALESCE(b.withdrawal_min_amount, 0) AND COALESCE(b.withdrawal_max_amount, ?)', [$amount, $amount])
            ->when($excludeBranchIds !== [], fn ($query) => $query->whereNotIn('partner_branch_mappings.branch_id', $excludeBranchIds))
            ->when($onlyBranchId !== null, fn ($query) => $query->where('partner_branch_mappings.branch_id', $onlyBranchId))
            ->orderByRaw('partner_branch_mappings.last_payout_assigned_at NULLS FIRST')
            ->orderBy('partner_branch_mappings.id')
            ->select('partner_branch_mappings.*')
            ->get();
    }

    private function fee(PartnerBranchMapping $mapping, int $amount): ?int
    {
        try {
            return $this->commissions->calculate($mapping, Direction::Withdrawal, $amount)['partner_commission'];
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Gives back everything a payout holds.
     *
     * @param  array<string, mixed>  $reservation  as returned by assign()
     */
    public function release(array $reservation): void
    {
        $this->ledger->release((string) $reservation['ledger_account_id'], (int) $reservation['needed']);

        foreach ($this->scopes($reservation) as [$type, $id]) {
            $this->usage->release($type, $id, (string) $reservation['date'], Direction::Withdrawal, (int) $reservation['amount']);
        }
    }

    /**
     * One transfer of a payout paid in parts was booked: that much of the
     * balance hold ends (the journal took it from the balance).
     *
     * @param  array<string, mixed>  $reservation
     */
    public function releasePart(array $reservation, int $amount): void
    {
        $this->ledger->release((string) $reservation['ledger_account_id'], min($amount, (int) $reservation['needed']));
    }

    /**
     * The payout was paid: the balance hold ends (the ledger journals have
     * booked the real movement) and the day's usage becomes confirmed.
     * $alreadyReleased: what earlier transfers already released.
     *
     * @param  array<string, mixed>  $reservation
     */
    public function confirm(array $reservation, int $alreadyReleased = 0): void
    {
        $this->ledger->release((string) $reservation['ledger_account_id'], max((int) $reservation['needed'] - $alreadyReleased, 0));

        foreach ($this->scopes($reservation) as [$type, $id]) {
            $this->usage->confirm($type, $id, (string) $reservation['date'], Direction::Withdrawal, (int) $reservation['amount']);
        }
    }

    /**
     * @return array{branch_id: string, mapping_id: string, ledger_account_id: string, needed: int, fee: int, date: string, amount: int}|null
     */
    private function tryReserve(Partner $partner, PartnerBranchMapping $mapping, int $amount, int $needed, int $fee, bool $enforceLimits = true): ?array
    {
        $accountId = $this->ledger->account(Ledger::PARTNER_POSITION, $partner->id, $mapping->branch_id);
        $date = UsageCounters::businessDate();

        try {
            return DB::transaction(function () use ($partner, $mapping, $amount, $needed, $fee, $accountId, $date, $enforceLimits) {
                $this->ledger->hold($accountId, $needed);

                /** @var Branch $branch */
                $branch = Branch::query()->findOrFail($mapping->branch_id);

                $limits = [
                    ['branch', $branch->id, $branch->withdrawal_daily_limit],
                    ['mapping', $mapping->id, $mapping->withdrawal_daily_limit],
                    ['partner', $partner->id, $partner->withdrawal_daily_limit],
                ];

                foreach ($limits as [$type, $id, $limit]) {
                    if (! $this->usage->reserve($type, $id, $date, Direction::Withdrawal, $amount, $enforceLimits ? $limit : null)) {
                        throw new LimitReached($type);
                    }
                }

                $mapping->forceFill(['last_payout_assigned_at' => now()])->save();

                return [
                    'branch_id' => $mapping->branch_id,
                    'mapping_id' => $mapping->id,
                    'ledger_account_id' => $accountId,
                    'needed' => $needed,
                    'fee' => $fee,
                    'date' => $date,
                    'amount' => $amount,
                ];
            });
        } catch (LimitReached) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $reservation
     * @return list<array{0: string, 1: string}>
     */
    private function scopes(array $reservation): array
    {
        $mapping = PartnerBranchMapping::query()->find((string) $reservation['mapping_id']);

        return array_values(array_filter([
            ['branch', (string) $reservation['branch_id']],
            $mapping ? ['mapping', $mapping->id] : null,
            $mapping ? ['partner', $mapping->partner_id] : null,
        ]));
    }
}
