<?php

namespace App\Domain\Branch\Actions;

use App\Domain\Branch\Models\Branch;
use App\Domain\Commission\Enums\Direction;
use App\Domain\Commission\RateBook;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Enums\UserStatus;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Organisation\Enums\OrganisationStatus;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Activates, suspends or offboards a branch. Activation needs a commission
 * rate for each enabled direction (commission is calculated on every
 * successful transaction). A branch without accounts may go live; it simply
 * receives no customers until an account is verified and active.
 *
 * Suspend and Offboard also switch off every active user of the branch, and
 * they are logged out on their next request (client request 2026-12-07,
 * UX-74). Reactivating a suspended branch switches back on only the users
 * the branch switched off. Offboard can't be undone, so its users stay off.
 *
 * Its bank / UPI accounts follow the same rule (UX-76): switched off with
 * the branch, and back on at Reactivate only those the branch switched off
 * (and still verified).
 */
class ChangeBranchStatus
{
    /** Users switched off or back on by the last handle() call. */
    public int $usersChanged = 0;

    /** Accounts switched off or back on by the last handle() call. */
    public int $accountsChanged = 0;

    public function __construct(private RateBook $rates) {}

    public function handle(User $actor, Branch $branch, OrganisationStatus $status, string $reason): Branch
    {
        if (! $branch->status->canMoveTo($status)) {
            throw ValidationException::withMessages(['status' => __('A :from branch can’t become :to.', [
                'from' => str_replace('_', ' ', $branch->status->value),
                'to' => str_replace('_', ' ', $status->value),
            ])]);
        }

        if ($status === OrganisationStatus::Active) {
            $missing = $this->activationBlockers($branch);

            if ($missing !== []) {
                throw ValidationException::withMessages(['status' => __('Not ready to go live: :missing.', ['missing' => implode('; ', $missing)])]);
            }
        }

        DB::transaction(function () use ($actor, $branch, $status, $reason) {
            $old = $branch->status;
            $branch->status = $status;

            if ($status === OrganisationStatus::Active && $branch->verified_at === null) {
                $branch->verified_at = now();
                $branch->verified_by = $actor->id;
            }

            $branch->save();

            AuditLog::record('branch.status_changed', $branch, ['status' => $old->value], ['status' => $status->value, 'reason' => $reason], $actor);

            $this->usersChanged = $branch->isStopped()
                ? $this->switchUsersOff($actor, $branch, $reason)
                : ($status === OrganisationStatus::Active && $old === OrganisationStatus::Suspended ? $this->switchUsersBackOn($actor, $branch, $reason) : 0);
            $this->accountsChanged = $branch->isStopped()
                ? $this->switchAccountsOff($actor, $branch, $reason)
                : ($status === OrganisationStatus::Active && $old === OrganisationStatus::Suspended ? $this->switchAccountsBackOn($actor, $branch, $reason) : 0);
        });

        return $branch;
    }

    private function switchUsersOff(User $actor, Branch $branch, string $reason): int
    {
        $users = $branch->users()->where('status', UserStatus::Active)->get();
        $why = __('Branch :status: :reason', ['status' => $branch->status->value, 'reason' => $reason]);

        foreach ($users as $user) {
            $user->forceFill(['status' => UserStatus::Suspended, 'inactive_by_branch' => true])->save();
            AuditLog::record('user.suspended', $user, ['status' => UserStatus::Active->value], ['status' => UserStatus::Suspended->value, 'reason' => $why], $actor);
        }

        return $users->count();
    }

    private function switchUsersBackOn(User $actor, Branch $branch, string $reason): int
    {
        $users = $branch->users()->where('status', UserStatus::Suspended)->where('inactive_by_branch', true)->get();
        $why = __('Branch reactivated: :reason', ['reason' => $reason]);

        foreach ($users as $user) {
            $user->forceFill(['status' => UserStatus::Active, 'inactive_by_branch' => false])->save();
            AuditLog::record('user.reactivated', $user, ['status' => UserStatus::Suspended->value], ['status' => UserStatus::Active->value, 'reason' => $why], $actor);
        }

        return $users->count();
    }

    private function switchAccountsOff(User $actor, Branch $branch, string $reason): int
    {
        $accounts = PaymentAccount::query()->where('branch_id', $branch->id)->where('status', AccountStatus::Active)->get();
        $why = __('Branch :status: :reason', ['status' => $branch->status->value, 'reason' => $reason]);

        foreach ($accounts as $account) {
            $account->forceFill(['status' => AccountStatus::Inactive, 'inactive_by_branch' => true, 'paused_until' => null])->save();
            AuditLog::record('payment_account.status_changed', $account, ['status' => AccountStatus::Active->value], ['status' => AccountStatus::Inactive->value, 'reason' => $why], $actor);
        }

        return $accounts->count();
    }

    private function switchAccountsBackOn(User $actor, Branch $branch, string $reason): int
    {
        $accounts = PaymentAccount::query()
            ->where('branch_id', $branch->id)
            ->where('status', AccountStatus::Inactive)
            ->where('inactive_by_branch', true)
            ->where('verification', AccountVerification::Verified)
            ->get();
        $why = __('Branch reactivated: :reason', ['reason' => $reason]);

        foreach ($accounts as $account) {
            $account->forceFill(['status' => AccountStatus::Active])->save();
            AuditLog::record('payment_account.status_changed', $account, ['status' => AccountStatus::Inactive->value], ['status' => AccountStatus::Active->value, 'reason' => $why], $actor);
        }

        return $accounts->count();
    }

    /**
     * @return list<string>
     */
    public function activationBlockers(Branch $branch): array
    {
        $missing = [];

        if (! $branch->is_deposit_enabled && ! $branch->is_withdrawal_enabled) {
            $missing[] = __('enable deposits or withdrawals');
        }

        if ($branch->is_deposit_enabled && $this->rates->branchRate($branch, Direction::Deposit) === null) {
            $missing[] = __('set the deposit commission');
        }

        if ($branch->is_withdrawal_enabled && $this->rates->branchRate($branch, Direction::Withdrawal) === null) {
            $missing[] = __('set the withdrawal commission');
        }

        return $missing;
    }
}
