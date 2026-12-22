<?php

namespace App\Http\Api\Middleware;

use App\Domain\PartnerApi\Exceptions\ApiException;
use App\Domain\Reconciliation\Models\ExtensionToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The statement Chrome extension's token (UX-82), sent as
 * "Authorization: Bearer a27x_…". The token must be the branch's active one
 * (not revoked, not expired, branch not suspended / offboarded). Failed
 * tries are limited per IP; good ones per token.
 */
class AuthenticateExtension
{
    private const MAX_FAILURES_PER_MINUTE = 10;

    private const MAX_PER_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $failures = 'extension-fail:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failures, self::MAX_FAILURES_PER_MINUTE)) {
            throw new ApiException('rate_limited', 'Too many wrong tokens from this address. Retry in '.RateLimiter::availableIn($failures).' seconds.', 429);
        }

        $plain = (string) $request->bearerToken();
        $token = $plain === '' || ! str_starts_with($plain, ExtensionToken::PREFIX)
            ? null
            : ExtensionToken::query()->with('branch')->where('token_hash', ExtensionToken::hash($plain))->first();

        if ($token === null || ! $token->isUsable()) {
            RateLimiter::hit($failures, 60);

            throw new ApiException('invalid_token', $token === null
                ? 'This token is not valid. Make a new token in the branch panel: Payments › Deposit › Manual Entry › Extension token.'
                : 'This token was stopped or has expired, or the branch is not active. Make a new token in Manual Entry.', 401);
        }

        if (! RateLimiter::attempt('extension:'.$token->id, self::MAX_PER_MINUTE, fn () => true, 60)) {
            throw new ApiException('rate_limited', 'Too many requests. Retry in '.RateLimiter::availableIn('extension:'.$token->id).' seconds.', 429);
        }

        $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        $request->attributes->set('extension_token', $token);

        return $next($request);
    }
}
