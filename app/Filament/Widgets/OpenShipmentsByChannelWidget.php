<?php

namespace App\Filament\Widgets;

use App\Enums\ShipmentGrouping;

class OpenShipmentsByChannelWidget extends OpenShipmentsBreakdownWidget
{
    protected static ?int $sort = -2;

    protected static function grouping(): ShipmentGrouping
    {
        return ShipmentGrouping::Channel;
    }
}
