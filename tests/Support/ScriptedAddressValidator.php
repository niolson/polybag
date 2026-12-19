<?php

namespace Tests\Support;

use App\Contracts\AddressValidationInterface;
use App\DataTransferObjects\AddressValidationResult;
use App\Enums\AddressValidator;
use App\Enums\Deliverability;
use App\Enums\ValidationReason;
use App\Models\Shipment;
use Closure;

/**
 * An address validator that gives the answer a test asks for, counts how often
 * it is asked, and can run something while "the validator is being asked".
 */
class ScriptedAddressValidator implements AddressValidationInterface
{
    public const SETTLED = 'settled';

    public const INCONCLUSIVE = 'inconclusive';

    public const UNAVAILABLE = 'unavailable';

    public int $calls = 0;

    /**
     * @param  (Closure(Shipment): void)|null  $during  Runs while the validator is asked
     */
    public function __construct(
        public Deliverability $deliverability = Deliverability::Yes,
        public ?string $message = null,
        public string $outcome = self::SETTLED,
        public ?Closure $during = null,
    ) {}

    public function validator(): AddressValidator
    {
        return AddressValidator::Fake;
    }

    public function supports(string $country): bool
    {
        return true;
    }

    public function validate(Shipment $shipment): AddressValidationResult
    {
        $this->calls++;

        if ($this->during !== null) {
            ($this->during)($shipment);
        }

        if ($this->outcome === self::UNAVAILABLE) {
            return AddressValidationResult::unavailable();
        }

        $shipment->forceFill(['validation_message' => $this->message]);

        if ($this->outcome === self::INCONCLUSIVE) {
            return AddressValidationResult::inconclusive(ValidationReason::NoMatch);
        }

        $shipment->forceFill([
            'checked' => in_array($this->deliverability, Deliverability::confirmed(), true),
            'deliverability' => $this->deliverability,
        ]);

        return AddressValidationResult::settled();
    }
}
