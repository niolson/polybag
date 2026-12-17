<?php

namespace App\Policies;

use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SettingsService;

class ShipmentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Shipment $shipment): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->role->isAtLeast(Role::Admin);
    }

    public function update(User $user, Shipment $shipment): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    public function delete(User $user, Shipment $shipment): bool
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
     * Placing, updating and releasing a hold is a manager's call: it decides
     * what the floor may work on (`shipment-holds/01`).
     */
    public function hold(User $user, Shipment $shipment): bool
    {
        return $this->holdAny($user);
    }

    /**
     * The Shipments list's bulk Put on Hold and Release Hold.
     */
    public function holdAny(User $user): bool
    {
        return $user->role->isAtLeast(Role::Manager);
    }

    /**
     * Pack slips are floor paperwork: every role that packs may print them, unless
     * PolyBag does not print pack slips at all.
     */
    public function printPackSlip(User $user, Shipment $shipment): bool
    {
        return app(SettingsService::class)->packSlipsEnabled();
    }

    /**
     * Whether another package may be packed and bought for this shipment. Once
     * it has shipped, another package is a reshipment — a lost or damaged
     * parcel, or the wrong item sent — and a second spend on postage, so it
     * is a manager's decision.
     */
    public function reship(User $user, Shipment $shipment): bool
    {
        return $shipment->status !== ShipmentStatus::Shipped
            || $user->role->isAtLeast(Role::Manager);
    }
}
