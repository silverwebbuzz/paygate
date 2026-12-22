<?php

namespace App\Domain\Reconciliation\Actions;

use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Import\ColumnMapping;
use App\Domain\Reconciliation\Import\StatementParser;
use App\Domain\Reconciliation\Models\ExtensionLine;
use App\Domain\Reconciliation\Models\ExtensionToken;
use App\Domain\Reconciliation\Models\StatementEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The statement Chrome extension sends the table it found on the branch's
 * open net-banking page (UX-82). The server reads it with the same
 * StatementParser as a file import (header row, date format, credit /
 * debit / amount columns, UTR from its column or the narration), so most
 * bank layouts work without a reader per bank.
 *
 * New lines are only put in the branch's "to check" list (ExtensionLine,
 * pending). Nothing reaches the statement until a branch user approves it.
 * A line already in the list (any status) or whose UTR is already on a
 * statement line is not added again.
 *
 * Credits only or debits only (client 2026-12-22): the branch picks one in
 * the extension when it starts watching; lines of the other kind are left
 * out (counted as "ignored"). Older extensions send nothing: credits.
 *
 * Account check (client 2026-12-22): the page's account number(s) the
 * extension found are compared (last 4 digits) with the chosen account.
 * No number on the page, or a different account: nothing is added and the
 * extension shows why. So lines never land on the wrong account.
 */
class ReceiveExtensionLines
{
    public const MAX_ROWS = 1000;

    /**
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $pageNumbers
     * @param  'credit'|'debit'  $bring
     * @return array{found: int, added: int, already: int, ignored: int, unreadable: int, account_checked: bool, problems: list<string>}
     */
    public function handle(ExtensionToken $token, string $accountId, array $rows, array $pageNumbers, ?string $pageHost, string $bring = 'credit'): array
    {
        $account = self::accounts($token->branch_id)->find($accountId);

        if ($account === null) {
            throw ValidationException::withMessages(['account_id' => __('This account is not an active account of your branch.')]);
        }

        $rows = array_slice($rows, 0, self::MAX_ROWS);
        $guess = StatementParser::guess($rows);

        try {
            $mapping = ColumnMapping::fromArray($guess);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['rows' => __('Could not read a statement table on this page (date, amount and UTR / narration columns).')]);
        }

        if (! self::accountShown($account, $pageNumbers)) {
            throw ValidationException::withMessages(['account_id' => self::accountProblem($account, $pageNumbers)]);
        }

        $parsed = StatementParser::parse($rows, $mapping);
        $checked = true;
        $added = 0;
        $already = 0;
        $ignored = 0;
        $seen = [];

        foreach ($parsed['lines'] as $line) {
            if ($line['direction'] !== $bring) {
                $ignored++;

                continue;
            }

            $key = implode('|', [$line['date'], $line['direction'], $line['amount'], $line['utr_normalized']]);
            $occurrence = $seen[$key] = ($seen[$key] ?? 0) + 1;
            $fingerprint = StatementEntry::rowHash($account->id, $line['date'], $line['direction'], $line['amount'], $line['utr_normalized'], $line['description'], $occurrence);

            $known = ExtensionLine::query()->where(['payment_account_id' => $account->id, 'fingerprint' => $fingerprint])->exists()
                || StatementEntry::query()->where('utr_normalized', $line['utr_normalized'])->exists();

            if ($known) {
                $already++;

                continue;
            }

            ExtensionLine::query()->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'branch_id' => $account->branch_id,
                'payment_account_id' => $account->id,
                'token_id' => $token->id,
                'value_date' => $line['date'],
                'entry_direction' => $line['direction'],
                'amount' => $line['amount'],
                'utr_normalized' => $line['utr_normalized'],
                'description' => $line['description'],
                'balance' => $line['balance'] === null ? null : mb_substr($line['balance'], 0, 40),
                'fingerprint' => $fingerprint,
                'account_checked' => $checked,
                'page_host' => $pageHost === null ? null : mb_substr($pageHost, 0, 255),
                'status' => 'pending',
                'created_at' => now(),
            ]);
            $added++;
        }

        return [
            'found' => count($parsed['lines']),
            'added' => $added,
            'already' => $already,
            'ignored' => $ignored,
            'unreadable' => count($parsed['errors']),
            'account_checked' => $checked,
            'problems' => array_map(fn (array $error) => $error['message'], array_slice($parsed['errors'], 0, 5)),
        ];
    }

    /**
     * Accounts the extension may send lines for: the branch's verified,
     * active accounts (the same as Manual Entry).
     *
     * @return Builder<PaymentAccount>
     */
    public static function accounts(string $branchId): Builder
    {
        return PaymentAccount::query()
            ->where('branch_id', $branchId)
            ->where('verification', AccountVerification::Verified)
            ->where('status', AccountStatus::Active)
            // The page's account number is checked against these 4 digits.
            ->whereNotNull('account_number_last4');
    }

    /**
     * Why the page's lines were refused for the chosen account.
     *
     * @param  list<string>  $pageNumbers
     */
    public static function accountProblem(PaymentAccount $account, array $pageNumbers): string
    {
        $endings = collect($pageNumbers)
            ->map(fn (string $number) => preg_replace('/\D/', '', $number) ?? '')
            ->filter(fn (string $digits) => strlen($digits) >= 4)
            ->map(fn (string $digits) => substr($digits, -4))
            ->unique()->values();

        if ($endings->isEmpty()) {
            return __('Account number not seen on this page, so nothing was added. Open the statement page that shows the account number (ending :last4).', ['last4' => $account->account_number_last4]);
        }

        return __('This page is for account ending :seen, but you chose :label (ending :last4). Nothing was added. Click Stop watching, then watch again and pick the right account.', [
            'seen' => $endings->implode(', '),
            'label' => $account->label,
            'last4' => $account->account_number_last4,
        ]);
    }

    /**
     * Whether a number on the page ends with the account's last 4 digits.
     *
     * @param  list<string>  $pageNumbers
     */
    public static function accountShown(PaymentAccount $account, array $pageNumbers): bool
    {
        foreach ($pageNumbers as $number) {
            $digits = preg_replace('/\D/', '', $number) ?? '';

            if ($account->account_number_last4 !== null && strlen($digits) >= 4 && substr($digits, -4) === $account->account_number_last4) {
                return true;
            }
        }

        return false;
    }
}
