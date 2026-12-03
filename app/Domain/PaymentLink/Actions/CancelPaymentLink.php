<?php

namespace App\Domain\PaymentLink\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentLink\Models\PaymentLink;
use App\Domain\Transaction\Actions\ClosePayin;
use App\Domain\Transaction\Enums\PayinStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The partner cancels a link the customer has not used yet (client answer
 * 2026-12-02). A deposit link's pay-in becomes `cancelled` (only while
 * unpaid); a withdrawal link is closed before any details are sent.
 */
class CancelPaymentLink
{
    public function __construct(private ClosePayin $close) {}

    public function handle(User $actor, PaymentLink $link): void
    {
        DB::transaction(function () use ($actor, $link) {
            /** @var PaymentLink $locked */
            $locked = PaymentLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();

            $done = $locked->direction === 'payin'
                ? $locked->transaction !== null && ! $locked->transaction->expires_at?->isPast() && $this->close->handle($locked->transaction, PayinStatus::Cancelled, 'user', $actor->id, __('Cancelled by the partner.'))
                : $locked->isOpen();

            if (! $done) {
                throw ValidationException::withMessages(['link' => __('This link can’t be cancelled: it has already been used or has expired.')]);
            }

            $locked->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id])->save();

            AuditLog::record('payment_link.cancelled', $locked, ['status' => 'open'], ['status' => 'cancelled'], $actor);
        });
    }
}
