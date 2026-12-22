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
 * Account check: the page's account number(s) the extension found are
 * compared (last 4 digits) with the chosen account. A match marks the lines
 * "account checked"; no match only warns in the list (some pages show no
 * number), the branch decides.
 */
class ReceiveExtensionLines
{
    public const MAX_ROWS = 1000;

    /**
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $pageNumbers
     * @return array{found: int, added: int, already: int, unreadable: int, account_checked: bool, problems: list<string>}
     */
    public function handle(ExtensionToken $token, string $accountId, array $rows, array $pageNumbers, ?string $pageHost): array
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

        $parsed = StatementParser::parse($rows, $mapping);
        $checked = self::accountShown($account, $pageNumbers);
        $added = 0;
        $already = 0;
        $seen = [];

        foreach ($parsed['lines'] as $line) {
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
            ->where('status', AccountStatus::Active);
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
