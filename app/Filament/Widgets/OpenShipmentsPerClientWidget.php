<?php

namespace App\Filament\Widgets;

use App\Enums\ShipmentGrouping;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use App\Services\SettingsService;

class OpenShipmentsPerClientWidget extends OpenShipmentsBreakdownWidget
{
    protected static ?int $sort = 0;

    protected static function grouping(): ShipmentGrouping
    {
        return ShipmentGrouping::Client;
    }

    public static function canView(): bool
    {
        return parent::canView()
            && (bool) app(SettingsService::class)->get('multi_client_enabled', false);
    }

    /**
     * The Client's edit page, for those who may edit it (Admins).
     *
     * @param  array<string, mixed>  $record
     */
    protected function nameUrl(array $record): ?string
    {
        // The policy decides by role, so an unsaved Client with the row's key
        // stands in for loading each row's Client.
        $client = (new Client)->forceFill(['id' => $record['record_id']]);

        return ClientResource::canEdit($client)
            ? ClientResource::getUrl('edit', ['record' => $record['record_id']])
            : null;
    }
}
