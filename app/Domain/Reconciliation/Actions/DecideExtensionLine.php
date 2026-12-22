<?php

namespace App\Domain\Reconciliation\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Reconciliation\Models\ExtensionLine;
use App\Domain\Reconciliation\Models\StatementEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A branch user checks a line the statement Chrome extension read (UX-82):
 *
 * - approve: "Approve & add". The line goes through RecordStatementEntry,
 *   exactly like a line typed in Manual Entry (UTR rules, duplicates,
 *   matching, auto-approval of a deposit with the same UTR and amount).
 * - skip: a personal entry, or anything not for the system. Never added,
 *   and the extension never brings it back.
 * - delete: removes a skipped line for good (the "Skipped" tab). If the
 *   line is still on the bank page, the extension may read it again.
 */
class DecideExtensionLine
{
    public function __construct(private RecordStatementEntry $record) {}

    public function approve(User $actor, ExtensionLine $line): StatementEntry
    {
        return DB::transaction(function () use ($actor, $line) {
            $line = $this->lockPending($actor, $line);

            if (! ReceiveExtensionLines::accounts($actor->branch_id)->whereKey($line->payment_account_id)->exists()) {
                throw ValidationException::withMessages(['line' => __('This account is switched off or not verified, so it takes no new lines. Skip the line, or switch the account on first.')]);
            }

            $entry = $this->record->handle(
                $actor,
                $line->paymentAccount,
                $line->value_date->toDateString(),
                $line->entry_direction,
                $line->amount,
                $line->utr_normalized,
                $line->description,
            );

            $line->update([
                'status' => 'added',
                'statement_entry_id' => $entry->id,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            return $entry;
        });
    }

    public function skip(User $actor, ExtensionLine $line): void
    {
        DB::transaction(function () use ($actor, $line) {
            $line = $this->lockPending($actor, $line);
            $line->update(['status' => 'skipped', 'decided_by' => $actor->id, 'decided_at' => now()]);

            AuditLog::record('extension.line_skipped', $line->paymentAccount, [], [
                'direction' => $line->entry_direction,
                'amount' => $line->amount,
                'utr' => $line->utr_normalized,
                'date' => $line->value_date->toDateString(),
            ], $actor);
        });
    }

    public function delete(User $actor, ExtensionLine $line): void
    {
        DB::transaction(function () use ($actor, $line) {
            /** @var ExtensionLine|null $fresh */
            $fresh = ExtensionLine::query()->whereKey($line->id)->where('branch_id', $actor->branch_id)->lockForUpdate()->first();

            if ($fresh === null) {
                abort(404);
            }

            if ($fresh->status !== 'skipped') {
                throw ValidationException::withMessages(['line' => __('Only skipped lines can be deleted.')]);
            }

            AuditLog::record('extension.line_deleted', $fresh->paymentAccount, [], [
                'direction' => $fresh->entry_direction,
                'amount' => $fresh->amount,
                'utr' => $fresh->utr_normalized,
                'date' => $fresh->value_date->toDateString(),
            ], $actor);

            $fresh->delete();
        });
    }

    private function lockPending(User $actor, ExtensionLine $line): ExtensionLine
    {
        /** @var ExtensionLine|null $fresh */
        $fresh = ExtensionLine::query()->whereKey($line->id)->where('branch_id', $actor->branch_id)->lockForUpdate()->first();

        if ($fresh === null) {
            abort(404);
        }

        if ($fresh->status !== 'pending') {
            throw ValidationException::withMessages(['line' => __('This line was already checked by someone else.')]);
        }

        return $fresh;
    }
}
