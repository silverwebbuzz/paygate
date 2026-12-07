<?php

namespace App\Domain\Core\Identity\Models;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Enums\UserStatus;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Rbac\Enums\Permission;
use App\Domain\Core\Rbac\Models\Role;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Notification\Enums\Alert;
use App\Domain\Partner\Models\Partner;
use App\Support\TwoFactor;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property string $id
 * @property UserType $type
 * @property string $role_id
 * @property string|null $partner_id
 * @property string|null $branch_id
 * @property-read Role $role
 * @property-read Partner|null $partner
 * @property-read Branch|null $branch
 * @property UserStatus $status
 * @property bool $inactive_by_branch switched off by its branch's Suspend / Offboard (UX-74)
 * @property string $name
 * @property string|null $username
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property string|null $session_token the current sign-in (one session per user)
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property array<string, bool>|null $notification_preferences alert => shown in the bell on/off
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(UserFactory::class)]
#[Fillable(['name', 'username', 'password', 'type', 'role_id', 'partner_id', 'branch_id', 'status'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'session_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'type' => UserType::class,
            'status' => UserStatus::class,
            'inactive_by_branch' => 'boolean',
            'notification_preferences' => 'array',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * A branch user whose branch is suspended or offboarded: can't be
     * switched on or added until the branch is active again (UX-74).
     */
    public function branchIsStopped(): bool
    {
        return $this->isType(UserType::Branch) && $this->branch !== null && $this->branch->isStopped();
    }

    /**
     * Whether this user must set up 2FA before using their portal: everyone
     * (partners too since 2026-12-01) where 2FA is on (App\Support\TwoFactor).
     */
    public function mustSetUpTwoFactor(): bool
    {
        return TwoFactor::on()
            && config('paygate.auth.enforce_two_factor')
            && ! $this->hasEnabledTwoFactorAuthentication();
    }

    public function isType(UserType $type): bool
    {
        return $this->type === $type;
    }

    /**
     * Status for display: active or inactive (stored as `suspended`).
     */
    public function displayStatus(): string
    {
        return $this->isActive() ? 'active' : 'inactive';
    }

    /**
     * The partner or branch the user works for (null for admins).
     */
    public function organisationId(): ?string
    {
        return $this->partner_id ?? $this->branch_id;
    }

    /**
     * True when this user is the only active super admin left, so they must
     * not be suspended or given another role.
     */
    public function isLastActiveSuperAdmin(): bool
    {
        if (! $this->isActive() || $this->role->slug !== SystemRoles::ADMIN_SUPER) {
            return false;
        }

        return ! self::query()
            ->whereKeyNot($this->getKey())
            ->where('status', UserStatus::Active)
            ->whereRelation('role', 'slug', SystemRoles::ADMIN_SUPER)
            ->exists();
    }

    /** Super admins alone open the QA Checklist and Section rollout, and always see every section. */
    public function isSuperAdmin(): bool
    {
        return $this->type === UserType::Admin && $this->role->slug === SystemRoles::ADMIN_SUPER;
    }

    /**
     * The main admins: the built-in Super admin and Admin roles. Not
     * Operations, Finance, Viewer or custom admin roles, whatever
     * permissions they hold. They alone open Guide › Deposit Cases.
     */
    public function isMainAdmin(): bool
    {
        return $this->type === UserType::Admin
            && $this->role->isActive()
            && in_array($this->role->slug, [SystemRoles::ADMIN_SUPER, SystemRoles::ADMIN_FULL], true);
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<Partner, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Whether this person wants this alert in the bell (on unless turned
     * off under Profile & settings › Notifications).
     */
    public function wantsAlert(Alert $alert): bool
    {
        return ($this->notification_preferences[$alert->value] ?? true) !== false;
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->isActive()
            && $permission->allowedFor($this->type)
            && $this->role->grants($permission);
    }

    /**
     * Permission names for the frontend (UI hints only — the server always re-checks).
     *
     * @return list<string>
     */
    public function permissionNames(): array
    {
        if (! $this->isActive() || ! $this->role->isActive()) {
            return [];
        }

        return array_values(array_filter(
            $this->role->permissionValues(),
            fn (string $value) => Permission::tryFrom($value)?->allowedFor($this->type) ?? false,
        ));
    }

    /**
     * The authenticator-app QR code. Fortify's own version reads the
     * `login` form field name off the user, which is not a column, so the
     * app showed "PayGate : Untitled". Label it with the username instead.
     */
    public function twoFactorQrCodeUrl(): string
    {
        return app(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            (string) config('app.name'),
            (string) ($this->username ?: $this->name),
            Fortify::currentEncrypter()->decrypt($this->two_factor_secret),
        );
    }
}
