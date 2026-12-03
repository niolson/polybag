<?php

namespace App\Models;

use App\Enums\PostageSourceKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingMethod extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'commitment_days',
        'active',
        'is_expedited',
        'excludes_late_rates',
    ];

    protected $casts = [
        'active' => 'boolean',
        'is_expedited' => 'boolean',
        'excludes_late_rates' => 'boolean',
    ];

    /**
     * Every method starts with its `direct` row: direct is on by default, and
     * deleting the row turns it off (`carrier-catalog-reset/09`).
     */
    protected static function booted(): void
    {
        static::created(function (ShippingMethod $method): void {
            $method->postageSources()->firstOrCreate(['source_kind' => PostageSourceKind::Direct]);
        });
    }

    /**
     * The row that lets this kind of source sell for the method, or null when
     * it may not. Reads the loaded rows, so rating loads them once.
     */
    public function postageSourceFor(PostageSourceKind $kind): ?ShippingMethodPostageSource
    {
        return $this->postageSources->first(
            fn (ShippingMethodPostageSource $row): bool => $row->source_kind === $kind,
        );
    }

    public function allowsSource(PostageSourceKind $kind): bool
    {
        return $this->postageSourceFor($kind) !== null;
    }

    /**
     * Whether this kind may sell beyond the method's listed services —
     * Shopify's `auto`, say.
     */
    public function allowsUnlistedServices(PostageSourceKind $kind): bool
    {
        return $this->postageSourceFor($kind)?->allowsUnlistedServices() ?? false;
    }

    /**
     * Whether automation must buy an OTDR-protected offer for this Amazon
     * order (`amazon-buy-shipping/17`). Set on the method's Amazon Buy
     * Shipping row, since only its offers can be protected: a method that
     * does not let Amazon sell never requires it.
     */
    public function requiresOtdrProtectionFor(Shipment $shipment): bool
    {
        return $this->postageSourceFor(PostageSourceKind::Amazon)?->requiresOtdrProtectionFor($shipment) ?? false;
    }

    /**
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /**
     * @return HasMany<ShippingMethodAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(ShippingMethodAlias::class);
    }

    /**
     * The rules that name this one in their scope. Rules for every one
     * name none, so this is not every rule that applies.
     *
     * @return BelongsToMany<ShippingRule, $this>
     */
    public function shippingRules(): BelongsToMany
    {
        return $this->belongsToMany(ShippingRule::class);
    }

    /**
     * The source policy: one row per kind of source that may sell.
     *
     * @return HasMany<ShippingMethodPostageSource, $this>
     */
    public function postageSources(): HasMany
    {
        return $this->hasMany(ShippingMethodPostageSource::class);
    }

    /**
     * The services the method lists. `excluded_from_rate_shopping` reserves
     * one for shipping rules: rate shopping skips it, whichever source sells
     * it, while a Try first rule can still buy it and a packer can still choose
     * it (shipping-rules PRD decision 1).
     *
     * @return BelongsToMany<CarrierService, $this>
     */
    public function carrierServices(): BelongsToMany
    {
        return $this->belongsToMany(CarrierService::class)
            ->withPivot('excluded_from_rate_shopping');
    }

    /**
     * The active services, of active carriers, that this method excludes from
     * rate shopping. A deactivated service is left out: nothing buys it, so it
     * is reported as inactive, never as reserved for rules.
     *
     * @return list<int>
     */
    public function serviceIdsExcludedFromRateShopping(): array
    {
        return $this->carrierServices()
            ->active()
            ->withActiveCarrier()
            ->wherePivot('excluded_from_rate_shopping', true)
            ->pluck('carrier_services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return BelongsToMany<SpecialService, $this>
     */
    public function specialServices(): BelongsToMany
    {
        return $this->belongsToMany(SpecialService::class)
            ->withPivot(['mode', 'config'])
            ->withTimestamps();
    }
}
