<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\Enums\AuditAction;
use App\Filament\Resources\ShipmentResource;
use App\Models\AuditLog;
use App\Models\Shipment;
use Filament\Resources\Pages\CreateRecord;

class CreateShipment extends CreateRecord
{
    protected static string $resource = ShipmentResource::class;

    /**
     * A Shipment made by hand, named by its reference and nothing else from
     * the order (`audit-log-coverage/01`).
     */
    protected function afterCreate(): void
    {
        $shipment = $this->getRecord();

        if (! $shipment instanceof Shipment) {
            return;
        }

        AuditLog::record(
            AuditAction::ModelCreated,
            $shipment,
            newValues: ['shipment_reference' => $shipment->shipment_reference],
            metadata: ['source' => 'edit', 'reason' => 'Created by hand'],
        );
    }
}
