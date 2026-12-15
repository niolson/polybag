<?php

namespace App\DataTransferObjects\Shipping;

use App\Enums\AmazonOrderProgram;

/**
 * Hypothetical package inputs for the dry-run shipping rule simulator
 * (`shipping-rules-redesign/06`). Constructed in memory — never written to the
 * database.
 */
final readonly class HypotheticalPackageInput
{
    /**
     * @param  list<AmazonOrderProgram>  $amazonPrograms
     */
    public function __construct(
        public ?int $shippingMethodId,
        public ?int $clientId = null,
        public ?int $locationId = null,
        public ?string $country = 'US',
        public ?string $region = null,
        public ?string $postalCode = null,
        public string $addressType = 'residential',
        public bool $isPoBox = false,
        public ?float $weight = null,
        public ?float $orderValue = null,
        public ?int $itemCount = null,
        public ?int $channelId = null,
        public array $amazonPrograms = [],
        public ?float $length = null,
        public ?float $width = null,
        public ?float $height = null,
    ) {}

    public function hasDimensions(): bool
    {
        return $this->length !== null || $this->width !== null || $this->height !== null;
    }
}
