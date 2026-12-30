<?php

namespace App\Http\Shared\Reconciliation;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Enums\AccountStatus;
use App\Domain\PaymentAccount\Enums\AccountVerification;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Actions\ManageDailyStatement;
use App\Domain\Reconciliation\Models\DailyStatement;
use App\Http\Controller;
use App\Support\ListPage;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Daily Statements (client request 2026-12-29, UX-87): every bank / UPI
 * account of a date with its statement file, or Pending without one. The
 * branch uploads for its own accounts; Admin sees all branches, opens the
 * file and marks it checked or wrong. Partners have no such page.
 *
 * An account that is switched off (or waiting for verification) is listed
 * as "off" and never counted as pending; an account added after the date
 * isn't listed for it.
 */
class DailyStatementController extends Controller
{
    private const MAX_KB = 10240;

    /** An account's state on the date (`ds` is its current file). */
    private const STATE_SQL = "(case when ds.id is not null then ds.status when payment_accounts.status = 'active' and payment_accounts.verification = 'verified' then 'pending' else 'off' end)";

    private const STATES = ['pending', 'uploaded', 'checked', 'wrong', 'off'];

    public function index(Request $request): Response
    {
        Gate::authorize('statements.view');

        $actor = $this->actor($request);
        $isAdmin = $actor->isType(UserType::Admin);
        $date = $this->date($request->query('date'));
        $branch = $isAdmin ? $this->uuid($request->query('branch')) : null;
        $account = $this->uuid($request->query('account'));
        $state = in_array($request->query('status'), self::STATES, true) ? (string) $request->query('status') : null;

        $base = $this->accounts($actor, $date)
            ->when($branch !== null, fn (Builder $query) => $query->where('payment_accounts.branch_id', $branch));
        $filtered = (clone $base)->when($account !== null, fn (Builder $query) => $query->where('payment_accounts.id', $account));

        $counts = (clone $filtered)->toBase()
            ->selectRaw(self::STATE_SQL.' as state, count(*) as total')
            ->groupBy('state')
            ->pluck('total', 'state');

        $page = (clone $filtered)
            ->when($state !== null, fn (Builder $query) => $query->whereRaw(self::STATE_SQL.' = ?', [$state]))
            ->join('branches', 'branches.id', '=', 'payment_accounts.branch_id')
            ->select('payment_accounts.*')
            ->selectRaw(self::STATE_SQL.' as state')
            ->with('branch')
            ->orderBy('branches.name')
            ->orderBy('payment_accounts.label')
            ->orderBy('payment_accounts.id')
            ->paginate(ListPage::SIZE)
            ->withQueryString();

        /** @var list<PaymentAccount> $items */
        $items = $page->items();
        $files = DailyStatement::query()
            ->whereIn('payment_account_id', array_map(fn (PaymentAccount $item) => $item->id, $items))
            ->whereDate('statement_date', $date->toDateString())
            ->with(['file', 'uploader', 'checker'])
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('payment_account_id');

        $rows = [];

        foreach ($items as $item) {
            $all = $files->get($item->id, collect());
            $current = $all->first(fn (DailyStatement $file) => $file->replaced_at === null);

            $rows[] = [
                'id' => $item->id,
                'label' => $item->label,
                'bank' => $item->bank_name,
                'number' => $item->maskedAccountNumber(),
                'upi' => $item->maskedUpiId(),
                'branch' => $item->branch->name,
                'state' => (string) $item->getAttribute('state'),
                'can_upload' => ! $item->isDeleted(),
                'current' => $current === null ? null : $this->file($current, $isAdmin),
                'older' => $all->filter(fn (DailyStatement $file) => $file->replaced_at !== null)
                    ->map(fn (DailyStatement $file) => $this->file($file, $isAdmin))->values()->all(),
            ];
        }

        $count = fn (string $key) => (int) ($counts[$key] ?? 0);

        return Inertia::render('statements/daily', [
            'portal' => $actor->type->value,
            'date' => $date->toDateString(),
            'today' => $this->today()->toDateString(),
            'rows' => [...$page->toArray(), 'data' => $rows],
            'counts' => [
                'total' => $count('pending') + $count('uploaded') + $count('checked') + $count('wrong'),
                'pending' => $count('pending'),
                'uploaded' => $count('uploaded'),
                'checked' => $count('checked'),
                'wrong' => $count('wrong'),
                'off' => $count('off'),
            ],
            'filters' => ['branch' => $branch, 'account' => $account, 'status' => $state],
            'accounts' => (clone $base)->orderBy('payment_accounts.label')->get('payment_accounts.*')
                ->map(fn (PaymentAccount $item) => ['id' => $item->id, 'label' => trim($item->label.' '.($item->maskedAccountNumber() ?? $item->maskedUpiId() ?? ''))])
                ->values(),
            'branches' => $isAdmin ? Branch::query()->orderBy('name')->get(['id', 'name']) : [],
            'can' => [
                'upload' => $actor->isType(UserType::Branch) && $actor->can('statements.create'),
                'check' => $isAdmin && $actor->can('statements.create'),
            ],
        ]);
    }

    /**
     * Branch: upload (or replace) the file of one account and date.
     */
    public function store(Request $request, ManageDailyStatement $manage): RedirectResponse
    {
        Gate::authorize('statements.create');

        $actor = $this->actor($request);
        $data = $request->validate([
            'payment_account_id' => ['required', 'uuid'],
            'statement_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()->toDateString()],
            'file' => ['bail', 'required', 'file', 'max:'.self::MAX_KB, 'extensions:pdf,csv,xls,xlsx', $this->readable()],
            'note' => ['nullable', 'string', 'max:500'],
            'replace' => ['nullable', 'boolean'],
        ], [
            'statement_date.before_or_equal' => __('The date can’t be in the future.'),
            'file.required' => __('Choose the statement file.'),
            'file.uploaded' => __('The file could not be uploaded. It can be up to 10 MB.'),
            'file.max' => __('The file can be up to 10 MB.'),
            'file.extensions' => __('Upload the statement as PDF, Excel or CSV.'),
        ]);

        $account = PaymentAccount::query()
            ->where('branch_id', $actor->branch_id)
            ->where('status', '!=', AccountStatus::Deleted->value)
            ->where(fn (Builder $query) => $this->listed($query))
            ->whereKey((string) $data['payment_account_id'])
            ->first();

        if ($account === null) {
            throw ValidationException::withMessages(['payment_account_id' => __('Choose one of your verified accounts.')]);
        }

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $date = CarbonImmutable::parse($data['statement_date']);
        $manage->upload($actor, $account, $date, $file, $data['note'] ?? null, $request->boolean('replace'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Statement of “:label” for :date uploaded.', ['label' => $account->label, 'date' => $date->format('d M Y')])]);

        return back();
    }

    /**
     * Admin: mark a file checked, or wrong with the reason the branch sees.
     */
    public function check(Request $request, DailyStatement $dailyStatement, ManageDailyStatement $manage): RedirectResponse
    {
        Gate::authorize('statements.create');

        $data = $request->validate([
            'status' => ['required', Rule::in(['checked', 'wrong'])],
            'reason' => ['nullable', 'required_if:status,wrong', 'string', 'max:500'],
        ], ['reason.required_if' => __('Write what is wrong, so the branch can fix it.')]);

        $manage->check($this->actor($request), $dailyStatement, (string) $data['status'], $data['reason'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['status'] === 'wrong'
            ? __('Marked wrong. The branch sees the reason and can upload again.')
            : __('Marked checked.')]);

        return back();
    }

    /**
     * The accounts listed for a date, joined to their current file (`ds`).
     *
     * @return Builder<PaymentAccount>
     */
    private function accounts(User $actor, CarbonImmutable $date): Builder
    {
        $endOfDay = CarbonImmutable::parse($date->toDateString(), (string) config('app.business_timezone'))->addDay()->utc();

        return PaymentAccount::query()
            ->leftJoin('daily_statements as ds', fn (JoinClause $join) => $join
                ->on('ds.payment_account_id', '=', 'payment_accounts.id')
                ->where('ds.statement_date', $date->toDateString())
                ->whereNull('ds.replaced_at'))
            ->when(! $actor->isType(UserType::Admin), fn (Builder $query) => $query->where('payment_accounts.branch_id', $actor->branch_id))
            ->where(fn (Builder $query) => $query
                ->whereNotNull('ds.id')
                ->orWhere(fn (Builder $query) => $query
                    ->where('payment_accounts.status', '!=', AccountStatus::Deleted->value)
                    ->where('payment_accounts.created_at', '<', $endOfDay)
                    ->where(fn (Builder $query) => $this->listed($query))));
    }

    /**
     * Verified accounts, and those that already have files (an edited
     * account waits for verification again but keeps its place here).
     *
     * @param  Builder<PaymentAccount>  $query
     */
    private function listed(Builder $query): void
    {
        $query->where('payment_accounts.verification', AccountVerification::Verified->value)
            ->orWhereIn('payment_accounts.id', DailyStatement::query()->select('payment_account_id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function file(DailyStatement $statement, bool $isAdmin): array
    {
        return [
            'id' => $statement->id,
            'file_id' => $statement->file_id,
            'name' => $statement->file?->original_name,
            'is_pdf' => $statement->file?->mime === 'application/pdf',
            'size' => $statement->file?->size_bytes,
            'status' => $statement->status,
            'note' => $statement->note,
            'uploaded_at' => $statement->created_at->toIso8601String(),
            'uploaded_by' => $statement->uploader?->name,
            'checked_at' => $statement->checked_at?->toIso8601String(),
            // The branch only learns that it was Admin.
            'checked_by' => $statement->checked_at === null ? null : ($isAdmin ? $statement->checker?->name : 'Admin'),
            'wrong_reason' => $statement->wrong_reason,
        ];
    }

    /**
     * Refuses an empty file, and a file only named .pdf.
     */
    private function readable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            if ((int) $value->getSize() === 0) {
                $fail(__('The file is empty.'));
            } elseif (strtolower($value->getClientOriginalExtension()) === 'pdf' && $value->getMimeType() !== 'application/pdf') {
                $fail(__('This is not a real PDF file. Download the statement from the bank again.'));
            }
        };
    }

    /**
     * The chosen date; yesterday (the last complete day) by default.
     */
    private function date(mixed $value): CarbonImmutable
    {
        $today = $this->today();

        if (is_string($value) && CarbonImmutable::hasFormat($value, 'Y-m-d') && $value <= $today->toDateString()) {
            return CarbonImmutable::parse($value);
        }

        return $today->subDay();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now((string) config('app.business_timezone'))->toDateString());
    }

    private function uuid(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? $value : null;
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
