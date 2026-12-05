<?php

namespace App\Services;

use App\Enums\AppMode;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Lets someone in a dev or demo install see the app as a lower role without
 * signing in as another user.
 *
 * The choice lives in the session and only ever lowers: the stored role is the
 * ceiling, so nobody can view the app as more than they are. Production ignores
 * it entirely, even if a session still holds one. Nothing is written to the
 * user's row; {@see User::role()} reads the override, and {@see User::actualRole()}
 * reads what is stored.
 */
class ViewAsRole
{
    private const SESSION_KEY = 'view_as_role';

    public function isAvailable(): bool
    {
        return in_array(AppMode::current(), [AppMode::Dev, AppMode::Demo], true);
    }

    /**
     * The roles this user may view the app as, lowest first. Only their stored
     * role and those beneath it.
     *
     * @return list<Role>
     */
    public function choicesFor(User $user): array
    {
        $actual = $user->actualRole();

        if ($actual === null || ! $this->isAvailable()) {
            return [];
        }

        return array_values(array_filter(
            Role::cases(),
            fn (Role $role): bool => $actual->isAtLeast($role),
        ));
    }

    /**
     * The lower role this user is viewing the app as, or null when they see it
     * as themselves.
     */
    public function overrideFor(User $user): ?Role
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $stored = $this->session()?->get(self::SESSION_KEY);

        if (! is_array($stored) || (string) ($stored['user_id'] ?? '') !== (string) $user->getKey()) {
            return null;
        }

        $override = Role::tryFrom((string) ($stored['role'] ?? ''));
        $actual = $user->actualRole();

        if ($override === null || $actual === null || $override === $actual || ! $actual->isAtLeast($override)) {
            return null;
        }

        return $override;
    }

    /**
     * View the app as the given role; the user's own role clears the override.
     */
    public function switchTo(User $user, Role $role): void
    {
        $session = $this->session();

        if ($session === null) {
            return;
        }

        if ($role === $user->actualRole()) {
            $session->forget(self::SESSION_KEY);

            return;
        }

        $session->put(self::SESSION_KEY, ['user_id' => $user->getKey(), 'role' => $role->value]);
    }

    /**
     * The current request's session. Queue jobs and console commands have none,
     * so a user model loaded there always carries its stored role.
     */
    private function session(): ?Session
    {
        $request = request();

        return $request->hasSession() ? $request->session() : null;
    }
}
