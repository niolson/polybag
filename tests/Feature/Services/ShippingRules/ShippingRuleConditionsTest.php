<?php

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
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
use App\Services\ShippingRules\Conditions\DestinationStateCondition;
use App\Services\ShippingRules\Conditions\DestinationZoneCondition;
use App\Services\ShippingRules\Conditions\ItemCountCondition;
use App\Services\ShippingRules\Conditions\OrderValueCondition;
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
            ->and($keys)->toBe(['weight', 'order_value', 'item_count', 'destination_zone', 'destination_state', 'channel', 'address_type', 'amazon_program'])
            ->and($registry->find('weight'))->toBeInstanceOf(WeightCondition::class)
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

    it('counts units across item lines', function (): void {
        $shipment = Shipment::factory()->create();
        ShipmentItem::factory()->count(3)->create(['shipment_id' => $shipment->id, 'quantity' => 2]);
        $context = RuleContext::for($shipment->fresh());

        expect(evaluateCondition(ItemCountCondition::class, $context, ['operator' => '>=', 'value' => 6]))->toBe(RuleConditionOutcome::Matched)
            ->and(evaluateCondition(ItemCountCondition::class, $context, ['operator' => '<=', 'value' => 5]))->toBe(RuleConditionOutcome::NotMatched)
            ->and(evaluateCondition(ItemCountCondition::class, $context, ['operator' => 'near', 'value' => 5]))->toBe(RuleConditionOutcome::Unreadable);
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

describe('destination zone', function (): void {
    it('places a destination in its zone', function (array $address, string $zone, RuleConditionOutcome $expected): void {
        expect(evaluateCondition(DestinationZoneCondition::class, conditionContext($address), ['zone' => $zone]))->toBe($expected);
    })->with([
        'NY is continental' => [['country' => 'US', 'state_or_province' => 'NY'], 'continental_us', RuleConditionOutcome::Matched],
        'HI is not continental' => [['country' => 'US', 'state_or_province' => 'HI'], 'continental_us', RuleConditionOutcome::NotMatched],
        'HI is non-continental' => [['country' => 'US', 'state_or_province' => 'HI'], 'non_continental_us', RuleConditionOutcome::Matched],
        'US / PR is a territory' => [['country' => 'US', 'state_or_province' => 'PR'], 'us_territories', RuleConditionOutcome::Matched],
        'PR is a territory' => [['country' => 'PR', 'state_or_province' => null], 'us_territories', RuleConditionOutcome::Matched],
        'US / PR is not international' => [['country' => 'US', 'state_or_province' => 'PR'], 'international', RuleConditionOutcome::NotMatched],
        'PR is not international' => [['country' => 'PR', 'state_or_province' => null], 'international', RuleConditionOutcome::NotMatched],
        'PR is not continental' => [['country' => 'PR', 'state_or_province' => null], 'continental_us', RuleConditionOutcome::NotMatched],
        'CA is international' => [['country' => 'CA', 'state_or_province' => 'ON'], 'international', RuleConditionOutcome::Matched],
        'NY is not international' => [['country' => 'US', 'state_or_province' => 'NY'], 'international', RuleConditionOutcome::NotMatched],
    ]);

    it('cannot read an unknown zone or a destination with no country', function (): void {
        expect(evaluateCondition(DestinationZoneCondition::class, conditionContext(), ['zone' => 'atlantis']))->toBe(RuleConditionOutcome::Unreadable)
            ->and(evaluateCondition(DestinationZoneCondition::class, noCountryContext(), ['zone' => 'international']))->toBe(RuleConditionOutcome::Unreadable);
    });
});

describe('destination state', function (): void {
    it('matches, does not match, and negates', function (string $operator, array $states, RuleConditionOutcome $expected): void {
        $context = conditionContext(['country' => 'US', 'state_or_province' => 'NY']);

        expect(evaluateCondition(DestinationStateCondition::class, $context, ['operator' => $operator, 'states' => $states]))->toBe($expected);
    })->with([
        'in, listed' => ['in', ['CA', 'NY'], RuleConditionOutcome::Matched],
        'in, not listed' => ['in', ['CA'], RuleConditionOutcome::NotMatched],
        'not in, listed' => ['not_in', ['CA', 'NY'], RuleConditionOutcome::NotMatched],
        'not in, not listed' => ['not_in', ['CA'], RuleConditionOutcome::Matched],
    ]);

    it('matches a territory by its code under either import encoding', function (array $address): void {
        expect(evaluateCondition(DestinationStateCondition::class, conditionContext($address), ['operator' => 'in', 'states' => ['PR']]))
            ->toBe(RuleConditionOutcome::Matched);
    })->with([
        'country US, state PR' => [['country' => 'US', 'state_or_province' => 'PR']],
        'country PR' => [['country' => 'PR', 'state_or_province' => null]],
    ]);

    it('cannot read an empty list or an unknown operator, negated or not', function (array $data): void {
        expect(evaluateCondition(DestinationStateCondition::class, conditionContext(), $data))->toBe(RuleConditionOutcome::Unreadable);
    })->with([
        'an empty list' => [['operator' => 'in', 'states' => []]],
        'an empty list, negated' => [['operator' => 'not_in', 'states' => []]],
        'an unknown operator' => [['operator' => 'near', 'states' => ['CA']]],
    ]);
});
