<?php

namespace App\Http\Branch\Statements;

use App\Domain\Core\Identity\Models\User;
use App\Domain\Reconciliation\Actions\DecideExtensionLine;
use App\Domain\Reconciliation\Actions\IssueExtensionToken;
use App\Domain\Reconciliation\Models\ExtensionLine;
use App\Domain\Reconciliation\Models\ExtensionToken;
use App\Http\Controller;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Branch › Payments › Deposit › Manual Entry: the statement Chrome
 * extension (UX-82). The branch's token, and the "From extension: to
 * check" list where each line read from the bank page is approved & added
 * or skipped, one by one. Needs the Manual Entry permission
 * (statements.create).
 */
class ExtensionController extends Controller
{
    /**
     * The `extension` prop of the Manual Entry page (branch only).
     *
     * @return array<string, mixed>|null
     */
    public static function props(User $actor): ?array
    {
        if (! $actor->can('statements.create') || $actor->branch_id === null) {
            return null;
        }

        $token = ExtensionToken::query()->where('branch_id', $actor->branch_id)->usable()->with('creator')->latest()->first();
        $tz = config('app.business_timezone');

        return [
            'token' => $token === null ? null : [
                'ending' => $token->last4,
                'created_by' => $token->creator->name,
                'created_at' => $token->created_at->toIso8601String(),
                'expires_at' => $token->expires_at->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
            ],
            'lines' => ExtensionLine::query()
                ->where(['branch_id' => $actor->branch_id, 'status' => 'pending'])
                ->with('paymentAccount')
                ->orderBy('value_date')
                ->orderBy('created_at')
                ->limit(200)
                ->get()
                ->map(fn (ExtensionLine $line) => [
                    'id' => $line->id,
                    'date' => $line->value_date->toDateString(),
                    'direction' => $line->entry_direction,
                    'amount' => $line->amount,
                    'utr' => $line->utr_normalized,
                    'description' => $line->description,
                    'balance' => $line->balance,
                    'account' => $line->paymentAccount->label,
                    'account_number' => $line->paymentAccount->maskedAccountNumber(),
                    'account_checked' => $line->account_checked,
                    'received_at' => $line->created_at->timezone($tz)->toIso8601String(),
                ])->values(),
            'waiting' => ExtensionLine::query()->where(['branch_id' => $actor->branch_id, 'status' => 'pending'])->count(),
            // The "Skipped" tab: delete them one by one when no longer needed.
            'skipped' => ExtensionLine::query()
                ->where(['branch_id' => $actor->branch_id, 'status' => 'skipped'])
                ->with(['paymentAccount', 'decider'])
                ->orderByDesc('decided_at')
                ->limit(200)
                ->get()
                ->map(fn (ExtensionLine $line) => [
                    'id' => $line->id,
                    'date' => $line->value_date->toDateString(),
                    'direction' => $line->entry_direction,
                    'amount' => $line->amount,
                    'utr' => $line->utr_normalized,
                    'description' => $line->description,
                    'account' => $line->paymentAccount->label,
                    'skipped_by' => $line->decider?->name,
                    'skipped_at' => $line->decided_at?->timezone($tz)->toIso8601String(),
                ])->values(),
            'skipped_count' => ExtensionLine::query()->where(['branch_id' => $actor->branch_id, 'status' => 'skipped'])->count(),
        ];
    }

    public function storeToken(Request $request, IssueExtensionToken $issue): RedirectResponse
    {
        $actor = $this->actor($request);
        Gate::authorize('statements.create');

        ['plain' => $plain] = $issue->issue($actor);

        // Shown once: only its hash is stored.
        Inertia::flash('extension_token', $plain);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('New extension token made. Copy it now: it is shown only once. Any old token stopped working.')]);

        return back();
    }

    public function destroyToken(Request $request, IssueExtensionToken $issue): RedirectResponse
    {
        $actor = $this->actor($request);
        Gate::authorize('statements.create');

        $count = $issue->revokeAll($actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => $count > 0
            ? __('Extension token stopped. The extension can no longer send lines.')
            : __('There was no active token.')]);

        return back();
    }

    public function approve(Request $request, ExtensionLine $line, DecideExtensionLine $decide): RedirectResponse
    {
        $actor = $this->actor($request);
        Gate::authorize('statements.create');

        $entry = $decide->approve($actor, $line);
        $entry->refresh();
        $txn = $entry->transaction;
        $approvedNow = $txn?->decided_at !== null && $txn->decided_at->gte($entry->created_at);

        $message = match (true) {
            $entry->status === 'reconciled' && $approvedNow => __('Added: :reference matched (UTR and amount) and was approved automatically.', ['reference' => $txn->reference]),
            $entry->status === 'matched' => __('Added and matched to :reference: approve it when you’re ready.', ['reference' => $txn?->reference]),
            $entry->status === 'reconciled' => __('Added and reconciled with :reference.', ['reference' => $txn?->reference]),
            default => __('Added: ₹:amount, UTR :utr. It matches no transaction yet, so it is in Unsettled.', ['amount' => Money::toRupees($entry->amount), 'utr' => $entry->utr_normalized]),
        };

        Inertia::flash('toast', ['type' => $entry->transaction_id === null ? 'warning' : 'success', 'message' => $message]);

        return back();
    }

    public function skip(Request $request, ExtensionLine $line, DecideExtensionLine $decide): RedirectResponse
    {
        $actor = $this->actor($request);
        Gate::authorize('statements.create');

        $decide->skip($actor, $line);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Skipped: ₹:amount, UTR :utr. It will not come back.', ['amount' => Money::toRupees($line->amount), 'utr' => $line->utr_normalized])]);

        return back();
    }

    public function destroy(Request $request, ExtensionLine $line, DecideExtensionLine $decide): RedirectResponse
    {
        $actor = $this->actor($request);
        Gate::authorize('statements.create');

        $decide->delete($actor, $line);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted skipped line: ₹:amount, UTR :utr.', ['amount' => Money::toRupees($line->amount), 'utr' => $line->utr_normalized])]);

        return back();
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
