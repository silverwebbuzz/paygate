<?php

namespace App\Domain\Reconciliation\Actions;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Reconciliation\Models\ExtensionToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The statement Chrome extension's token (UX-82): one per branch. A new
 * token stops the old one straight away. Returns the plain token, shown to
 * the branch once; only its hash is stored.
 */
class IssueExtensionToken
{
    /**
     * @return array{token: ExtensionToken, plain: string}
     */
    public function issue(User $actor): array
    {
        $plain = ExtensionToken::PREFIX.Str::random(40);

        $token = DB::transaction(function () use ($actor, $plain) {
            $this->revokeAll($actor);

            $token = ExtensionToken::create([
                'branch_id' => $actor->branch_id,
                'token_hash' => ExtensionToken::hash($plain),
                'last4' => substr($plain, -4),
                'created_by' => $actor->id,
                'expires_at' => now()->addDays(ExtensionToken::VALID_DAYS),
            ]);

            AuditLog::record('extension.token_created', $token, [], [
                'ending' => $token->last4,
                'expires_at' => $token->expires_at->toIso8601String(),
            ], $actor);

            return $token;
        });

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * Stops the branch's tokens. Returns how many were active.
     */
    public function revokeAll(User $actor): int
    {
        $active = ExtensionToken::query()->where('branch_id', $actor->branch_id)->whereNull('revoked_at')->get();

        foreach ($active as $token) {
            $token->update(['revoked_at' => now(), 'revoked_by' => $actor->id]);
            AuditLog::record('extension.token_revoked', $token, [], ['ending' => $token->last4], $actor);
        }

        return $active->count();
    }
}
