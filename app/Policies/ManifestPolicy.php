<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Manifest;
use App\Models\User;

class ManifestPolicy
{
    /**
     * Manager and up, the same as End of Day. No Location check: End of Day
     * already lets a manager switch Location.
     */
    public function view(User $user, Manifest $manifest): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }
}
