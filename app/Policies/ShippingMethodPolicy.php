<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ShippingMethod;
use App\Models\User;

/**
 * A shipping method decides what automation may buy, so changing one is
 * Admin-only; a Manager may look (`warehouse-permissions/02`).
 */
class ShippingMethodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function view(User $user, ShippingMethod $shippingMethod): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function create(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function update(User $user, ShippingMethod $shippingMethod): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function delete(User $user, ShippingMethod $shippingMethod): bool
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
