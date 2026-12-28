<?php

namespace App\Domain\Reconciliation\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Reconciliation\Models\ReconciliationCase;
use App\Domain\Reconciliation\Models\StatementEntry;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin deletes one wrong Unsettled statement line (client request
 * 2026-12-04: a branch typed a false line). Typed or imported, the same
 * rules as Undo import, so no approval, ledger entry or decision is ever
 * undone:
 *
 * - the line is Unsettled (imported / unmatched / duplicate);
 * - it is not linked to a deposit or a payout transfer;
 * - none of its cases was resolved or used by a settlement adjustment.
 *
 * Its open cases go with it. The audit log keeps the reason and the whole
 * line (account, branch, date, direction, amount, UTR, description, who
 * entered it), so there is always proof.
 */
class DeleteStatementEntry
{
    public const DELETABLE = ['imported', 'unmatched', 'duplicate'];

    public function handle(User $actor, StatementEntry $entry, string $reason): void
    {
        DB::transaction(function () use ($actor, $entry, $reason) {
            /** @var StatementEntry|null $locked */
            $locked = StatementEntry::query()->whereKey($entry->id)->lockForUpdate()->first();

            if ($locked === null || ! self::deletable($locked)) {
                throw ValidationException::withMessages(['line' => __('Only an Unsettled line that is not linked to a deposit or payout, and whose case nobody resolved, can be deleted.')]);
            }

            $locked->loadMissing(['paymentAccount', 'branch', 'creator']);

            AuditLog::record('statement.line_deleted', $locked, [
                'account' => $locked->paymentAccount->label,
                'branch' => $locked->branch->name,
                'value_date' => $locked->value_date->toDateString(),
                'direction' => $locked->entry_direction,
                'amount' => $locked->amount,
                'utr' => $locked->utr,
                'description' => $locked->description,
                'status' => $locked->status,
                'imported' => $locked->import_id !== null,
                'entered_by' => $locked->creator?->name,
                'entered_at' => $locked->created_at->toIso8601String(),
            ], ['reason' => $reason], $actor);

            ReconciliationCase::query()->where('statement_entry_id', $locked->id)->delete();
            $locked->delete();
        });
    }

    /**
     * The same check the page uses to show the Delete button.
     */
    public static function deletable(StatementEntry $entry): bool
    {
        return in_array($entry->status, self::DELETABLE, true)
            && $entry->transaction_id === null
            && $entry->payout_payment_id === null
            && ! ($entry->hasAttribute('has_used_case')
                ? (bool) $entry->getAttribute('has_used_case')
                : self::usedCases($entry->cases()->getQuery())->exists());
    }

    /**
     * For lists: answers deletable() for every line in the one list query,
     * instead of one query per line.
     *
     * @return array<string, Closure>
     */
    public static function listCheck(): array
    {
        return ['cases as has_used_case' => fn (Builder $cases) => self::usedCases($cases)];
    }

    /**
     * Cases that were resolved, or used by a settlement adjustment.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $cases
     * @return Builder<TModel>
     */
    private static function usedCases(Builder $cases): Builder
    {
        return $cases->where(fn (Builder $cases) => $cases
            ->where('status', 'resolved')
            ->orWhereExists(fn ($query) => $query->selectRaw('1')->from('adjustments')->whereColumn('adjustments.case_id', 'reconciliation_cases.id')));
    }
}
