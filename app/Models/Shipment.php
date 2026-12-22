<?php

namespace App\Models;

use App\DataTransferObjects\WaveFilters;
use App\Enums\AddressValidationOutcome;
use App\Enums\AddressValidator;
use App\Enums\AppMode;
use App\Enums\Deliverability;
use App\Enums\DeliverabilityGroup;
use App\Enums\DutiesTerms;
use App\Enums\OrderShape;
use App\Enums\PackageStatus;
use App\Enums\PackSlipState;
use App\Enums\PickBatchStatus;
use App\Enums\PickingStatus;
use App\Enums\RecipientTaxIdType;
use App\Enums\ShipByDue;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentStatusOrigin;
use App\Enums\TaxRegistrationRegime;
use App\Enums\ValidationTrigger;
use App\Models\Concerns\HasDefaultClient;
use App\Services\AddressReferenceService;
use App\Services\AddressValidationService;
use App\Services\ExchangeRates\ShipmentAmountConverter;
use App\Services\PhoneParserService;
use App\Services\PickBatchService;
use App\Services\SettingsService;
use App\Services\ShipDateService;
use App\Services\ShipmentImport\Sources\AmazonSource;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Attributes\SearchUsingPrefix;
use Laravel\Scout\Searchable;

class Shipment extends Model
{
    use HasDefaultClient, HasFactory, Searchable;

    /**
     * The address a validator checks. A change to it discards the validation
     * result, since rating and labels prefer the validated address over it.
     *
     * @var list<string>
     */
    public const ADDRESS_FIELDS = [
        'address1',
        'address2',
        'city',
        'state_or_province',
        'postal_code',
        'country',
    ];

    /**
     * Everything a validation result consists of, as a fresh Shipment has it.
     * `validation_attempts` is deliberately absent: it bounds scheduled
     * validation across address changes.
     *
     * @var array<string, mixed>
     */
    public const UNVALIDATED = [
        'checked' => false,
        'deliverability' => Deliverability::NotChecked,
        'validation_message' => null,
        'validation_source' => null,
        'validation_attempted_at' => null,
        ...self::NO_VALIDATED_ADDRESS,
    ];

    /**
     * A validator's correction, which `AddressData::fromShipment()` prefers
     * over the entered address for rates and Labels.
     */
    public const NO_VALIDATED_ADDRESS = [
        'validated_company' => null,
        'validated_address1' => null,
        'validated_address2' => null,
        'validated_city' => null,
        'validated_state_or_province' => null,
        'validated_postal_code' => null,
        'validated_country' => null,
        'validated_residential' => null,
        'validated_carrier_route' => null,
    ];

    /**
     * Line 1 of an address imported without the buyer's street, name, phone
     * or email: in Demo an Amazon order keeps only its city, state, postal
     * code and country (`live-store-demo/03`). It reads as a placeholder on a
     * pack slip and a Label, and could never be mistaken for a street. Ask
     * {@see isAddressWithheld()} rather than comparing it.
     */
    public const WITHHELD_ADDRESS_LINE = 'Address withheld';

    /**
     * Recipient data `PurgePiiCommand` clears once retention passes
     * (`pii-retention/02`). `external_tracking_number` is deliberately absent:
     * like a Label's tracking number it identifies a parcel, not a person.
     *
     * @var list<string>
     */
    public const PII_FIELDS = [
        'first_name',
        'last_name',
        'company',
        'address1',
        'address2',
        'city',
        'state_or_province',
        'phone',
        'phone_e164',
        'phone_extension',
        'email',
        'validated_company',
        'validated_address1',
        'validated_address2',
        'validated_city',
        'validated_state_or_province',
        // A national ID number: a CPF, a PCCC, a VAT number.
        'recipient_tax_id',
    ];

    /**
     * The order's own customs terms (ADR-0008 decisions 2, 3 and 10), each
     * filled by an import or a manager's edit and each null until then.
     *
     * @var list<string>
     */
    public const CUSTOMS_FIELDS = [
        'duties_terms',
        'seller_tax_regime',
        'seller_tax_number',
        'recipient_tax_id_type',
        'recipient_tax_id',
        'export_itn',
    ];

    /**
     * Fields whose old and new values the Audit Log records
     * (`audit-log-coverage/01`). None is PII: the seller's tax registration
     * belongs to the client, not the customer.
     *
     * @var list<string>
     */
    public const AUDIT_VALUE_FIELDS = [
        'shipment_reference',
        'channel_id',
        'status',
        'status_origin',
        'shipping_method_id',
        'location_id',
        'ship_by',
        'deliver_by',
        'duties_terms',
        'value',
        'currency',
        'seller_tax_regime',
        'seller_tax_number',
        'export_itn',
    ];

    /**
     * Recipient fields the Audit Log records by name only, under
     * `pii_fields_changed`, so no address or contact detail is ever in it.
     *
     * @var list<string>
     */
    public const AUDIT_NAME_ONLY_FIELDS = [
        ...self::ADDRESS_FIELDS,
        'first_name',
        'last_name',
        'company',
        'phone',
        'phone_extension',
        'email',
        'recipient_tax_id',
        'recipient_tax_id_type',
        'residential',
    ];

    /**
     * The currency an order's values are in when nothing says otherwise.
     */
    public const DEFAULT_CURRENCY = 'USD';

    /**
     * `value` and every item's `value` are in `currency`, the ISO 4217 code
     * the order was paid in (`order-currency/01`). Converted only where a
     * rule is stated in another currency, through {@see ShipmentAmountConverter}.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => self::DEFAULT_CURRENCY,
    ];

    protected $fillable = [
        'client_id',
        'location_id',
        'shipment_reference',
        'source_record_id',
        'source_checksum',
        'first_name',
        'last_name',
        'company',
        'address1',
        'address2',
        'city',
        'state_or_province',
        'postal_code',
        'country',
        'phone',
        'phone_e164',
        'phone_extension',
        'email',
        'value',
        'currency',
        'residential',
        'checked',
        'deliverability',
        'validation_message',
        'validation_source',
        'validation_attempted_at',
        'validation_attempts',
        'validated_company',
        'validated_address1',
        'validated_address2',
        'validated_city',
        'validated_state_or_province',
        'validated_postal_code',
        'validated_country',
        'validated_residential',
        'shipping_method_reference',
        'shipping_method_id',
        'channel_reference',
        'channel_id',
        'data_source_id',
        'data_source_location_id',
        'status',
        'status_origin',
        'external_carrier',
        'external_tracking_number',
        'picking_status',
        'on_hold',
        'hold_reason',
        'awaiting_validation',
        'deliver_by',
        'ship_by',
        'ordered_at',
        'duties_terms',
        'seller_tax_regime',
        'seller_tax_number',
        'recipient_tax_id_type',
        'recipient_tax_id',
        'export_itn',
        'metadata',
    ];

    protected $casts = [
        'checked' => 'boolean',
        'validation_attempted_at' => 'datetime',
        'validation_attempts' => 'integer',
        'residential' => 'boolean',
        'validated_residential' => 'boolean',
        'value' => 'decimal:2',
        'deliverability' => Deliverability::class,
        'validation_source' => AddressValidator::class,
        'status' => ShipmentStatus::class,
        'status_origin' => ShipmentStatusOrigin::class,
        'status_changed_at' => 'datetime',
        'picking_status' => PickingStatus::class,
        'on_hold' => 'boolean',
        'awaiting_validation' => 'boolean',
        'deliver_by' => 'date',
        'ship_by' => 'date',
        'ordered_at' => 'datetime',
        'duties_terms' => DutiesTerms::class,
        'seller_tax_regime' => TaxRegistrationRegime::class,
        'recipient_tax_id_type' => RecipientTaxIdType::class,
        'customs_rate_date' => 'immutable_date',
        'pii_purged_at' => 'datetime',
        'metadata' => 'array',
        'items_version' => 'integer',
        'pack_slip_items_version' => 'integer',
        'pack_slip_printed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Shipment $shipment): void {
            if ($shipment->exists && $shipment->isDirty('status')) {
                $shipment->status_changed_at = now();
            }

            // Recipient data written back after a purge, by a manager's edit,
            // is held again and needs its own retention clock.
            if ($shipment->pii_purged_at !== null && collect(self::PII_FIELDS)->contains(
                fn (string $field): bool => $shipment->isDirty($field) && filled($shipment->getAttribute($field))
            )) {
                $shipment->pii_purged_at = null;
            }

            $addressReference = app(AddressReferenceService::class);

            $shipment->country = $addressReference->normalizeCountry($shipment->country) ?? ($shipment->country ? strtoupper(trim($shipment->country)) : null);
            $shipment->state_or_province = $addressReference->normalizeSubdivision($shipment->country, $shipment->state_or_province);

            $shipment->validated_country = $addressReference->normalizeCountry($shipment->validated_country) ?? ($shipment->validated_country ? strtoupper(trim($shipment->validated_country)) : null);
            $shipment->validated_state_or_province = $addressReference->normalizeSubdivision($shipment->validated_country, $shipment->validated_state_or_province);

            $shipment->phone = filled($shipment->phone) ? trim($shipment->phone) : null;
            $shipment->phone_extension = filled($shipment->phone_extension) ? trim($shipment->phone_extension) : null;

            if ($shipment->phone) {
                $parsedPhone = PhoneParserService::parse($shipment->phone, $shipment->country);
                $shipment->phone_e164 = $parsedPhone->e164;

                if (blank($shipment->phone_extension) && $parsedPhone->extension !== null) {
                    $shipment->phone_extension = $parsedPhone->extension;
                }
            } else {
                $shipment->phone_e164 = null;
                $shipment->phone_extension = null;
            }

            if (! $shipment->exists || $shipment->isDirty('validation_attempted_at')) {
                return;
            }

            $changes = self::addressChanges($shipment->getOriginal(), $shipment->getAttributes());

            if ($changes !== null) {
                // The old result describes an address the Shipment no longer has.
                $shipment->forceFill(self::UNVALIDATED);
                self::stampAddressChanged($shipment->id, $changes);
            } elseif ($shipment->isDirty('shipping_method_id')) {
                // The method decides which carrier validators may run, so one
                // the old method ruled out deserves its turn on the schedule.
                $shipment->validation_attempted_at = null;
            }
        });

        // Every way an order closes passes through here: PolyBag shipping it,
        // its source closing it on import, and a manager's edit. Pickers
        // should not pull goods for an order that is no longer ours to ship.
        static::updated(function (Shipment $shipment): void {
            if ($shipment->wasChanged('status') && $shipment->status !== ShipmentStatus::Open) {
                app(PickBatchService::class)->removeFromActiveBatches($shipment);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[SearchUsingPrefix(['shipment_reference', 'external_tracking_number', 'first_name', 'last_name', 'address1', 'city', 'email'])]
    public function toSearchableArray(): array
    {
        return [
            'shipment_reference' => $this->shipment_reference,
            // Shipped by other software (`order-reconciliation/02`), so the
            // number a customer quotes still finds the order.
            'external_tracking_number' => $this->external_tracking_number,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'address1' => $this->address1,
            'city' => $this->city,
            'email' => $this->email,
        ];
    }

    /**
     * Everything but Manual Ship's drafts: the Shipments anyone works with.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeWithoutDrafts(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), '!=', ShipmentStatus::Draft);
    }

    /**
     * Recalculate and persist the status based on package status.
     */
    public function updateShippedStatus(): void
    {
        // A cancelled order stays cancelled whatever its packages say. So does
        // an order its source reported shipped: it stays shipped at the
        // source, so a reship Label bought here does not make it PolyBag's,
        // and voiding that Label does not reopen it. A manager reopens it by
        // hand (`order-reconciliation/06`).
        if ($this->status === ShipmentStatus::Cancelled || $this->wasShippedBySource()) {
            return;
        }

        $hasShippedPackage = $this->packages()->where('status', PackageStatus::Shipped)->exists();

        if (! $hasShippedPackage) {
            // A draft with nothing shipped is still a draft; it becomes an
            // order only when a label is bought.
            if ($this->status !== ShipmentStatus::Draft) {
                $this->reopen();
            }

            return;
        }

        if (! app(SettingsService::class)->get('packing_validation_enabled', true)) {
            $this->markShipped();

            return;
        }

        $shippedPackageIds = $this->packages()->where('status', PackageStatus::Shipped)->pluck('id');

        $packedQuantities = PackageItem::whereIn('package_id', $shippedPackageIds)
            ->selectRaw('shipment_item_id, SUM(quantity) as total_packed')
            ->groupBy('shipment_item_id')
            ->pluck('total_packed', 'shipment_item_id');

        $allItemsShipped = $this->shipmentItems->every(function (ShipmentItem $item) use ($packedQuantities): bool {
            return ($packedQuantities[$item->id] ?? 0) >= $item->quantity;
        });

        if ($allItemsShipped) {
            $this->markShipped();
        } else {
            $this->reopen();
        }
    }

    private function markShipped(): void
    {
        $this->update(['status' => ShipmentStatus::Shipped, 'status_origin' => ShipmentStatusOrigin::PolyBag]);
    }

    /**
     * Back to open once its packages no longer ship it. An open Shipment has no
     * origin; only a move off `open` records one.
     */
    private function reopen(): void
    {
        $this->update(['status' => ShipmentStatus::Open, 'status_origin' => null]);
    }

    /**
     * Whether the originating connection, not PolyBag or a manager, set the
     * current status.
     */
    public function wasClosedBySource(): bool
    {
        return $this->status !== ShipmentStatus::Open
            && $this->status_origin === ShipmentStatusOrigin::Source;
    }

    /**
     * Whether the originating connection reported this order shipped.
     */
    public function wasShippedBySource(): bool
    {
        return $this->status === ShipmentStatus::Shipped
            && $this->status_origin === ShipmentStatusOrigin::Source;
    }

    /**
     * Whether this shipment has no shipping method, so nothing may be bought
     * for it (`carrier-catalog-reset/16`). It can still be packed.
     *
     * Worked out, never stored: a stored state would have to follow every
     * method assignment and every alias that resolves an import.
     */
    public function needsShippingMethod(): bool
    {
        return $this->shipping_method_id === null;
    }

    /**
     * The order open work is done in, shared by pick batch generation and the
     * pack slip queue: past ship-by first (earliest ship-by first), then due
     * today, then future and undated together. Within each, the channel's order
     * time (import time when the source gives none), then ID.
     *
     * Only urgent orders jump the line: a future ship-by date does not put an
     * order ahead of an older undated one. "Today" is the default location's
     * calendar date, bound in PHP so the SQL is the same on MySQL and SQLite.
     * `DATE()` reads `ship_by` the same whether it was stored as a date or a
     * midnight timestamp.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeInWorkOrder(Builder $query): Builder
    {
        $today = now(Location::timezone())->toDateString();

        return $query
            ->orderByRaw('CASE WHEN DATE(shipments.ship_by) < ? THEN 0 WHEN DATE(shipments.ship_by) = ? THEN 1 ELSE 2 END', [$today, $today])
            ->orderByRaw('CASE WHEN DATE(shipments.ship_by) < ? THEN DATE(shipments.ship_by) END', [$today])
            ->orderByRaw('COALESCE(shipments.ordered_at, shipments.created_at)')
            ->orderBy('shipments.id');
    }

    /**
     * Shipments in the slice a pick batch or pack-slip run is pulled from. Each
     * filter applies when set; an ID of 0 (see `WaveFilters`) matches nothing.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeInWave(Builder $query, WaveFilters $filters): Builder
    {
        return $query
            ->when($filters->clientId !== null, fn (Builder $query): Builder => $query->where('shipments.client_id', $filters->clientId))
            ->when($filters->channelIds !== [], fn (Builder $query): Builder => $query->whereIn('shipments.channel_id', $filters->channelIds))
            ->when($filters->shippingMethodIds !== [], fn (Builder $query): Builder => $query->whereIn('shipments.shipping_method_id', $filters->shippingMethodIds))
            ->when($filters->shipByDue, fn (Builder $query, ShipByDue $due): Builder => $due->apply($query))
            ->when($filters->orderShape, fn (Builder $query, OrderShape $shape): Builder => $shape->apply($query))
            ->when($filters->deliverability, fn (Builder $query, DeliverabilityGroup $group): Builder => $group->apply($query));
    }

    /**
     * How pressing an open Shipment's ship-by date is: `danger` once it has
     * passed, `warning` on the day, otherwise null. Shown on the Pack header,
     * the Shipments list and Print Pack Slips.
     */
    public function shipByColor(): ?string
    {
        if ($this->status !== ShipmentStatus::Open || $this->ship_by === null) {
            return null;
        }

        $today = now(Location::timezone())->toDateString();
        $shipBy = $this->ship_by->toDateString();

        return match (true) {
            $shipBy < $today => 'danger',
            $shipBy === $today => 'warning',
            default => null,
        };
    }

    /**
     * Open Shipments whose ship-by date is today or earlier, in the default
     * location's timezone. `ship_by` is a calendar date, so "today" is too.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeDueToShip(Builder $query, bool $includeToday = true): Builder
    {
        $today = now(Location::timezone())->toDateString();

        return $query
            ->where('status', ShipmentStatus::Open)
            ->whereNotNull('ship_by')
            ->whereDate('ship_by', $includeToday ? '<=' : '<', $today);
    }

    /**
     * Open Shipments due to ship exactly today.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeShipByToday(Builder $query): Builder
    {
        return $query
            ->where('status', ShipmentStatus::Open)
            ->whereDate('ship_by', now(Location::timezone())->toDateString());
    }

    /**
     * Open shipments with no shipping method: the *Needs shipping method* view
     * on the Shipments list and the Exceptions widget.
     */
    public function scopeNeedingShippingMethod(Builder $query): Builder
    {
        return $query->where('status', ShipmentStatus::Open)->whereNull('shipping_method_id');
    }

    /**
     * Open shipments with no Channel: the Shipments list's *No channel* view and
     * the Dashboard's "No channel" row.
     */
    public function scopeOpenWithoutChannel(Builder $query): Builder
    {
        return $query->where('status', ShipmentStatus::Open)->whereNull('channel_id');
    }

    /**
     * Whether this Shipment is on hold. The hold survives closing, so a caller
     * deciding whether the hold is in force checks the status too.
     */
    public function isOnHold(): bool
    {
        return (bool) $this->on_hold;
    }

    /**
     * Whether this Shipment is kept off the floor until address validation
     * answers: only while the validation gate is on.
     */
    public function waitsForValidation(): bool
    {
        return (bool) $this->awaiting_validation
            && app(SettingsService::class)->addressValidationGateEnabled();
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeHeld(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('on_hold'), true);
    }

    /**
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeNotHeld(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('on_hold'), false);
    }

    /**
     * Open Shipments on hold: the holds in force. A closed Shipment keeps its
     * hold fields only so reopening restores the hold.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeOpenHeld(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), ShipmentStatus::Open)->held();
    }

    /**
     * Open held Shipments whose address validation now confirms: most often an
     * address fixed at the source and re-imported. Validation never releases a
     * hold, so these wait for a person.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeOpenHeldWithConfirmedAddress(Builder $query): Builder
    {
        return $query->openHeld()->whereIn($query->qualifyColumn('deliverability'), Deliverability::confirmed());
    }

    /**
     * Whether this Shipment's hold is in force: held and open.
     */
    public function hasActiveHold(): bool
    {
        return $this->status === ShipmentStatus::Open && $this->isOnHold();
    }

    /**
     * Why this Shipment is kept off the floor, or null when it is not: on hold,
     * or waiting on address validation while the gate is on. Read the status
     * first: closing keeps the hold fields.
     */
    public function keptOffFloorReason(): ?string
    {
        return match (true) {
            $this->isOnHold() => 'On hold: '.($this->hold_reason ?: 'no reason given'),
            $this->waitsForValidation() => 'Awaiting address validation',
            default => null,
        };
    }

    /**
     * Why this Shipment may not be packed or shipped now, or null when it may:
     * {@see keptOffFloorReason()}, for an open Shipment only. A closed one
     * keeps its hold fields just so reopening restores the hold.
     */
    public function activeFloorBlockReason(): ?string
    {
        return $this->status === ShipmentStatus::Open ? $this->keptOffFloorReason() : null;
    }

    /**
     * Whether this open Shipment waits behind the address validation gate.
     */
    public function hasActiveValidationGate(): bool
    {
        return $this->status === ShipmentStatus::Open && $this->waitsForValidation();
    }

    /**
     * Shipments that may go to the floor: not held, and not waiting on address
     * validation while the validation gate is on.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeReadyForFloor(Builder $query): Builder
    {
        $query->where($query->qualifyColumn('on_hold'), false);

        if (app(SettingsService::class)->addressValidationGateEnabled()) {
            $query->where($query->qualifyColumn('awaiting_validation'), false);
        }

        return $query;
    }

    /**
     * Shipments kept off the floor only by the address validation gate: not on
     * hold, waiting on validation, and only while the gate is on. With it off
     * this matches nothing.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeBehindValidationGate(Builder $query): Builder
    {
        if (! app(SettingsService::class)->addressValidationGateEnabled()) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where($query->qualifyColumn('on_hold'), false)
            ->where($query->qualifyColumn('awaiting_validation'), true);
    }

    /**
     * Shipments whose latest pack slip is in any of the given states.
     */
    public function scopeWithPackSlipState(Builder $query, PackSlipState ...$states): Builder
    {
        return $query->where(function (Builder $query) use ($states): void {
            foreach ($states as $state) {
                $query->orWhere(fn (Builder $query): Builder => match ($state) {
                    PackSlipState::NotPrinted => $query->whereNull('shipments.pack_slip_items_version'),
                    PackSlipState::ChangedSincePrinted => $query
                        ->whereNotNull('shipments.pack_slip_items_version')
                        ->whereColumn('shipments.items_version', '>', 'shipments.pack_slip_items_version'),
                    PackSlipState::Printed => $query
                        ->whereNotNull('shipments.pack_slip_items_version')
                        ->whereColumn('shipments.items_version', '<=', 'shipments.pack_slip_items_version'),
                });
            }
        });
    }

    /**
     * Shipments holding any of the given products or, with `$only`, made up of
     * nothing else. A Shipment with no items matches neither.
     *
     * @param  Builder<Shipment>  $query
     * @param  array<int, int|string>  $productIds
     * @return Builder<Shipment>
     */
    public function scopeWithProducts(Builder $query, array $productIds, bool $only = false): Builder
    {
        if (! $only) {
            return $query->whereHas('shipmentItems', fn (Builder $items): Builder => $items->whereIn('product_id', $productIds));
        }

        return $query
            ->whereHas('shipmentItems')
            ->whereDoesntHave('shipmentItems', fn (Builder $items): Builder => $items->whereNotIn('product_id', $productIds));
    }

    /**
     * Shipments whose items add up to between `$min` and `$max` units, either
     * bound optional. A Shipment with no items matches no range.
     *
     * Correlated on purpose: its cost follows the Shipments the rest of the query
     * leaves, each answered from `shipment_items_contents_index`. A grouped
     * `id IN (... GROUP BY shipment_id)` reads every item ever imported, about 13 s
     * against 3 million orders where this takes 30 ms (`shipments-product-filters/01`).
     *
     * A Shipment with no items sums to NULL, which fails every bound, so only an
     * unbounded range needs to ask whether it has items. An exact count is one
     * comparison: against 50,000 pending orders, Generate Pick Batch's "Single
     * unit" preview takes 0.46 s that way and 0.76 s as two bounds plus the check.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeWithUnitCount(Builder $query, ?int $min = null, ?int $max = null): Builder
    {
        $units = '(select sum(quantity) from shipment_items where shipment_items.shipment_id = '.$query->qualifyColumn('id').')';

        return match (true) {
            $min === null && $max === null => $query->whereHas('shipmentItems'),
            $min === $max => $query->whereRaw("{$units} = ?", [$min]),
            default => $query
                ->when($min !== null, fn (Builder $query): Builder => $query->whereRaw("{$units} >= ?", [$min]))
                ->when($max !== null, fn (Builder $query): Builder => $query->whereRaw("{$units} <= ?", [$max])),
        };
    }

    /**
     * Shipments holding exactly one distinct product, or with `$single` false,
     * two or more. A Shipment with no items matches neither. Correlated for the
     * same reason as `scopeWithUnitCount()`.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeWithSingleProduct(Builder $query, bool $single = true): Builder
    {
        $products = '(select count(distinct product_id) from shipment_items where shipment_items.shipment_id = '.$query->qualifyColumn('id').')';

        return $query->whereRaw($single ? "{$products} = 1" : "{$products} >= 2");
    }

    /**
     * Shipments made up of exactly the given products in exactly the given
     * quantities, a product's lines added together: 1× A + 1× B matches neither
     * 2× A, 2× B nor 1× A + 1× B + 1× C. An empty make-up matches nothing.
     * Correlated for the same reason as `scopeWithUnitCount()`.
     *
     * @param  Builder<Shipment>  $query
     * @param  array<int, int>  $makeup  quantity by product ID
     * @return Builder<Shipment>
     */
    public function scopeWithContents(Builder $query, array $makeup): Builder
    {
        if ($makeup === []) {
            return $query->whereRaw('1 = 0');
        }

        $shipmentId = $query->qualifyColumn('id');
        $productIds = array_keys($makeup);
        $placeholders = implode(', ', array_fill(0, count($productIds), '?'));

        $query->whereRaw(
            "not exists (select 1 from shipment_items where shipment_items.shipment_id = {$shipmentId} and shipment_items.product_id not in ({$placeholders}))",
            $productIds,
        );

        foreach ($makeup as $productId => $quantity) {
            $query->whereRaw(
                "(select sum(quantity) from shipment_items where shipment_items.shipment_id = {$shipmentId} and shipment_items.product_id = ?) = ?",
                [$productId, $quantity],
            );
        }

        return $query;
    }

    /**
     * Whether Amazon fulfills this order itself (FBA) rather than the seller.
     *
     * An FBA order is picked, packed and shipped from an Amazon warehouse, so
     * packing one here produces a duplicate physical shipment and a
     * `confirmShipment` call Amazon rejects. These are excluded from import by
     * default; this covers the ones that arrive when a source opts back in.
     */
    public function isAmazonFulfilled(): bool
    {
        return ($this->metadata['amazon_fulfilled_by'] ?? null) === AmazonSource::FULFILLED_BY_AMAZON;
    }

    /**
     * The Amazon marketplace this order was placed in, from its imported
     * `salesChannel`, or null when it has none recorded. One Amazon
     * connection reads several marketplaces, so a call about one order uses
     * the order's own (`connection-identity/01`).
     */
    public function amazonMarketplaceId(): ?string
    {
        $salesChannel = $this->metadata['amazon_sales_channel'] ?? null;
        $marketplaceId = is_array($salesChannel) ? ($salesChannel['marketplaceId'] ?? null) : null;

        return is_string($marketplaceId) && $marketplaceId !== '' ? $marketplaceId : null;
    }

    /**
     * Whether this address was imported withheld: no street, name, phone or
     * email, so no validator checks it and a carrier is told only where it
     * is going ({@see self::WITHHELD_ADDRESS_LINE}). Only a Demo install
     * withholds an address: elsewhere the same text is an ordinary street
     * someone typed, and it is validated like any other. The single test
     * every other withheld check reads.
     */
    public function isAddressWithheld(): bool
    {
        return AppMode::current() === AppMode::Demo
            && $this->address1 === self::WITHHELD_ADDRESS_LINE;
    }

    /**
     * Validate the shipment's address using USPS API.
     */
    /**
     * Whether the address in `$after` differs from `$before`, ignoring case
     * and whitespace: a source that reformats an address on every import must
     * not discard its validation each time. Only fields present in `$after`
     * are compared.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function addressChanged(array $before, array $after): bool
    {
        return self::addressChanges($before, $after) !== null;
    }

    /**
     * Which parts of the address differ, ignoring case and spacing, or null
     * when none does. Only fields present in `$after` count, so a partial
     * update compares what it sets. A new country changes every part.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{street_changed: bool, unit_changed: bool, locality_changed: bool, postcode_changed: bool}|null
     */
    public static function addressChanges(array $before, array $after): ?array
    {
        $changed = fn (string $field): bool => array_key_exists($field, $after)
            && self::normalizeAddressValue($after[$field]) !== self::normalizeAddressValue($before[$field] ?? null);

        $country = $changed('country');
        $changes = [
            'street_changed' => $country || $changed('address1'),
            'unit_changed' => $country || $changed('address2'),
            'locality_changed' => $country || $changed('city') || $changed('state_or_province'),
            'postcode_changed' => $country || $changed('postal_code'),
        ];

        return in_array(true, $changes, true) ? $changes : null;
    }

    /**
     * An address field as validation compares it: case and spacing ignored,
     * so `123 MAIN ST` and `123 Main  St` are the same address.
     */
    public static function normalizeAddressValue(mixed $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '');
    }

    /**
     * Record on the Shipment's validator answers that its address changed
     * after validation, and which parts — evidence that an answer was wrong,
     * which outlives the address once PII is purged. An answer keeps its
     * first stamp.
     *
     * @param  array{street_changed: bool, unit_changed: bool, locality_changed: bool, postcode_changed: bool}  $changes
     */
    public static function stampAddressChanged(int $shipmentId, array $changes): void
    {
        AddressValidationAnswer::where('shipment_id', $shipmentId)
            ->whereNull('address_changed_at')
            ->update(['address_changed_at' => now(), ...$changes]);
    }

    public function validateAddress(ValidationTrigger $trigger = ValidationTrigger::Manual): AddressValidationOutcome
    {
        return app(AddressValidationService::class)->validate($this, $trigger);
    }

    /**
     * @return HasMany<AddressValidationAnswer, $this>
     */
    public function validationAnswers(): HasMany
    {
        return $this->hasMany(AddressValidationAnswer::class);
    }

    /**
     * Calculate the deliver-by deadline for this shipment.
     *
     * Priority: explicit deliver_by date > calculated from commitment_days > null.
     *
     * Commitment days are business days counted by
     * {@see ShipDateService::commitmentDeadline()}, from the soonest the
     * order can leave: the earliest ship date among the carriers being rated,
     * which the caller passes. One deadline serves every rate, because the
     * commitment stands in for a date promised to the customer, and a carrier
     * that missed its cutoff really does deliver later
     * (`carrier-aware-deadlines/01`). Without a ship date — nothing rated yet,
     * or only Amazon Buy Shipping, which dates its own labels — the count
     * starts at the next weekday at the Package's location (today, if today
     * is one), not the UTC date. At a US location the count skips federal
     * holidays too (`carrier-aware-deadlines/02`).
     *
     * @param  int|null  $locationId  The Package's location, whose timezone, next ship date and holidays the count uses; the Shipment's own location, else the default, when null
     * @param  CarbonInterface|null  $soonestShipDate  The earliest date any rated carrier can ship, from `ShippingRateService::soonestShipDateFor()`
     */
    public function getDeliverByDate(?int $locationId = null, ?CarbonInterface $soonestShipDate = null): ?Carbon
    {
        // 1. Explicit deliver_by date on the shipment
        if ($this->deliver_by) {
            return $this->deliver_by;
        }

        // 2. Calculated from ShippingMethod.commitment_days
        $commitmentDays = $this->shippingMethod?->commitment_days;
        if ($commitmentDays) {
            $shipDates = app(ShipDateService::class);
            $locationId ??= $this->location_id;

            return $shipDates->commitmentDeadline(
                $soonestShipDate ?? $shipDates->getShipDate(null, $locationId),
                $commitmentDays,
                $locationId,
            );
        }

        // 3. No deadline
        return null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function packSlipPrintedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pack_slip_printed_by_user_id');
    }

    /**
     * Whether a pack slip has ever been recorded as printed for this Shipment.
     */
    public function hasPrintedPackSlip(): bool
    {
        return $this->pack_slip_items_version !== null;
    }

    /**
     * Whether the items have changed since the latest recorded slip was drawn.
     */
    public function packSlipIsOutOfDate(): bool
    {
        return $this->hasPrintedPackSlip() && $this->items_version > $this->pack_slip_items_version;
    }

    /**
     * Record that these Shipments' items changed, which makes any slip already
     * printed for them out of date. A database increment, so concurrent writers
     * never lose a change. Call it in the same transaction as the item write.
     */
    public static function incrementItemsVersion(int ...$shipmentIds): void
    {
        static::query()->whereKey($shipmentIds)->increment('items_version');
    }

    /**
     * The in-progress pick batch this Shipment is in, if any.
     */
    public function activePickBatch(): ?PickBatch
    {
        return once(fn (): ?PickBatch => PickBatch::query()
            ->where('status', PickBatchStatus::InProgress)
            ->whereHas('pickBatchShipments', fn (Builder $query) => $query->where('shipment_id', $this->id))
            ->latest('id')
            ->first());
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return HasMany<ShipmentItem, $this>
     */
    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /**
     * @return BelongsTo<ShippingMethod, $this>
     */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class);
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * @return BelongsTo<DataSource, $this>
     */
    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<DataSourceLocation, $this> */
    public function dataSourceLocation(): BelongsTo
    {
        return $this->belongsTo(DataSourceLocation::class);
    }

    /**
     * @return HasMany<PickBatchShipment, $this>
     */
    public function pickBatchShipments(): HasMany
    {
        return $this->hasMany(PickBatchShipment::class);
    }
}
