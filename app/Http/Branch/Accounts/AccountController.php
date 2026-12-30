<?php

namespace App\Http\Branch\Accounts;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Actions\ChangeAccountStatus;
use App\Domain\PaymentAccount\Actions\PauseAccount;
use App\Domain\PaymentAccount\Actions\SavePaymentAccount;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Platform\SectionRollout;
use App\Http\Controller;
use App\Http\Shared\Accounts\AccountPresenter;
use App\Http\Shared\Accounts\PauseInput;
use App\Http\Shared\Accounts\PaymentAccountRequest;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Branch portal: the branch's own bank & UPI accounts. New and changed
 * accounts go to PayGate for verification; the branch then activates them.
 */
class AccountController extends Controller
{
    public function index(Request $request, AccountPresenter $presenter, SectionRollout $rollout): Response
    {
        Gate::authorize('accounts.view');

        $actor = $this->actor($request);
        $branch = $this->branch($actor);

        return Inertia::render('branch/accounts', [
            'branch' => [
                'code' => $branch->code,
                'name' => $branch->name,
                'deposit_limit_type' => $branch->deposit_limit_type,
                'deposit_topup_balance' => $branch->deposit_topup_balance,
                'deposit_min_amount' => Money::toRupees($branch->deposit_min_amount),
                'deposit_max_amount' => Money::toRupees($branch->deposit_max_amount),
            ],
            'accounts' => $presenter->rows($branch->paymentAccounts()->notDeleted()->with('branch')->orderBy('label')->get(), $actor),
            'can' => [
                'create' => $actor->can('accounts.create'),
                // Shortcut to Daily Statements (UX-87).
                'upload_statement' => $actor->can('statements.create') && $rollout->allows($actor, '/branch/daily-statements'),
            ],
        ]);
    }

    public function store(PaymentAccountRequest $request, SavePaymentAccount $save): RedirectResponse
    {
        $account = $save->handle($request->actor(), $this->branch($request->actor()), null, $request->accountData());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account “:label” added. PayGate will verify it before customers are sent to it.', ['label' => $account->label])]);

        return back();
    }

    public function update(PaymentAccountRequest $request, PaymentAccount $account, SavePaymentAccount $save): RedirectResponse
    {
        $this->ensureOwn($request->actor(), $account);
        $save->handle($request->actor(), $this->branch($request->actor()), $account, $request->accountData());

        Inertia::flash('toast', ['type' => 'success', 'message' => $account->verification === AccountVerification::Pending
            ? __('Account saved and sent to PayGate for verification.')
            : __('Account saved.')]);

        return back();
    }

    public function status(Request $request, PaymentAccount $account, ChangeAccountStatus $change): RedirectResponse
    {
        Gate::authorize('accounts.update');

        $actor = $this->actor($request);
        $this->ensureOwn($actor, $account);

        $data = $request->validate([
            'status' => ['required', Rule::in(AccountStatus::switchable())],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $status = AccountStatus::from($data['status']);
        $change->handle($actor, $account, $status, $data['reason'] ?? null, $status === AccountStatus::Inactive);

        $message = __('“:label” is now :status.', ['label' => $account->label, 'status' => $status->value]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Pause the account for a few minutes, add 10 minutes, or end the pause
     * now (UX-73). See PauseAccount.
     */
    public function pause(Request $request, PaymentAccount $account, PauseAccount $pause): RedirectResponse
    {
        Gate::authorize('accounts.update');

        $actor = $this->actor($request);
        $this->ensureOwn($actor, $account);

        PauseInput::apply($request, $actor, $account, $pause);

        return back();
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function branch(User $actor): Branch
    {
        return Branch::query()->findOrFail($actor->branch_id);
    }

    private function ensureOwn(User $actor, PaymentAccount $account): void
    {
        abort_unless($account->branch_id === $actor->branch_id && ! $account->isDeleted(), 404);
    }
}
