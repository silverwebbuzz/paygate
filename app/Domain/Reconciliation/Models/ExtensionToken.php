<?php

namespace App\Domain\Reconciliation\Models;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The statement Chrome extension's key for one branch (UX-82). Only the
 * SHA-256 of the token is kept. It works while it is not revoked, not
 * expired, and its branch is not suspended / offboarded.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $token_hash
 * @property string $last4
 * @property string $created_by
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $revoked_at
 * @property string|null $revoked_by
 * @property CarbonInterface|null $last_used_at
 * @property string|null $last_used_ip
 * @property CarbonInterface $created_at
 * @property-read Branch $branch
 * @property-read User $creator
 */
class ExtensionToken extends Model
{
    use HasUuids;

    /** Every token starts with this, so a pasted one is easy to recognise. */
    public const PREFIX = 'a27x_';

    public const VALID_DAYS = 30;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', trim($plain));
    }

    /**
     * @param  Builder<ExtensionToken>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture() && ! $this->branch->isStopped();
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
