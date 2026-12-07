<?php

namespace App\Domain\PaymentAccount\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pause an active account for a few minutes (client request 2026-12-07,
 * UX-73). Used when an account gets too many payments at once: new
 * customers are not sent to it, but it stays active, so the branch can
 * still type its money in Manual Entry. It takes customers again by itself
 * when the time ends. Payments already shown to customers are not touched.
 */
class PauseAccount
{
    /** Minutes a branch or Admin may choose. */
    public const MINUTES = [5, 10, 15, 30];

    /** "Add 10 min" adds this much. */
    public const EXTEND_MINUTES = 10;

    /** A pause never reaches further than this from now: for longer, turn the account off. */
    public const MAX_MINUTES = 60;

    public function pause(User $actor, PaymentAccount $account, int $minutes): PaymentAccount
    {
        if (! in_array($minutes, self::MINUTES, true)) {
            throw ValidationException::withMessages(['minutes' => __('Choose 5, 10, 15 or 30 minutes.')]);
        }

        $this->ensureActive($account);

        if ($account->isPaused()) {
            throw ValidationException::withMessages(['minutes' => __('This account is already paused. Use “Add 10 min” for more time.')]);
        }

        return $this->save($actor, $account, now()->addMinutes($minutes), 'payment_account.paused', $minutes);
    }

    public function extend(User $actor, PaymentAccount $account): PaymentAccount
    {
        $this->ensureActive($account);

        if (! $account->isPaused()) {
            throw ValidationException::withMessages(['minutes' => __('This account is not paused.')]);
        }

        $until = $account->paused_until->copy()->addMinutes(self::EXTEND_MINUTES);

        if ($until->gt(now()->addMinutes(self::MAX_MINUTES))) {
            throw ValidationException::withMessages(['minutes' => __('A pause can be at most :max minutes from now. For a longer break, turn the account off.', ['max' => self::MAX_MINUTES])]);
        }

        return $this->save($actor, $account, $until, 'payment_account.pause_extended', self::EXTEND_MINUTES);
    }

    public function resume(User $actor, PaymentAccount $account): PaymentAccount
    {
        if (! $account->isPaused()) {
            throw ValidationException::withMessages(['minutes' => __('This account is not paused.')]);
        }

        return $this->save($actor, $account, null, 'payment_account.resumed', null);
    }

    private function ensureActive(PaymentAccount $account): void
    {
        if ($account->status !== AccountStatus::Active) {
            throw ValidationException::withMessages(['minutes' => __('Only an active account can be paused.')]);
        }
    }

    private function save(User $actor, PaymentAccount $account, mixed $until, string $event, ?int $minutes): PaymentAccount
    {
        DB::transaction(function () use ($actor, $account, $until, $event, $minutes) {
            $old = $account->paused_until?->toIso8601String();
            $account->forceFill(['paused_until' => $until])->save();

            AuditLog::record($event, $account, ['paused_until' => $old], array_filter([
                'paused_until' => $account->paused_until?->toIso8601String(),
                'minutes' => $minutes,
            ]), $actor);
        });

        return $account;
    }
}
