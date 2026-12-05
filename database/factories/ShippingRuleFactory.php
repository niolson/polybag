<?php

namespace Database\Factories;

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
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Factory for {@see ShippingRule} backed by `shipping_rule_actions` and
 * `shipping_rule_action_targets`.
 *
 * Chain one or more action helpers (`holdForPerson()`, `priceLimit()`,
 * `blockForEveryone()`, `blockForAutomation()`, `withAction()`) to create
 * single-action or multi-action Guardrails rules. Calling `create()` without
 * any action helper defaults to a single `hold_for_person` action; call
 * `withoutActions()` to create a 0-action rule (e.g. for unreadable-action tests).
 *
 * @extends Factory<ShippingRule>
 */
class ShippingRuleFactory extends Factory
{
    protected $model = ShippingRule::class;

    /**
     * @var list<array{type: string, config: array<string, mixed>, carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}>
     */
    protected array $actionSpecs = [];

    protected bool $skipDefaultAction = false;

    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'group' => ShippingRuleGroup::Guardrail,
            'priority' => 0,
            'conditions' => null,
            'enabled' => true,
        ];
    }

    protected function newInstance(array $arguments = []): static
    {
        /** @var static $instance */
        $instance = parent::newInstance($arguments);
        $instance->actionSpecs = $this->actionSpecs;
        $instance->skipDefaultAction = $this->skipDefaultAction;

        return $instance;
    }

    protected function callAfterCreating(Collection $instances, ?Model $parent = null): void
    {
        $instances->each(function (ShippingRule $rule): void {
            if ($this->actionSpecs !== []) {
                $rule->replaceActions($this->actionSpecs);

                return;
            }

            if (! $this->skipDefaultAction && $rule->group === ShippingRuleGroup::Guardrail) {
                $rule->replaceActions([[
                    'type' => HoldForPersonAction::KEY,
                    'config' => [],
                    'carrier_service_ids' => [],
                    'carrier_ids' => [],
                    'special_service_ids' => [],
                ]]);
            }
        });

        parent::callAfterCreating($instances, $parent);
    }

    public function guardrail(): static
    {
        return $this->state(fn (): array => ['group' => ShippingRuleGroup::Guardrail]);
    }

    public function routing(): static
    {
        return $this->state(fn (): array => ['group' => ShippingRuleGroup::Routing]);
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['enabled' => false]);
    }

    public function withoutActions(): static
    {
        $clone = clone $this;
        $clone->actionSpecs = [];
        $clone->skipDefaultAction = true;

        return $clone;
    }

    public function holdForPerson(): static
    {
        return $this->withAction(HoldForPersonAction::KEY);
    }

    /**
     * @param  list<CarrierService|int>  $services
     * @param  list<Carrier|int>  $carriers
     */
    public function priceLimit(
        float $limit,
        ?ShippingRuleSoldThrough $soldThrough = null,
        array $services = [],
        array $carriers = [],
    ): static {
        return $this->withAction(
            PriceLimitAction::KEY,
            config: [
                'price_limit' => round($limit, 2),
                'sold_through' => ($soldThrough ?? ShippingRuleSoldThrough::Any)->value,
            ],
            services: $services,
            carriers: $carriers,
        );
    }

    /**
     * @param  list<CarrierService|int>  $services
     * @param  list<Carrier|int>  $carriers
     */
    public function block(
        ShippingRuleBlockScope $appliesTo = ShippingRuleBlockScope::Automation,
        ?ShippingRuleSoldThrough $soldThrough = null,
        array $services = [],
        array $carriers = [],
    ): static {
        return $this->withAction(
            BlockAction::KEY,
            config: [
                'applies_to' => $appliesTo->value,
                'sold_through' => ($soldThrough ?? ShippingRuleSoldThrough::Any)->value,
            ],
            services: $services,
            carriers: $carriers,
        );
    }

    /**
     * @param  list<CarrierService|int>  $services
     * @param  list<Carrier|int>  $carriers
     */
    public function blockForEveryone(
        ?ShippingRuleSoldThrough $soldThrough = null,
        array $services = [],
        array $carriers = [],
    ): static {
        return $this->block(ShippingRuleBlockScope::Everyone, $soldThrough, $services, $carriers);
    }

    /**
     * @param  list<CarrierService|int>  $services
     * @param  list<Carrier|int>  $carriers
     */
    public function blockForAutomation(
        ?ShippingRuleSoldThrough $soldThrough = null,
        array $services = [],
        array $carriers = [],
    ): static {
        return $this->block(ShippingRuleBlockScope::Automation, $soldThrough, $services, $carriers);
    }

    public function addSpecialService(
        SpecialService|int $specialService,
        SpecialServiceMode|string $mode = SpecialServiceMode::Required,
    ): static {
        $modeValue = $mode instanceof SpecialServiceMode ? $mode->value : $mode;

        return $this->withAction(
            AddSpecialServiceAction::KEY,
            config: ['mode' => $modeValue],
            specialServices: [$specialService],
        );
    }

    /**
     * @param  list<CarrierService|int>  $services
     */
    public function prefer(
        array $services = [],
        ?ShippingRuleSoldThrough $soldThrough = null,
        bool $shopifyAuto = false,
    ): static {
        return $this->routing()->withAction(
            PreferAction::KEY,
            config: [
                'shopify_auto' => $shopifyAuto,
                'sold_through' => $shopifyAuto
                    ? ShippingRuleSoldThrough::Shopify->value
                    : ($soldThrough ?? ShippingRuleSoldThrough::Any)->value,
            ],
            services: $shopifyAuto ? [] : $services,
        );
    }

    public function preferShopifyAuto(): static
    {
        return $this->prefer(shopifyAuto: true);
    }

    /**
     * @param  list<CarrierService|int>  $services
     */
    public function require(
        array $services = [],
        ?ShippingRuleSoldThrough $soldThrough = null,
        bool $shopifyAuto = false,
    ): static {
        return $this->routing()->withAction(
            RequireAction::KEY,
            config: [
                'shopify_auto' => $shopifyAuto,
                'sold_through' => $shopifyAuto
                    ? ShippingRuleSoldThrough::Shopify->value
                    : ($soldThrough ?? ShippingRuleSoldThrough::Any)->value,
            ],
            services: $shopifyAuto ? [] : $services,
        );
    }

    public function requireShopifyAuto(): static
    {
        return $this->require(shopifyAuto: true);
    }

    /**
     * @param  list<CarrierService|int>  $services
     */
    public function alsoRateShop(
        array $services = [],
        ?ShippingRuleSoldThrough $soldThrough = null,
    ): static {
        return $this->routing()->withAction(
            AlsoRateShopAction::KEY,
            config: [
                'sold_through' => ($soldThrough ?? ShippingRuleSoldThrough::Any)->value,
            ],
            services: $services,
        );
    }

    /**
     * Append an action to this factory's rule (enables multi-action rules).
     *
     * @param  array<string, mixed>  $config
     * @param  list<CarrierService|int>  $services
     * @param  list<Carrier|int>  $carriers
     * @param  list<SpecialService|int>  $specialServices
     */
    public function withAction(
        string $type,
        array $config = [],
        array $services = [],
        array $carriers = [],
        array $specialServices = [],
    ): static {
        $clone = clone $this;
        $clone->actionSpecs[] = [
            'type' => $type,
            'config' => $config,
            'carrier_service_ids' => array_values(array_map(fn (CarrierService|int $s): int => $s instanceof CarrierService ? $s->id : $s, $services)),
            'carrier_ids' => array_values(array_map(fn (Carrier|int $c): int => $c instanceof Carrier ? $c->id : $c, $carriers)),
            'special_service_ids' => array_values(array_map(fn (SpecialService|int $ss): int => $ss instanceof SpecialService ? $ss->id : $ss, $specialServices)),
        ];

        return $clone;
    }

    /**
     * Scoped to these methods; with none, the rule applies to every method.
     */
    public function forMethods(ShippingMethod ...$methods): static
    {
        return $methods === [] ? $this : $this->hasAttached($methods, [], 'shippingMethods');
    }

    /**
     * Scoped to these clients; with none, the rule applies to every client.
     */
    public function forClients(Client ...$clients): static
    {
        return $clients === [] ? $this : $this->hasAttached($clients, [], 'clients');
    }

    /**
     * Conditions in the stored envelope shape (`match: 'all'|'any'`).
     *
     * @param  list<array{type: string, data: array<string, mixed>}>  $conditions
     * @param  'all'|'any'  $match
     */
    public function withConditions(array $conditions, string $match = 'all'): static
    {
        return $this->state(fn (): array => ['conditions' => ShippingRule::conditionEnvelope($match, $conditions)]);
    }

    /**
     * Conditions where any one may match (`match: 'any'`).
     *
     * @param  list<array{type: string, data: array<string, mixed>}>  $conditions
     */
    public function withAnyConditions(array $conditions): static
    {
        return $this->withConditions($conditions, 'any');
    }

    public function priority(int $priority): static
    {
        return $this->state(fn (): array => ['priority' => $priority]);
    }
}
