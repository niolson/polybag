<?php

use App\DataTransferObjects\Shipping\RuleExclusion;
use App\Enums\ShippingRuleAction;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Shipment;
use App\Models\ShippingRule;
use App\Services\RuleEvaluator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| shipping-rules/09 Part 1 — actions named by their effect
|--------------------------------------------------------------------------
|
| Demo and local databases hold rules in the old shape. Each keeps what it
| did: Don't offer is Never use, Prefer is Try first, Don't auto-buy
| *everything* is Hold for a person, and Don't auto-buy *services* and
| *rates over a price* are both Don't buy automatically.
|
*/

it('maps every old action and target kind to the action that does the same', function (): void {
    $migration = require database_path('migrations/2026_12_03_215621_name_shipping_rule_actions_by_their_effect.php');
    $migration->down();

    $service = CarrierService::factory()->create();
    $carrier = Carrier::factory()->create();

    $insert = function (string $name, string $action, string $targetKind, ?string $priceLimit = null, string $soldThrough = 'any', array $services = [], array $carriers = []): int {
        $id = DB::table('shipping_rules')->insertGetId([
            'name' => $name,
            'priority' => 1,
            'action' => $action,
            'target_kind' => $targetKind,
            'sold_through' => $soldThrough,
            'price_limit' => $priceLimit,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($services as $serviceId) {
            DB::table('shipping_rule_targets')->insert(['shipping_rule_id' => $id, 'carrier_service_id' => $serviceId]);
        }

        foreach ($carriers as $carrierId) {
            DB::table('shipping_rule_targets')->insert(['shipping_rule_id' => $id, 'carrier_id' => $carrierId]);
        }

        return $id;
    };

    $insert('No carrier', 'dont_offer', 'services', soldThrough: 'amazon', carriers: [$carrier->id]);
    $insert('Skip service', 'dont_auto_buy', 'services', services: [$service->id]);
    // A stray target left behind a kind that names none.
    $insert('Review', 'dont_auto_buy', 'everything', services: [$service->id]);
    $insert('Over $40', 'dont_auto_buy', 'price', priceLimit: '40.00');
    $insert('Hawaii', 'prefer', 'services', services: [$service->id]);

    $migration->up();

    expect(Schema::hasColumn('shipping_rules', 'target_kind'))->toBeFalse();

    $rules = ShippingRule::with(['targetServices', 'targetCarriers'])->get()->keyBy('name');

    expect($rules['No carrier']->action)->toBe(ShippingRuleAction::NeverUse)
        ->and($rules['No carrier']->targetCarriers->pluck('id')->all())->toBe([$carrier->id])
        ->and($rules['Skip service']->action)->toBe(ShippingRuleAction::DontBuyAutomatically)
        ->and($rules['Skip service']->setsPriceLimit())->toBeFalse()
        ->and($rules['Review']->action)->toBe(ShippingRuleAction::HoldForPerson)
        ->and($rules['Review']->targetServices)->toBeEmpty()
        ->and($rules['Over $40']->action)->toBe(ShippingRuleAction::DontBuyAutomatically)
        ->and($rules['Over $40']->priceLimit())->toBe(40.0)
        ->and($rules['Over $40']->targetServices)->toBeEmpty()
        ->and($rules['Hawaii']->action)->toBe(ShippingRuleAction::TryFirst);

    // And they apply as they did.
    $result = app(RuleEvaluator::class)->evaluate(Shipment::factory()->create(['shipping_method_id' => null]));
    $byName = fn (array $exclusions): array => collect($exclusions)->keyBy('ruleName')->all();
    $exclusions = $byName($result->exclusions);
    $automationExclusions = $byName($result->automationExclusions);

    expect(array_keys($exclusions))->toBe(['No carrier'])
        ->and($exclusions['No carrier'])->toEqual(new RuleExclusion($rules['No carrier']->id, 'No carrier', $rules['No carrier']->sold_through->kind(), [], [$carrier->id]))
        ->and(array_keys($automationExclusions))->toEqualCanonicalizing(['Skip service', 'Review', 'Over $40'])
        ->and($automationExclusions['Skip service'])->toEqual(new RuleExclusion($rules['Skip service']->id, 'Skip service', null, [$service->id]))
        ->and($automationExclusions['Review'])->toEqual(new RuleExclusion($rules['Review']->id, 'Review', null, [], [], everything: true))
        ->and($automationExclusions['Over $40'])->toEqual(new RuleExclusion($rules['Over $40']->id, 'Over $40', null, [], [], priceLimit: 40.0));
});
