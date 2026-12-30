<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Platform\Models\StoredFile;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The bank statement file a branch uploaded for one account and one date
 * (Daily Statements, UX-87). A replaced file stays with replaced_at set.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $payment_account_id
 * @property CarbonInterface $statement_date
 * @property string|null $file_id
 * @property string $status uploaded (Admin to check) / checked / wrong
 * @property string|null $note from the branch
 * @property string $uploaded_by
 * @property string|null $checked_by
 * @property CarbonInterface|null $checked_at
 * @property string|null $wrong_reason what Admin tells the branch
 * @property CarbonInterface|null $replaced_at
 * @property CarbonInterface $created_at
 * @property-read Branch $branch
 * @property-read PaymentAccount $paymentAccount
 * @property-read StoredFile|null $file
 * @property-read User|null $uploader
 * @property-read User|null $checker
 */
class DailyStatement extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'statement_date' => 'immutable_date',
            'checked_at' => 'datetime',
            'replaced_at' => 'datetime',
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
     * @return BelongsTo<StoredFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
