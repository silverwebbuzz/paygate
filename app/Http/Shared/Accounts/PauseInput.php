<?php

namespace App\Http\Shared\Accounts;

use App\Domain\Core\Identity\Models\User;
use App\Domain\PaymentAccount\Actions\PauseAccount;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The Pause buttons of both account screens (Admin, branch portal), UX-73:
 * action "pause" with minutes, "extend" (Add 10 min) or "resume" (Resume now).
 * Flashes a toast: success, or the reason it was refused (red).
 */
class PauseInput
{
    public static function apply(Request $request, User $actor, PaymentAccount $account, PauseAccount $pause): void
    {
        try {
            Inertia::flash('toast', ['type' => 'success', 'message' => self::run($request, $actor, $account, $pause)]);
        } catch (ValidationException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => collect($e->errors())->flatten()->first() ?? __('This could not be done.')]);
        }
    }

    private static function run(Request $request, User $actor, PaymentAccount $account, PauseAccount $pause): string
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['pause', 'extend', 'resume'])],
            'minutes' => ['required_if:action,pause', 'nullable', 'integer', Rule::in(PauseAccount::MINUTES)],
        ]);

        $label = ['label' => $account->label];

        switch ($data['action']) {
            case 'pause':
                $pause->pause($actor, $account, (int) $data['minutes']);

                return __('“:label” is paused for :minutes minutes. Customers are not sent to it; it starts again by itself.', $label + ['minutes' => (int) $data['minutes']]);
            case 'extend':
                $pause->extend($actor, $account);

                return __('“:label” is paused :minutes minutes more.', $label + ['minutes' => PauseAccount::EXTEND_MINUTES]);
            default:
                $pause->resume($actor, $account);

                return __('“:label” is active again and takes customers now.', $label);
        }
    }
}
