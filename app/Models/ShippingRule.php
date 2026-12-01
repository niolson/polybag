<?php

namespace App\Models;

use App\Enums\ShippingRuleAction;
use App\Enums\ShippingRuleSource;
use App\Services\RuleEvaluator;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rule names a source and a service — `carrier-catalog-reset/07`.
 *
 * A *Use* rule picks within what the shipment's method allows and grants
 * nothing. An *Exclude* rule matches a source, a carrier, a service, or any
 * combination of them.
 *
 * @property ShippingRuleAction $action
 * @property ShippingRuleSource $source
 * @property int|null $carrier_service_id
 * @property bool $any_service
 * @property int|null $carrier_id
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
        'client_id',
        'name',
        'shipping_method_id',
        'priority',
        'conditions',
        'action',
        'source',
        'carrier_service_id',
        'any_service',
        'carrier_id',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'action' => ShippingRuleAction::class,
            'source' => ShippingRuleSource::class,
            'any_service' => 'boolean',
            'conditions' => 'array',
            'enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ShippingRule $rule): void {
            $rule->assertCoherent();
        });
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<ShippingMethod, $this>
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class);
    }

    /**
     * @return BelongsTo<CarrierService, $this>
     */
    public function carrierService(): BelongsTo
    {
        return $this->belongsTo(CarrierService::class);
    }

    /**
     * The carrier an *Exclude* rule matches, whether or not the offer's
     * service is mapped.
     *
     * @return BelongsTo<Carrier, $this>
     */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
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
        return $query->where('enabled', true)->orderBy('priority');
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
            ->where('carrier_id', $carrier->getKey())
            ->orWhereIn('carrier_service_id', $carrier->carrierServices()->select('id')));
    }

    /**
     * How a person finds the rule: "“Never OnTrac” on Standard".
     */
    public function describe(): string
    {
        $method = $this->shippingMethod?->name;

        return $method !== null ? "“{$this->name}” on {$method}" : "“{$this->name}” (every shipping method)";
    }

    /**
     * How a person reads the rule's target: "Direct · UPS Ground".
     */
    public function describeTarget(): string
    {
        $parts = [$this->source->getLabel()];

        if ($this->carrier_id !== null) {
            $parts[] = $this->carrier?->label() ?? 'Unknown carrier';
        }

        $parts[] = $this->any_service
            ? ($this->source === ShippingRuleSource::Shopify && $this->action === ShippingRuleAction::UseService ? "Shopify's choice (auto)" : 'Any service')
            : ($this->carrierService ? "{$this->carrierService->carrier->label()} {$this->carrierService->name}" : 'Unknown service');

        return implode(' · ', $parts);
    }

    /**
     * Refuse a rule that says nothing, or two things at once.
     *
     * @throws DomainException
     */
    private function assertCoherent(): void
    {
        if ($this->getAttribute('action') === null || $this->getAttribute('source') === null) {
            throw new DomainException('A shipping rule must name an action and a source.');
        }

        $action = $this->action;
        $source = $this->source;

        if (! $source->allowedFor($action)) {
            throw new DomainException("A {$action->getLabel()} rule cannot name {$source->getLabel()}.");
        }

        if (($this->carrier_service_id !== null) === (bool) $this->any_service) {
            throw new DomainException('A shipping rule must name one service or any service, never both or neither.');
        }

        if ($action === ShippingRuleAction::UseService) {
            if ($this->carrier_id !== null) {
                throw new DomainException('Only an Exclude rule can name a carrier.');
            }

            // Amazon Buy Shipping discovers its services per quote, and Shopify
            // may choose for itself (`auto`), so they are the only sources a
            // *Use* rule can leave to choose. Whether the method allows
            // Shopify's choice is the evaluator's question, not this one's.
            if ($this->any_service && ! in_array($source, [ShippingRuleSource::Amazon, ShippingRuleSource::Shopify], true)) {
                throw new DomainException("A Use rule must name a service, except for Amazon Buy Shipping or Shopify's choice.");
            }

            return;
        }

        // Every field an *Exclude* rule names must match one rate, and a rate
        // has one carrier: a service of another carrier would match nothing.
        if ($this->carrier_id !== null && $this->carrier_service_id !== null
            && (int) CarrierService::whereKey($this->carrier_service_id)->value('carrier_id') !== (int) $this->carrier_id) {
            throw new DomainException('An Exclude rule cannot name a carrier and a service of another carrier.');
        }

        if ($source === ShippingRuleSource::Any && $this->carrier_id === null && $this->any_service) {
            throw new DomainException('An Exclude rule must name a source, a carrier or a service.');
        }
    }
}
