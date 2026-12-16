<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Manifest;
use App\Models\User;

class ManifestPolicy
{
    /**
     * An active Manager and up, the same as End of Day. The PDF route sits
     * outside the panel, so the panel's own check that the user is still
     * active does not run there. No Location check: End of Day already lets a
     * manager switch Location.
     */
    public function view(User $user, Manifest $manifest): bool
    {
        return $user->active && $user->role->isAtLeast(Role::Manager);
    }
}
