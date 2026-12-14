<?php

namespace App\Models;

use App\Services\AddressReferenceService;
use App\Services\AmazonPromiseDates;
use App\Services\PhoneParserService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Throwable;

class Location extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'company',
        'first_name',
        'last_name',
        'address1',
        'address2',
        'city',
        'state_or_province',
        'postal_code',
        'country',
        'timezone',
        'fedex_hub_id',
        'phone',
        'phone_e164',
        'is_default',
        'active',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'active' => 'boolean',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Get the default location, memoized for the request lifecycle.
     */
    public static function getDefault(): ?self
    {
        return once(fn () => static::where('is_default', true)->first());
    }

    /**
     * Get the default location's timezone, or fall back to America/New_York.
     */
    public static function timezone(): string
    {
        return Cache::remember('location_default_timezone', 3600, function () {
            return static::where('is_default', true)->value('timezone') ?? 'America/New_York';
        });
    }

    /**
     * Convert an ISO 8601 timestamp to a calendar date in the default
     * location's timezone, for a source whose timestamp is an instant meant
     * for the location: taking the raw UTC date would push an evening-local
     * deadline onto the next day. Not Amazon's: its windows end a day in the
     * marketplace's timezone, whatever the location's
     * ({@see AmazonPromiseDates}).
     */
    public static function localDateFromTimestamp(mixed $timestamp): ?string
    {
        if (! is_string($timestamp) || trim($timestamp) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($timestamp)
                ->setTimezone(static::timezone())
                ->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Clear the default location cache.
     */
    public static function clearDefaultCache(): void
    {
        Cache::forget('location_default_timezone');
    }

    /**
     * When setting this location as default, unset all others.
     */
    protected static function booted(): void
    {
        static::saving(function (Location $location): void {
            $addressReference = app(AddressReferenceService::class);

            $location->country = $addressReference->normalizeCountry($location->country) ?? ($location->country ? strtoupper(trim($location->country)) : null);
            $location->state_or_province = $addressReference->normalizeSubdivision($location->country, $location->state_or_province);
            $location->phone = filled($location->phone) ? trim($location->phone) : null;
            $location->phone_e164 = $location->phone
                ? PhoneParserService::parse($location->phone, $location->country)->e164
                : null;

            if ($location->is_default && $location->isDirty('is_default')) {
                static::where('id', '!=', $location->id ?? 0)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });

        static::saved(function (): void {
            static::clearDefaultCache();
        });

        static::deleted(function (): void {
            static::clearDefaultCache();
        });
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /** @return HasMany<Shipment, $this> */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /** @return HasMany<DataSourceLocation, $this> */
    public function dataSourceLocations(): HasMany
    {
        return $this->hasMany(DataSourceLocation::class);
    }

    /**
     * @return BelongsToMany<Carrier, $this>
     */
    public function carriers(): BelongsToMany
    {
        return $this->belongsToMany(Carrier::class, 'carrier_location')
            ->withPivot('pickup_days', 'last_end_of_day_at')
            ->withTimestamps();
    }

    /**
     * @return HasMany<CarrierLocation, $this>
     */
    public function carrierLocations(): HasMany
    {
        return $this->hasMany(CarrierLocation::class);
    }

    /**
     * @return HasMany<LocationClosure, $this>
     */
    public function closures(): HasMany
    {
        return $this->hasMany(LocationClosure::class);
    }

    /**
     * @return HasMany<CarrierAccountScope, $this>
     */
    public function carrierAccountScopes(): HasMany
    {
        return $this->hasMany(CarrierAccountScope::class);
    }
}
