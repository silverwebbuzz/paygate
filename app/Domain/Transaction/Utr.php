<?php

namespace App\Domain\Transaction;

use App\Domain\Payout\Models\PayoutPayment;
use App\Domain\Settlement\Models\SettlementPayment;
use App\Domain\Transaction\Models\Transaction;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A UTR is issued once, for one bank transfer: it can belong to one
 * transaction only, across pay-ins and payouts (decided 2026-10-19).
 *
 * - A bank UTR (approved deposit, paid payout) holds it for good, unless the
 *   transaction was declined / expired / cancelled / failed (no money moved
 *   under it). Chargebacks, refunds and returns keep it.
 * - A customer's UTR holds it while the deposit waits for the branch.
 * - A payout payment (one transfer of a payout paid in parts) holds it.
 * - A settlement payment's bank reference (platform ⇄ branch / partner)
 *   holds it too.
 *
 * Backed by partial unique indexes (transactions_unique_bank_utr,
 * transactions_unique_claimed_utr) for two people saving at the same moment.
 */
final class Utr
{
    /** UPI / IMPS / QR: numbers only (client request 2026-11-18). */
    public const NUMBER_PATTERN = '/^[0-9]{6,22}$/';

    /**
     * NEFT (16 characters) / RTGS (22): the bank's 4-letter code, one or two
     * letters / digits (N, R, RC, CN…: banks differ), then digits, e.g.
     * HDFCN52026092812, SBINR52026092812345678, HDFCRC2026092812345678
     * (client 2026-11-18; two letters allowed after checking bank formats).
     * Also a 16-character NEFT reference of 2 letters + 14 digits, as Axis
     * Bank shows inward NEFT: IN42630652572907 (2026-12-22).
     */
    public const BANK_REFERENCE_PATTERN = '/^(?=[A-Z0-9]{16,22}$)(?:[A-Z]{4}[A-Z0-9]{1,2}[0-9]{10,17}|[A-Z]{2}[0-9]{14})$/';

    /** The rule in words, for messages. */
    public const RULE = 'A UTR is 12 digits for UPI / IMPS, or the NEFT / RTGS bank reference (16–22 characters: 4-letter bank code, then letters / digits, e.g. HDFCN52026092812; or 2 letters + 14 digits, e.g. IN42630652572907).';

    public const MESSAGE = 'Enter the 12-digit UTR, or the NEFT / RTGS reference from your bank statement (e.g. HDFCN52026092812). Other letters or text are not accepted.';

    /**
     * Whether a normalised UTR has a valid format: numbers, or (when bank
     * references are allowed) a NEFT / RTGS reference.
     */
    public static function valid(string $normalised, bool $bankReference = true): bool
    {
        return preg_match(self::NUMBER_PATTERN, $normalised) === 1
            || ($bankReference && preg_match(self::BANK_REFERENCE_PATTERN, $normalised) === 1);
    }

    /** Statuses in which a transaction no longer holds its bank UTR. */
    public const RELEASED = ['rejected', 'expired', 'cancelled', 'failed'];

    /** Pay-in statuses in which the customer's UTR is claimed. */
    public const CLAIMING = ['payment_submitted', 'payment_detected', 'under_review'];

    /**
     * The transaction that already holds this (normalised) UTR, if any.
     */
    public static function holder(string $utr, ?string $exceptId = null): ?Transaction
    {
        $part = PayoutPayment::query()
            ->where('utr_normalized', $utr)
            ->when($exceptId !== null, fn ($query) => $query->where('transaction_id', '<>', $exceptId))
            ->with('transaction')
            ->first();

        if ($part !== null) {
            return $part->transaction;
        }

        return Transaction::query()
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('bank_utr_normalized', $utr)->whereNotIn('status', self::RELEASED))
                ->orWhere(fn ($query) => $query->where('direction', 'payin')->where('customer_utr_normalized', $utr)->whereIn('status', self::CLAIMING)))
            ->orderBy('created_at')
            ->first();
    }

    /**
     * A UTR is one bank transfer: refuse one another transaction holds.
     */
    public static function ensureFree(string $utr, ?string $transactionId, string $field = 'bank_utr'): void
    {
        $settlement = self::settlementWith($utr);

        if ($settlement !== null) {
            throw ValidationException::withMessages([$field => __('UTR :utr was already recorded as the bank reference of settlement :reference. One UTR is one bank transfer.', ['utr' => $utr, 'reference' => $settlement])]);
        }

        $holder = self::holder($utr, $transactionId);

        if ($holder !== null) {
            throw ValidationException::withMessages([$field => __('UTR :utr already belongs to :direction :reference (:status). One UTR is one bank transfer.', [
                'utr' => $utr,
                'direction' => $holder->direction === 'payout' ? __('payout') : __('deposit'),
                'reference' => $holder->reference,
                'status' => str_replace('_', ' ', $holder->status),
            ])]);
        }
    }

    /**
     * The settlement whose payment already used this bank reference, if any
     * (references are free text, so compared normalised).
     */
    public static function settlementWith(string $utr): ?string
    {
        return SettlementPayment::query()
            ->join('settlements', 'settlements.id', '=', 'settlement_payments.settlement_id')
            ->whereRaw("upper(regexp_replace(settlement_payments.external_reference, '[^A-Za-z0-9]', '', 'g')) = ?", [$utr])
            ->value('settlements.reference');
    }

    /**
     * Whether a database error is one of the UTR unique indexes.
     */
    public static function isDuplicateError(Throwable $exception): bool
    {
        return $exception instanceof QueryException
            && $exception->getCode() === '23505'
            && (str_contains($exception->getMessage(), 'transactions_unique_bank_utr') || str_contains($exception->getMessage(), 'transactions_unique_claimed_utr') || str_contains($exception->getMessage(), 'payout_payments_unique_utr'));
    }
}
