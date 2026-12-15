<?php

namespace App\Domain\PaymentAccount\Actions;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Notification\AlertDispatcher;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountType;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Support\Crypto\BlindIndex;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds or edits a branch's bank / UPI account.
 *
 * - Numbers are stored encrypted with a blind index (uniqueness across all
 *   branches) and last-4 digits for display. The activity log keeps the
 *   readable account number and UPI ID when they change; the ciphertext
 *   and blind index are not logged.
 * - A new account goes straight to Admin for verification.
 * - Changing the details customers pay to (bank holder name, bank, IFSC,
 *   account number, UPI ID, UPI name) sends a verified account back for
 *   verification. The bank side and the UPI side each carry their own name.
 * - Per-transaction limits must sit inside the branch's deposit limits.
 * - A deleted account cannot be edited, and its numbers may be added again.
 * - The account type (Only Bank / Only UPI / Both) is chosen when it is
 *   added and never changes (UX-81). A new account has every method of its
 *   type on; on edit a "Both" account keeps its two switches, while a
 *   single-type account never gets the other method.
 */
class SavePaymentAccount
{
    /** Changing any of these needs a new verification. */
    private const VERIFIED_DETAILS = [
        'account_holder_name', 'is_bank_enabled', 'bank_name', 'ifsc', 'account_number_hash',
        'is_upi_enabled', 'upi_id_hash', 'upi_display_name', 'upi_code',
    ];

    /**
     * @param  array<string, mixed>  $data  columns plus plain `account_number` / `upi_id`
     *                                      (null on edit = unchanged); `account_type`
     *                                      is read on add only (default: from the switches)
     */
    public function handle(User $actor, Branch $branch, ?PaymentAccount $account, array $data): PaymentAccount
    {
        if ($account?->isDeleted()) {
            throw ValidationException::withMessages(['label' => __('A deleted account cannot be edited.')]);
        }

        $account ??= new PaymentAccount(['branch_id' => $branch->id, 'created_by' => $actor->id]);
        $isNew = ! $account->exists;

        $type = $isNew ? self::type($data) : $account->account_type;
        unset($data['account_type']);

        $accountNumber = $type->hasBank() ? self::normaliseAccountNumber($data['account_number'] ?? null) : null;
        $upiId = $type->hasUpi() ? self::normaliseUpiId($data['upi_id'] ?? null) : null;
        $previousNumber = $isNew ? null : $account->account_number_encrypted;
        $previousUpi = $isNew ? null : $account->upi_id_encrypted;
        unset($data['account_number'], $data['upi_id']);

        $account->fill($data);
        $account->account_type = $type;

        // A new account has every method of its type on; a single-type
        // account never has the other one.
        $account->is_bank_enabled = $type->hasBank() && ($isNew || (bool) $account->is_bank_enabled);
        $account->is_upi_enabled = $type->hasUpi() && ($isNew || (bool) $account->is_upi_enabled);
        $account->ifsc = $account->ifsc === null ? null : strtoupper($account->ifsc);

        if ($accountNumber !== null) {
            $account->account_number_encrypted = $accountNumber;
            $account->account_number_hash = BlindIndex::of('bank_account', $accountNumber);
            $account->account_number_last4 = substr($accountNumber, -4);
        }

        if ($upiId !== null) {
            $account->upi_id_encrypted = $upiId;
            $account->upi_id_hash = BlindIndex::of('upi_id', $upiId);
            $account->upi_id_last4 = substr(explode('@', $upiId)[0], -4);
        }

        if (! $account->is_upi_enabled) {
            $account->is_qr_enabled = false;
        }

        $this->ensureComplete($account);
        $this->ensureUnique($account);
        $this->ensureInsideBranchLimits($account, $branch);

        $needsVerification = $isNew || $account->isDirty(self::VERIFIED_DETAILS) || $account->verification === AccountVerification::Unverified;

        if ($needsVerification) {
            $account->verification = AccountVerification::Pending;
            $account->status = AccountStatus::Inactive;
            $account->verified_at = null;
            $account->verified_by = null;
            $account->rejected_reason = null;
        }

        $changed = array_keys($account->getDirty());

        if (! $isNew && $changed === []) {
            return $account;
        }

        $old = $isNew ? [] : $this->safe(array_intersect_key($account->getOriginal(), array_flip($changed)));
        $new = $this->safe($account->only($changed));
        $this->rememberReadableNumber($old, $new, 'account_number', $previousNumber, $accountNumber, $isNew);
        $this->rememberReadableNumber($old, $new, 'upi_id', $previousUpi, $upiId, $isNew);

        DB::transaction(function () use ($actor, $account, $isNew, $changed, $old, $new) {
            $account->save();

            AuditLog::record($isNew ? 'payment_account.created' : 'payment_account.updated', $account, $old, $new, $actor);

            if (in_array('verification', $changed, true) || $isNew) {
                app(AlertDispatcher::class)->accountSaved($account);
            }
        });

        return $account;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function type(array $data): AccountType
    {
        $type = $data['account_type'] ?? null;

        if ($type instanceof AccountType) {
            return $type;
        }

        return is_string($type) && AccountType::tryFrom($type) !== null
            ? AccountType::from($type)
            : AccountType::fromSwitches((bool) ($data['is_bank_enabled'] ?? false), (bool) ($data['is_upi_enabled'] ?? false));
    }

    public static function normaliseAccountNumber(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return preg_replace('/[\s-]+/', '', $value) ?? $value;
    }

    public static function normaliseUpiId(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? strtolower(trim($value)) : null;
    }

    private function ensureComplete(PaymentAccount $account): void
    {
        if (! $account->is_bank_enabled && ! $account->is_upi_enabled) {
            throw ValidationException::withMessages(['is_bank_enabled' => __('Enable bank transfer, UPI or both.')]);
        }

        if ($account->is_bank_enabled && blank($account->account_holder_name)) {
            throw ValidationException::withMessages(['account_holder_name' => __('Enter the name on the bank account.')]);
        }

        if ($account->is_upi_enabled && blank($account->upi_display_name)) {
            throw ValidationException::withMessages(['upi_display_name' => __('Enter the name on the UPI ID.')]);
        }

        if ($account->is_bank_enabled && ($account->account_number_hash === null || $account->ifsc === null || $account->bank_name === null)) {
            throw ValidationException::withMessages(['account_number' => __('Bank name, IFSC and account number are needed for bank transfers.')]);
        }

        if ($account->is_upi_enabled && $account->upi_id_hash === null) {
            throw ValidationException::withMessages(['upi_id' => __('Enter the UPI ID.')]);
        }
    }

    private function ensureUnique(PaymentAccount $account): void
    {
        $others = PaymentAccount::query()->notDeleted()->when($account->exists, fn ($query) => $query->whereKeyNot($account->id));

        if ($account->is_bank_enabled && (clone $others)->where(['account_number_hash' => $account->account_number_hash, 'ifsc' => $account->ifsc])->exists()) {
            throw ValidationException::withMessages(['account_number' => __('This bank account is already registered.')]);
        }

        if ($account->upi_id_hash !== null && (clone $others)->where('upi_id_hash', $account->upi_id_hash)->exists()) {
            throw ValidationException::withMessages(['upi_id' => __('This UPI ID is already registered.')]);
        }
    }

    private function ensureInsideBranchLimits(PaymentAccount $account, Branch $branch): void
    {
        if ($account->min_amount !== null && $account->max_amount !== null && $account->min_amount > $account->max_amount) {
            throw ValidationException::withMessages(['max_amount' => __('The maximum must be at least the minimum.')]);
        }

        if ($branch->deposit_min_amount !== null && $account->min_amount !== null && $account->min_amount < $branch->deposit_min_amount) {
            throw ValidationException::withMessages(['min_amount' => __('Below the branch minimum of ₹:amount.', ['amount' => Money::format($branch->deposit_min_amount)])]);
        }

        if ($branch->deposit_max_amount !== null && $account->max_amount !== null && $account->max_amount > $branch->deposit_max_amount) {
            throw ValidationException::withMessages(['max_amount' => __('Above the branch maximum of ₹:amount.', ['amount' => Money::format($branch->deposit_max_amount)])]);
        }
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function rememberReadableNumber(array &$old, array &$new, string $key, ?string $previous, ?string $current, bool $isNew): void
    {
        if ($current === null || (! $isNew && $previous === $current)) {
            return;
        }

        if (! $isNew) {
            $old[$key] = $previous;
        }

        $new[$key] = $current;
        unset($old[$key.'_last4'], $new[$key.'_last4']);
    }

    /**
     * Audit values without the ciphertext and blind index.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function safe(array $values): array
    {
        unset($values['account_number_encrypted'], $values['upi_id_encrypted'], $values['account_number_hash'], $values['upi_id_hash']);

        foreach ($values as $key => $value) {
            if ($value instanceof \BackedEnum) {
                $values[$key] = $value->value;
            }
        }

        return $values;
    }
}
