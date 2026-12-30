<?php

namespace App\DataTransferObjects\Shipping;

use App\Models\PackageItem;
use App\Models\Product;
use App\Models\ShipmentItem;
use App\Support\Gtin;

readonly class CustomsItem
{
    /**
     * The three identifiers are the EU product identifiers, each null when the
     * product has nothing to say: the M-PID (the seller's SKU), the NS-PID (the
     * manufacturer's part number) and the S-PID (a GTIN).
     */
    public function __construct(
        public string $description,
        public int $quantity,
        public float $unitValue,
        public float $weight,
        public ?string $hsTariffNumber = null,
        public ?string $countryOfOrigin = null,
        public ?string $merchantProductId = null,
        public ?string $manufacturerProductId = null,
        public ?string $standardProductId = null,
    ) {}

    public static function fromPackageItem(PackageItem $packageItem): self
    {
        return self::fromProduct(
            $packageItem->product,
            $packageItem->quantity,
            // No value is 0, never a stand-in: `CustomsReadiness` blocks it.
            $packageItem->declaredUnitValue(),
        );
    }

    public static function fromShipmentItem(ShipmentItem $shipmentItem, ?int $quantity = null): self
    {
        return self::fromProduct(
            $shipmentItem->product,
            $quantity ?? $shipmentItem->quantity,
            $shipmentItem->value === null ? null : (float) $shipmentItem->value,
        );
    }

    private static function fromProduct(Product $product, int $quantity, ?float $unitValue): self
    {
        return new self(
            description: $product->description ?? $product->name,
            quantity: $quantity,
            unitValue: $unitValue ?? 0.0,
            weight: (float) ($product->weight ?? 0.1),
            hsTariffNumber: $product->hs_tariff_number,
            countryOfOrigin: self::blankToNull($product->country_of_origin),
            merchantProductId: self::blankToNull($product->sku),
            manufacturerProductId: self::blankToNull($product->manufacturer_part_number),
            standardProductId: self::standardProductIdFor($product->gtin, $product->barcode),
        );
    }

    /**
     * This item with another unit weight and everything else carried over, so a
     * field added later cannot be dropped by a caller rebuilding the item by hand.
     */
    public function withWeight(float $weight): self
    {
        return new self(...array_merge(get_object_vars($this), ['weight' => $weight]));
    }

    /**
     * This item with another unit value, as {@see withWeight()} does for weight.
     */
    public function withUnitValue(float $unitValue): self
    {
        return new self(...array_merge(get_object_vars($this), ['unitValue' => $unitValue]));
    }

    /**
     * The product's GTIN, else its scan barcode when that is a GTIN. A barcode
     * that is not one — an internal Code 128 label — is never declared as one.
     */
    private static function standardProductIdFor(?string $gtin, ?string $barcode): ?string
    {
        foreach ([$gtin, $barcode] as $candidate) {
            if (Gtin::isValid($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function blankToNull(?string $value): ?string
    {
        return filled($value) ? trim($value) : null;
    }
}
