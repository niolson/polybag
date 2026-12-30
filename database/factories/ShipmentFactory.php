<?php

namespace Database\Factories;

use App\Enums\Deliverability;
use App\Enums\DutiesTerms;
use App\Enums\PickingStatus;
use App\Enums\RecipientTaxIdType;
use App\Enums\TaxRegistrationRegime;
use App\Models\Channel;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Services\ClientContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    protected $model = Shipment::class;

    public function definition(): array
    {
        return [
            'client_id' => app(ClientContext::class)->id(),
            'shipment_reference' => fake()->regexify('[A-Z]{2}[0-9]{8}'),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'company' => fake()->optional()->company(),
            // Within every carrier's limits (FedEx street 35, USPS city 28), which a
            // label is refused over rather than cut: a test wanting a long line sets one.
            'address1' => rtrim(mb_substr(fake()->streetAddress(), 0, 35)),
            'address2' => fake()->optional()->secondaryAddress(),
            'city' => rtrim(mb_substr(fake()->city(), 0, 28)),
            'state_or_province' => fake()->stateAbbr(),
            'postal_code' => fake()->postcode(),
            'country' => 'US',
            'phone' => fake()->optional()->phoneNumber(),
            'phone_extension' => null,
            'email' => fake()->optional()->email(),
            'value' => fake()->randomFloat(2, 10, 500),
            'currency' => 'USD',
            'checked' => false,
            'deliverability' => Deliverability::NotChecked,
            'shipping_method_id' => ShippingMethod::factory(),
            'channel_reference' => null,
            'channel_id' => Channel::factory(),
            'status' => 'open',
            'reopened_by_manager' => false,
            'picking_status' => PickingStatus::Pending,
        ];
    }

    public function validated(): static
    {
        return $this->state(fn (array $attributes): array => [
            'checked' => true,
            'deliverability' => Deliverability::Yes,
            'validation_message' => 'Address confirmed deliverable',
            'validated_address1' => $attributes['address1'],
            'validated_city' => $attributes['city'],
            'validated_state_or_province' => $attributes['state_or_province'],
            'validated_postal_code' => $attributes['postal_code'],
            'validated_country' => $attributes['country'],
        ]);
    }

    public function undeliverable(): static
    {
        return $this->state(fn (): array => [
            'checked' => true,
            'deliverability' => Deliverability::No,
            'validation_message' => 'Address found but not confirmed as deliverable',
        ]);
    }

    public function partlyVerified(): static
    {
        return $this->state(fn (): array => [
            'checked' => true,
            'deliverability' => Deliverability::Partial,
            'validation_message' => 'Primary address confirmed, secondary number missing',
        ]);
    }

    /**
     * Every validator answered and none could settle the address.
     */
    public function validationExhausted(): static
    {
        return $this->state(fn (): array => [
            'checked' => false,
            'deliverability' => Deliverability::No,
            'validation_message' => 'Multiple addresses were found for the information you entered.',
            'validation_attempted_at' => now()->subHour(),
        ]);
    }

    public function held(string $reason = 'Customer asked us to wait'): static
    {
        return $this->state(fn (): array => [
            'on_hold' => true,
            'hold_reason' => $reason,
        ]);
    }

    /**
     * Address validation has not answered for the current address yet.
     */
    public function awaitingValidation(): static
    {
        return $this->state(fn (): array => [
            'awaiting_validation' => true,
        ]);
    }

    public function shipped(): static
    {
        return $this->state(fn (): array => [
            'status' => 'shipped',
            'status_origin' => 'polybag',
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => 'cancelled',
            'status_origin' => 'manager',
        ]);
    }

    public function reopenedByManager(): static
    {
        return $this->state(fn (): array => [
            'status' => 'open',
            'status_origin' => 'manager',
            'reopened_by_manager' => true,
        ]);
    }

    /**
     * Closed by its originating connection rather than by PolyBag or a manager.
     */
    public function closedBySource(string $status = 'cancelled'): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'status_origin' => 'source',
            'status_changed_at' => now(),
        ]);
    }

    /**
     * Create an international shipment (non-US).
     */
    public function international(): static
    {
        return $this->state(fn (): array => [
            'country' => fake()->randomElement(['CA', 'MX', 'GB', 'DE', 'FR', 'AU', 'JP']),
            'state_or_province' => fake()->stateAbbr(),
            'postal_code' => fake()->postcode(),
        ]);
    }

    /**
     * Create a shipment with residential flag set.
     */
    public function residential(): static
    {
        return $this->state(fn (): array => [
            'residential' => true,
            'validated_residential' => true,
        ]);
    }

    /**
     * Create a shipment with commercial flag set.
     */
    public function commercial(): static
    {
        return $this->state(fn (): array => [
            'residential' => false,
            'validated_residential' => false,
            'company' => fake()->company(),
        ]);
    }

    /**
     * Create a shipment without a shipping method (for testing rate shopping).
     */
    public function withoutShippingMethod(): static
    {
        return $this->state(fn (): array => [
            'shipping_method_id' => null,
        ]);
    }

    /**
     * A Brazilian order carrying every customs field, each a synthetic value of
     * the right format: DDP, a seller IOSS registration, a CPF and an ITN.
     */
    public function withCustomsTerms(): static
    {
        return $this->state(fn (): array => [
            'country' => 'BR',
            'state_or_province' => 'SP',
            'postal_code' => '01000-000',
            'duties_terms' => DutiesTerms::Ddp,
            'seller_tax_regime' => TaxRegistrationRegime::Ioss,
            'seller_tax_number' => 'IM0000000001',
            'recipient_tax_id_type' => RecipientTaxIdType::Cpf,
            'recipient_tax_id' => '12345678909',
            'export_itn' => 'X00000000000001',
        ]);
    }
}
