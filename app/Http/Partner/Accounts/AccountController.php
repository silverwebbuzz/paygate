<?php

namespace App\Http\Partner\Accounts;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Organisation\Enums\OrganisationStatus;
use App\Domain\Partner\Models\Partner;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Http\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    /** Switched-off accounts stay on the partner's list this many days (UX-76). */
    public const DISABLED_DAYS = 7;

    public function index(Request $request): Response
    {
        Gate::authorize('accounts.view');

        /** @var User $actor */
        $actor = $request->user();
        $partner = Partner::query()->findOrFail($actor->partner_id);

        // Accounts of the branches mapped to the partner, while the branch is
        // active; active ones, and those switched off in the last 7 days with
        // a "Disabled" tag, so a customer's slip for an account switched off
        // meanwhile makes sense (client request 2026-12-07, UX-76).
        $accounts = PaymentAccount::query()
            ->whereIn('branch_id', $partner->branches()->where('branches.status', OrganisationStatus::Active)->select('branches.id'))
            ->where(fn (Builder $query) => $query
                ->where('status', AccountStatus::Active)
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', AccountStatus::Inactive)
                    ->where('inactive_since', '>=', now()->subDays(self::DISABLED_DAYS))))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [AccountStatus::Active->value])
            ->orderBy('bank_name')
            ->orderBy('account_holder_name')
            ->orderBy('id')
            ->get();

        return Inertia::render('partner/accounts', [
            'accounts' => $accounts->map(fn (PaymentAccount $account) => [
                'id' => $account->id,
                'label' => $account->label,
                'holder' => $account->account_holder_name,
                'account_type' => $account->account_type->value,
                'is_bank_enabled' => $account->is_bank_enabled,
                'bank_name' => $account->bank_name,
                'ifsc' => $account->ifsc,
                'account_number' => is_string($account->account_number_encrypted) && $account->account_number_encrypted !== ''
                    ? $account->account_number_encrypted
                    : $account->maskedAccountNumber(),
                'is_upi_enabled' => $account->is_upi_enabled,
                'upi_id' => is_string($account->upi_id_encrypted) && $account->upi_id_encrypted !== ''
                    ? $account->upi_id_encrypted
                    : $account->maskedUpiId(),
                'upi_display_name' => $account->upi_display_name,
                'upi_code' => $account->upi_code,
                'is_qr_enabled' => $account->is_qr_enabled,
                // Partners don't see deposit limits or usage (client request 2026-11-14).
                'min_amount' => null,
                'max_amount' => null,
                'daily_amount_limit' => null,
                'daily_count_limit' => null,
                'max_open_sessions' => 0,
                'used_today' => ['amount' => 0, 'count' => 0],
                'verification' => $account->verification->value,
                'status' => $account->status->value,
                // Partners see the Paused tag too, but can't pause (UX-73).
                'paused_until' => $account->isPaused() ? $account->paused_until?->toIso8601String() : null,
                'rejected_reason' => $account->rejected_reason,
                'inactive_since' => $account->status === AccountStatus::Inactive ? $account->inactive_since?->toIso8601String() : null,
                'verified_at' => $account->verified_at?->toIso8601String(),
                'created_at' => $account->created_at?->toIso8601String(),
                'can' => [
                    'update' => false,
                    'verify' => false,
                    'set_verification' => false,
                    'switch_to' => [],
                    'pause' => false,
                    'delete' => false,
                ],
            ])->values(),
        ]);
    }
}
