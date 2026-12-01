<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ShippingRule;
use App\Models\User;

/**
 * A rule steers what automation buys, so it is part of the method's
 * configuration: an Admin changes it, a Manager may look
 * (`warehouse-permissions/02`).
 */
class ShippingRulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function view(User $user, ShippingRule $rule): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function create(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function update(User $user, ShippingRule $rule): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function delete(User $user, ShippingRule $rule): bool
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

    /**
     * Dragging rules changes their priority. Filament allows a reorder when the
     * policy has no such method, so it must be here.
     */
    public function reorder(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }
}
