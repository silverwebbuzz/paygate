<?php

namespace App\Http\Shared\Transactions;

use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Payout\Models\PayoutPayment;
use App\Domain\Reporting\ReportWriter;
use App\Domain\Transaction\Models\Transaction;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Deposit / Withdrawal list as an Excel or CSV file. Same rule as
 * TransactionPresenter on who sees what: partners never get the branch, the
 * account or who decided, and nobody gets fees, commission or margin here
 * (those are in Reports).
 */
class TransactionExport
{
    private const CHUNK = 500;

    private const SECONDS = 300;

    private const RELATIONS = ['partner', 'branch', 'paymentAccount', 'customer', 'beneficiary', 'decider', 'currentChargeback', 'payoutPayments.approvedReturn'];

    /** Same words as the status pill (resources/js/lib/status.ts). */
    private const STATUSES = [
        'created' => 'Created', 'awaiting_payment' => 'Awaiting payment', 'payment_submitted' => 'Pending', 'payment_detected' => 'Detected',
        'under_review' => 'Payment hold', 'success' => 'Success', 'rejected' => 'Declined', 'expired' => 'Expired',
        'assigned' => 'Assigned', 'processing' => 'Processing', 'failed' => 'Failed', 'returned' => 'Returned',
    ];

    private const METHODS = ['upi' => 'UPI', 'qr' => 'QR code', 'upi_intent' => 'UPI app', 'bank_transfer' => 'Bank transfer'];

    /** @var array<string, string> Account names already worked out (UPI ids are encrypted). */
    private array $accounts = [];

    private DateTimeZone $utc;

    private DateTimeZone $zone;

    public function __construct(private ReportWriter $writer)
    {
        $this->utc = new DateTimeZone('UTC');
        $this->zone = new DateTimeZone((string) config('app.business_timezone'));
    }

    /**
     * Writes a temporary file; the caller sends and deletes it.
     *
     * @param  Builder<Transaction>  $query  filtered and ordered
     * @param  bool  $reversals  chargebacks / returns are open to this viewer
     * @return array{0: string, 1: int} the path and the rows written
     */
    public function write(Builder $query, string $direction, User $viewer, bool $reversals, string $format): array
    {
        // A long period can take longer than PHP's usual 30 seconds.
        set_time_limit(self::SECONDS);
        self::prune();
        File::ensureDirectoryExists(self::folder());
        $path = self::folder().'/'.Str::uuid()->toString().'.'.$format;

        try {
            return [$path, $this->writer->writeRows($this->columns($direction, $viewer->type, $reversals), $this->rows($query, $viewer->type), $format, $path)];
        } catch (Throwable $exception) {
            File::delete($path);

            throw $exception;
        }
    }

    /**
     * Files left behind when someone closed the page during a download.
     */
    private static function prune(): void
    {
        foreach (File::glob(self::folder().'/*') as $path) {
            // Another download may have just sent and deleted it.
            if ((int) @filemtime($path) < time() - 3600) {
                File::delete($path);
            }
        }
    }

    private static function folder(): string
    {
        return storage_path('app/private/exports/lists');
    }

    /**
     * Plain date functions, not Carbon: this runs twice for every row.
     */
    private function time(?string $value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable($value, $this->utc))->setTimezone($this->zone)->format('Y-m-d H:i:s');
    }

    /**
     * @return list<array{key: string, label: string, type: string}>
     */
    private function columns(string $direction, UserType $type, bool $reversals): array
    {
        $payout = $direction === 'payout';
        $partner = $type === UserType::Partner;
        $column = fn (string $key, string $label, string $as = 'text') => ['key' => $key, 'label' => $label, 'type' => $as];

        return array_values(array_filter([
            $column('reference', 'Transaction'),
            $column('order_id', 'Order id'),
            $partner ? null : $column('partner', 'Partner'),
            $type === UserType::Admin ? $column('branch', 'Branch') : null,
            $column('customer_id', 'Customer id'),
            $column('customer_name', 'Customer name'),
            $column('customer_mobile', 'Customer mobile'),
            $payout ? $column('beneficiary', 'Beneficiary') : null,
            $payout ? $column('beneficiary_account', 'Beneficiary account') : null,
            $column('amount', 'Amount', 'money'),
            $payout ? $column('paid_amount', 'Paid amount', 'money') : $column('order_amount', 'Ordered amount', 'money'),
            $column('method', 'Method'),
            $partner ? null : $column('account', 'Bank / UPI account'),
            $payout ? null : $column('customer_utr', 'Customer UTR'),
            $column('bank_utr', $payout ? 'UTR' : 'Bank UTR'),
            $column('status', 'Status'),
            $column('reason', 'Reason / note'),
            $column('created_at', 'Created'),
            $column('decided_at', $payout ? 'Paid / failed' : 'Decided'),
            $partner ? null : $column('decided_by', 'Decided by'),
            $reversals && ! $payout ? $column('chargeback_status', 'Chargeback') : null,
            $reversals && ! $payout ? $column('chargeback_amount', 'Chargeback amount', 'money') : null,
            $reversals && $payout ? $column('returned_amount', 'Returned amount', 'money') : null,
        ]));
    }

    /**
     * The ids first, then the rows in small groups: a deposit decided while
     * the file is written is never skipped or listed twice.
     *
     * @param  Builder<Transaction>  $query
     * @return iterable<array<string, mixed>>
     */
    private function rows(Builder $query, UserType $type): iterable
    {
        foreach ($query->toBase()->pluck('transactions.id')->chunk(self::CHUNK) as $ids) {
            $found = Transaction::query()->with(self::RELATIONS)->whereKey($ids->all())->get()->keyBy('id');

            foreach ($ids as $id) {
                if ($found->has($id)) {
                    yield $this->row($found->get($id), $type);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Transaction $txn, UserType $type): array
    {
        $payout = $txn->direction === 'payout';
        $chargeback = $txn->chargeback_status === null ? null : $txn->currentChargeback;

        // Partners see an approved chargeback only.
        if ($type === UserType::Partner && $chargeback?->status !== 'approved') {
            $chargeback = null;
        }

        return [
            'reference' => $txn->reference,
            'order_id' => $txn->partner_transaction_id,
            'partner' => $txn->partner->name,
            'branch' => $txn->branch?->name,
            'customer_id' => $txn->customer?->external_id,
            'customer_name' => $txn->customer?->name,
            'customer_mobile' => $txn->customer?->mobile,
            'beneficiary' => $txn->beneficiary?->account_holder_name,
            'beneficiary_account' => $txn->beneficiary?->full(),
            'amount' => $txn->amount,
            'paid_amount' => $payout ? (int) $txn->payoutPayments->sum('amount') : null,
            'order_amount' => $txn->order_amount ?? $txn->amount,
            'method' => self::METHODS[$txn->method] ?? $txn->method,
            'account' => $txn->paymentAccount === null ? null : $this->accounts[$txn->paymentAccount->id] ??= (string) ($txn->paymentAccount->bank_name ?? $txn->paymentAccount->maskedUpiId()),
            'customer_utr' => $txn->customer_utr_normalized,
            // A payout paid in parts has one UTR per transfer.
            'bank_utr' => $payout && $txn->payoutPayments->isNotEmpty()
                ? $txn->payoutPayments->map(fn (PayoutPayment $part) => $part->utr_normalized)->filter()->implode(', ')
                : $txn->bank_utr_normalized,
            'status' => self::STATUSES[$txn->status] ?? Str::headline($txn->status),
            'reason' => implode(' — ', array_filter([
                $txn->status_reason_code === null ? null : str_replace('_', ' ', $txn->status_reason_code),
                $txn->status_note,
            ])),
            'created_at' => $this->time($txn->getRawOriginal('created_at')),
            'decided_at' => $this->time($txn->getRawOriginal('decided_at')),
            'decided_by' => $txn->decider?->name,
            'chargeback_status' => $chargeback === null ? null : Str::headline($chargeback->status),
            'chargeback_amount' => $chargeback?->amount,
            'returned_amount' => $payout ? (int) $txn->payoutPayments->sum(fn (PayoutPayment $part) => $part->approvedReturn->amount ?? 0) : null,
        ];
    }
}
