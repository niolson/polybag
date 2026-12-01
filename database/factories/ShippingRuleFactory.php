<?php

namespace Database\Factories;

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\ShippingRuleTargetKind;
use App\Models\Carrier;
use App\Models\CarrierService;
use App\Models\Client;
use App\Models\ShippingMethod;
use App\Models\ShippingRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A rule with no methods, clients or targets applies everywhere and names
 * nothing: give it an action's state and its targets.
 *
 * @extends Factory<ShippingRule>
 */
class ShippingRuleFactory extends Factory
{
    protected $model = ShippingRule::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'priority' => 0,
            'conditions' => null,
            'action' => ShippingRuleAction::Prefer,
            'target_kind' => ShippingRuleTargetKind::Services,
            'sold_through' => ShippingRuleSoldThrough::Any,
            'enabled' => true,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['enabled' => false]);
    }

    public function prefer(CarrierService ...$services): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::Prefer])->targetingServices(...$services);
    }

    public function dontOffer(): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::DontOffer]);
    }

    public function dontAutoBuy(): static
    {
        return $this->state(fn (): array => [
            'action' => ShippingRuleAction::DontAutoBuy,
            'target_kind' => ShippingRuleTargetKind::Services,
        ]);
    }

    /**
     * Don't auto-buy *everything*: how "hold for a person" is written.
     */
    public function dontAutoBuyEverything(): static
    {
        return $this->state(fn (): array => [
            'action' => ShippingRuleAction::DontAutoBuy,
            'target_kind' => ShippingRuleTargetKind::Everything,
        ]);
    }

    /**
     * Don't auto-buy *rates over a price*: every rate whose quoted total is
     * over the limit, in USD, or unknown, and every blind purchase.
     */
    public function dontAutoBuyOver(float $priceLimit = 40.0): static
    {
        return $this->state(fn (): array => [
            'action' => ShippingRuleAction::DontAutoBuy,
            'target_kind' => ShippingRuleTargetKind::Price,
            'price_limit' => $priceLimit,
        ]);
    }

    public function soldThrough(ShippingRuleSoldThrough $soldThrough): static
    {
        return $this->state(fn (): array => ['sold_through' => $soldThrough]);
    }

    public function targetingServices(CarrierService ...$services): static
    {
        return $services === [] ? $this : $this->hasAttached($services, [], 'targetServices');
    }

    public function targetingCarriers(Carrier ...$carriers): static
    {
        return $carriers === [] ? $this : $this->hasAttached($carriers, [], 'targetCarriers');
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
     * Conditions that must all match, in the stored shape.
     *
     * @param  list<array{type: string, data: array<string, mixed>}>  $conditions
     */
    public function withConditions(array $conditions): static
    {
        return $this->state(fn (): array => ['conditions' => ShippingRule::allOf($conditions)]);
    }

    public function priority(int $priority): static
    {
        return $this->state(fn (): array => ['priority' => $priority]);
    }
}
