<?php

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\CarrierPackaging;
use App\Enums\DestinationZone;
use App\Enums\RuleConditionOutcome;
use App\Models\BoxSize;
use App\Models\Channel;
use App\Models\Location;
use App\Models\Package;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\SettingsService;
use App\Services\ShippingRules\Conditions\AddressTypeCondition;
use App\Services\ShippingRules\Conditions\AmazonProgramCondition;
use App\Services\ShippingRules\Conditions\ChannelCondition;
use App\Services\ShippingRules\Conditions\DestinationCondition;
use App\Services\ShippingRules\Conditions\DimExcessCondition;
use App\Services\ShippingRules\Conditions\EffectiveWeightCondition;
use App\Services\ShippingRules\Conditions\ItemCountCondition;
use App\Services\ShippingRules\Conditions\OrderValueCondition;
use App\Services\ShippingRules\Conditions\PostalCodeCondition;
use App\Services\ShippingRules\Conditions\WeightCondition;
use App\Services\ShippingRules\ShippingRuleConditions;

/**
 * @param  array<string, mixed>  $attributes
 */
function conditionContext(array $attributes = [], ?Package $package = null): RuleContext
{
    $shipment = Shipment::factory()->create($attributes);

    return RuleContext::for($shipment->fresh(), $package);
}

/**
 * An address with no country at all, which the schema only lets an unsaved
 * Shipment have, so a hand-edited or future row is covered too.
 */
function noCountryContext(): RuleContext
{
    return RuleContext::for(Shipment::factory()->make(['country' => null, 'state_or_province' => null]));
}

/**
 * @param  array<string, mixed>  $data
 */
function evaluateCondition(string $class, RuleContext $context, array $data): RuleConditionOutcome
{
    return app($class)->evaluate($context, $data);
}

describe('negation', function (): void {
    it('swaps a match and a non-match and leaves unreadable alone', function (): void {
        expect(RuleConditionOutcome::Matched->negated())->toBe(RuleConditionOutcome::NotMatched)
            ->and(RuleConditionOutcome::NotMatched->negated())->toBe(RuleConditionOutcome::Matched)
            ->and(RuleConditionOutcome::Unreadable->negated())->toBe(RuleConditionOutcome::Unreadable)
            ->and(RuleConditionOutcome::Matched->negatedWhen(false))->toBe(RuleConditionOutcome::Matched);
    });
});

describe('the registry', function (): void {
    it('registers each condition once, by its key', function (): void {
        $registry = app(ShippingRuleConditions::class);
        $keys = array_map(fn (ShippingRuleCondition $condition): string => $condition->key(), $registry->all());

        expect($keys)->toBe(array_unique($keys))
            ->and($keys)->toBe(['weight', 'effective_weight', 'dim_excess', 'order_value', 'item_count', 'destination', 'postal_code', 'channel', 'address_type', 'amazon_program'])
            ->and($registry->find('weight'))->toBeInstanceOf(WeightCondition::class)
            ->and($registry->find('effective_weight'))->toBeInstanceOf(EffectiveWeightCondition::class)
            ->and($registry->find('dim_excess'))->toBeInstanceOf(DimExcessCondition::class)
            ->and($registry->find('residential'))->toBeNull()
            ->and($registry->find('future_condition_type'))->toBeNull();
    });

    it('summarizes the conditions it knows and skips the rest', function (): void {
        expect(app(ShippingRuleConditions::class)->summarize([
            ['type' => 'weight', 'data' => ['operator' => '>=', 'value' => 16]],
            ['type' => 'future_condition_type', 'data' => []],
            ['type' => 'order_value', 'data' => ['operator' => 'between', 'value' => 10, 'max_value' => 50]],
            'not a condition',
        ]))->toBe('Weight >= 16lbs, Value $10–$50')
            ->and(app(ShippingRuleConditions::class)->summarize([]))->toBeNull();
    });
});

describe('RuleContext', function (): void {
    it('reads a US territory as its own country under either import encoding', function (array $address): void {
        $context = conditionContext($address);

        expect($context->country)->toBe('PR')
            ->and($context->region)->toBeNull()
            ->and($context->isUsTerritory())->toBeTrue();
    })->with([
        'country US, state PR' => [['country' => 'US', 'state_or_province' => 'PR']],
        'country PR, no state' => [['country' => 'PR', 'state_or_province' => null]],
        'country PR, state PR' => [['country' => 'pr', 'state_or_province' => 'pr']],
        'validated as US / PR' => [['country' => 'PR', 'state_or_province' => null, 'validated_country' => 'US', 'validated_state_or_province' => 'PR']],
    ]);

    it('prefers the validated destination', function (): void {
        $context = conditionContext([
            'country' => 'US', 'state_or_province' => 'XX', 'postal_code' => '00000',
            'validated_country' => 'US', 'validated_state_or_province' => 'ny', 'validated_postal_code' => '10001-1234',
        ]);

        expect($context->country)->toBe('US')
            ->and($context->region)->toBe('NY')
            ->and($context->postalCode)->toBe('10001-1234');
    });

    it('leaves a missing country unknown rather than assuming the US', function (): void {
        expect(noCountryContext()->country)->toBeNull();
    });

    it('takes the Package\'s Location, else the Shipment\'s', function (): void {
        $shipmentLocation = Location::factory()->create();
        $packageLocation = Location::factory()->create();
        $shipment = Shipment::factory()->create(['location_id' => $shipmentLocation->id]);
        $package = Package::factory()->create(['shipment_id' => $shipment->id, 'location_id' => $packageLocation->id]);

        expect(RuleContext::for($shipment, $package)->location->id)->toBe($packageLocation->id)
            ->and(RuleContext::for($shipment)->location->id)->toBe($shipmentLocation->id)
            ->and(RuleContext::for(Shipment::factory()->create(['location_id' => null]))->location)->toBeNull();
    });
});

describe('numeric conditions', function (): void {
    it('compares each operator', function (string $operator, array $values, RuleConditionOutcome $expected): void {
        $context = conditionContext(['value' => 100]);

        expect(evaluateCondition(OrderValueCondition::class, $context, ['operator' => $operator, ...$values]))->toBe($expected);
    })->with([
        '>= matches' => ['>=', ['value' => 100], RuleConditionOutcome::Matched],
        '>= does not' => ['>=', ['value' => 100.01], RuleConditionOutcome::NotMatched],
        '<= matches' => ['<=', ['value' => 100], RuleConditionOutcome::Matched],
        '<= does not' => ['<=', ['value' => 99], RuleConditionOutcome::NotMatched],
        'between matches' => ['between', ['value' => 50, 'max_value' => 150], RuleConditionOutcome::Matched],
        'between does not' => ['between', ['value' => 150, 'max_value' => 200], RuleConditionOutcome::NotMatched],
        'no value' => ['>=', [], RuleConditionOutcome::Unreadable],
        'a text value' => ['>=', ['value' => 'lots'], RuleConditionOutcome::Unreadable],
        'between with a text maximum' => ['between', ['value' => 1, 'max_value' => 'lots'], RuleConditionOutcome::Unreadable],
        'an unknown operator' => ['!=', ['value' => 10], RuleConditionOutcome::Unreadable],
    ]);

    it('weighs the Package, else the item lines', function (): void {
        $shipment = Shipment::factory()->create();
        $product = Product::factory()->create(['weight' => 3]);
        ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 2]);
        $package = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 20]);

        $withPackage = RuleContext::for($shipment->fresh(), $package);
        $withoutPackage = RuleContext::for($shipment->fresh());

        expect(evaluateCondition(WeightCondition::class, $withPackage, ['operator' => '>=', 'value' => 20]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(WeightCondition::class, $withoutPackage, ['operator' => 'between', 'value' => 6, 'max_value' => 6]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(WeightCondition::class, $withoutPackage, ['operator' => '>=', 'value' => 7]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(WeightCondition::class, $withoutPackage, ['operator' => '>=']))->toBe(RuleConditionOutcome::Unreadable);
    });

    it('weighs the item lines while the Package has no weight recorded', function (): void {
        $shipment = Shipment::factory()->create();
        $product = Product::factory()->create(['weight' => 3]);
        ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 2]);
        $unweighed = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => null]);
        $weighedAtZero = Package::factory()->create(['shipment_id' => $shipment->id, 'weight' => 0]);

        expect(evaluateCondition(WeightCondition::class, RuleContext::for($shipment->fresh(), $unweighed), ['operator' => 'between', 'value' => 6, 'max_value' => 6]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(WeightCondition::class, RuleContext::for($shipment->fresh(), $weighedAtZero), ['operator' => '<=', 'value' => 0]))->toBe(RuleConditionOutcome::Matched);
    });

    it('counts units across item lines', function (): void {
        $shipment = Shipment::factory()->create();
        ShipmentItem::factory()->count(3)->create(['shipment_id' => $shipment->id, 'quantity' => 2]);
        $context = RuleContext::for($shipment->fresh());

        expect(evaluateCondition(ItemCountCondition::class, $context, ['operator' => '>=', 'value' => 6]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(ItemCountCondition::class, $context, ['operator' => '<=', 'value' => 5]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(ItemCountCondition::class, $context, ['operator' => 'near', 'value' => 5]))->toBe(RuleConditionOutcome::Unreadable);
    });

    it('evaluates effective weight using max(actual, reference ÷139 DIM) and falls back cleanly', function (): void {
        $shipment = Shipment::factory()->create();
        $product = Product::factory()->create(['weight' => 2.5]);
        ShipmentItem::factory()->create(['shipment_id' => $shipment->id, 'product_id' => $product->id, 'quantity' => 2]);

        // 16 × 12 × 10 = 1920 in³ → ceil(1920 / 139) = 14 lb DIM vs 1.5 lb actual → 14 lb effective
        $bulkyLight = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 1.5,
            'length' => 16,
            'width' => 12,
            'height' => 10,
        ]);

        // Fractional dimension 10.25 × 8 × 7 rounds up to 11 × 8 × 7 = 616 in³ → 5 lb DIM vs 1.5 lb actual
        $fractional = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 1.5,
            'length' => 10.25,
            'width' => 8,
            'height' => 7,
        ]);

        // Heavy dense parcel: 20 lb actual in 10 × 8 × 6 (4 lb DIM) → 20 lb effective
        $denseHeavy = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 20,
            'length' => 10,
            'width' => 8,
            'height' => 6,
        ]);

        // Flat-rate packaging: DIM weight does not apply, uses actual weight (2 lb)
        $flatRateBox = BoxSize::factory()->create([
            'length' => 14,
            'width' => 12,
            'height' => 6,
            'carrier_packaging' => CarrierPackaging::UspsMediumFlatRateBox,
        ]);
        $flatRatePackage = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'box_size_id' => $flatRateBox->id,
            'weight' => 2.0,
            'length' => 14,
            'width' => 12,
            'height' => 6,
        ]);

        // No Package yet → falls back to summed item weight (2 × 2.5 = 5 lb)
        $withoutPackage = RuleContext::for($shipment->fresh());

        expect(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $bulkyLight), ['operator' => '>=', 'value' => 14]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $bulkyLight), ['operator' => '>=', 'value' => 15]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $fractional), ['operator' => '>=', 'value' => 5]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $denseHeavy), ['operator' => '>=', 'value' => 20]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $flatRatePackage), ['operator' => '<=', 'value' => 2]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, RuleContext::for($shipment->fresh(), $flatRatePackage), ['operator' => '>=', 'value' => 3]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, $withoutPackage, ['operator' => 'between', 'value' => 5, 'max_value' => 5]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(EffectiveWeightCondition::class, $withoutPackage, ['operator' => '>=']))->toBe(RuleConditionOutcome::Unreadable);

        $condition = app(EffectiveWeightCondition::class);
        expect($condition->summarize(['operator' => '>=', 'value' => 10]))->toBe('Effective weight >= 10lbs')
            ->and($condition->clause(['operator' => '>=', 'value' => 10]))->toBe('the effective weight is at least 10 lbs');
    });

    it('evaluates DIM weight excess and fails closed without turning unreadable when dimensions are absent', function (): void {
        $shipment = Shipment::factory()->create();

        // 16 × 12 × 10 = 14 lb DIM, 1.5 lb actual → ceil(1.5) = 2 → excess = 12 lb
        $oversized = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 1.5,
            'length' => 16,
            'width' => 12,
            'height' => 10,
        ]);

        // 10 × 8 × 6 = 4 lb DIM, 5 lb actual → ceil(5) = 5 → excess = 0 lb
        $dense = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 5.0,
            'length' => 10,
            'width' => 8,
            'height' => 6,
        ]);

        // Flat-rate box → 0 lb DIM excess
        $flatRateBox = BoxSize::factory()->create([
            'length' => 14,
            'width' => 12,
            'height' => 6,
            'carrier_packaging' => CarrierPackaging::UspsMediumFlatRateBox,
        ]);
        $flatRatePackage = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'box_size_id' => $flatRateBox->id,
            'weight' => 1.5,
            'length' => 14,
            'width' => 12,
            'height' => 6,
        ]);

        // Package with dimensions but 0 actual weight → cannot compute excess (NotMatched)
        $unweighed = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 0,
            'length' => 16,
            'width' => 12,
            'height' => 10,
        ]);

        // Package without dimensions & Shipment without Package → NotMatched (never Unreadable)
        $noDimsPackage = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'weight' => 2.0,
            'length' => null,
            'width' => null,
            'height' => null,
        ]);
        $withoutPackage = RuleContext::for($shipment->fresh());

        expect(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $oversized), ['operator' => '>=', 'value' => 12]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $oversized), ['operator' => '>=', 'value' => 13]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $oversized), ['operator' => 'between', 'value' => 10, 'max_value' => 15]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $dense), ['operator' => '>=', 'value' => 1]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $dense), ['operator' => '<=', 'value' => 0]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $flatRatePackage), ['operator' => '>=', 'value' => 1]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $flatRatePackage), ['operator' => '<=', 'value' => 0]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $unweighed), ['operator' => '>=', 'value' => 1]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, RuleContext::for($shipment->fresh(), $noDimsPackage), ['operator' => '<=', 'value' => 5]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, $withoutPackage, ['operator' => '>=', 'value' => 5]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, $withoutPackage, ['operator' => '<=', 'value' => 5]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DimExcessCondition::class, $withoutPackage, ['operator' => '>=']))->toBe(RuleConditionOutcome::Unreadable);

        $condition = app(DimExcessCondition::class);
        expect($condition->summarize(['operator' => '>=', 'value' => 5]))->toBe('DIM excess >= 5lbs')
            ->and($condition->clause(['operator' => '>=', 'value' => 5]))->toBe('the dimensional weight excess is at least 5 lbs');
    });
});

describe('channel', function (): void {
    it('matches, does not match, negates, and cannot read a missing channel', function (): void {
        $channel = Channel::factory()->create();
        $other = Channel::factory()->create();
        $context = conditionContext(['channel_id' => $channel->id]);

        expect(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is', 'channel_id' => $channel->id]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is', 'channel_id' => $other->id]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is_not', 'channel_id' => $channel->id]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is_not', 'channel_id' => $other->id]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is']))->toBe(RuleConditionOutcome::Unreadable)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'is_not', 'channel_id' => 999999]))->toBe(RuleConditionOutcome::Unreadable)
            ->and(evaluateCondition(ChannelCondition::class, $context, ['operator' => 'near', 'channel_id' => $channel->id]))->toBe(RuleConditionOutcome::Unreadable);
    });
});

describe('address type', function (): void {
    it('matches residential and commercial', function (array $attributes, string $type, RuleConditionOutcome $expected): void {
        expect(evaluateCondition(AddressTypeCondition::class, conditionContext($attributes), ['type' => $type]))->toBe($expected);
    })->with([
        'residential, residential' => [['residential' => true, 'validated_residential' => true], 'residential', RuleConditionOutcome::Matched],
        'residential, commercial' => [['residential' => true, 'validated_residential' => true], 'commercial', RuleConditionOutcome::NotMatched],
        'commercial, commercial' => [['residential' => false, 'validated_residential' => false], 'commercial', RuleConditionOutcome::Matched],
        'unknown counts as residential' => [['residential' => null, 'validated_residential' => null], 'residential', RuleConditionOutcome::Matched],
        'unknown is not commercial' => [['residential' => null, 'validated_residential' => null], 'commercial', RuleConditionOutcome::NotMatched],
    ]);

    it('cannot read a missing or unknown type', function (array $data): void {
        expect(evaluateCondition(AddressTypeCondition::class, conditionContext(), $data))->toBe(RuleConditionOutcome::Unreadable);
    })->with([
        'none' => [[]],
        'the old flag' => [['is_residential' => true]],
        'po box' => [['type' => 'po_box']],
    ]);
});

describe('Amazon program', function (): void {
    it('matches an enrolled order, not another, and cannot read an unknown program', function (): void {
        $prime = conditionContext(['metadata' => ['amazon_order_id' => '1', 'amazon_programs' => ['PRIME']]]);

        expect(evaluateCondition(AmazonProgramCondition::class, $prime, ['program' => 'prime']))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(AmazonProgramCondition::class, $prime, ['program' => 'premium']))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(AmazonProgramCondition::class, $prime, ['program' => 'gold']))->toBe(RuleConditionOutcome::Unreadable);
    });

    it('is available only with Amazon features on', function (): void {
        expect(app(AmazonProgramCondition::class)->isAvailable())->toBeFalse();

        app(SettingsService::class)->set('amazon_features_enabled', true, 'boolean');

        expect(app(AmazonProgramCondition::class)->isAvailable())->toBeTrue();
    });
});

/**
 * A shipment from a Location in `$locationCountry`, or from no Location.
 *
 * @param  array<string, mixed>  $address
 */
function destinationContext(array $address, ?string $locationCountry = 'US'): RuleContext
{
    $location = $locationCountry === null ? null : Location::factory()->create([
        'country' => $locationCountry,
        'state_or_province' => null,
        'postal_code' => '00000',
    ]);

    return conditionContext([...$address, 'location_id' => $location?->id]);
}

describe('destination', function (): void {
    it('places a US territory under either import encoding', function (array $address): void {
        $context = destinationContext($address);

        expect(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'countries' => ['PR']]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'countries' => ['US']]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'preset' => 'domestic']))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'preset' => 'international']))->toBe(RuleConditionOutcome::NotMatched);
    })->with([
        'country US, state PR' => [['country' => 'US', 'state_or_province' => 'PR']],
        'country PR' => [['country' => 'PR', 'state_or_province' => null]],
    ]);

    it('works out Domestic and International from the Location\'s country', function (?string $locationCountry, array $address, RuleConditionOutcome $domestic): void {
        $context = destinationContext($address, $locationCountry);

        expect(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'preset' => 'domestic']))->toBe($domestic)
            ->and(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'preset' => 'international']))->toBe($domestic->negated());
    })->with([
        'US Location, US destination' => ['US', ['country' => 'US', 'state_or_province' => 'NY'], RuleConditionOutcome::Matched],
        'US Location, Guam' => ['US', ['country' => 'GU', 'state_or_province' => null], RuleConditionOutcome::Matched],
        'US Location, Canada' => ['US', ['country' => 'CA', 'state_or_province' => 'ON'], RuleConditionOutcome::NotMatched],
        'Canadian Location, Canada' => ['CA', ['country' => 'CA', 'state_or_province' => 'ON'], RuleConditionOutcome::Matched],
        'Canadian Location, US' => ['CA', ['country' => 'US', 'state_or_province' => 'NY'], RuleConditionOutcome::NotMatched],
        'Canadian Location, Puerto Rico' => ['CA', ['country' => 'US', 'state_or_province' => 'PR'], RuleConditionOutcome::NotMatched],
        'no Location' => [null, ['country' => 'US', 'state_or_province' => 'NY'], RuleConditionOutcome::Unreadable],
    ]);

    it('takes the Package\'s Location over the Shipment\'s', function (): void {
        $shipment = Shipment::factory()->create([
            'country' => 'CA',
            'state_or_province' => 'ON',
            'location_id' => Location::factory()->create(['country' => 'US'])->id,
        ]);
        $package = Package::factory()->create([
            'shipment_id' => $shipment->id,
            'location_id' => Location::factory()->create(['country' => 'CA', 'state_or_province' => 'ON'])->id,
        ]);

        expect(evaluateCondition(DestinationCondition::class, RuleContext::for($shipment, $package), ['operator' => 'in', 'preset' => 'domestic']))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DestinationCondition::class, RuleContext::for($shipment), ['operator' => 'in', 'preset' => 'domestic']))->toBe(RuleConditionOutcome::NotMatched);
    });

    it('narrows one country to its regions and matches anywhere in another', function (array $address, RuleConditionOutcome $expected): void {
        $data = ['operator' => 'in', 'countries' => ['US', 'CA'], 'regions' => ['US-AK', 'US-HI']];

        expect(evaluateCondition(DestinationCondition::class, destinationContext($address), $data))->toBe($expected);
    })->with([
        'Hawaii' => [['country' => 'US', 'state_or_province' => 'hi'], RuleConditionOutcome::Matched],
        'Alaska' => [['country' => 'US', 'state_or_province' => 'AK'], RuleConditionOutcome::Matched],
        'New York' => [['country' => 'US', 'state_or_province' => 'NY'], RuleConditionOutcome::NotMatched],
        'anywhere in Canada' => [['country' => 'CA', 'state_or_province' => 'BC'], RuleConditionOutcome::Matched],
        'Mexico' => [['country' => 'MX', 'state_or_province' => 'JAL'], RuleConditionOutcome::NotMatched],
        'a US address with no state' => [['country' => 'US', 'state_or_province' => null], RuleConditionOutcome::Unreadable],
    ]);

    it('keeps the same region code in two countries apart', function (): void {
        $context = destinationContext(['country' => 'AU', 'state_or_province' => 'WA']);

        expect(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'countries' => ['US', 'AU'], 'regions' => ['US-WA', 'AU-NSW']]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DestinationCondition::class, $context, ['operator' => 'in', 'countries' => ['US', 'AU'], 'regions' => ['US-WA', 'AU-WA']]))->toBe(RuleConditionOutcome::Matched);
    });

    it('negates a match and a non-match, and leaves unreadable unreadable', function (): void {
        $hawaii = destinationContext(['country' => 'US', 'state_or_province' => 'HI']);
        $noRegion = destinationContext(['country' => 'US', 'state_or_province' => null]);
        $noLocation = destinationContext(['country' => 'US', 'state_or_province' => 'HI'], null);
        $notIn = ['operator' => 'not_in', 'countries' => ['US'], 'regions' => ['US-HI']];

        expect(evaluateCondition(DestinationCondition::class, $hawaii, $notIn))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(DestinationCondition::class, destinationContext(['country' => 'US', 'state_or_province' => 'NY']), $notIn))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(DestinationCondition::class, $noRegion, $notIn))->toBe(RuleConditionOutcome::Unreadable)
            ->and(evaluateCondition(DestinationCondition::class, $noLocation, ['operator' => 'not_in', 'preset' => 'domestic']))->toBe(RuleConditionOutcome::Unreadable)
            ->and(evaluateCondition(DestinationCondition::class, $hawaii, ['operator' => 'not_in', 'preset' => 'international']))->toBe(RuleConditionOutcome::Matched);
    });

    it('cannot read data that names no country or preset, or a destination with no country', function (array $data, bool $noCountry): void {
        $context = $noCountry ? noCountryContext() : destinationContext(['country' => 'US', 'state_or_province' => 'NY']);

        expect(evaluateCondition(DestinationCondition::class, $context, $data))->toBe(RuleConditionOutcome::Unreadable);
    })->with([
        'no countries' => [['operator' => 'in', 'countries' => []], false],
        'no countries, negated' => [['operator' => 'not_in', 'preset' => 'countries'], false],
        'blank countries' => [['operator' => 'in', 'countries' => ['', null]], false],
        'an unknown preset' => [['operator' => 'in', 'preset' => 'continental_us'], false],
        'an unknown operator' => [['operator' => 'near', 'countries' => ['US']], false],
        'a destination with no country' => [['operator' => 'in', 'countries' => ['US']], true],
        'a region with no country' => [['operator' => 'in', 'countries' => ['US'], 'regions' => ['NY']], false],
        'a region with no country, negated' => [['operator' => 'not_in', 'countries' => ['US'], 'regions' => ['NY']], false],
        'a region outside the countries' => [['operator' => 'in', 'countries' => ['US'], 'regions' => ['CA-ON']], false],
        'regions that are not a list' => [['operator' => 'in', 'countries' => ['US'], 'regions' => 'US-NY'], false],
        'a region that is not a string' => [['operator' => 'not_in', 'countries' => ['US'], 'regions' => ['US-NY', 5]], false],
        'a country that is not a string' => [['operator' => 'in', 'countries' => ['US', 5]], false],
        'countries keyed by name' => [['operator' => 'in', 'countries' => ['first' => 'US']], false],
        'an operator that is not a string' => [['operator' => ['in'], 'countries' => ['US']], false],
    ]);

    it('reads a missing operator as is in and a missing preset as countries', function (): void {
        $context = destinationContext(['country' => 'US', 'state_or_province' => 'HI']);

        expect(evaluateCondition(DestinationCondition::class, $context, ['countries' => ['US'], 'regions' => ['US-HI']]))->toBe(RuleConditionOutcome::Matched)
            ->and(app(DestinationCondition::class)->summarize(['countries' => ['US'], 'regions' => ['US-HI']]))->toBe('In US (HI)');
    });

    it('summarizes codes, counting past five', function (array $data, ?string $expected): void {
        expect(app(DestinationCondition::class)->summarize($data))->toBe($expected);
    })->with([
        'regions' => [['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-AK', 'US-HI']], 'In US (AK, HI)'],
        'many regions' => [
            ['operator' => 'in', 'countries' => ['US', 'PR', 'GU'], 'regions' => array_map(fn (string $state): string => "US-{$state}", DestinationZone::ContinentalUs->states())],
            'In US (48 states, DC), PR, GU',
        ],
        'states and military regions' => [
            ['operator' => 'in', 'countries' => ['US'], 'regions' => ['US-AA', 'US-AE', 'US-AP', 'US-NY', 'US-NJ', 'US-CT']],
            'In US (3 states, AA, AE, AP)',
        ],
        'many provinces' => [['operator' => 'in', 'countries' => ['CA'], 'regions' => ['CA-AB', 'CA-BC', 'CA-MB', 'CA-NB', 'CA-NL', 'CA-NS']], 'In CA (6 provinces)'],
        'negated' => [['operator' => 'not_in', 'countries' => ['CA', 'MX']], 'Not in CA, MX'],
        'many countries' => [['operator' => 'in', 'countries' => ['US', 'CA', 'GB', 'DE', 'FR', 'IT', 'ES', 'NL']], 'In US, CA, GB, DE, FR +3 more'],
        'Domestic' => [['operator' => 'in', 'preset' => 'domestic'], 'Domestic'],
        'not International' => [['operator' => 'not_in', 'preset' => 'international', 'countries' => ['US']], 'Not International'],
        'nothing' => [['operator' => 'in', 'countries' => []], null],
        'an unknown operator' => [['operator' => 'near', 'countries' => ['US']], null],
        'an unknown preset' => [['operator' => 'in', 'preset' => 'continental_us', 'countries' => ['US']], null],
        'a malformed region' => [['operator' => 'in', 'countries' => ['US'], 'regions' => ['HI']], null],
    ]);

    it('groups regions by country, labeled the way each country names them, with no US territories', function (): void {
        $options = app(DestinationCondition::class)->regionOptions(['US', 'CA', 'PR']);

        expect(array_keys($options))->toBe(['United States (State)', 'Canada (Province)'])
            ->and($options['United States (State)'])->toHaveKey('US-HI', 'Hawaii')
            ->and($options['United States (State)'])->not->toHaveKeys(['US-PR', 'US-GU', 'US-VI', 'US-AS', 'US-MP'])
            ->and($options['Canada (Province)'])->toHaveKey('CA-ON', 'Ontario');
    });
});

describe('postal code', function (): void {
    it('matches by prefix and by list, ignoring case, spaces and a ZIP+4', function (array $address, string $operator, array $codes, RuleConditionOutcome $expected): void {
        $context = conditionContext([...$address, 'validated_postal_code' => null]);

        expect(evaluateCondition(PostalCodeCondition::class, $context, ['operator' => $operator, 'codes' => $codes]))->toBe($expected);
    })->with([
        'prefix' => [['country' => 'US', 'postal_code' => '99501'], 'starts_with', ['995', '996'], RuleConditionOutcome::Matched],
        'prefix, not listed' => [['country' => 'US', 'postal_code' => '98072'], 'starts_with', ['995', '996'], RuleConditionOutcome::NotMatched],
        'ZIP+4 in a list of ZIPs' => [['country' => 'US', 'postal_code' => '10001-1234'], 'in', ['10001'], RuleConditionOutcome::Matched],
        'ZIP in a list of ZIP+4s' => [['country' => 'US', 'postal_code' => '10001'], 'in', ['10001-9999'], RuleConditionOutcome::Matched],
        'a Puerto Rico ZIP+4' => [['country' => 'PR', 'postal_code' => '00901-0001'], 'in', ['00901'], RuleConditionOutcome::Matched],
        'not the whole code' => [['country' => 'US', 'postal_code' => '10001'], 'in', ['1000'], RuleConditionOutcome::NotMatched],
        'lowercase, spaces' => [['country' => 'GB', 'postal_code' => 'sw1a 1aa'], 'in', ['SW1A1AA'], RuleConditionOutcome::Matched],
        'a spaced, lowercase prefix' => [['country' => 'CA', 'postal_code' => 'K1A0B1'], 'starts_with', ['k1a 0'], RuleConditionOutcome::Matched],
        'not starts with' => [['country' => 'US', 'postal_code' => '99501'], 'not_starts_with', ['995'], RuleConditionOutcome::NotMatched],
        'not one of' => [['country' => 'US', 'postal_code' => '98072'], 'not_in', ['99501'], RuleConditionOutcome::Matched],
    ]);

    it('prefers the validated postal code', function (): void {
        $context = conditionContext(['country' => 'US', 'postal_code' => '00000', 'validated_postal_code' => '99501-0001']);

        expect(evaluateCondition(PostalCodeCondition::class, $context, ['operator' => 'in', 'codes' => ['99501']]))->toBe(RuleConditionOutcome::Matched);
    });

    it('cannot read an empty list, an unknown operator or a missing postal code, negated or not', function (array $data, ?string $postalCode): void {
        $context = conditionContext(['country' => 'US', 'postal_code' => $postalCode ?? '', 'validated_postal_code' => null]);

        expect(evaluateCondition(PostalCodeCondition::class, $context, $data))->toBe(RuleConditionOutcome::Unreadable);
    })->with([
        'an empty list' => [['operator' => 'in', 'codes' => []], '10001'],
        'an empty prefix' => [['operator' => 'starts_with', 'codes' => [' ']], '10001'],
        'an empty list, negated' => [['operator' => 'not_in', 'codes' => []], '10001'],
        'an unknown operator' => [['operator' => 'near', 'codes' => ['10001']], '10001'],
        'no postal code, negated' => [['operator' => 'not_starts_with', 'codes' => ['995']], null],
    ]);

    it('summarizes the operator and codes', function (): void {
        $condition = app(PostalCodeCondition::class);

        expect($condition->summarize(['operator' => 'starts_with', 'codes' => ['995', '996']]))->toBe('Postal code starts with 995, 996')
            ->and($condition->summarize(['operator' => 'not_in', 'codes' => ['1', '2', '3', '4', '5', '6', '7']]))->toBe('Postal code is not one of 1, 2, 3, 4, 5 +2 more')
            ->and($condition->summarize(['operator' => 'in', 'codes' => []]))->toBeNull();
    });
});
