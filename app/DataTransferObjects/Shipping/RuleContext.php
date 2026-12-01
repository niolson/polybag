<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\DestinationZone;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Collection;

/**
 * What shipping-rule conditions read about one shipment, worked out once per
 * evaluation (shipping-rules PRD decision 8).
 *
 * The destination prefers the validated address. A US territory is its own
 * country (`PR`, `GU`, `VI`, `AS`, `MP`) whether the import filed it as
 * country `US` with state `PR` or as country `PR`. A missing country stays
 * null, rather than taking {@see AddressData}'s `US` fallback, so a condition
 * that needs one can say it cannot tell.
 */
final readonly class RuleContext
{
    /**
     * @param  Collection<int, ShipmentItem>  $items  item lines, with their products
     */
    public function __construct(
        public Shipment $shipment,
        public ?Package $package,
        public ?Location $location,
        public Collection $items,
        public AddressData $address,
        public ?string $country,
        public ?string $region,
        public ?string $postalCode,
    ) {}

    /**
     * The Location is the Package's, else the Shipment's; either may be unset.
     */
    public static function for(Shipment $shipment, ?Package $package = null): self
    {
        $shipment->loadMissing(['shipmentItems.product', 'location']);
        $package?->loadMissing('location');

        $country = self::code($shipment->validated_country ?? $shipment->country);
        $region = self::code($shipment->validated_state_or_province ?? $shipment->state_or_province);
        $territories = DestinationZone::UsTerritories->states();

        if ($country === 'US' && in_array($region, $territories, true)) {
            [$country, $region] = [$region, null];
        } elseif ($region !== null && $region === $country && in_array($country, $territories, true)) {
            $region = null;
        }

        return new self(
            shipment: $shipment,
            package: $package,
            location: $package->location ?? $shipment->location,
            items: $shipment->shipmentItems,
            address: AddressData::fromShipment($shipment),
            country: $country,
            region: $region,
            postalCode: self::code($shipment->validated_postal_code ?? $shipment->postal_code),
        );
    }

    public function isUsTerritory(): bool
    {
        return in_array($this->country, DestinationZone::UsTerritories->states(), true);
    }

    private static function code(?string $value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }
}
