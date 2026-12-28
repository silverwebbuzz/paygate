<?php

namespace App\Http\Admin\Accounts;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Actions\ChangeAccountStatus;
use App\Domain\PaymentAccount\Actions\DeletePaymentAccount;
use App\Domain\PaymentAccount\Actions\PauseAccount;
use App\Domain\PaymentAccount\Actions\ReviewPaymentAccount;
use App\Domain\PaymentAccount\Actions\SavePaymentAccount;
use App\Domain\PaymentAccount\Actions\SetAccountVerification;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Http\Controller;
use App\Http\Shared\Accounts\AccountPresenter;
use App\Http\Shared\Accounts\PauseInput;
use App\Http\Shared\Accounts\PaymentAccountRequest;
use App\Support\ListPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bank & UPI accounts of every branch: Admin verifies new or changed
 * accounts, and can add, edit, pause, disable or delete them. Deleted
 * accounts only show under the "Deleted" tab.
 */
class AccountController extends Controller
{
    public const VIEWS = ['pending', 'verified', 'unverified', 'active', 'inactive', 'deleted'];

    public function index(Request $request, AccountPresenter $presenter): Response
    {
        Gate::authorize('accounts.view');

        /** @var User $actor */
        $actor = $request->user();
        $status = in_array($request->query('status'), self::VIEWS, true) ? (string) $request->query('status') : null;
        // Any number of branches (none = all); the old single ?branch= still works.
        $branchIds = array_values(array_unique(array_filter(
            [...(array) $request->query('branches', []), $request->query('branch')],
            fn ($id) => is_string($id) && Str::isUuid($id),
        )));
        $search = trim((string) $request->query('search'));

        $accounts = PaymentAccount::query()
            ->with('branch')
            ->when($status === 'deleted', fn (Builder $query) => $query->where('status', AccountStatus::Deleted), fn (Builder $query) => $query->notDeleted())
            ->when(in_array($status, ['pending', 'verified', 'unverified'], true), fn (Builder $query) => $query->where('verification', $status))
            ->when(in_array($status, ['active', 'inactive'], true), fn (Builder $query) => $query->where('status', $status))
            ->when($branchIds !== [], fn (Builder $query) => $query->whereIn('branch_id', $branchIds))
            // Search starts at 3 characters and finds any part of each field.
            ->when(mb_strlen($search) >= 3, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('label', "%{$search}%")
                ->orWhereLike('account_holder_name', "%{$search}%")
                ->orWhereLike('upi_display_name', "%{$search}%")
                ->orWhereLike('bank_name', "%{$search}%")
                ->orWhereLike('ifsc', "%{$search}%")
                ->orWhereLike('upi_code', "%{$search}%")
                ->orWhereHas('branch', fn (Builder $branch) => $branch
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('code', "%{$search}%"))
                ->orWhereIn('id', $this->idsByNumber($search))))
            ->orderByRaw("CASE WHEN verification = 'pending' THEN 0 ELSE 1 END")
            ->orderBy('label')
            ->paginate(ListPage::SIZE)
            ->withQueryString();

        $revealId = $request->query('reveal');

        return Inertia::render('admin/accounts/index', [
            'accounts' => [
                ...$accounts->toArray(),
                'data' => $presenter->rows($accounts->getCollection(), $actor),
            ],
            'filters' => ['status' => $status, 'branches' => $branchIds, 'search' => $search],
            'counts' => [
                'all' => PaymentAccount::query()->notDeleted()->count(),
                ...PaymentAccount::query()->notDeleted()->toBase()->selectRaw('verification, count(*) as total')->groupBy('verification')->pluck('total', 'verification')->all(),
                ...PaymentAccount::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            ],
            'branches' => Branch::query()->where('status', '!=', 'offboarded')->orderBy('name')->get(['id', 'code', 'name']),
            // Full numbers for verification, loaded on request and audited.
            'reveal' => Inertia::optional(fn () => is_string($revealId) ? $this->reveal($actor, $revealId) : null),
            'can' => [
                'create' => $actor->can('accounts.create'),
                'verify' => $actor->can('accounts.verify'),
            ],
        ]);
    }

    public function store(PaymentAccountRequest $request, SavePaymentAccount $save): RedirectResponse
    {
        $branch = Branch::query()->findOrFail($request->string('branch_id')->value());
        $account = $save->handle($request->actor(), $branch, null, $request->accountData());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account “:label” added and waiting for verification.', ['label' => $account->label])]);

        return back();
    }

    public function update(PaymentAccountRequest $request, PaymentAccount $account, SavePaymentAccount $save): RedirectResponse
    {
        $save->handle($request->actor(), $account->branch, $account, $request->accountData());

        Inertia::flash('toast', ['type' => 'success', 'message' => $account->verification === AccountVerification::Pending
            ? __('Account saved. It needs verification before customers are sent to it.')
            : __('Account saved.')]);

        return back();
    }

    public function approve(Request $request, PaymentAccount $account, ReviewPaymentAccount $review): RedirectResponse
    {
        Gate::authorize('accounts.verify');

        /** @var User $actor */
        $actor = $request->user();
        $review->approve($actor, $account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('“:label” verified. The branch can now activate it.', ['label' => $account->label])]);

        return back();
    }

    public function reject(Request $request, PaymentAccount $account, ReviewPaymentAccount $review): RedirectResponse
    {
        Gate::authorize('accounts.verify');

        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        /** @var User $actor */
        $actor = $request->user();
        $review->reject($actor, $account, $reason);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('“:label” rejected; the branch sees your reason.', ['label' => $account->label])]);

        return back();
    }

    public function verification(Request $request, PaymentAccount $account, SetAccountVerification $set): RedirectResponse
    {
        Gate::authorize('accounts.verify');

        $data = $request->validate([
            'verification' => ['required', Rule::enum(AccountVerification::class)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $set->handle($actor, $account, AccountVerification::from($data['verification']), $data['reason'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('“:label” is now :verification.', [
            'label' => $account->label,
            'verification' => $data['verification'],
        ])]);

        return back();
    }

    public function status(Request $request, PaymentAccount $account, ChangeAccountStatus $change): RedirectResponse
    {
        Gate::authorize('accounts.update');

        $data = $request->validate([
            'status' => ['required', Rule::in(AccountStatus::switchable())],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $change->handle($actor, $account, AccountStatus::from($data['status']), $data['reason'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('“:label” is now :status.', ['label' => $account->label, 'status' => $data['status']])]);

        return back();
    }

    /**
     * Pause the account for a few minutes, add 10 minutes, or end the pause
     * now (UX-73). See PauseAccount.
     */
    public function pause(Request $request, PaymentAccount $account, PauseAccount $pause): RedirectResponse
    {
        Gate::authorize('accounts.update');

        /** @var User $actor */
        $actor = $request->user();

        PauseInput::apply($request, $actor, $account, $pause);

        return back();
    }

    /**
     * Soft delete: the account moves to the "Deleted" tab.
     */
    public function destroy(Request $request, PaymentAccount $account, DeletePaymentAccount $delete): RedirectResponse
    {
        Gate::authorize('accounts.update');

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        /** @var User $actor */
        $actor = $request->user();
        $delete->handle($actor, $account, $reason);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('“:label” deleted. It is listed under Deleted.', ['label' => $account->label])]);

        return back();
    }

    /**
     * Accounts with this text anywhere in the account number or UPI ID
     * (UX-84). Both are encrypted, so the database can't look inside them:
     * they are decrypted here. Whoever sees this page sees them in full.
     *
     * @return list<string>
     */
    private function idsByNumber(string $search): array
    {
        $number = (string) SavePaymentAccount::normaliseAccountNumber($search);
        $upi = (string) SavePaymentAccount::normaliseUpiId($search);

        return array_values(PaymentAccount::query()
            ->get(['id', 'account_number_encrypted', 'upi_id_encrypted'])
            ->filter(fn (PaymentAccount $account) => ($number !== '' && str_contains((string) $account->account_number_encrypted, $number))
                || ($upi !== '' && str_contains((string) $account->upi_id_encrypted, $upi)))
            ->map(fn (PaymentAccount $account) => $account->id)
            ->all());
    }

    /**
     * @return array{id: string, account_number: string|null, upi_id: string|null}|null
     */
    private function reveal(User $actor, string $accountId): ?array
    {
        if (! $actor->can('accounts.verify')) {
            return null;
        }

        $account = PaymentAccount::query()->findOrFail($accountId);

        AuditLog::record('payment_account.revealed', $account, [], ['purpose' => 'verification'], $actor);

        return [
            'id' => $account->id,
            'account_number' => $account->account_number_encrypted,
            'upi_id' => $account->upi_id_encrypted,
        ];
    }
}
