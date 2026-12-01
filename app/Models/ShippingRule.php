<?php

namespace App\Models;

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\ShippingRuleTargetKind;
use App\Services\RuleEvaluator;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One shipping rule: a scope, conditions, an action and its targets
 * (shipping-rules PRD decisions 2, 6 and 7).
 *
 * Its methods and clients are scope, each meaning *all* when it lists none.
 * Its targets are services and carriers: an offer matches when its service is
 * listed or its carrier is. Sold through narrows that to one kind of source,
 * and with no targets it is the whole match.
 *
 * @property ShippingRuleAction $action
 * @property ShippingRuleTargetKind $target_kind
 * @property ShippingRuleSoldThrough $sold_through
 * @property string|null $price_limit The USD limit of a Don't auto-buy *rates over a price* rule; null on every other
 * @property array{match: 'all', conditions: list<array{type: string, data: array<string, mixed>}>}|null $conditions
 *
 * Conditions are stored as `{match: "all", conditions: [...]}`, leaving room
 * for `any` and groups later (shipping-rules PRD decision 8). Only `all` is
 * built; anything else is unreadable to {@see RuleEvaluator}.
 */
class ShippingRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'priority',
        'conditions',
        'action',
        'target_kind',
        'sold_through',
        'price_limit',
        'enabled',
    ];

    protected $attributes = [
        'target_kind' => 'services',
        'sold_through' => 'any',
    ];

    protected function casts(): array
    {
        return [
            'action' => ShippingRuleAction::class,
            'target_kind' => ShippingRuleTargetKind::class,
            'sold_through' => ShippingRuleSoldThrough::class,
            'price_limit' => 'decimal:2',
            'conditions' => 'array',
            'enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ShippingRule $rule): void {
            if ($rule->getAttribute('action') === null) {
                throw new DomainException('A shipping rule must name an action.');
            }

            // Only Don't auto-buy has target kinds. *Everything* and *rates
            // over a price* name no source: each withholds what it matches
            // whoever sells it, and a price limit every blind purchase.
            if ($rule->action !== ShippingRuleAction::DontAutoBuy) {
                $rule->target_kind = ShippingRuleTargetKind::Services;
            }

            if ($rule->namesNoTargets()) {
                $rule->sold_through = ShippingRuleSoldThrough::Any;
            }

            if (! $rule->setsPriceLimit()) {
                $rule->price_limit = null;
            }
        });

        // A form hides the targets an action can't name, and a hidden field
        // is never synced, so what it held would otherwise outlive the switch.
        static::saved(function (ShippingRule $rule): void {
            if ($rule->namesNoTargets()) {
                $rule->targetRows()->delete();
            } elseif ($rule->action === ShippingRuleAction::Prefer) {
                $rule->targetRows()->whereNotNull('carrier_id')->delete();
            }
        });
    }

    /**
     * The methods it applies to; none means every method.
     *
     * @return BelongsToMany<ShippingMethod, $this>
     */
    public function shippingMethods(): BelongsToMany
    {
        return $this->belongsToMany(ShippingMethod::class);
    }

    /**
     * The clients it applies to; none means every client.
     *
     * @return BelongsToMany<Client, $this>
     */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class);
    }

    /**
     * @return BelongsToMany<CarrierService, $this>
     */
    public function targetServices(): BelongsToMany
    {
        return $this->belongsToMany(CarrierService::class, 'shipping_rule_targets')
            ->wherePivotNotNull('carrier_service_id');
    }

    /**
     * A carrier matches every offer it carries, unmapped Amazon services
     * included.
     *
     * @return BelongsToMany<Carrier, $this>
     */
    public function targetCarriers(): BelongsToMany
    {
        return $this->belongsToMany(Carrier::class, 'shipping_rule_targets')
            ->wherePivotNotNull('carrier_id');
    }

    /**
     * Every target row, service or carrier.
     */
    private function targetRows(): \Illuminate\Database\Query\Builder
    {
        return DB::table('shipping_rule_targets')->where('shipping_rule_id', $this->getKey());
    }

    /**
     * The stored shape for a list of conditions that must all match.
     *
     * @param  array<array-key, array{type: string, data: array<string, mixed>}>  $conditions
     * @return array{match: 'all', conditions: list<array{type: string, data: array<string, mixed>}>}
     */
    public static function allOf(array $conditions): array
    {
        return ['match' => 'all', 'conditions' => array_values($conditions)];
    }

    /**
     * The conditions that must all match: empty for none, null when the
     * stored value can't be read (shipping-rules PRD decision 8).
     *
     * Read from the raw column rather than through the `array` cast, which
     * decodes `{}` as an empty list and so as "no conditions", matching
     * everything. A null column, JSON `null` and `all` of nothing are no
     * conditions. Anything else is unreadable: a bare list from before
     * `shipping-rules/02` (nothing converts one), a `match` other than `all`,
     * or an envelope whose `conditions` is not a JSON array.
     *
     * @return list<mixed>|null
     */
    public function conditionList(): ?array
    {
        $raw = $this->getAttributes()['conditions'] ?? null;

        if ($raw === null) {
            return [];
        }

        if (! is_string($raw)) {
            return null;
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if ($decoded === null) {
            return [];
        }

        // Objects stay objects here, so only a JSON array is a list.
        if (! $decoded instanceof \stdClass || ($decoded->match ?? null) !== 'all' || ! is_array($decoded->conditions ?? null)) {
            return null;
        }

        return json_decode((string) json_encode($decoded->conditions), true);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('enabled', true)->orderBy('priority')->orderBy('id');
    }

    /**
     * Rules in scope on this method: its own and every all-method rule.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeForMethod(Builder $query, ?int $shippingMethodId): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereDoesntHave('shippingMethods')
            ->when($shippingMethodId !== null, fn (Builder $query) => $query
                ->orWhereHas('shippingMethods', fn (Builder $query) => $query->whereKey($shippingMethodId))));
    }

    /**
     * Rules in scope for this client: its own and every all-client rule.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeForClient(Builder $query, ?int $clientId): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereDoesntHave('clients')
            ->when($clientId !== null, fn (Builder $query) => $query
                ->orWhereHas('clients', fn (Builder $query) => $query->whereKey($clientId))));
    }

    /**
     * Rules whose only method (`shippingMethods`) or only client (`clients`)
     * is this one. Deleting it would leave them listing none, which means
     * every one, so they stop the deletion. A rule listing others too only
     * narrows when this one goes.
     *
     * @param  Builder<ShippingRule>  $query
     * @param  'shippingMethods'|'clients'  $relation
     */
    public function scopeScopedOnlyTo(Builder $query, string $relation, int $id): void
    {
        $query->whereHas($relation, fn (Builder $query) => $query->whereKey($id))
            ->has($relation, '=', 1);
    }

    /**
     * Rules that name this carrier, or any of its services — every rule that
     * would stop the carrier being deleted.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeNamingCarrier(Builder $query, Carrier $carrier): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereHas('targetCarriers', fn (Builder $query) => $query->whereKey($carrier->getKey()))
            ->orWhereHas('targetServices', fn (Builder $query) => $query->where('carrier_services.carrier_id', $carrier->getKey())));
    }

    /**
     * Rules that name this service, which would stop it being deleted.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeNamingService(Builder $query, int $carrierServiceId): void
    {
        $query->whereHas('targetServices', fn (Builder $query) => $query->whereKey($carrierServiceId));
    }

    public function withholdsEverything(): bool
    {
        return $this->action === ShippingRuleAction::DontAutoBuy
            && $this->target_kind === ShippingRuleTargetKind::Everything;
    }

    /**
     * Whether it is Don't auto-buy *rates over a price* (shipping-rules PRD
     * decision 4).
     */
    public function setsPriceLimit(): bool
    {
        return $this->action === ShippingRuleAction::DontAutoBuy
            && $this->target_kind === ShippingRuleTargetKind::Price;
    }

    /**
     * The limit in USD, or null when the rule sets none.
     */
    public function priceLimit(): ?float
    {
        return $this->setsPriceLimit() && $this->price_limit !== null ? (float) $this->price_limit : null;
    }

    /**
     * Whether its kind is the whole match, so it holds no services, carriers
     * or source: Don't auto-buy *everything* or *rates over a price*.
     */
    public function namesNoTargets(): bool
    {
        return $this->withholdsEverything() || $this->setsPriceLimit();
    }

    /**
     * How a person finds the rule: "“Never OnTrac” on Standard".
     */
    public function describe(): string
    {
        $methods = $this->shippingMethods->pluck('name');

        return $methods->isEmpty()
            ? "“{$this->name}” (every shipping method)"
            : "“{$this->name}” on {$methods->implode(', ')}";
    }

    /**
     * How a person reads the rule's targets: "UPS · USPS Priority Mail ·
     * sold through Amazon Buy Shipping".
     */
    public function describeTargets(): string
    {
        if ($this->withholdsEverything()) {
            return 'Everything';
        }

        if ($this->setsPriceLimit()) {
            return 'Rates over $'.number_format((float) $this->price_limit, 2);
        }

        $parts = $this->targetCarriers
            ->toBase()
            ->map(fn (Carrier $carrier): string => $carrier->label())
            ->merge($this->targetServices->loadMissing('carrier')->map(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}"));

        if ($this->sold_through !== ShippingRuleSoldThrough::Any) {
            $parts->push($parts->isEmpty() && $this->action === ShippingRuleAction::Prefer && $this->sold_through === ShippingRuleSoldThrough::Shopify
                ? "Shopify's own choice"
                : "sold through {$this->sold_through->getLabel()}");
        }

        return $parts->implode(' · ');
    }

    /**
     * Why a rule with these targets can't be saved, or null when it can
     * (shipping-rules PRD decision 7).
     *
     * A rule must name something: a service or carrier, or a Sold through
     * narrower than Any; Don't auto-buy *everything* names nothing. Don't
     * auto-buy *rates over a price* names a positive limit and nothing else
     * (PRD decision 4). A Prefer
     * rule names services only, and since blind purchases can't be compared,
     * one sold through Shopify names one service at most.
     *
     * @param  Collection<int, int>|array<int, int>  $serviceIds
     * @param  Collection<int, int>|array<int, int>  $carrierIds
     * @param  float|string|null  $priceLimit  The limit a *rates over a price* rule sets, in USD
     */
    public static function incoherence(
        ShippingRuleAction $action,
        ShippingRuleTargetKind $targetKind,
        ShippingRuleSoldThrough $soldThrough,
        Collection|array $serviceIds,
        Collection|array $carrierIds,
        float|string|null $priceLimit = null,
    ): ?string {
        $serviceCount = count(collect($serviceIds)->filter());
        $carrierCount = count(collect($carrierIds)->filter());

        if ($action === ShippingRuleAction::DontAutoBuy && $targetKind === ShippingRuleTargetKind::Everything) {
            return null;
        }

        if ($action === ShippingRuleAction::DontAutoBuy && $targetKind === ShippingRuleTargetKind::Price) {
            if ($serviceCount > 0 || $carrierCount > 0) {
                return 'A price limit names no services or carriers: it withholds every rate over the limit, and every Shopify Shipping purchase.';
            }

            return is_numeric($priceLimit) && (float) $priceLimit > 0
                ? null
                : 'Set a price limit above $0.';
        }

        if ($action === ShippingRuleAction::Prefer && $carrierCount > 0) {
            return 'A Prefer rule names services, not carriers. To prefer every service of a carrier, list them.';
        }

        if ($action === ShippingRuleAction::Prefer && $soldThrough === ShippingRuleSoldThrough::Shopify && $serviceCount > 1) {
            return 'A Prefer rule sold through Shopify names one service at most: Shopify Shipping quotes no prices, so there is nothing to choose between them by.';
        }

        if ($serviceCount === 0 && $carrierCount === 0 && $soldThrough === ShippingRuleSoldThrough::Any) {
            return $action === ShippingRuleAction::Prefer
                ? 'Name at least one service, or a source to sell it.'
                : 'Name at least one service or carrier, or a source that sells it.';
        }

        return null;
    }

    /**
     * Replace the rule's targets, refusing a set the rule can't name.
     *
     * @param  array<int, int>  $serviceIds
     * @param  array<int, int>  $carrierIds
     *
     * @throws DomainException
     */
    public function syncTargets(array $serviceIds, array $carrierIds = []): void
    {
        if (($problem = self::incoherence($this->action, $this->target_kind, $this->sold_through, $serviceIds, $carrierIds, $this->price_limit)) !== null) {
            throw new DomainException($problem);
        }

        DB::transaction(function () use ($serviceIds, $carrierIds): void {
            $this->targetServices()->sync($this->namesNoTargets() ? [] : $serviceIds);
            $this->targetCarriers()->sync($this->namesNoTargets() || $this->action === ShippingRuleAction::Prefer ? [] : $carrierIds);
        });

        $this->unsetRelation('targetServices');
        $this->unsetRelation('targetCarriers');
    }
}
