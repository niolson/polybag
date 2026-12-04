<?php

namespace Database\Factories;

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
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
            'action' => ShippingRuleAction::TryFirst,
            'sold_through' => ShippingRuleSoldThrough::Any,
            'enabled' => true,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['enabled' => false]);
    }

    /**
     * Try first: buys the cheapest on-time of these services, else rate shops.
     */
    public function tryFirst(CarrierService ...$services): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::TryFirst])->targetingServices(...$services);
    }

    /**
     * Also compare: lets these services, where the method lists them as Only
     * by rules, compete in rate shopping.
     */
    public function alsoCompare(CarrierService ...$services): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::AlsoCompare])->targetingServices(...$services);
    }

    public function neverUse(): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::NeverUse]);
    }

    /**
     * Don't buy automatically what its targets match, or with a price, only
     * what is over it: every rate when it names no target.
     */
    public function dontBuyAutomatically(?float $over = null): static
    {
        return $this->state(fn (): array => [
            'action' => ShippingRuleAction::DontBuyAutomatically,
            'price_limit' => $over,
        ]);
    }

    public function holdForPerson(): static
    {
        return $this->state(fn (): array => ['action' => ShippingRuleAction::HoldForPerson]);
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
