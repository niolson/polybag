<?php

namespace App\Models;

use App\Enums\Role;
use App\Services\PasswordPolicyService;
use App\Services\ViewAsRole;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\Email\Concerns\InteractsWithEmailAuthentication;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property Role $role
 */
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasEmailAuthentication
{
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, InteractsWithEmailAuthentication, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'password_changed_at',
        'role',
        'auto_ship_enabled',
        'pack_slip_batch_size',
        'location_id',
        'active',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'pack_slip_batch_size' => 25,
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            'locked_until' => 'datetime',
            'auto_ship_enabled' => 'boolean',
            'pack_slip_batch_size' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * Track password changes automatically.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('password') && $user->password !== null) {
                $user->password_changed_at = now();
            }
        });

        static::saved(function (User $user): void {
            if ($user->wasChanged('password') && $user->getOriginal('password') !== null) {
                $user->passwordHistories()->create([
                    'password_hash' => $user->getOriginal('password'),
                ]);

                app(PasswordPolicyService::class)->pruneHistory($user);
            }
        });
    }

    /**
     * @return HasMany<PasswordHistory, $this>
     */
    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class)->latest();
    }

    /**
     * Whether this user has a local password (vs SSO-only).
     */
    public function hasLocalPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * The account label shown in an authenticator app, qualified with this
     * instance's host so entries from different instances can be told apart.
     * The host comes from APP_URL, never the request, so it cannot be spoofed.
     */
    public function getAppAuthenticationHolderName(): string
    {
        $holder = $this->email ?? $this->username ?? $this->name;
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? "{$holder} ({$host})" : $holder;
    }

    /**
     * The role the app treats this user as: their stored role, or a lower one
     * they chose to view the app as in a dev or demo install ({@see ViewAsRole}).
     * Only the read is overridden; the stored value never changes.
     *
     * This accessor is also the enum cast. Eloquent cannot pair an enum cast
     * with an accessor on one attribute: serializing the model fails.
     *
     * @return Attribute<Role|null, Role|string|null>
     */
    protected function role(): Attribute
    {
        return Attribute::make(
            get: fn (): ?Role => app(ViewAsRole::class)->overrideFor($this) ?? $this->actualRole(),
            set: fn (Role|string|null $value): ?string => $value === null
                ? null
                : ($value instanceof Role ? $value : Role::from($value))->value,
        )->withoutObjectCaching();
    }

    /**
     * The role stored on the user, ignoring any view-as override.
     */
    public function actualRole(): ?Role
    {
        $stored = $this->attributes['role'] ?? null;

        return $stored === null ? null : Role::tryFrom((string) $stored);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active;
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function resolveLocation(): ?Location
    {
        return $this->location ?? Location::getDefault();
    }
}
