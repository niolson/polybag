<?php

namespace App\Models;

use App\Contracts\ShippingRuleActionHandler;
use App\Enums\ShippingRuleBlockScope;
use App\Enums\ShippingRuleSoldThrough;
use App\Enums\SpecialServiceMode;
use App\Services\ShippingRules\ShippingRuleActions;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One action attached to a {@see ShippingRule} (shipping-rules-redesign PRD decision 3).
 *
 * `type` is the handler key registered in {@see ShippingRuleActions} (stored
 * as a string rather than a closed enum so unknown future types fail safe as
 * unreadable). Scalar options live in `config`; catalog entity references live
 * in `shipping_rule_action_targets` with real foreign keys (`restrictOnDelete`).
 *
 * @property array<string, mixed>|null $config
 */
class ShippingRuleAction extends Model
{
    protected $fillable = [
        'shipping_rule_id',
        'type',
        'config',
        'sort_order',
    ];

    protected $attributes = [
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $action): void {
            $handler = app(ShippingRuleActions::class)->find((string) $action->type);

            if ($handler === null) {
                throw new DomainException("Unknown shipping rule action type “{$action->type}”.");
            }

            $rule = $action->relationLoaded('shippingRule')
                ? $action->shippingRule
                : ShippingRule::query()->find($action->shipping_rule_id);

            if ($rule !== null && $handler->group() !== $rule->group) {
                throw new DomainException("“{$handler->label()}” is a {$handler->group()->getLabel()} action, not a {$rule->group->getLabel()} action.");
            }

            if ($rule !== null && ! $rule->group->allowsMultipleActions()) {
                $otherExists = self::query()
                    ->where('shipping_rule_id', $rule->getKey())
                    ->when($action->exists, fn ($query) => $query->whereKeyNot($action->getKey()))
                    ->exists();

                if ($otherExists) {
                    throw new DomainException("{$rule->group->getLabel()} rules allow exactly one action.");
                }
            }
        });
    }

    /**
     * @return BelongsTo<ShippingRule, $this>
     */
    public function shippingRule(): BelongsTo
    {
        return $this->belongsTo(ShippingRule::class);
    }

    /**
     * @return HasMany<ShippingRuleActionTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(ShippingRuleActionTarget::class);
    }

    /**
     * @return BelongsToMany<CarrierService, $this>
     */
    public function targetServices(): BelongsToMany
    {
        return $this->belongsToMany(CarrierService::class, 'shipping_rule_action_targets')
            ->wherePivotNotNull('carrier_service_id');
    }

    /**
     * @return BelongsToMany<Carrier, $this>
     */
    public function targetCarriers(): BelongsToMany
    {
        return $this->belongsToMany(Carrier::class, 'shipping_rule_action_targets')
            ->wherePivotNotNull('carrier_id');
    }

    /**
     * @return BelongsToMany<SpecialService, $this>
     */
    public function targetSpecialServices(): BelongsToMany
    {
        return $this->belongsToMany(SpecialService::class, 'shipping_rule_action_targets')
            ->wherePivotNotNull('special_service_id');
    }

    public function handler(): ?ShippingRuleActionHandler
    {
        return app(ShippingRuleActions::class)->find((string) $this->type);
    }

    /**
     * Raw decoded config array, or null when the stored column cannot be read
     * as a JSON object/array (for fail-safe runtime validation).
     *
     * @return array<string, mixed>|null
     */
    public function parsedConfig(): ?array
    {
        $raw = $this->getAttributes()['config'] ?? null;

        if ($raw === null) {
            return [];
        }

        if (is_array($raw)) {
            return $raw;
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

        if (! $decoded instanceof \stdClass && ! ($decoded === [])) {
            return null;
        }

        return json_decode((string) json_encode($decoded), true);
    }

    public function configValue(string $key, mixed $default = null): mixed
    {
        $config = $this->config ?? [];

        return array_key_exists($key, $config) ? $config[$key] : $default;
    }

    public function soldThrough(): ShippingRuleSoldThrough
    {
        $value = $this->configValue('sold_through', ShippingRuleSoldThrough::Any->value);

        return is_string($value)
            ? (ShippingRuleSoldThrough::tryFrom($value) ?? ShippingRuleSoldThrough::Any)
            : ShippingRuleSoldThrough::Any;
    }

    public function blockScope(): ShippingRuleBlockScope
    {
        $value = $this->configValue('applies_to', ShippingRuleBlockScope::Automation->value);

        return is_string($value)
            ? (ShippingRuleBlockScope::tryFrom($value) ?? ShippingRuleBlockScope::Automation)
            : ShippingRuleBlockScope::Automation;
    }

    public function priceLimit(): ?float
    {
        $limit = $this->configValue('price_limit');

        return is_numeric($limit) && (float) $limit > 0 ? (float) $limit : null;
    }

    public function isShopifyAuto(): bool
    {
        return $this->configValue('shopify_auto', false) === true;
    }

    public function specialServiceMode(): SpecialServiceMode
    {
        $value = $this->configValue('mode', SpecialServiceMode::Required->value);
        $mode = is_string($value) ? SpecialServiceMode::tryFrom($value) : null;

        return in_array($mode, [SpecialServiceMode::Required, SpecialServiceMode::Default], true)
            ? $mode
            : SpecialServiceMode::Required;
    }

    /**
     * Target IDs grouped by FK kind, for handler validation.
     *
     * @return array{carrier_service_ids: list<int>, carrier_ids: list<int>, special_service_ids: list<int>}
     */
    public function targetIds(): array
    {
        return [
            'carrier_service_ids' => $this->targetServices->map(fn (CarrierService $service): int => (int) $service->id)->values()->all(),
            'carrier_ids' => $this->targetCarriers->map(fn (Carrier $carrier): int => (int) $carrier->id)->values()->all(),
            'special_service_ids' => $this->targetSpecialServices->map(fn (SpecialService $service): int => (int) $service->id)->values()->all(),
        ];
    }

    /**
     * Plain-English phrase for this action.
     */
    public function phrase(): string
    {
        return $this->handler()?->phrase($this) ?? ShippingRuleActions::UNREADABLE_PHRASE;
    }

    /**
     * How a person reads this action's carrier/service/source targets.
     */
    public function describeTargets(string $emptyFallback = 'anything'): string
    {
        $names = $this->targetCarriers
            ->toBase()
            ->map(fn (Carrier $carrier): string => $carrier->label())
            ->merge($this->targetServices->loadMissing('carrier')->map(fn (CarrierService $service): string => "{$service->carrier->label()} {$service->name}"))
            ->values()
            ->all();

        $soldThrough = $this->soldThrough() === ShippingRuleSoldThrough::Any
            ? ''
            : " sold through {$this->soldThrough()->getLabel()}";

        if ($names !== []) {
            return ShippingRule::listed($names, 'or').$soldThrough;
        }

        return "{$emptyFallback}{$soldThrough}";
    }

    /**
     * Replace this action's FK targets, validating against its handler first.
     *
     * @param  list<int>  $serviceIds
     * @param  list<int>  $carrierIds
     * @param  list<int>  $specialServiceIds
     *
     * @throws DomainException
     */
    public function syncTargets(array $serviceIds = [], array $carrierIds = [], array $specialServiceIds = []): void
    {
        $handler = $this->handler();

        if ($handler === null) {
            throw new DomainException("Unknown shipping rule action type “{$this->type}”.");
        }

        $serviceIds = array_values(array_unique(array_map(intval(...), $serviceIds)));
        $carrierIds = array_values(array_unique(array_map(intval(...), $carrierIds)));
        $specialServiceIds = array_values(array_unique(array_map(intval(...), $specialServiceIds)));

        $problem = $handler->validate($this->config ?? [], [
            'carrier_service_ids' => $serviceIds,
            'carrier_ids' => $carrierIds,
            'special_service_ids' => $specialServiceIds,
        ]);

        if ($problem !== null) {
            throw new DomainException($problem);
        }

        DB::transaction(function () use ($serviceIds, $carrierIds, $specialServiceIds): void {
            $this->targetServices()->sync($serviceIds);
            $this->targetCarriers()->sync($carrierIds);
            $this->targetSpecialServices()->sync($specialServiceIds);
        });

        $this->unsetRelation('targetServices');
        $this->unsetRelation('targetCarriers');
        $this->unsetRelation('targetSpecialServices');
    }
}
