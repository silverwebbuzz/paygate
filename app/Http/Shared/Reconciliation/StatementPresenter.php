<?php

namespace App\Http\Shared\Reconciliation;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Actions\DeleteStatementEntry;
use App\Domain\Reconciliation\Enums\CaseType;
use App\Domain\Reconciliation\Models\ReconciliationCase;
use App\Domain\Reconciliation\Models\StatementEntry;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Shared\Transactions\TransactionController;
use App\Http\Shared\Transactions\TransactionPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Statement lines and reconciliation cases as the Admin and branch portals
 * show them (design: Manual A/C Statement table and drawer).
 */
class StatementPresenter
{
    /** Relations entry() reads; eager-load them for lists. */
    public const WITH = ['paymentAccount', 'branch', 'creator', 'import.file', 'import.importer', 'transaction.branch', 'transaction.decider', 'transaction.partner', 'cases.transaction.branch'];

    /** @var array<string, Collection<int, PaymentAccount>> */
    private array $branchAccounts = [];

    public function __construct(private TransactionPresenter $transactions) {}

    /**
     * @return array<string, mixed>
     */
    public function entry(StatementEntry $entry, User $viewer): array
    {
        $txn = $entry->transaction;
        $case = $entry->cases->last();
        $pointsAt = $txn ?? $case?->transaction;

        return [
            'id' => $entry->id,
            'value_date' => $entry->value_date->toDateString(),
            'direction' => $entry->entry_direction,
            'amount' => $entry->amount,
            'utr' => $entry->utr_normalized,
            'description' => $entry->description,
            'status' => $entry->status,
            'display' => match ($entry->status) {
                'matched' => $txn?->status === 'under_review' ? 'hold' : 'pending',
                'reconciled' => 'approved',
                'ignored' => 'ignored',
                default => 'unsettled',
            },
            'account' => $this->account($entry->paymentAccount),
            'branch' => ['code' => $entry->branch->code, 'name' => $entry->branch->name],
            'source' => $entry->import_id === null ? 'manual' : 'import',
            'entered_by' => $entry->import_id === null ? $entry->creator?->name : $entry->import?->importer?->name,
            'file' => $entry->import?->file?->original_name,
            'created_at' => $entry->created_at->toIso8601String(),
            'matched_at' => $entry->matched_at?->toIso8601String(),
            'transaction' => $pointsAt === null ? null : $this->transaction($pointsAt, $viewer),
            'linked' => $txn !== null,
            // Design "branch match": the bank line's branch vs the branch of
            // the transaction it is linked to (or its case points at).
            'branch_match' => match (true) {
                $pointsAt === null => 'none',
                $pointsAt->branch_id === $entry->branch_id => 'matched',
                default => 'mismatch',
            },
            'case' => $case === null ? null : $this->caseSummary($case),
            // Admin may delete a wrong Unsettled line (client request 2026-12-04).
            'deletable' => $viewer->isType(UserType::Admin) && $viewer->can('reconciliation.resolve')
                && in_array($entry->status, DeleteStatementEntry::DELETABLE, true)
                && DeleteStatementEntry::deletable($entry),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function caseRow(ReconciliationCase $case, User $viewer): array
    {
        return [
            ...$this->caseSummary($case),
            'branch' => ['code' => $case->branch->code, 'name' => $case->branch->name],
            'entry' => $case->entry === null ? null : $this->entry($case->entry, $viewer),
            'resolved_by' => $case->resolver->name ?? ($case->resolved_at !== null ? 'System' : null),
            'resolved_at' => $case->resolved_at?->toIso8601String(),
            'created_at' => $case->created_at?->toIso8601String(),
            'can' => [
                'resolve' => $case->isOpen() && $viewer->can('reconciliation.resolve'),
                'approve_late' => $case->isOpen() && $viewer->isType(UserType::Admin) && $viewer->can('reconciliation.resolve') && $viewer->can('payins.approve'),
            ],
            // "Wrong branch": the waiting deposit Admin can move to this line's account.
            'move' => $this->movable($case, $viewer),
            // A typed line under the wrong account: the branch's other accounts it can move to.
            'move_line' => $this->lineAccounts($case, $viewer),
        ];
    }

    /**
     * @return list<array{id: string, label: string, bank: ?string, last4: ?string, upi: ?string}>
     */
    private function lineAccounts(ReconciliationCase $case, User $viewer): array
    {
        $entry = $case->entry;

        if (! $case->isOpen() || $entry === null || $entry->import_id !== null || $entry->transaction_id !== null || ! $viewer->can('reconciliation.resolve')) {
            return [];
        }

        // One query per branch, not per row of the list.
        $accounts = $this->branchAccounts[$entry->branch_id] ??= PaymentAccount::query()
            ->where('branch_id', $entry->branch_id)
            ->orderBy('label')
            ->get();

        return $accounts
            ->where('id', '!=', $entry->payment_account_id)
            ->map(fn (PaymentAccount $account) => [
                'id' => $account->id,
                'label' => $account->label,
                'bank' => $account->is_bank_enabled ? $account->bank_name : null,
                'last4' => $account->is_bank_enabled ? $account->account_number_last4 : null,
                'upi' => $account->is_upi_enabled ? $account->maskedUpiId() : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{reference: string, amount: int, status: string, branch: ?string}|null
     */
    private function movable(ReconciliationCase $case, User $viewer): ?array
    {
        $txn = $case->transaction;

        if (! $case->isOpen() || ! in_array($case->type, [CaseType::WrongBranch, CaseType::WrongAccount], true) || $txn === null || ! $txn->isPayin()
            || ! in_array($txn->status, ['payment_submitted', 'payment_detected', 'under_review'], true)
            || ! $viewer->isType(UserType::Admin) || ! $viewer->can('reconciliation.resolve') || ! $viewer->can('payins.approve')) {
            return null;
        }

        return ['reference' => $txn->reference, 'amount' => $txn->amount, 'status' => $txn->status, 'branch' => $txn->branch?->name];
    }

    /**
     * What the statement line drawer adds: its cases and audit trail.
     *
     * @return array<string, mixed>
     */
    public function entryDetail(StatementEntry $entry, User $viewer): array
    {
        return [
            'id' => $entry->id,
            'transaction' => $entry->transaction === null ? null : $this->transactions->row($entry->transaction, $viewer),
            'cases' => $entry->cases->map(fn (ReconciliationCase $case) => [
                ...$this->caseSummary($case),
                'resolved_by' => $case->resolver->name ?? ($case->resolved_at !== null ? 'System' : null),
                'resolved_at' => $case->resolved_at?->toIso8601String(),
                'created_at' => $case->created_at?->toIso8601String(),
            ])->values()->all(),
            'audit' => AuditLog::query()
                ->where(fn ($query) => $query
                    ->where(['subject_type' => 'statement_entry', 'subject_id' => $entry->id])
                    ->orWhere(fn ($query) => $query->where('subject_type', 'reconciliation_case')->whereIn('subject_id', $entry->cases->pluck('id'))))
                ->with('actor')
                ->orderBy('created_at')
                ->get()
                ->map(fn (AuditLog $log) => [
                    'action' => $log->action,
                    'actor' => $log->actor->name ?? 'System',
                    'new' => $log->new_values,
                    'at' => $log->created_at->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * Transactions a person could link a case's bank line to: same account
     * (deposits) or branch (payouts), exact amount, around the line's date,
     * not linked elsewhere. A payout counts while one of its transfers has
     * no bank line; its amount is that transfer's. `$reference` finds one by
     * our id, order id or UTR instead.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(ReconciliationCase $case, User $viewer, ?string $reference = null): array
    {
        $entry = $case->entry;

        if ($entry === null || ! $case->isOpen()) {
            return [];
        }

        $credit = $entry->isCredit();
        $from = CarbonImmutable::parse($entry->value_date->toDateString(), config('app.business_timezone'))->subDays(10)->utc();
        $to = CarbonImmutable::parse($entry->value_date->toDateString(), config('app.business_timezone'))->addDays(4)->utc();

        $finding = $reference !== null && trim($reference) !== '';

        // A payout paid in parts has one bank line per transfer, so a payout
        // is linkable while one of its transfers has no line yet: match on
        // that transfer's amount, not the payout's total.
        $freePart = fn ($query) => $query->whereDoesntHave('statementEntry');
        $freePartOfAmount = fn ($query) => $freePart($query)->where('amount', $entry->amount);

        $query = TransactionController::scoped($viewer)
            ->with(['partner', 'branch', 'customer'])
            ->where('direction', $credit ? 'payin' : 'payout')
            ->where($credit ? 'payment_account_id' : 'branch_id', $credit ? $entry->payment_account_id : $entry->branch_id)
            ->when($credit, fn ($query) => $query->whereDoesntHave('statementEntry'))
            ->when(! $credit, fn ($query) => $query
                ->whereHas('payoutPayments', $freePart)
                ->withExists(['payoutPayments as free_part_of_amount' => $freePartOfAmount]));

        if ($finding) {
            $query->where(fn ($query) => TransactionController::search($query, trim($reference)));
        } elseif ($credit && $entry->utr_normalized !== null) {
            // A line with a UTR belongs only to the deposit with that UTR
            // (client report 2026-11-17: other deposits of the same amount
            // were offered); the amount is shown, and must match to link.
            $utr = $entry->utr_normalized;
            $query->where(fn ($query) => $query->where('customer_utr_normalized', $utr)->orWhere('bank_utr_normalized', $utr)
                ->when($case->transaction_id !== null, fn ($query) => $query->orWhere('transactions.id', $case->transaction_id)))
                ->whereIn('status', ['payment_submitted', 'payment_detected', 'under_review', 'success', 'rejected', 'expired']);
        } elseif ($credit) {
            // No UTR on the line (e.g. a cash deposit): same amount, around its date.
            $query->where(fn ($query) => $query->where('amount', $entry->amount)->when($case->transaction_id !== null, fn ($query) => $query->orWhere('transactions.id', $case->transaction_id)))
                ->whereIn('status', ['payment_submitted', 'payment_detected', 'under_review', 'success', 'rejected', 'expired'])
                ->whereBetween('created_at', [$from, $to]);
        } else {
            $query->where(fn ($query) => $query
                ->whereHas('payoutPayments', fn ($parts) => $freePartOfAmount($parts)->whereBetween('paid_at', [$from, $to]))
                ->when($case->transaction_id !== null, fn ($query) => $query->orWhere('transactions.id', $case->transaction_id)));
        }

        return array_values($query->orderByDesc('created_at')->limit(20)->get()
            ->map(fn (Transaction $txn) => [
                ...$this->transaction($txn, $viewer),
                'late' => $credit && in_array($txn->status, ['rejected', 'expired'], true),
                'same_amount' => $credit ? $txn->amount === $entry->amount : (bool) $txn->getAttribute('free_part_of_amount'),
            ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function caseSummary(ReconciliationCase $case): array
    {
        return [
            'id' => $case->id,
            'reference' => $case->reference,
            'type' => $case->type->value,
            'type_label' => $case->type->label(),
            'status' => $case->status,
            'resolution' => $case->resolution?->value,
            'resolution_label' => $case->resolution?->label(),
            'notes' => $case->notes,
            'late' => $case->type === CaseType::LatePayment,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transaction(Transaction $txn, User $viewer): array
    {
        return [
            'id' => $txn->id,
            'reference' => $txn->reference,
            'direction' => $txn->direction,
            'amount' => $txn->amount,
            'status' => $txn->status,
            'partner' => $txn->partner->name,
            'branch' => $txn->branch?->name,
            // The account the money was meant for: a line typed under another
            // account of the branch can be moved there (branch "Match").
            'account_id' => $txn->payment_account_id,
            'customer_utr' => $txn->customer_utr_normalized,
            'bank_utr' => $txn->bank_utr_normalized,
            'decided_by' => $txn->decider?->name,
            'created_at' => $txn->created_at?->toIso8601String(),
            'submitted_at' => $txn->submitted_at?->toIso8601String(),
            'decided_at' => $txn->decided_at?->toIso8601String(),
            'can_decide' => $viewer->can('decide', $txn),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function account(PaymentAccount $account): array
    {
        return [
            'id' => $account->id,
            'label' => $account->label,
            'bank' => $account->bank_name,
            'number' => $account->maskedAccountNumber(),
            'upi' => $account->maskedUpiId(),
        ];
    }
}
