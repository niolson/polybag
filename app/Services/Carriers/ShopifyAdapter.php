<?php

namespace App\Services\Carriers;

use App\Contracts\BlindPurchaseSource;
use App\Contracts\RecoversUnresolvedPurchase;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\BlindPurchaseOffer;
use App\DataTransferObjects\Shipping\RateRequest;
use App\DataTransferObjects\Shipping\RateResponse;
use App\DataTransferObjects\Shipping\ServiceInference;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\DataTransferObjects\Shipping\ShopifyPurchasedLabel;
use App\Enums\CustomsDocumentDelivery;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Enums\PostageSourceKind;
use App\Enums\ServiceCapability;
use App\Exceptions\Carriers\ShopifyLabelPurchaseException;
use App\Exceptions\LabelNotRecoverableException;
use App\Models\CarrierService;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\ShippingOffer;
use App\Models\SourceServiceMapping;
use App\Services\PostageSources\OfferStore;
use App\Services\ServiceInference\ServiceInferrer;
use App\Services\ShipmentImport\Sources\ShopifySource;
use App\Services\Shipping\ContentsFilter;
use App\Services\ShopifyFulfillmentOrderReplacer;
use App\Services\ShopifyShippingLabelService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Buys postage through Shopify Shipping rather than through a carrier account
 * of our own — the way to reach USPS Connect eCommerce rates without an NSA.
 *
 * Shopify is not a carrier, and since ADR-0002 decision 7 this no longer has to
 * pretend otherwise: it implements the offer seam only. Voiding, tracking and
 * manifest eligibility follow the postage source and live on
 * `ShopifyPostageSource`; carrier policy belongs to whichever carrier Shopify
 * picks, which is not known until the purchase comes back.
 *
 * Since ADR-0003 decision 6 it does not pretend to quote either. Shopify's
 * Admin API has no rate operation and exposes no price on a purchased label, so
 * what it sells is a {@see BlindPurchaseOffer} and never a `RateResponse`:
 *
 * - there is no price to state, so there is no price field to invent one in,
 *   and the cost recorded on the package is left null;
 * - no purchased service is reported either, so the package records the service
 *   as `unknown` and keeps what was asked for as a requested preference;
 * - the offer is advertised only by a connection that sells postage, and
 *   automation can select it only through an explicit shipping rule or as the
 *   ShippingMethod's sole eligible configured choice;
 * - only shipments imported from an active Shopify data source are eligible,
 *   since a purchase is keyed to a Shopify fulfillment order.
 *
 * Service codes are `carrier:service` pairs for Shopify's
 * `preferredRateSelection` (`usps:GroundAdvantage`), or the bare code `auto` to
 * let Shopify pick the rate the way its admin would. Either way they are a
 * preference we asked for, never a service we were sold.
 *
 * Shopify sells real catalog services (`carrier-catalog-reset/09`): a pair is
 * a Shopify row in the source mapping table, and the offer names the catalog
 * service it maps to. `auto` is no catalog row at all, but the shipping
 * method's source policy allowing Shopify's own choice.
 */
class ShopifyAdapter implements BlindPurchaseSource, RecoversUnresolvedPurchase
{
    /**
     * The name this source is registered under in `CarrierRegistry`. Not a
     * carrier: no catalog row carries it (`carrier-catalog-reset/09`).
     */
    public const CARRIER_NAME = 'Shopify';

    /** Service code that leaves rate selection to Shopify. */
    public const AUTO_SERVICE_CODE = 'auto';

    /** What Shopify's own choice is called on screen. */
    public const AUTO_SELECTION_LABEL = "Shopify's choice";

    /** How the seller is named to a packer choosing an offer. */
    public const SOURCE_LABEL = 'Shopify Shipping';

    /**
     * Why Shopify Shipping is withheld in Demo from a store that is not a
     * development store (`live-store-demo/02`).
     */
    public const DEMO_LIVE_STORE_MESSAGE = 'Shopify Shipping is not available in demo mode on a live store.';

    /**
     * Service codes Shopify only quotes inside a weight band, as
     * `[minimum inclusive, maximum exclusive]` in pounds.
     *
     * UPS splits Ground Saver across two codes by weight and quotes exactly one
     * of them for any given parcel — `92` under a pound, `93` at a pound or
     * more. A rated carrier never has to know this: its rate response comes back
     * carrying whichever tier applies, so the other simply is not there. A blind
     * offer has no rate to filter, so both would be advertised from the catalog,
     * and the packer would be shown two lines with nothing to choose between
     * them — one of which is certain to fail with `RATES_NOT_FOUND` after the
     * box is taped shut and the purchase confirmed. Withdrawing the ineligible
     * one is the same discipline `shipmentAlreadyBoughtALabel()` applies to a
     * fulfillment order that can no longer be bought against.
     *
     * Keyed on the full `carrier:service` code because the bare service code is
     * only meaningful beside its carrier — `92` is UPS's, and another carrier
     * could reuse the string for something else entirely.
     */
    private const WEIGHT_BANDED_SERVICES = [
        'ups_shipping:92' => [0.0, 1.0],
        'ups_shipping:93' => [1.0, null],
    ];

    public function getCarrierName(): string
    {
        return self::CARRIER_NAME;
    }

    /**
     * Configured when any active Shopify data source exists — that data source
     * carries both the credentials and the fulfillment orders labels are bought
     * against.
     */
    public function isConfigured(): bool
    {
        return DataSource::query()
            ->where('active', true)
            ->where('source_type', ShopifySource::class)
            ->exists();
    }

    /**
     * Nothing bought here can be promised a special service.
     *
     * Not modesty about what USPS or UPS would do — the point is that Shopify
     * chooses the carrier and the rate itself, after the purchase, so any
     * promise made at quote time is one we have no way to keep. ADR-0002
     * decision 8 puts this judgment on the offer for exactly that reason:
     * asked as carrier policy it has no honest answer, because there is no
     * carrier yet.
     *
     * A shipment that hard-requires the service drops this offer, visibly. One
     * that merely prefers it keeps the offer and goes without.
     */
    public function offerCapability(string $serviceCode): ServiceCapability
    {
        return ServiceCapability::Unguaranteed;
    }

    /**
     * No cap to report for the same reason: the carrier that would insure the
     * parcel is not known until Shopify has bought the label.
     */
    public function offerDeclaredValueCap(): ?float
    {
        return null;
    }

    /**
     * An international purchase returns `documentType: CUSTOMS_FORM` as its
     * own document — a three-page Letter commercial invoice, nothing like the
     * 4×6 label — which `ShopifyShippingLabelService` downloads into
     * `customsFormData` for the report printer. Asked of the pair, as the
     * decision in `shopify-shipping-carrier/07` requires: a blind offer has no
     * rate, so the lane is the only thing there is to ask.
     */
    public function customsDocumentDelivery(AddressData $from, AddressData $to, ?RateResponse $rate = null): CustomsDocumentDelivery
    {
        return $from->sharesCustomsZoneWith($to)
            ? CustomsDocumentDelivery::None
            : CustomsDocumentDelivery::Separate;
    }

    /**
     * What Shopify will sell for this package, priceless.
     *
     * Five gates, and none of them is an error worth telling a packer about:
     * the shipment has to have come from a live Shopify data source that
     * sells postage (ADR-0006 decision 6), with a fulfillment order to
     * buy against, no label can have been bought against
     * that fulfillment order already, the selection has to be `auto` or a
     * pair the source mapping table maps to a catalog service, and the Package
     * has to qualify for any contents that service requires.
     *
     * The last is Media Mail's rule, which binds Shopify as it binds our own
     * USPS account (ADR-0006 decision 10). A blind offer has no rate for
     * {@see ContentsFilter} to read, so the requirement is read here, off the
     * catalog service the offer names. The purchase re-derives these offers, so
     * a stale Media Mail selection, or a rule's, is refused there too.
     *
     * `PostageSourceResolver` already leaves a connection that does not sell
     * out of rating. The setting is checked again here because it is a fact
     * about this kind of purchase, not about rate shopping: there is no price
     * and no service to consent to after the fact, so consent has to be on
     * file before the offer is shown at all.
     *
     * @param  array<string>  $serviceCodes
     * @return Collection<int, BlindPurchaseOffer>
     */
    public function blindPurchaseOffers(RateRequest $request, array $serviceCodes): Collection
    {
        if ($serviceCodes === [] || ! $request->packageId) {
            return collect();
        }

        $package = Package::with('shipment.dataSource')->find($request->packageId);

        if (! $package) {
            return collect();
        }

        $labelService = app(ShopifyShippingLabelService::class);
        $connection = $labelService->dataSourceFor($package);

        if (! $connection || ! $connection->sellsPostage() || ! $labelService->canPurchaseFor($package)) {
            return collect();
        }

        if ($this->shipmentAlreadyBoughtALabel($package)) {
            return collect();
        }

        $mappings = SourceServiceMapping::forIdentities(
            PostageSourceKind::Shopify,
            collect($serviceCodes)
                ->map(fn (string $code): array => $this->splitServiceCode($code))
                ->filter(fn (array $pair): bool => $pair[0] !== null)
                ->all(),
        );

        $dataSourceId = $connection->id;
        $offers = collect();

        foreach ($serviceCodes as $code) {
            if (! $this->weightAllows($code, (float) $package->weight)) {
                continue;
            }

            if ($code === self::AUTO_SERVICE_CODE) {
                $offers->push(new BlindPurchaseOffer(
                    source: self::CARRIER_NAME,
                    sourceLabel: self::SOURCE_LABEL,
                    serviceCode: $code,
                    selectionLabel: self::AUTO_SELECTION_LABEL,
                    postageDataSourceId: $dataSourceId,
                ));

                continue;
            }

            [$carrierCode, $serviceCode] = $this->splitServiceCode($code);
            $service = $carrierCode === null
                ? null
                : $mappings->get(SourceServiceMapping::key($carrierCode, $serviceCode))?->carrierService;

            if ($service === null || ! $this->contentsAllow($service, $package)) {
                continue;
            }

            $offers->push(new BlindPurchaseOffer(
                source: self::CARRIER_NAME,
                sourceLabel: self::SOURCE_LABEL,
                serviceCode: $code,
                selectionLabel: self::selectionLabelFor($service),
                postageDataSourceId: $dataSourceId,
                carrierServiceId: $service->id,
                carrierId: $service->carrier_id,
            ));
        }

        return $offers;
    }

    /**
     * The code a purchase sends for this catalog service, or null when Shopify
     * has no mapping for it: its one outward Shopify row, joined back into the
     * `carrier:service` pair `preferredRateSelection` takes.
     */
    public static function serviceCodeFor(int $carrierServiceId): ?string
    {
        $mapping = SourceServiceMapping::forServices(PostageSourceKind::Shopify, [$carrierServiceId])->first();

        return $mapping === null ? null : self::serviceCodeFromMapping($mapping);
    }

    public static function serviceCodeFromMapping(SourceServiceMapping $mapping): string
    {
        return $mapping->external_carrier_id.':'.$mapping->external_service_id;
    }

    /**
     * What a packer reads for a requested service: "USPS Ground Advantage",
     * "UPS Ground" — the carrier's label, unless the service already says it.
     */
    private static function selectionLabelFor(CarrierService $service): string
    {
        $carrierLabel = $service->carrier?->label();

        if ($carrierLabel === null || str_starts_with($service->name, $carrierLabel)) {
            return $service->name;
        }

        return "{$carrierLabel} {$service->name}";
    }

    /**
     * Whether the Package qualifies for the contents this service requires, if
     * any — {@see Package::qualifiesFor()}, the one rule every source calls.
     */
    private function contentsAllow(CarrierService $service, Package $package): bool
    {
        return $service->required_contents === null
            || $package->qualifiesFor($service->required_contents);
    }

    /**
     * Whether a weight-banded service can be sold for this package's weight.
     *
     * Unbanded codes always pass — most services have no weight rule, and one
     * we have not recorded is not one to guess at.
     *
     * An unweighed package withdraws a banded offer rather than having a tier
     * picked for it — `weight` is nullable and a `decimal:2` cast, so it arrives
     * here as `0.0` when there is no answer. Nothing can be sold without a
     * weight anyway: Shopify rejects the purchase with `TOTAL_WEIGHT_ZERO`, so
     * offering a choice between two tiers of a service that cannot be bought at
     * all would only move the failure later.
     */
    private function weightAllows(string $serviceCode, float $weight): bool
    {
        $band = self::WEIGHT_BANDED_SERVICES[$serviceCode] ?? null;

        if ($band === null) {
            return true;
        }

        if ($weight <= 0.0) {
            return false;
        }

        [$minimum, $maximum] = $band;

        return $weight >= $minimum && ($maximum === null || $weight < $maximum);
    }

    /**
     * Whether a label has already been bought against this shipment's
     * fulfillment order, or is being bought right now.
     *
     * `shopify_fulfillment_order_id` lives on the shipment, so every package of
     * a shipment buys against the same fulfillment order. A second purchase
     * asks Shopify to fulfill what it has already fulfilled, and what comes
     * back — `JOB_NOT_ENQUEUED` or `FULFILLMENT_ORDER_INVALID` — reaches the
     * packer verbatim, after the box is taped shut. Withdrawing the offer is
     * the honest answer: this shipment's remaining packages need postage from a
     * carrier account.
     *
     * A shipped sibling is the obvious case and not the dangerous one.
     * `EloquentPackageShippingWorkflow` issues and consumes a `ShippingOffer`
     * before the mutation leaves, and `ShopifyShippingLabelService` stamps the
     * purchase-result ID and label ID onto it as Shopify answers — all *before*
     * the package is marked shipped. A sibling carrying an unaccounted Shopify
     * offer holds a live or unanswered purchase, so status alone would let this
     * package buy a second label against the same fulfillment order.
     *
     * Voiding a shipped label clears its shipping data and re-points the
     * shipment at Shopify's replacement fulfillment order
     * (`ShopifyFulfillmentSynchronizer::applyVoid()`). When there is no
     * replacement, `applyVoid()` clears the stored fulfillment order and
     * `canPurchaseFor()` withdraws the offer without this ever being asked.
     */
    private function shipmentAlreadyBoughtALabel(Package $package): bool
    {
        return $package->shipment?->packages()
            ->whereKeyNot($package->getKey())
            ->where(fn (Builder $query): Builder => $query
                ->where('status', PackageStatus::Shipped)
                ->orWhereHas(
                    'shippingOffers',
                    fn (Builder $offers): Builder => $offers
                        ->unaccounted()
                        ->where('postage_source', PostageSource::PostageDataSource)
                        ->where('carrier', self::CARRIER_NAME),
                ))
            ->exists() ?? false;
    }

    /**
     * Shopify's shipping label ID for a package, or null when Shopify did not
     * sell it.
     *
     * Static because the channel export reads it to decide whether Shopify has
     * already fulfilled the order, and that path holds no adapter and wants no
     * registry — the same reason
     * {@see AmazonBuyShippingAdapter::shipmentIdFor()} is static.
     *
     * Reads the label ID rather than `postage_source` for two reasons. What
     * matters is that *Shopify* bought this label, and the label ID is the only
     * thing that says so. And it is cleared on a void: `applyVoid()` strips it
     * along with the other three markers, so a package that was voided and then
     * re-shipped on one of our own carrier accounts correctly exports again.
     */
    public static function shippingLabelIdFor(Package $package): ?string
    {
        $labelId = $package->metadata['shopify_shipping_label_id'] ?? null;

        return filled($labelId) ? (string) $labelId : null;
    }

    public function createShipment(ShipRequest $request): ShipResponse
    {
        $package = $request->packageId ? Package::with('shipment.dataSource')->find($request->packageId) : null;

        if (! $package) {
            return ShipResponse::failure('Shopify Shipping labels can only be bought for a saved package.');
        }

        // The only way in. A Shopify label has no rate behind it by
        // construction, so a request carrying one instead of a blind offer came
        // from somewhere that still thinks this quotes.
        $offer = $request->blindOffer;

        if (! $offer) {
            return ShipResponse::failure('Shopify Shipping labels are bought as a blind purchase, which this request did not carry.');
        }

        [$carrierCode, $serviceCode] = $this->splitServiceCode($offer->serviceCode);

        $labelService = app(ShopifyShippingLabelService::class);

        try {
            $label = $labelService->purchase($package, $request, $carrierCode, $serviceCode, $request->offer);
        } catch (ShopifyLabelPurchaseException $e) {
            logger()->error('Shopify label purchase failed', [
                'package_id' => $package->id,
                'service_code' => $offer->serviceCode,
                'purchase_may_exist' => $e->purchaseMayExist,
                'error' => $e->getMessage(),
            ]);

            if ($e->purchaseMayExist) {
                throw $e;
            }

            return ShipResponse::failure($e->getMessage());
        }

        return $this->shipResponseFromLabel(
            $package,
            $request,
            $label,
            $carrierCode,
            $serviceCode,
            $labelService->dataSourceFor($package),
            $offer,
        );
    }

    /**
     * Ask Shopify what became of an earlier blind purchase offer.
     *
     * Three stages, matching how much of the purchase reply arrived:
     *
     * - `purchase_reference` set (label GID) — re-read and download the label
     *   we already own, or throw {@see LabelNotRecoverableException} when
     *   Shopify no longer returns it.
     * - `shopify_purchase_result_id` in `purchase_context` — keep polling the
     *   in-flight purchase; `PURCHASED` ships the package, `PURCHASE_FAILED`
     *   settles the offer as declined, still pending returns null.
     * - neither (unanswered mutation) — check the fulfillment order for an
     *   unrecorded live fulfillment. One found proves a label exists and throws
     *   {@see LabelNotRecoverableException} with its tracking number; none
     *   found proves nothing because Shopify buys asynchronously, so null
     *   keeps the package blocked.
     *
     * @throws LabelNotRecoverableException
     */
    public function recoverPurchase(ShipRequest $request): ?ShipResponse
    {
        $offer = $request->offer;
        $blindOffer = $request->blindOffer;
        $package = $request->packageId ? Package::with('shipment.dataSource')->find($request->packageId) : null;

        if (! $offer || ! $blindOffer || ! $package) {
            return null;
        }

        $labelService = app(ShopifyShippingLabelService::class);
        $dataSource = $labelService->dataSourceForOffer($offer);

        if (! $dataSource) {
            return null;
        }

        [$carrierCode, $serviceCode] = $this->splitServiceCode($blindOffer->serviceCode);

        // Stage 3: Shopify already sold a label and returned its GID.
        if (filled($offer->purchase_reference)) {
            try {
                $label = $labelService->recoverPurchasedLabel($dataSource, $offer->purchase_reference, $package, $offer);
            } catch (LabelNotRecoverableException $e) {
                throw $e;
            } catch (\Throwable $e) {
                logger()->warning('Could not re-download a purchased Shopify label', [
                    'package_id' => $package->id,
                    'offer' => $offer->public_id,
                    'shipping_label_id' => $offer->purchase_reference,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            if ($label === null) {
                return $this->settleVoidedRecovery($package, $offer);
            }

            return $this->shipResponseFromLabel($package, $request, $label, $carrierCode, $serviceCode, $dataSource, $blindOffer);
        }

        // Stage 2: Shopify accepted the mutation and gave a result ID to poll.
        $resultId = $offer->purchase_context[ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY] ?? null;

        if (filled($resultId)) {
            try {
                $label = $labelService->resumePurchase($dataSource, (string) $resultId, $offer, $package);
            } catch (ShopifyLabelPurchaseException $e) {
                if (! $e->purchaseMayExist) {
                    return ShipResponse::failure($e->getMessage());
                }

                logger()->info('Shopify label purchase is still in flight or could not be downloaded yet', [
                    'package_id' => $package->id,
                    'offer' => $offer->public_id,
                    'purchase_result_id' => $resultId,
                    'error' => $e->getMessage(),
                ]);

                return null;
            } catch (\Throwable $e) {
                logger()->warning('Could not poll an in-flight Shopify label purchase', [
                    'package_id' => $package->id,
                    'offer' => $offer->public_id,
                    'purchase_result_id' => $resultId,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            if ($label === null) {
                return $this->settleVoidedRecovery($package, $offer);
            }

            return $this->shipResponseFromLabel($package, $request, $label, $carrierCode, $serviceCode, $dataSource, $blindOffer);
        }

        // Stage 1: mutation left with no reply. Shopify cannot be asked to
        // recover a purchase without its result ID; we can only check whether
        // an unrecorded fulfillment appeared on the order.
        $fulfillmentOrderId = $labelService->fulfillmentOrderIdForOffer($offer, $package);

        if (! $fulfillmentOrderId) {
            return null;
        }

        try {
            $unrecorded = $labelService->unrecordedFulfillment($package, $dataSource, $fulfillmentOrderId, $offer->consumed_at);
        } catch (\Throwable $e) {
            logger()->warning('Could not ask Shopify about an unanswered label purchase', [
                'package_id' => $package->id,
                'offer' => $offer->public_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($unrecorded !== null) {
            $trackingNumber = $unrecorded['trackingInfo'][0]['number'] ?? null;

            logger()->error('Shopify holds a fulfillment for a label purchase whose reply never arrived', [
                'package_id' => $package->id,
                'offer' => $offer->public_id,
                'fulfillment_id' => $unrecorded['id'] ?? null,
                'tracking_number' => $trackingNumber,
            ]);

            if (filled($trackingNumber)) {
                app(OfferStore::class)->recordReportedTrackingNumber($offer, (string) $trackingNumber);
            }

            throw new LabelNotRecoverableException(
                'Shopify shows the order fulfilled'
                .(filled($trackingNumber) ? " with tracking number {$trackingNumber}" : '')
                .', which PolyBag did not record. Print it in the Shopify admin and record it here, or void it there.'
            );
        }

        return null;
    }

    /**
     * Settle an unaccounted Shopify purchase whose label was voided in the
     * Shopify admin before PolyBag saved it (`shopify-shipping-carrier/28`,
     * `31`), then move the shipment off the closed fulfillment order.
     */
    private function settleVoidedRecovery(Package $package, ShippingOffer $offer): ShipResponse
    {
        logger()->info('Settled an unrecorded Shopify label that was voided in Shopify', [
            'package_id' => $package->id,
            'offer' => $offer->public_id,
            'shipping_label_id' => $offer->purchase_reference,
        ]);

        app(OfferStore::class)->recordSettledWithoutLabel(
            $offer,
            'Label was voided in the Shopify admin before PolyBag saved it',
        );

        try {
            app(ShopifyFulfillmentOrderReplacer::class)->repoint($package);
        } catch (\Throwable $e) {
            logger()->warning('Could not re-point Shopify fulfillment order after settling a voided label', [
                'package_id' => $package->id,
                'offer' => $offer->public_id,
                'error' => $e->getMessage(),
            ]);
        }

        return ShipResponse::failure('The Shopify label was voided in the Shopify admin.');
    }

    /**
     * @throws ShopifyLabelPurchaseException when the label carries no tracking number
     */
    private function shipResponseFromLabel(
        Package $package,
        ShipRequest $request,
        ShopifyPurchasedLabel $label,
        ?string $carrierCode,
        ?string $serviceCode,
        ?DataSource $dataSource,
        BlindPurchaseOffer $offer,
    ): ShipResponse {
        if (! $label->trackingNumber) {
            throw new ShopifyLabelPurchaseException(
                'Shopify bought the label but returned no tracking number.',
                purchaseMayExist: true,
            );
        }

        $carrier = self::carrierNameFor($label->trackingCompany ?? $carrierCode);

        // Shopify reports no service, so the only record of what it bought is
        // the label it produced. Inferred here rather than lazily, because
        // `PurgePiiCommand` nulls `label_data` after the retention period and
        // rung 2 would have nothing left to read. Rung 1 survives that, so a
        // package this leaves `unknown` can still be re-run later by
        // `app:infer-package-services` under a newer ruleset.
        //
        // Inconclusive is an ordinary outcome rather than a fault. A Shopify UPS
        // label is a wrapped raster with no text layer, so rung 2 cannot read it
        // and rung 1 answers only where the 1Z service indicator is one the
        // ruleset has evidence for; a consolidator handoff stops rung 1 outright,
        // by design, rather than decoding the last mile. Where both decline, an
        // explicit selection Shopify honored is the last thing left to read.
        //
        // The selection is the third rung, and it is evidence only where the
        // carrier Shopify reports can vouch for it. When Shopify omits the
        // tracking company the carrier above was filled in from the request, and
        // a request agreeing with itself is no check at all -- so the ladder
        // gets the pair only when Shopify named the carrier.
        $honoredSelection = $serviceCode !== null && filled($label->trackingCompany)
            ? $offer->serviceCode
            : null;

        // Wrapped because Shopify has already bought and charged for the label by
        // this point. Everything below is our own bookkeeping about a purchase
        // that succeeded, and the ladder is not throw-free -- the ruleset reads
        // files and decodes JSON, and carrier resolution goes to the database. An
        // exception escaping here would lose the ShipResponse and leave a package
        // unshipped against a label the merchant has been billed for, so
        // inference failing degrades to `unknown` exactly as inference concluding
        // nothing does.
        try {
            $inference = app(ServiceInferrer::class)->inferFrom(
                $carrier,
                $label->trackingNumber,
                $label->labelData,
                $honoredSelection,
            );
        } catch (\Throwable $e) {
            logger()->error('Shopify label bought, but service inference failed', [
                'package_id' => $package->id,
                'carrier' => $carrier,
                'error' => $e->getMessage(),
            ]);

            $inference = ServiceInference::inconclusive('inference failed');
        }

        // Deliberately no cost: Shopify bills the merchant for the label and
        // exposes no price through the API, and a fabricated 0.00 would read as
        // a free label everywhere the cost is reported.
        return new ShipResponse(
            success: true,
            trackingNumber: $label->trackingNumber,
            cost: null,
            // What Shopify actually did, not what was asked for. Shopify may
            // ignore preferredRateSelection outright, and it can pick a carrier
            // PolyBag has no account with at all — DHL eCommerce, Canada Post —
            // so the carrier it reports is the only trustworthy record.
            carrier: $carrier,
            // Shopify reports no purchased service, before or after the buy —
            // `ShippingLabel` has no service, service code, rate or price. What
            // the ladder derives from the label is inferred, and a service
            // on a Shopify purchase always is; what was asked for is kept as the requested
            // preference, which is audit metadata and not the service value,
            // and stays recorded either way. ADR-0003 decisions 5 and 7.
            service: $inference->service,
            requestedService: $serviceCode === null ? null : $offer->selectionLabel,
            serviceInferred: $inference->isResolved(),
            labelData: $label->labelData,
            labelOrientation: 'portrait',
            labelFormat: $label->labelFormat,
            labelDpi: $request->labelDpi,
            // International only, and a separate document rather than pages
            // appended to the label: three Letter pages of commercial invoice
            // that go to the report printer while the label goes to the thermal
            // one. Null where the download failed, which leaves
            // `shopify_customs_form_url` below as the way to get at it.
            customsFormData: $label->customsFormData,
            shipDate: $request->shipDate,
            // The postage was bought on the merchant's Shopify account, not on
            // one of ours — so the provenance is the data source the shipment
            // came from, which purchasing has just proved resolves.
            postageSource: PostageSource::PostageDataSource,
            postageDataSourceId: $dataSource?->id,
            sourceLabelReference: $label->shippingLabelId,
            metadata: array_filter([
                'shopify_shipping_label_id' => $label->shippingLabelId,
                'shopify_tracking_company' => $label->trackingCompany,
                'shopify_customs_form_url' => $label->customsFormUrl,
                'shopify_label_document_url' => $label->labelDocumentUrl,
                // The raw code beside the requested preference the package
                // records, so a selection Shopify silently ignored stays visible.
                'shopify_requested_service_code' => $offer->serviceCode,
            ], fn (?string $value): bool => filled($value)) + [
                // Written even when null, unlike the keys above. Metadata is
                // merged over what the package already carries and survives a
                // void, so a key only written when present would let a voided
                // label's value stand in for this purchase's -- and this one
                // says whether the selection may be read as honored, which is
                // exactly the thing a previous label must not vouch for.
                'shopify_honored_selection' => $honoredSelection,
            ],
        );
    }

    /**
     * The carrier a Shopify string names, as PolyBag spells it.
     *
     * `ShippingLabel.trackingInfo.company` returns Shopify's own carrier code —
     * `ups_shipping`, not UPS — and that value becomes the package's carrier of
     * record. Anything outside the known vocabulary passes through untouched:
     * Shopify sells through nineteen carriers and reports the rest as names
     * already, so translating only what is known to be a code leaves a real
     * name alone rather than mangling it.
     */
    public static function carrierNameFor(?string $company): ?string
    {
        if (! filled($company)) {
            return null;
        }

        return ShopifyShippingLabelService::CARRIER_NAMES[Str::lower($company)] ?? $company;
    }

    /**
     * Split a `carrier:service` code into its Shopify parts. The `auto` code —
     * and anything without a carrier prefix — leaves the choice to Shopify.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function splitServiceCode(string $serviceCode): array
    {
        if (! str_contains($serviceCode, ':')) {
            return [null, null];
        }

        [$carrierCode, $service] = explode(':', $serviceCode, 2);

        return filled($carrierCode) && filled($service) ? [$carrierCode, $service] : [null, null];
    }
}
