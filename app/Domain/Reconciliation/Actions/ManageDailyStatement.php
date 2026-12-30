<?php

namespace App\Domain\Reconciliation\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Platform\Models\StoredFile;
use App\Domain\Reconciliation\Models\DailyStatement;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily Statements (UX-87): the branch uploads or replaces an account's
 * statement of one date; Admin marks it checked or wrong. A checked file
 * can't be replaced until Admin marks it wrong. Nothing is ever deleted.
 */
class ManageDailyStatement
{
    public function upload(User $actor, PaymentAccount $account, CarbonImmutable $date, UploadedFile $file, ?string $note, bool $replace): DailyStatement
    {
        return DB::transaction(function () use ($actor, $account, $date, $file, $note, $replace) {
            // One upload at a time per account.
            PaymentAccount::query()->whereKey($account->id)->lockForUpdate()->first();

            $old = DailyStatement::query()
                ->where('payment_account_id', $account->id)
                ->whereDate('statement_date', $date->toDateString())
                ->whereNull('replaced_at')
                ->lockForUpdate()
                ->first();

            if ($old?->status === 'checked') {
                throw ValidationException::withMessages(['file' => __('Admin has already checked the file of this date, so it can’t be replaced. Ask Admin to mark it Wrong first.')]);
            }

            if ($old !== null && ! $replace) {
                throw ValidationException::withMessages(['replace' => __('A file is already uploaded for this date. Tick “Replace the old file” to upload this one instead.')]);
            }

            $old?->forceFill(['replaced_at' => now()])->save();

            $statement = DailyStatement::create([
                'branch_id' => $account->branch_id,
                'payment_account_id' => $account->id,
                'statement_date' => $date->toDateString(),
                'status' => 'uploaded',
                'note' => $note,
                'uploaded_by' => $actor->id,
            ]);
            $stored = StoredFile::store($file, 'statement', $statement, 'user', $actor->id);
            $statement->forceFill(['file_id' => $stored->id])->save();

            AuditLog::record($old === null ? 'daily_statement.uploaded' : 'daily_statement.replaced', $statement, $old === null ? [] : ['file' => $old->file?->original_name], [
                'account' => $account->label,
                'date' => $date->toDateString(),
                'file' => $stored->original_name,
            ], $actor);

            return $statement;
        });
    }

    public function check(User $actor, DailyStatement $statement, string $status, ?string $reason): DailyStatement
    {
        return DB::transaction(function () use ($actor, $statement, $status, $reason) {
            $current = DailyStatement::query()->whereKey($statement->id)->lockForUpdate()->firstOrFail();

            if ($current->replaced_at !== null) {
                throw ValidationException::withMessages(['status' => __('The branch has uploaded a newer file. Open that one and check it.')]);
            }

            $old = $current->status;
            $current->forceFill([
                'status' => $status,
                'wrong_reason' => $status === 'wrong' ? $reason : null,
                'checked_by' => $actor->id,
                'checked_at' => now(),
            ])->save();

            AuditLog::record('daily_statement.'.($status === 'wrong' ? 'marked_wrong' : 'checked'), $current, ['status' => $old], array_filter([
                'status' => $status,
                'account' => $current->paymentAccount->label,
                'date' => $current->statement_date->toDateString(),
                'reason' => $current->wrong_reason,
            ]), $actor);

            return $current;
        });
    }
}
