<?php

namespace App\Models;

use App\Enums\ShippingRuleGroup;
use App\Services\RuleEvaluator;
use App\Services\ShippingRules\Actions\AlsoRateShopAction;
use App\Services\ShippingRules\Actions\PreferAction;
use App\Services\ShippingRules\Actions\RequireAction;
use App\Services\ShippingRules\ShippingRuleActions;
use App\Services\ShippingRules\ShippingRuleConditions;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One shipping rule: a group, scope (methods/clients), conditions, and one or
 * more actions backed by {@see ShippingRuleAction} (shipping-rules-redesign PRD
 * decisions 2 and 3).
 *
 * Conditions are stored as `{match: "all"|"any", conditions: [...]}`. Anything
 * else is unreadable to {@see RuleEvaluator}.
 *
 * @property ShippingRuleGroup $group
 * @property array{match: 'all'|'any', conditions: list<array{type: string, data: array<string, mixed>}>}|null $conditions
 */
class ShippingRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'group',
        'priority',
        'conditions',
        'enabled',
    ];

    protected $attributes = [
        'group' => 'guardrail',
        'priority' => 0,
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'group' => ShippingRuleGroup::class,
            'conditions' => 'array',
            'enabled' => 'boolean',
            'priority' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            if ($rule->getAttribute('group') === null) {
                throw new DomainException('A shipping rule must belong to a group.');
            }
        });
    }

    /**
     * The methods it applies to; none means every method (for Guardrails).
     *
     * @return BelongsToMany<ShippingMethod, $this>
     */
    public function shippingMethods(): BelongsToMany
    {
        return $this->belongsToMany(ShippingMethod::class);
    }

    /**
     * Sync shipping methods, refusing an empty method list on groups that
     * require at least one shipping method (Service Routing).
     *
     * @param  list<int>  $methodIds
     *
     * @throws DomainException
     */
    public function syncShippingMethods(array $methodIds): void
    {
        $methodIds = array_values(array_unique(array_map(intval(...), array_filter($methodIds))));

        if ($this->group->requiresShippingMethod() && $methodIds === []) {
            throw new DomainException("{$this->group->getLabel()} rules must apply to at least one shipping method.");
        }

        $this->shippingMethods()->sync($methodIds);
        $this->unsetRelation('shippingMethods');
    }

    /**
     * Assert the rule's method scope is valid for its group.
     *
     * @throws DomainException
     */
    public function assertScopeIsValid(): void
    {
        if ($this->group->requiresShippingMethod() && ! $this->shippingMethods()->exists()) {
            throw new DomainException("{$this->group->getLabel()} rules must apply to at least one shipping method.");
        }
    }

    /**
     * Whether this rule participates in the drag-to-reorder priority list
     * (Prefer / Require rules).
     */
    public function isPrioritizedRouting(): bool
    {
        if ($this->group !== ShippingRuleGroup::Routing) {
            return false;
        }

        $actions = $this->relationLoaded('actions') ? $this->actions : $this->actions()->get();

        return $actions->contains(fn (ShippingRuleAction $action): bool => in_array($action->type, [PreferAction::KEY, RequireAction::KEY], true));
    }

    /**
     * Next priority value at the bottom of the Service Routing priority list.
     */
    public static function nextRoutingPriority(): int
    {
        return ((int) self::query()->where('group', ShippingRuleGroup::Routing->value)->max('priority')) + 1;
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
     * The actions attached to this rule, in sort order.
     *
     * @return HasMany<ShippingRuleAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(ShippingRuleAction::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Replace all actions on this rule atomically, validating group membership,
     * cardinality, and every handler's config/targets.
     *
     * @param  list<array{type: string, config?: array<string, mixed>, carrier_service_ids?: list<int>, carrier_ids?: list<int>, special_service_ids?: list<int>}>  $actions
     *
     * @throws DomainException
     */
    public function replaceActions(array $actions): void
    {
        if ($actions === []) {
            throw new DomainException('A shipping rule must have at least one action.');
        }

        if (! $this->group->allowsMultipleActions() && count($actions) > 1) {
            throw new DomainException("{$this->group->getLabel()} rules allow exactly one action.");
        }

        $registry = app(ShippingRuleActions::class);
        $validated = [];

        foreach ($actions as $index => $spec) {
            $type = $spec['type'];
            $handler = $registry->find($type);

            if ($handler === null) {
                throw new DomainException("Unknown shipping rule action type “{$type}”.");
            }

            if ($handler->group() !== $this->group) {
                throw new DomainException("“{$handler->label()}” is a {$handler->group()->getLabel()} action, not a {$this->group->getLabel()} action.");
            }

            $config = is_array($spec['config'] ?? null) ? $spec['config'] : [];
            $serviceIds = array_values(array_unique(array_map(intval(...), array_filter($spec['carrier_service_ids'] ?? []))));
            $carrierIds = array_values(array_unique(array_map(intval(...), array_filter($spec['carrier_ids'] ?? []))));
            $specialServiceIds = array_values(array_unique(array_map(intval(...), array_filter($spec['special_service_ids'] ?? []))));

            $problem = $handler->validate($config, [
                'carrier_service_ids' => $serviceIds,
                'carrier_ids' => $carrierIds,
                'special_service_ids' => $specialServiceIds,
            ]);

            if ($problem !== null) {
                throw new DomainException($problem);
            }

            $validated[] = [
                'type' => $type,
                'config' => $config,
                'sort_order' => $index,
                'carrier_service_ids' => $serviceIds,
                'carrier_ids' => $carrierIds,
                'special_service_ids' => $specialServiceIds,
            ];
        }

        DB::transaction(function () use ($validated): void {
            $this->actions()->delete();

            foreach ($validated as $item) {
                /** @var ShippingRuleAction $action */
                $action = $this->actions()->create([
                    'type' => $item['type'],
                    'config' => $item['config'],
                    'sort_order' => $item['sort_order'],
                ]);

                $action->syncTargets(
                    serviceIds: $item['carrier_service_ids'],
                    carrierIds: $item['carrier_ids'],
                    specialServiceIds: $item['special_service_ids'],
                );
            }
        });

        $this->unsetRelation('actions');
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
     * The stored shape for a list of conditions where any one may match.
     *
     * @param  array<array-key, array{type: string, data: array<string, mixed>}>  $conditions
     * @return array{match: 'any', conditions: list<array{type: string, data: array<string, mixed>}>}
     */
    public static function anyOf(array $conditions): array
    {
        return ['match' => 'any', 'conditions' => array_values($conditions)];
    }

    /**
     * @param  'all'|'any'  $match
     * @param  array<array-key, array{type: string, data: array<string, mixed>}>  $conditions
     * @return array{match: 'all'|'any', conditions: list<array{type: string, data: array<string, mixed>}>}
     */
    public static function conditionEnvelope(string $match, array $conditions): array
    {
        return $match === 'any' ? self::anyOf($conditions) : self::allOf($conditions);
    }

    /**
     * Parsed condition envelope (`match` + `conditions`), or null when the
     * stored column cannot be read.
     *
     * Accepts `match: 'all'` or `match: 'any'`. A null column or JSON `null`
     * means no conditions (`all` of `[]`). Anything else is unreadable.
     *
     * @return array{match: 'all'|'any', conditions: list<mixed>}|null
     */
    public function parsedConditions(): ?array
    {
        $raw = $this->getAttributes()['conditions'] ?? null;

        if ($raw === null) {
            return ['match' => 'all', 'conditions' => []];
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
            return ['match' => 'all', 'conditions' => []];
        }

        if (! $decoded instanceof \stdClass) {
            return null;
        }

        $match = $decoded->match ?? null;

        if (! in_array($match, ['all', 'any'], true) || ! is_array($decoded->conditions ?? null)) {
            return null;
        }

        return [
            'match' => $match,
            'conditions' => json_decode((string) json_encode($decoded->conditions), true),
        ];
    }

    /**
     * The stored conditions list, empty for none, or null when unreadable.
     *
     * @return list<mixed>|null
     */
    public function conditionList(): ?array
    {
        $parsed = $this->parsedConditions();

        return $parsed === null ? null : $parsed['conditions'];
    }

    /**
     * The top-level match mode (`'all'` or `'any'`), or null when unreadable.
     *
     * @return 'all'|'any'|null
     */
    public function conditionMatch(): ?string
    {
        $parsed = $this->parsedConditions();

        return $parsed === null ? null : $parsed['match'];
    }

    public function hasUnreadableConditions(): bool
    {
        return $this->parsedConditions() === null;
    }

    /**
     * Whether any action on this rule is missing, unregistered, in the wrong
     * group, or has invalid config/targets.
     */
    public function hasUnreadableActions(): bool
    {
        $actions = $this->relationLoaded('actions')
            ? $this->actions
            : $this->actions()->with(['targetServices', 'targetCarriers', 'targetSpecialServices'])->get();

        if ($actions->isEmpty()) {
            return true;
        }

        if (! $this->group->allowsMultipleActions() && $actions->count() > 1) {
            return true;
        }

        $registry = app(ShippingRuleActions::class);

        foreach ($actions as $action) {
            $handler = $registry->find((string) $action->type);

            if ($handler === null || $handler->group() !== $this->group) {
                return true;
            }

            $config = $action->parsedConfig();

            if ($config === null || $handler->validate($config, $action->targetIds()) !== null) {
                return true;
            }
        }

        return false;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('enabled', true)->orderBy('priority')->orderBy('id');
    }

    /**
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeInGroup(Builder $query, ShippingRuleGroup $group): void
    {
        $query->where('group', $group->value);
    }

    /**
     * Prioritized Service Routing rules (Prefer and Require), which share one
     * drag-to-reorder priority list.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopePrioritizedRouting(Builder $query): void
    {
        $query->where('group', ShippingRuleGroup::Routing->value)
            ->whereHas('actions', fn (Builder $actions) => $actions->whereIn('type', [PreferAction::KEY, RequireAction::KEY]));
    }

    /**
     * Additive Service Routing rules (Also rate-shop), listed separately below
     * the priority list and never reordered.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeAlsoRateShop(Builder $query): void
    {
        $query->where('group', ShippingRuleGroup::Routing->value)
            ->whereHas('actions', fn (Builder $actions) => $actions->where('type', AlsoRateShopAction::KEY));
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
     * every one, so they stop the deletion.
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
     * Rules that name this carrier, or any of its services, on any action —
     * every rule that stops the carrier being deleted.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeNamingCarrier(Builder $query, Carrier $carrier): void
    {
        $query->whereHas('actions', fn (Builder $actions) => $actions
            ->whereHas('targetCarriers', fn (Builder $q) => $q->whereKey($carrier->getKey()))
            ->orWhereHas('targetServices', fn (Builder $q) => $q->where('carrier_services.carrier_id', $carrier->getKey())));
    }

    /**
     * Rules that name this service on any action, stopping it being deleted.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeNamingService(Builder $query, int $carrierServiceId): void
    {
        $query->whereHas('actions', fn (Builder $actions) => $actions
            ->whereHas('targetServices', fn (Builder $q) => $q->whereKey($carrierServiceId)));
    }

    /**
     * Default list ordering: Guardrails first by name, then Routing by
     * priority then name.
     *
     * @param  Builder<ShippingRule>  $query
     */
    public function scopeInListOrder(Builder $query): void
    {
        $guardrail = ShippingRuleGroup::Guardrail->value;
        $routing = ShippingRuleGroup::Routing->value;

        $query
            ->orderByRaw("CASE `group` WHEN '{$guardrail}' THEN 1 WHEN '{$routing}' THEN 2 ELSE 99 END")
            ->orderByRaw("CASE WHEN `group` = '{$routing}' THEN priority ELSE 0 END")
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
     * The rule as one plain-English sentence:
     * "On Economy, for Acme: when the destination is international, hold for a person."
     */
    public function sentence(bool $withScope = true): string
    {
        $parsed = $this->parsedConditions();
        $conjunction = ($parsed['match'] ?? 'all') === 'any' ? 'or' : 'and';
        $clauses = app(ShippingRuleConditions::class)->clauses($parsed === null ? null : $parsed['conditions']);

        $when = $clauses === [] ? 'For every shipment' : 'When '.self::listed($clauses, $conjunction);
        $then = $this->actionsPhrase();
        $sentence = "{$when}, {$then}.";

        $scope = $withScope ? $this->scopePhrase() : null;

        return $scope === null ? $sentence : "{$scope}: ".lcfirst($sentence);
    }

    /**
     * Concise auto-suggested name derived from the rule's actions and scope/conditions.
     */
    public function suggestedName(): string
    {
        $actions = $this->actions;
        $actionSummary = $actions->isEmpty()
            ? 'New shipping rule'
            : ucfirst(self::listed($actions->map(fn (ShippingRuleAction $a): string => $a->phrase())->all(), 'and'));

        $methods = $this->shippingMethods->pluck('name')->all();

        if ($methods !== []) {
            $actionSummary .= ' ('.implode(', ', $methods).')';
        }

        return Str::limit($actionSummary, 255, '');
    }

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

    private function actionsPhrase(): string
    {
        $actions = $this->actions;

        if ($actions->isEmpty()) {
            return ShippingRuleActions::UNREADABLE_PHRASE;
        }

        return self::listed(
            $actions->map(fn (ShippingRuleAction $action): string => $action->phrase())->all(),
            'and',
        );
    }

    /**
     * "A, B and C" (or "A, B or C").
     *
     * @param  array<int, string>  $items
     */
    public static function listed(array $items, string $conjunction): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items)." {$conjunction} {$last}";
    }
}
