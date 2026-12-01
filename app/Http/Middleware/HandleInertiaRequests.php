<?php

namespace App\Http\Middleware;

use App\Domain\Platform\SectionRollout;
use App\Support\ApiEnvironment;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                'role' => $request->user()?->role?->only(['name', 'slug']),
                // UI hints only (show/hide menu items) — every action is re-checked on the server.
                'permissions' => $request->user()?->permissionNames() ?? [],
            ],
            // The bell: unread count and the latest alerts (G-47).
            'alerts' => fn () => $request->user() === null ? null : [
                'unread' => $request->user()->unreadNotifications()->count(),
                'latest' => $request->user()->notifications()->latest()->limit(8)->get()->map(fn ($notification) => [
                    'id' => $notification->id,
                    'title' => $notification->data['title'] ?? '',
                    'body' => $notification->data['body'] ?? '',
                    'url' => $notification->data['url'] ?? null,
                    'read' => $notification->read_at !== null,
                    'at' => $notification->created_at?->toIso8601String(),
                ]),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Admin › Testing (super admins only): the QA Checklist and
            // Section rollout.
            'superAdmin' => $request->user()?->isSuperAdmin() ?? false,
            // Guide › Deposit Cases is for the main admins only.
            'mainAdmin' => $request->user()?->isMainAdmin() ?? false,
            'qaChecklist' => ($request->user()?->isSuperAdmin() ?? false) && config('paygate.qa.enabled'),
            // Section rollout: menu links of sections not open for this person.
            'rolloutLimited' => fn () => app(SectionRollout::class)->limits($request->user()),
            'rolloutHidden' => fn () => app(SectionRollout::class)->hiddenLinks($request->user()),
            // Server for the top-bar pill ("Admin · Live" / "Sandbox" /
            // "Testbox", client request 2026-11-23), as partners see it.
            'environment' => ApiEnvironment::current(),
        ];
    }
}
