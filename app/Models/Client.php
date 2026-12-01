<?php

namespace App\Models;

use App\Enums\LabelReferenceSource;
use App\Filament\Pages\Reports\PrepaidDutiesReport;
use App\Services\ClientContext;
use App\Support\ExporterEin;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'currency',
        'logo',
        'company_name',
        'custom_message',
        'return_instructions',
        'is_default',
        'active',
        'return_company',
        'return_name',
        'return_address1',
        'return_address2',
        'return_city',
        'return_state_or_province',
        'return_postal_code',
        'return_country',
        'return_phone',
        'pick_fee_first_item',
        'pick_fee_additional_item',
        'label_fee_per_package',
        'label_reference_source',
        'duties_policy',
        'exporter_ein',
    ];

    /**
     * `currency` is the ISO 4217 code its Products' customs values are in, and
     * its Manual Ship Shipments' (`manual-ship-contents/01`).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => Shipment::DEFAULT_CURRENCY,
    ];

    /**
     * The `duties_policy` key for every EU member state at once. Any other key
     * is an ISO 3166 alpha-2 country code, and the more specific entry wins.
     */
    public const DUTIES_POLICY_EU = 'EU';

    /**
     * The client an import row names in a source's `client_column`, matched by
     * name, ignoring case and surrounding space.
     */
    public static function findByImportName(string $name): ?self
    {
        return self::query()->whereRaw('LOWER(name) = ?', [strtolower(trim($name))])->first();
    }

    public function hasReturnAddress(): bool
    {
        return filled($this->return_address1) && filled($this->return_city) && filled($this->return_postal_code);
    }

    /**
     * The exporter EIN, stored as nine digits without the hyphen.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function exporterEin(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?string => $value,
            set: fn (?string $value): ?string => ExporterEin::normalize($value),
        );
    }

    protected $casts = [
        'is_default' => 'boolean',
        'active' => 'boolean',
        'pick_fee_first_item' => 'decimal:2',
        'pick_fee_additional_item' => 'decimal:2',
        'label_fee_per_package' => 'decimal:2',
        'label_reference_source' => LabelReferenceSource::class,
        'duties_policy' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (Client $client): void {
            if ($client->is_default && $client->isDirty('is_default')) {
                static::where('id', '!=', $client->id ?? 0)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });

        // A policy that starts or stops naming DDP shows or hides Prepaid
        // Duties now, not when its cached answer runs out.
        static::saved(function (Client $client): void {
            if ($client->wasChanged('duties_policy') || $client->wasRecentlyCreated) {
                PrepaidDutiesReport::forgetDdpInUse();
            }

            app(ClientContext::class)->forget();
        });

        static::deleted(function (): void {
            app(ClientContext::class)->forget();
        });
    }

    /**
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return HasMany<DataSource, $this>
     */
    public function dataSources(): HasMany
    {
        return $this->hasMany(DataSource::class);
    }

    /**
     * @return HasMany<ChannelAlias, $this>
     */
    public function channelAliases(): HasMany
    {
        return $this->hasMany(ChannelAlias::class);
    }

    /**
     * @return HasMany<ShippingMethodAlias, $this>
     */
    public function shippingMethodAliases(): HasMany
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
     * @return HasMany<ClientTaxRegistration, $this>
     */
    public function taxRegistrations(): HasMany
    {
        return $this->hasMany(ClientTaxRegistration::class);
    }
}
