<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\DestinationZone;
use App\Models\Location;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Support\DimensionalWeight;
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
        public ?DimensionalWeight $dimensionalWeight = null,
    ) {}

    /**
     * The Location is the Package's, else the Shipment's; either may be unset.
     */
    public static function for(Shipment $shipment, ?Package $package = null): self
    {
        $shipment->loadMissing(['shipmentItems.product', 'location']);
        $package?->loadMissing(['location', 'boxSize']);

        $country = self::code($shipment->validated_country ?? $shipment->country);
        $region = self::code($shipment->validated_state_or_province ?? $shipment->state_or_province);
        $territories = DestinationZone::UsTerritories->states();

        if ($country === 'US' && in_array($region, $territories, true)) {
            [$country, $region] = [$region, null];
        } elseif ($region !== null && $region === $country && in_array($country, $territories, true)) {
            $region = null;
        }

        $dimensionalWeight = $package !== null
            ? DimensionalWeight::fromDimensions(
                $package->length,
                $package->width,
                $package->height,
                $package->boxSize?->carrier_packaging,
            )
            : null;

        return new self(
            shipment: $shipment,
            package: $package,
            location: $package->location ?? $shipment->location,
            items: $shipment->shipmentItems,
            address: AddressData::fromShipment($shipment),
            country: $country,
            region: $region,
            postalCode: self::code($shipment->validated_postal_code ?? $shipment->postal_code),
            dimensionalWeight: $dimensionalWeight,
        );
    }

    /**
     * The Package's actual weight when present, else the sum of item product weights.
     */
    public function actualWeight(): float
    {
        if ($this->package !== null && $this->package->weight !== null) {
            return (float) $this->package->weight;
        }

        return (float) $this->items->sum(fn (ShipmentItem $item): int|float => $item->quantity * ($item->product->weight ?? 0));
    }

    /**
     * Greater of actual weight and reference ÷139 dimensional weight, falling
     * back to actual weight when dimensions are absent or flat-rate.
     */
    public function effectiveWeight(): float
    {
        $actual = $this->actualWeight();
        $dimWeight = $this->dimensionalWeight?->dimWeight;

        if ($dimWeight === null) {
            return $actual;
        }

        return max($actual, (float) $dimWeight);
    }

    /**
     * Whole-pound excess of reference ÷139 dimensional weight over rounded-up
     * actual weight (`max(0, dimWeight - ceil(actualWeight))`).
     *
     * Returns `0.0` for flat-rate packaging (never DIM-billed), and `null`
     * when dimensions are absent or actual weight is non-positive.
     */
    public function dimExcess(): ?float
    {
        if ($this->dimensionalWeight === null) {
            return null;
        }

        if ($this->dimensionalWeight->isFlatRate) {
            return 0.0;
        }

        $dimWeight = $this->dimensionalWeight->dimWeight;
        $actual = $this->actualWeight();

        if ($dimWeight === null || $actual <= 0) {
            return null;
        }

        return max(0.0, (float) $dimWeight - ceil($actual));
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
