<?php

namespace App\Services\Demo;

use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleGroup;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use App\Models\SpecialService;
use App\Services\ShippingRules\Actions\AddSpecialServiceAction;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\BlockAction;
use App\Services\ShippingRules\Actions\HoldForPersonAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\PriceLimitAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\Conditions\DestinationCondition;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The example shipping rules a demo tenant and the marketing screenshots
 * start with (`shipping-rules/07`): a few guardrails and Service Routing rules
 * written the way an operations manager would, with synthetic values. Each is
 * found again by its name and left alone once it exists.
 */
class ExampleShippingRules
{
    /** The example guardrail shipping rules, found again by these names. */
    public const INTERNATIONAL_REVIEW = 'International: review first';

    public const PRICE_LIMIT = 'Price limit';

    public const CLIENT_CARRIER_BLOCK = 'Never OnTrac';

    public const HIGH_VALUE_RESIDENTIAL = 'High-value residential: signature & declared value';

    /** The example Service Routing rules, found again by these names. */
    public const REMOTE_US_PRIORITY = 'Alaska, Hawaii & Puerto Rico: USPS Priority';

    public const HEAVY_REQUIRE_UPS = 'Heavy packages (10+ lbs): UPS Ground';

    public const MEDIUM_ALSO_UPS = 'Midweight packages (5+ lbs): also rate-shop UPS Ground';

    /** The method the international review rule is scoped to. */
    public const INTERNATIONAL_METHOD = 'International Economy';

    /** The method the Service Routing rules are scoped to. */
    public const ROUTING_METHOD = 'Standard Ground';

    /**
     * Make each example rule that does not exist yet, ranked after the rules
     * already there.
     *
     * @return array<string, string> What happened to each rule, by name:
     *                               `created`, `exists`, or `skipped, <why>`
     */
    public function provision(): array
    {
        $results = [];

        foreach ($this->builders() as $name => $build) {
            $results[$name] = $this->provisionRule($name, $build);
        }

        return $results;
    }

    /**
     * @return array<string, Closure(ShippingRule): ?string>
     */
    private function builders(): array
    {
        return [
            self::INTERNATIONAL_REVIEW => function (ShippingRule $rule): ?string {
                $method = ShippingMethod::query()->where('name', self::INTERNATIONAL_METHOD)->first();

                if (! $method) {
                    return 'no '.self::INTERNATIONAL_METHOD.' method to scope it to';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Guardrail,
                    'conditions' => ShippingRule::allOf([[
                        'type' => 'destination',
                        'data' => ['operator' => 'in', 'preset' => DestinationCondition::PRESET_INTERNATIONAL],
                    ]]),
                ])->save();
                $rule->shippingMethods()->sync([$method->id]);
                $rule->replaceActions([[
                    'type' => HoldForPersonAction::KEY,
                ]]);

                return null;
            },

            self::PRICE_LIMIT => function (ShippingRule $rule): ?string {
                $rule->fill([
                    'group' => ShippingRuleGroup::Guardrail,
                    'conditions' => ShippingRule::allOf([]),
                ])->save();
                $rule->replaceActions([[
                    'type' => PriceLimitAction::KEY,
                    'config' => [
                        'price_limit' => 40.00,
                        'sold_through' => ShippingRuleSoldThrough::Any->value,
                    ],
                ]]);

                return null;
            },

            self::CLIENT_CARRIER_BLOCK => function (ShippingRule $rule): ?string {
                $client = Client::query()->where('is_default', true)->first();
                $onTrac = Carrier::query()->where('name', Carrier::ONTRAC)->first();

                if (! $client || ! $onTrac) {
                    return 'no default client or OnTrac carrier to block';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Guardrail,
                    'conditions' => ShippingRule::allOf([]),
                ])->save();
                $rule->clients()->sync([$client->id]);
                $rule->replaceActions([[
                    'type' => BlockAction::KEY,
                    'config' => [
                        'applies_to' => ShippingRuleBlockScope::Everyone->value,
                        'sold_through' => ShippingRuleSoldThrough::Any->value,
                    ],
                    'carrier_ids' => [$onTrac->id],
                ]]);

                return null;
            },

            self::HIGH_VALUE_RESIDENTIAL => function (ShippingRule $rule): ?string {
                $signature = SpecialService::query()->where('code', 'signature_required')->where('active', true)->first();
                $declaredValue = SpecialService::query()->where('code', 'declared_value')->where('active', true)->first();

                if (! $signature || ! $declaredValue) {
                    return 'no active Signature Required or Declared Value special service';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Guardrail,
                    'conditions' => ShippingRule::allOf([
                        [
                            'type' => 'order_value',
                            'data' => ['operator' => '>=', 'value' => 300],
                        ],
                        [
                            'type' => 'address_type',
                            'data' => ['type' => 'residential'],
                        ],
                    ]),
                ])->save();
                $rule->replaceActions([
                    [
                        'type' => AddSpecialServiceAction::KEY,
                        'config' => ['mode' => SpecialServiceMode::Required->value],
                        'special_service_ids' => [$signature->id],
                    ],
                    [
                        'type' => AddSpecialServiceAction::KEY,
                        'config' => ['mode' => SpecialServiceMode::Default->value],
                        'special_service_ids' => [$declaredValue->id],
                    ],
                ]);

                return null;
            },

            self::REMOTE_US_PRIORITY => function (ShippingRule $rule): ?string {
                $method = ShippingMethod::query()->where('name', self::ROUTING_METHOD)->first();
                $priority = $this->service(Carrier::USPS, 'PRIORITY_MAIL');

                if (! $method || ! $priority) {
                    return 'no '.self::ROUTING_METHOD.' method or USPS Priority Mail service';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Routing,
                    'conditions' => ShippingRule::allOf([[
                        'type' => 'destination',
                        'data' => [
                            'operator' => 'in',
                            'preset' => DestinationCondition::PRESET_COUNTRIES,
                            'countries' => ['US', 'PR'],
                            'regions' => ['US-AK', 'US-HI'],
                        ],
                    ]]),
                ])->save();
                $rule->syncShippingMethods([$method->id]);
                $rule->replaceActions([[
                    'type' => PreferAction::KEY,
                    'config' => [
                        'shopify_auto' => false,
                        'sold_through' => ShippingRuleSoldThrough::Any->value,
                    ],
                    'carrier_service_ids' => [$priority->id],
                ]]);

                return null;
            },

            self::HEAVY_REQUIRE_UPS => function (ShippingRule $rule): ?string {
                $method = ShippingMethod::query()->where('name', self::ROUTING_METHOD)->first();
                $upsGround = $this->service(Carrier::UPS, '03');

                if (! $method || ! $upsGround) {
                    return 'no '.self::ROUTING_METHOD.' method or UPS Ground service';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Routing,
                    'conditions' => ShippingRule::allOf([[
                        'type' => 'weight',
                        'data' => ['operator' => '>=', 'value' => 10],
                    ]]),
                ])->save();
                $rule->syncShippingMethods([$method->id]);
                $rule->replaceActions([[
                    'type' => RequireAction::KEY,
                    'config' => [
                        'shopify_auto' => false,
                        'sold_through' => ShippingRuleSoldThrough::Any->value,
                    ],
                    'carrier_service_ids' => [$upsGround->id],
                ]]);

                return null;
            },

            self::MEDIUM_ALSO_UPS => function (ShippingRule $rule): ?string {
                $method = ShippingMethod::query()->where('name', self::ROUTING_METHOD)->first();
                $upsGround = $this->service(Carrier::UPS, '03');

                if (! $method || ! $upsGround) {
                    return 'no '.self::ROUTING_METHOD.' method or UPS Ground service';
                }

                $rule->fill([
                    'group' => ShippingRuleGroup::Routing,
                    'conditions' => ShippingRule::allOf([[
                        'type' => 'weight',
                        'data' => ['operator' => '>=', 'value' => 5],
                    ]]),
                ])->save();
                $rule->syncShippingMethods([$method->id]);
                $rule->replaceActions([[
                    'type' => AlsoRateShopAction::KEY,
                    'config' => [
                        'sold_through' => ShippingRuleSoldThrough::Any->value,
                    ],
                    'carrier_service_ids' => [$upsGround->id],
                ]]);

                return null;
            },
        ];
    }

    private function service(string $carrier, string $serviceCode): ?CarrierService
    {
        return CarrierService::query()
            ->where('service_code', $serviceCode)
            ->whereHas('carrier', fn ($query) => $query->where('name', $carrier))
            ->first();
    }

    /**
     * Make the rule named `$name` with `$build`, ranked last, unless it
     * exists. `$build` saves the rule, or returns why it can't before
     * writing anything.
     *
     * @param  Closure(ShippingRule): ?string  $build
     */
    private function provisionRule(string $name, Closure $build): string
    {
        if (ShippingRule::query()->where('name', $name)->exists()) {
            return 'exists';
        }

        $problem = DB::transaction(function () use ($name, $build): ?string {
            $rule = new ShippingRule([
                'name' => $name,
                'enabled' => true,
                'priority' => ((int) ShippingRule::query()->max('priority')) + 1,
            ]);

            return $build($rule);
        });

        return $problem === null ? 'created' : "skipped, {$problem}";
    }
}
