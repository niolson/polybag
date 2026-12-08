<?php

namespace App\Filament\Widgets;

use App\Enums\ShipmentGrouping;

class OpenShipmentsByShippingMethodWidget extends OpenShipmentsBreakdownWidget
{
    protected static ?int $sort = -1;

    protected static function grouping(): ShipmentGrouping
    {
        return ShipmentGrouping::ShippingMethod;
    }
}
