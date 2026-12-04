<?php

namespace App\Models;

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSoldThrough;
use App\Services\RuleEvaluator;
use App\Services\ShippingRules\ShippingRuleConditions;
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
 * and with no targets it is the whole match. A Don't buy automatically rule
 * may also set a price, which applies within those targets, or to every rate
 * when it names none (`shipping-rules/09`).
 *
 * @property ShippingRuleAction $action
 * @property ShippingRuleSoldThrough $sold_through
 * @property string|null $price_limit The USD limit of a Don't buy automatically rule that sets one; null on every other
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
        'sold_through',
        'price_limit',
        'enabled',
    ];

    protected $attributes = [
        'sold_through' => 'any',
    ];

    protected function casts(): array
    {
        return [
            'action' => ShippingRuleAction::class,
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

            // Hold for a person names no source: it holds whoever sells.
            if ($rule->namesNoTargets()) {
                $rule->sold_through = ShippingRuleSoldThrough::Any;
            }

            // A rule that becomes Try first goes to the bottom of their
            // order, so it never jumps ahead of the rules already there. One
            // that leaves keeps its priority, which nothing reads.
            // A new one with no priority given does too, however it is made.
            if ($rule->action === ShippingRuleAction::TryFirst
                && ($rule->exists ? $rule->isDirty('action') : $rule->getAttribute('priority') === null)) {
                $rule->priority = self::nextTryFirstPriority($rule->getKey());
            }

            // Only Don't buy automatically sets a price.
            if ($rule->action !== ShippingRuleAction::DontBuyAutomatically) {
                $rule->price_limit = null;
            }
        });

        // A form hides the targets an action can't name, and a hidden field
        // is never synced, so what it held would otherwise outlive the switch.
        static::saved(function (ShippingRule $rule): void {
            if ($rule->namesNoTargets()) {
                $rule->targetRows()->delete();
            } elseif (! $rule->action->namesCarriers()) {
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

    /**
     * Whether it is Hold for a person: automation buys nothing for the
     * shipments it matches.
     */
    public function withholdsEverything(): bool
    {
        return $this->action === ShippingRuleAction::HoldForPerson;
    }

    /**
     * Whether it is Don't buy automatically with a price (shipping-rules PRD
     * decision 4): within its targets, or every rate when it names none.
     */
    public function setsPriceLimit(): bool
    {
        return $this->action === ShippingRuleAction::DontBuyAutomatically
            && $this->price_limit !== null;
    }

    /**
     * The limit in USD, or null when the rule sets none.
     */
    public function priceLimit(): ?float
    {
        return $this->setsPriceLimit() ? (float) $this->price_limit : null;
    }

    /**
     * Whether it holds no services, carriers or source: Hold for a person.
     */
    public function namesNoTargets(): bool
    {
        return ! $this->action->namesTargets();
    }

    /**
     * The priority that puts a rule at the bottom of the Try first order
     * (`shipping-rules/09` decision 4).
     */
    public static function nextTryFirstPriority(?int $exceptId = null): int
    {
        return ((int) self::query()
            ->where('action', ShippingRuleAction::TryFirst)
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->max('priority')) + 1;
    }

    /**
     * The order a list of rules reads in: by action, in the order they apply;
     * Try first rules by priority, which orders only them; then by name.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeInListOrder(Builder $query): void
    {
        // Inlined, not bound: a reorder runs an UPDATE on the list's query,
        // which drops its ORDER BY but would keep the bindings. The values
        // are the enum's own, never input.
        $order = collect(ShippingRuleAction::cases())
            ->map(fn (ShippingRuleAction $action): string => "WHEN '{$action->value}' THEN {$action->sortOrder()}")
            ->implode(' ');
        $tryFirst = ShippingRuleAction::TryFirst->value;

        $query
            ->orderByRaw("CASE action {$order} ELSE 99 END")
            ->orderByRaw("CASE WHEN action = '{$tryFirst}' THEN priority ELSE 0 END")
            ->orderBy('name')
            ->orderBy('id');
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
     * The rule as one sentence (`shipping-rules/09` decision 3): "On Ground,
     * for Acme: when the destination is international, hold for a person."
     *
     * Scope comes first, and only when the rule narrows it. A method's own
     * page leaves it out, since every rule there applies to that method.
     */
    public function sentence(bool $withScope = true): string
    {
        $clauses = app(ShippingRuleConditions::class)->clauses($this->conditionList());
        $sentence = ($clauses === [] ? 'For every shipment' : 'When '.self::listed($clauses, 'and'))
            .', '.$this->actionPhrase().'.';

        $scope = $withScope ? $this->scopePhrase() : null;

        return $scope === null ? $sentence : "{$scope}: ".lcfirst($sentence);
    }

    /**
     * "On Ground and Priority, for Acme", or null when it applies to every
     * method and client.
     */
    private function scopePhrase(): ?string
    {
        $methods = $this->shippingMethods->pluck('name')->all();
        $clients = $this->clients->pluck('name')->all();

        $parts = array_filter([
            $methods === [] ? null : 'on '.self::listed($methods, 'and'),
            $clients === [] ? null : 'for '.self::listed($clients, 'and'),
        ]);

        return $parts === [] ? null : ucfirst(implode(', ', $parts));
    }

    /**
     * What it does, as it follows "When …,": "don't buy UPS over $30.00
     * automatically".
     */
    private function actionPhrase(): string
    {
        $targets = $this->describeTargets();
        $over = $this->setsPriceLimit() ? ' over $'.number_format((float) $this->price_limit, 2) : '';

        return match ($this->action) {
            ShippingRuleAction::NeverUse => "never use {$targets}",
            ShippingRuleAction::DontBuyAutomatically => "don't buy {$targets}{$over} automatically",
            ShippingRuleAction::HoldForPerson => 'hold for a person',
            ShippingRuleAction::TryFirst => "try {$targets} first",
            ShippingRuleAction::AlsoCompare => "also compare {$targets}",
        };
    }

    /**
     * How a person reads the rule's targets: "UPS or USPS Priority Mail sold
     * through Amazon Buy Shipping". With no services or carriers, "anything
     * sold through …", "any rate" for a price, and "Shopify's own choice" for
     * a Try first rule sold through Shopify.
     */
    public function describeTargets(): string
    {
        $names = $this->targetCarriers
            ->toBase()
            ->map(fn (Carrier $carrier): string => $carrier->label())
            ->merge($this->targetServices->loadMissing('carrier')->map(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}"))
            ->values()
            ->all();

        $soldThrough = $this->sold_through === ShippingRuleSoldThrough::Any
            ? ''
            : " sold through {$this->sold_through->getLabel()}";

        if ($names !== []) {
            return self::listed($names, 'or').$soldThrough;
        }

        if ($this->action === ShippingRuleAction::TryFirst && $this->sold_through === ShippingRuleSoldThrough::Shopify) {
            return "Shopify's own choice";
        }

        if ($this->setsPriceLimit()) {
            return $soldThrough === '' ? 'any rate' : "any rate{$soldThrough}";
        }

        return "anything{$soldThrough}";
    }

    /**
     * "A, B and C".
     *
     * @param  array<int, string>  $items
     */
    private static function listed(array $items, string $conjunction): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items)." {$conjunction} {$last}";
    }

    /**
     * Why a rule with these targets can't be saved, or null when it can
     * (shipping-rules PRD decision 7, `shipping-rules/09` decision 1).
     *
     * A rule must name something: a service or carrier, or a Sold through
     * narrower than Any, and a Don't buy automatically rule may name a price
     * instead. A price must be positive. Hold for a person names nothing. A
     * Try first rule names services only, and since blind purchases can't be
     * compared, one sold through Shopify names one service at most. An Also
     * compare rule names at least one service and is never sold through
     * Shopify (`shipping-rules/09` decision 1).
     *
     * @param  Collection<int, int>|array<int, int>  $serviceIds
     * @param  Collection<int, int>|array<int, int>  $carrierIds
     * @param  float|string|null  $priceLimit  The limit a Don't buy automatically rule sets, in USD, or null for none
     */
    public static function incoherence(
        ShippingRuleAction $action,
        ShippingRuleSoldThrough $soldThrough,
        Collection|array $serviceIds,
        Collection|array $carrierIds,
        float|string|null $priceLimit = null,
    ): ?string {
        $serviceCount = count(collect($serviceIds)->filter());
        $carrierCount = count(collect($carrierIds)->filter());
        $setsPrice = $action === ShippingRuleAction::DontBuyAutomatically && $priceLimit !== null && $priceLimit !== '';

        if ($action === ShippingRuleAction::HoldForPerson) {
            return null;
        }

        if ($setsPrice) {
            return is_numeric($priceLimit) && (float) $priceLimit > 0
                ? null
                : 'Set a price limit above $0, or leave it blank.';
        }

        if (! $action->namesCarriers() && $carrierCount > 0) {
            return "A {$action->getLabel()} rule names services, not carriers. To name every service of a carrier, list them.";
        }

        if ($action === ShippingRuleAction::AlsoCompare && $soldThrough === ShippingRuleSoldThrough::Shopify) {
            return "An Also compare rule can't be sold through Shopify: a Shopify Shipping label has no price until it is bought, so there is nothing to compare.";
        }

        if ($action === ShippingRuleAction::AlsoCompare && $serviceCount === 0) {
            return 'Name at least one service to compare.';
        }

        if ($action === ShippingRuleAction::TryFirst && $soldThrough === ShippingRuleSoldThrough::Shopify && $serviceCount > 1) {
            return 'A Try first rule sold through Shopify names one service at most: Shopify Shipping quotes no prices, so there is nothing to choose between them by.';
        }

        if ($serviceCount === 0 && $carrierCount === 0 && $soldThrough === ShippingRuleSoldThrough::Any) {
            return match ($action) {
                ShippingRuleAction::TryFirst => 'Name at least one service, or a source to sell it.',
                ShippingRuleAction::DontBuyAutomatically => 'Name at least one service or carrier, a source that sells it, or a price.',
                default => 'Name at least one service or carrier, or a source that sells it.',
            };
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
        if (($problem = self::incoherence($this->action, $this->sold_through, $serviceIds, $carrierIds, $this->price_limit)) !== null) {
            throw new DomainException($problem);
        }

        DB::transaction(function () use ($serviceIds, $carrierIds): void {
            $this->targetServices()->sync($this->namesNoTargets() ? [] : $serviceIds);
            $this->targetCarriers()->sync($this->action->namesCarriers() ? $carrierIds : []);
        });

        $this->unsetRelation('targetServices');
        $this->unsetRelation('targetCarriers');
    }
}
