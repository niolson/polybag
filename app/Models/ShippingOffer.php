<?php

namespace App\Models;

use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\ShippingRulePlan;
use App\Enums\AmazonChannelType;
use App\Enums\PostageSource;
use App\Enums\PostageSourceKind;
use App\Enums\SourceEnvironment;
use App\Exceptions\MissingDeclaredValueException;
use App\Services\AmazonBuyShippingService;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PostageSources\OfferStore;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\ShopifyShippingLabelService;
use Database\Factories\ShippingOfferFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One ephemeral, package-specific quote, and the authority to buy it.
 *
 * ADR-0002 decision 4. Everything a purchase needs that a carrier and a service
 * name cannot reconstruct lives here — the source instance, the opaque tokens,
 * the environment, the expiry — so that the browser can hold {@see $public_id}
 * alone and still buy exactly the thing the operator looked at.
 *
 * Consumption is one-way. An offer whose purchase failed is not returned to the
 * pool: re-quoting is cheap and correct, while re-spending an identifier the
 * source may already have honored is neither.
 *
 * @property string $public_id
 * @property int $package_id
 * @property PostageSource $postage_source
 * @property SourceEnvironment $environment
 * @property string $carrier
 * @property int|null $carrier_id
 * @property int|null $carrier_service_id
 * @property array<string, mixed>|null $rate_metadata
 * @property array<string, mixed>|null $purchase_context
 * @property string|null $purchase_reference
 * @property string|null $purchase_failure_reason
 * @property int|null $rate_quote_id
 * @property int|null $carrier_account_id
 * @property Carbon|null $expires_at
 * @property string|null $quote_fingerprint
 * @property string|null $carrier_account_fingerprint
 * @property Carbon|null $consumed_at
 * @property Carbon|null $purchase_failed_at
 * @property Carbon|null $recovery_unanswered_at
 * @property array<string, mixed>|null $declared_customs_terms
 * @property string|null $billable_weight
 */
class ShippingOffer extends Model
{
    /** @use HasFactory<ShippingOfferFactory> */
    use HasFactory;

    protected $fillable = [
        'package_id',
        'postage_source',
        'carrier_account_id',
        'postage_data_source_id',
        'rate_quote_id',
        'carrier',
        'carrier_id',
        'service_code',
        'carrier_service_id',
        'service_name',
        'price',
        'currency',
        'billable_weight',
        'rate_metadata',
        'purchase_context',
        'environment',
        'marketplace',
        'expires_at',
        'quote_fingerprint',
        'carrier_account_fingerprint',
    ];

    /**
     * The purchase context never belongs in an array cast of this model — it is
     * the one field that can spend money, and `toArray()` is how state reaches
     * Livewire.
     *
     * @var list<string>
     */
    protected $hidden = [
        'purchase_context',
    ];

    protected function casts(): array
    {
        return [
            'postage_source' => PostageSource::class,
            'environment' => SourceEnvironment::class,
            'price' => 'decimal:2',
            'billable_weight' => 'decimal:2',
            'rate_metadata' => 'array',
            'purchase_context' => 'encrypted:array',
            'declared_customs_terms' => 'array',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'purchase_failed_at' => 'datetime',
            'recovery_unanswered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $offer): void {
            $offer->public_id ??= (string) Str::ulid();
        });
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<CarrierAccount, $this>
     */
    public function carrierAccount(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class);
    }

    /**
     * Whether the source has said a label exists for this offer: it confirmed
     * the sale, or it said the label exists and will not be sent again
     * (`OfferStore::UNRECOVERABLE_REASON`). Either way "nothing was bought"
     * is no longer a true answer.
     */
    public function isKnownSold(): bool
    {
        return $this->purchase_reference !== null
            || filled($this->purchase_context[OfferStore::UNRECOVERABLE_REASON] ?? null);
    }

    /**
     * Whether this offer is a purchase-time record for a blind purchase
     * (Shopify Shipping), which has no quote, price, carrier or confirmed
     * service until the purchase returns a label.
     */
    public function isBlindPurchase(): bool
    {
        return $this->postage_source === PostageSource::PostageDataSource
            && ($this->postageDataSource?->source_type === ShopifySource::class
                || $this->carrier === ShopifyAdapter::CARRIER_NAME);
    }

    /**
     * Whether a Shopify blind purchase carries a server handle Shopify can
     * actually be asked about — an async purchase result ID to keep polling,
     * or a purchased label ID to re-download. An unanswered mutation carries
     * neither, so asking Shopify again cannot fetch a label.
     */
    public function hasShopifyRecoveryHandle(): bool
    {
        return $this->purchase_reference !== null
            || filled($this->purchase_context[ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY] ?? null);
    }

    /**
     * Who sold it, as a person would look it up: the carrier for a direct
     * account, the marketplace for a channel's postage.
     */
    public function sellerName(): string
    {
        if ($this->postage_source !== PostageSource::PostageDataSource) {
            return $this->carrier;
        }

        return match ($this->postageDataSource?->source_type) {
            ShopifySource::class => 'Shopify',
            AmazonSource::class => 'Amazon',
            default => $this->carrier,
        };
    }

    /**
     * The Shipping v2 channel an Amazon offer was quoted on, or null for any
     * other offer.
     *
     * Read from what the issuing adapter recorded, never from the rate the
     * browser sent back: Buy Shipping for an Amazon order and Amazon Shipping
     * sold to another channel's order are bought on the same kind of
     * connection, so the connection alone cannot tell them apart.
     */
    public function amazonChannelType(): ?AmazonChannelType
    {
        if ($this->postage_source !== PostageSource::PostageDataSource) {
            return null;
        }

        $channelType = $this->purchase_context[AmazonBuyShippingService::CHANNEL_TYPE_KEY] ?? null;

        return is_string($channelType) ? AmazonChannelType::tryFrom($channelType) : null;
    }

    /**
     * The kind of source that sells it, as shipping rules name one.
     *
     * Amazon Shipping sold on a connection to another channel's order is a
     * direct sale (`carrier-catalog-reset/15`), so only Buy Shipping for an
     * Amazon order is the Amazon kind. Read from what the server recorded,
     * never from the rate the browser sent back.
     */
    public function sourceKind(): PostageSourceKind
    {
        if ($this->postage_source !== PostageSource::PostageDataSource) {
            return PostageSourceKind::Direct;
        }

        return match ($this->amazonChannelType()) {
            AmazonChannelType::Amazon => PostageSourceKind::Amazon,
            AmazonChannelType::External => PostageSourceKind::Direct,
            null => match ($this->postageDataSource?->source_type) {
                ShopifySource::class => PostageSourceKind::Shopify,
                AmazonSource::class => PostageSourceKind::Amazon,
                default => $this->carrier === ShopifyAdapter::CARRIER_NAME
                    ? PostageSourceKind::Shopify
                    : PostageSourceKind::Direct,
            },
        };
    }

    /**
     * @return BelongsTo<DataSource, $this>
     */
    public function postageDataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class, 'postage_data_source_id');
    }

    /**
     * The analytics row logged for the same quote, when rate shopping logged
     * one. The two tables are kept apart on purpose — different retention,
     * different purpose — and this is the one pointer between them.
     *
     * @return BelongsTo<RateQuote, $this>
     */
    public function rateQuote(): BelongsTo
    {
        return $this->belongsTo(RateQuote::class);
    }

    /**
     * The carrier expected to carry the parcel, resolved when the offer was
     * issued, so a rename before purchase changes nothing.
     *
     * @return BelongsTo<Carrier, $this>
     */
    public function carrierRow(): BelongsTo
    {
        return $this->belongsTo(Carrier::class, 'carrier_id');
    }

    /**
     * The catalog service this offer is for, when the source quoted one.
     *
     * @return BelongsTo<CarrierService, $this>
     */
    public function carrierService(): BelongsTo
    {
        return $this->belongsTo(CarrierService::class);
    }

    /**
     * An offer with no published window has not expired — the absence of an
     * expiry is not an expiry of zero. The window is exclusive: an offer has
     * expired from the instant `expires_at` names, as
     * {@see OfferStore} reads it when it looks for a live offer.
     */
    public function hasExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    /**
     * Whether what the carrier was asked to price has changed since the quote.
     *
     * The rate request is rebuilt from the package as the database has it now
     * — not from the instance the caller holds, since the Ship page keeps its
     * package loaded from before — and its digest compared with the one
     * recorded at issue. A digest of the inputs rather than the parents'
     * `updated_at`, because the inputs are spread across rows that do not
     * touch their parents: a `PackageItem` quantity, a `ShipmentItem` value
     * and a product's compliance flags all change the request without moving
     * either timestamp, while a save that changes nothing the carrier priced
     * would have retired every offer.
     *
     * A package that can no longer be priced at all — its declared value
     * removed after a rate that needed one — has changed by definition. An
     * offer that recorded no fingerprint, issued before the check existed or
     * hand-built, is not judged by it.
     */
    public function quoteInputsChangedSince(Package $package, ?ShippingRulePlan $plan = null): bool
    {
        if ($this->quote_fingerprint === null) {
            return false;
        }

        $stored = Package::query()
            ->with(['packageItems.product', 'packageItems.shipmentItem', 'shipment.shippingMethod', 'shipment.packages', 'boxSize', 'location'])
            ->find($package->id);

        if ($stored === null) {
            return true;
        }

        try {
            return RateRequest::fromPackage($stored, plan: $plan)->fingerprint() !== $this->quote_fingerprint;
        } catch (MissingDeclaredValueException) {
            return true;
        }
    }

    /**
     * Spent, with the source's answer unknown.
     *
     * The recovery case, and the reason a declined purchase is tracked apart
     * from a failed one. A source that answered "no" resolves the offer and
     * leaves nothing to recover. A timeout, a dropped connection or a crash
     * between the request and the response leaves a purchase that may have
     * succeeded upstream and failed here — indistinguishable from one that
     * never happened except by asking the source under this offer's identifier.
     *
     * Nothing may be spent on the package while one of these stands, and
     * `data:purge` never deletes one.
     */
    public function isAwaitingPurchaseConfirmation(): bool
    {
        return $this->isConsumed()
            && $this->purchase_reference === null
            && $this->purchase_failed_at === null;
    }

    /**
     * Spent and settled, one way or the other.
     */
    public function isResolved(): bool
    {
        return $this->purchase_reference !== null || $this->purchase_failed_at !== null;
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeUnconsumed(Builder $query): void
    {
        $query->whereNull('consumed_at');
    }

    /**
     * Offers whose package has a Label written since the offer was spent.
     *
     * A Label is saved in the same attempt that spends its offer, and voided
     * Labels are kept, so this is what separates a purchase PolyBag recorded
     * from one the source confirmed and PolyBag never saved.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithRecordedLabel(Builder $query): void
    {
        $query->whereExists($this->labelSinceConsumed(...));
    }

    /**
     * Spent offers nothing accounts for: the source's answer never arrived, or
     * it confirmed a sale whose Label was never saved. The two kinds a purchase
     * path refuses to buy past, and what a person resolves by hand when the
     * source cannot be asked (`postage-source-split/16`).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeUnaccounted(Builder $query): void
    {
        $query->whereNotNull('consumed_at')
            ->whereNull('purchase_failed_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('purchase_reference')
                ->orWhereNotExists($this->labelSinceConsumed(...)));
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeWithoutRecordedLabel(Builder $query): void
    {
        $query->whereNotExists($this->labelSinceConsumed(...));
    }

    private function labelSinceConsumed(QueryBuilder $labels): void
    {
        $labels->from('package_labels')
            ->whereColumn('package_labels.package_id', 'shipping_offers.package_id')
            ->whereColumn('package_labels.created_at', '>=', 'shipping_offers.consumed_at');
    }
}
