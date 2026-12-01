<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ShippingMethodPostageSource;
use App\Models\User;

/**
 * Who may say which sources sell for a shipping method —
 * `carrier-catalog-reset/09`.
 *
 * An Admin decides; a Manager may look, as with the rest of the method's
 * configuration (`warehouse-permissions/02`).
 */
class ShippingMethodPostageSourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function view(User $user, ShippingMethodPostageSource $row): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function create(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function update(User $user, ShippingMethodPostageSource $row): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function delete(User $user, ShippingMethodPostageSource $row): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function deleteAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }
}
