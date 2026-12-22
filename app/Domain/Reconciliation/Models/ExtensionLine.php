<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bank line the statement Chrome extension read from the branch's open
 * net-banking page (UX-82). It is NOT a statement line yet: a branch user
 * checks it, then "Approve & add" (it becomes a Manual Entry line, with the
 * usual matching and auto-approval) or "Skip" (a personal entry).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $payment_account_id
 * @property string $token_id
 * @property CarbonInterface $value_date
 * @property string $entry_direction credit / debit
 * @property int $amount paise
 * @property string $utr_normalized
 * @property string|null $description
 * @property string|null $balance
 * @property string $fingerprint
 * @property bool $account_checked the page showed this account's number
 * @property string|null $page_host
 * @property string $status pending / added / skipped
 * @property string|null $statement_entry_id
 * @property string|null $decided_by
 * @property CarbonInterface|null $decided_at
 * @property CarbonInterface $created_at
 * @property-read Branch $branch
 * @property-read PaymentAccount $paymentAccount
 * @property-read StatementEntry|null $statementEntry
 * @property-read User|null $decider
 */
class ExtensionLine extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'value_date' => 'immutable_date',
            'amount' => 'integer',
            'account_checked' => 'boolean',
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<PaymentAccount, $this>
     */
    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    /**
     * @return BelongsTo<StatementEntry, $this>
     */
    public function statementEntry(): BelongsTo
    {
        return $this->belongsTo(StatementEntry::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
