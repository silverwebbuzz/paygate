<?php

namespace App\Http\Shared\Settings;

use App\Domain\Core\Identity\Models\User;
use App\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Fortify;

/**
 * Step-by-step two-factor setup on its own page, without the portal menu
 * (client request 2026-12-01: the Security settings page also has the
 * password form, so people changed their password instead). Users who must
 * set up 2FA land here after login (RequireTwoFactor) and go on to their
 * dashboard once it is done. Fortify's own routes do the work.
 */
class TwoFactorSetupController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Just confirmed: show the recovery codes once, then the dashboard.
        $done = $user->hasEnabledTwoFactorAuthentication()
            && $request->session()->get('status') === Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED;

        if (! $done && ! $user->mustSetUpTwoFactor()) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/two-factor-setup', [
            'done' => $done,
            'username' => $user->username,
            'portal' => $user->type->value,
        ]);
    }
}
