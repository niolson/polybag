<?php

namespace App\Enums;

use App\Models\Channel;
use App\Models\Client;
use App\Models\ShippingMethod;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the Dashboard breaks open Shipments down by: one row per record a
 * Shipment column names, and a row for Shipments that name none.
 */
enum ShipmentGrouping: string
{
    case Channel = 'channel';
    case ShippingMethod = 'shipping_method';
    case Client = 'client';

    /**
     * @return 'client_id'|'channel_id'|'shipping_method_id'
     */
    public function column(): string
    {
        return match ($this) {
            self::Channel => 'channel_id',
            self::ShippingMethod => 'shipping_method_id',
            self::Client => 'client_id',
        };
    }

    /**
     * @return Builder<Channel>|Builder<ShippingMethod>|Builder<Client>
     */
    public function records(): Builder
    {
        return match ($this) {
            self::Channel => Channel::query(),
            self::ShippingMethod => ShippingMethod::query(),
            self::Client => Client::query(),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Channel => 'Channel',
            self::ShippingMethod => 'Shipping Method',
            self::Client => 'Client',
        };
    }

    /**
     * The name of the row for Shipments with no record. `client_id` is
     * required, so a Client breakdown never has one.
     */
    public function noneLabel(): string
    {
        return match ($this) {
            self::Channel => 'No channel',
            self::ShippingMethod => 'No shipping method',
            self::Client => 'No client',
        };
    }

    /**
     * The Shipments list filters for a row's Shipments, as named arguments to
     * `ShipmentResource::openShipmentsUrl()`; a null ID is the "none" row.
     *
     * @return array<string, int|bool>
     */
    public function listFilters(?int $recordId): array
    {
        return match ($this) {
            self::Channel => $recordId === null ? ['withoutChannel' => true] : ['channelId' => $recordId],
            self::ShippingMethod => $recordId === null ? ['withoutShippingMethod' => true] : ['shippingMethodId' => $recordId],
            self::Client => $recordId === null ? [] : ['clientId' => $recordId],
        };
    }

    /**
     * A row's slice as named arguments to the wave pages' `waveUrl()`. A Channel
     * or Shipping Method row counts across Clients, so it names no Client.
     *
     * @return array<string, int>
     */
    public function waveFilters(int $recordId): array
    {
        return match ($this) {
            self::Channel => ['channelId' => $recordId],
            self::ShippingMethod => ['shippingMethodId' => $recordId],
            self::Client => ['clientId' => $recordId],
        };
    }

    public function cacheKey(): string
    {
        return "widget:open_shipments_by_{$this->value}:v1";
    }
}
