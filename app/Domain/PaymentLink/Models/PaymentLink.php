<?php

namespace App\Domain\PaymentLink\Models;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Partner\Models\Partner;
use App\Domain\Transaction\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment link an offline partner made in the partner portal and sends
 * to its customer by hand (client request 2026-12-02).
 *
 * Deposit link: the pay-in is made with the link, and the link is the
 * pay-in's normal payment page. Withdrawal link: our own page where the
 * customer enters bank or UPI details; sending them makes the payout.
 *
 * Time: the link stays open `link_ttl_minutes` after it is made; once the
 * customer opens it, they have the partner's `session_ttl_minutes` (but
 * never past the first deadline).
 *
 * @property string $id
 * @property string $reference
 * @property string $partner_id
 * @property string $direction payin / payout
 * @property string $customer_name
 * @property string|null $customer_mobile
 * @property int $amount
 * @property string $status open / used / cancelled (withdrawal links)
 * @property string|null $token_hash
 * @property string|null $transaction_id
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $opened_at
 * @property CarbonInterface|null $used_at
 * @property string $created_by
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancelled_by
 * @property CarbonInterface $created_at
 * @property-read Partner $partner
 * @property-read Transaction|null $transaction
 * @property-read User $creator
 */
class PaymentLink extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'opened_at' => 'datetime',
            'used_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public static function newReference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $random = '';

        for ($i = 0; $i < 8; $i++) {
            $random .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'PL'.now(config('app.business_timezone'))->format('ymd').$random;
    }

    /**
     * Withdrawal links: the URL token, an HMAC of the id under APP_KEY (only
     * its SHA-256 is stored), as for payment pages.
     */
    public static function tokenFor(string $id): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'payment-link:'.$id, (string) config('app.key'), true)), '+/', '-_'), '=');
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return self::query()->where('token_hash', self::hashToken($token))->first();
    }

    /**
     * The link the partner sends: the pay-in's payment page, or our
     * withdrawal details page.
     */
    public function url(): ?string
    {
        if ($this->direction === 'payin') {
            return $this->transaction?->session?->url();
        }

        return route('pay.withdraw.show', ['token' => self::tokenFor($this->id)]);
    }

    /**
     * A withdrawal link the customer can still fill in.
     */
    public function isOpen(): bool
    {
        return $this->direction === 'payout' && $this->status === 'open' && $this->expires_at->isFuture();
    }

    /**
     * What the partner sees in "My links": open, submitted (paid, being
     * checked / details sent, being paid), paid, expired, cancelled, rejected,
     * failed…
     */
    public function state(): string
    {
        $transaction = $this->transaction;

        if ($this->direction === 'payin') {
            return match ($transaction?->status) {
                'created', 'awaiting_payment' => $transaction->expires_at?->isPast() ? 'expired' : 'open',
                'payment_submitted', 'payment_detected', 'under_review' => 'submitted',
                'success' => 'paid',
                null => 'open',
                default => $transaction->status,
            };
        }

        if ($this->status === 'cancelled') {
            return 'cancelled';
        }

        if ($transaction === null) {
            return $this->expires_at->isPast() ? 'expired' : 'open';
        }

        return match ($transaction->status) {
            'assigned', 'processing', 'created', 'validated' => 'submitted',
            'success' => 'paid',
            default => $transaction->status,
        };
    }

    /**
     * The customer opened the link: from now they have the partner's
     * payment time (never more than the link had left).
     */
    public static function shortenOnOpen(CarbonInterface $expiresAt, int $sessionMinutes): CarbonInterface
    {
        $limit = now()->addMinutes($sessionMinutes);

        return $expiresAt->lessThan($limit) ? $expiresAt : $limit;
    }

    /**
     * @return BelongsTo<Partner, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
