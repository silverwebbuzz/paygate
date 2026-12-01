<?php

namespace App\Http\Middleware;

use App\Domain\Core\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every user must set up two-factor authentication before using their portal
 * (on live only: App\Support\TwoFactor), on its own step-by-step page.
 */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->mustSetUpTwoFactor()) {
            return redirect()->route('two-factor-setup.show');
        }

        return $next($request);
    }
}
