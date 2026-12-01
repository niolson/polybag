<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ShippingMethodAlias;
use App\Models\User;

/**
 * An alias decides which method an imported order gets, so it is part of the
 * method's configuration: an Admin changes it, a Manager may look
 * (`warehouse-permissions/02`).
 */
class ShippingMethodAliasPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function view(User $user, ShippingMethodAlias $alias): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function create(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function update(User $user, ShippingMethodAlias $alias): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function delete(User $user, ShippingMethodAlias $alias): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    /**
     * Filament's bulk delete asks this, not delete(), so it must be as strict.
     */
    public function deleteAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }
}
