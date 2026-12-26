<?php

namespace App\Services\PostageSources;

use App\Contracts\PackageLabelWorkflow;
use App\Contracts\RecoversUnresolvedPurchase;
use App\DataTransferObjects\PackageLabels\LabelVoidResult;
use App\DataTransferObjects\Shipping\ServiceInference;
use App\DataTransferObjects\Shipping\ShipResponse;
use App\Enums\AuditAction;
use App\Enums\PackageStatus;
use App\Enums\PostageSource;
use App\Exceptions\PurchaseNotResolvableException;
use App\Listeners\InvalidateDashboardCache;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Package;
use App\Models\ShippingOffer;
use App\Models\User;
use App\Services\Carriers\AmazonBuyShippingAdapter;
use App\Services\Carriers\CarrierRegistry;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PackageShipping\PurchaseLock;
use App\Services\RateQuoteLogger;
use App\Services\ServiceInference\ServiceInferrer;
use App\Services\ShipmentImport\Sources\AmazonSource;
use App\Services\ShopifyFulfillmentOrderReplacer;
use App\Services\ShopifyShippingLabelService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A person's answer to a purchase nothing accounts for —
 * `postage-source-split/16`.
 *
 * The way out of ADR-0002 decision 4's "spent, nothing confirmed" state when
 * the source cannot answer: recovery keeps getting no reply, the connection
 * that sold it is gone, or the source confirmed a sale whose Label was never
 * saved. Neither outcome asks the source anything; it has been asked, or
 * cannot be. The person checked the carrier or channel and says what they
 * found, and that is what is recorded, audit-logged with who said it.
 */
class UnresolvedPurchaseResolver
{
    /**
     * How long a Shopify purchase may stay pending before a manager can clear
     * it behind an explicit confirmation that they checked the Shopify admin
     * (`shopify-shipping-carrier/29`).
     */
    public const int STUCK_PENDING_HOURS = 24;

    public function __construct(
        private readonly OfferStore $offerStore,
        private readonly CarrierRegistry $carrierRegistry,
        private readonly PackageLabelWorkflow $labels,
        private readonly RateQuoteLogger $rateQuoteLogger,
    ) {}

    /**
     * The unaccounted offers a person has to answer.
     *
     * All of them but one kind: an unanswered direct purchase on a carrier
     * that cannot be asked — FedEx, which bills only on tender. The next
     * attempt settles that as failed on its own
     * (`EloquentPackageShippingWorkflow::recoverPurchase()`), so it never
     * blocks a package and sending someone to check the carrier would be work
     * for nothing. A sale such a carrier *confirmed* stays: a retry cannot
     * settle a confirmed sale, so a person is the only way out of it.
     *
     * @return Builder<ShippingOffer>
     */
    public function needingAPerson(): Builder
    {
        return ShippingOffer::query()
            ->unaccounted()
            ->where(fn (Builder $query) => $query
                ->where('postage_source', '!=', PostageSource::CarrierAccount->value)
                ->orWhereNotNull('purchase_reference')
                ->orWhereIn('carrier', $this->carriersThatCanBeAsked()));
    }

    /**
     * How many packages have an offer {@see needingAPerson()}, read through
     * indexes for the sidebar.
     *
     * Read as a whole, `needingAPerson()` checks every bought offer still kept
     * for a Label since. Its two kinds are each found by index instead:
     *
     * - no reply at all (`purchase_reference` null), which is rare;
     * - a confirmed sale with no Label since, which can only be on an unshipped
     *   package: a purchase starts from an unshipped package, and shipping it
     *   afterwards saves a Label later than the offer.
     */
    public function packagesNeedingAPersonCount(): int
    {
        $unanswered = $this->needingAPerson()
            ->whereNull('purchase_reference')
            ->distinct()
            ->pluck('package_id');

        $confirmedWithoutLabel = $this->needingAPerson()
            ->whereNotNull('purchase_reference')
            ->whereIn('package_id', Package::query()->select('id')->where('status', PackageStatus::Unshipped))
            ->distinct()
            ->pluck('package_id');

        return $unanswered->merge($confirmedWithoutLabel)->unique()->count();
    }

    /**
     * Whether the source that sold this offer can be asked what became of it
     * — USPS, UPS, Amazon, or a Shopify purchase carrying a result or label ID
     * — so *Ask again* has something to do.
     */
    public function canBeAsked(ShippingOffer $offer): bool
    {
        return app(PostageSourceDispatcher::class)->sellerFor($offer) instanceof RecoversUnresolvedPurchase
            && (! $offer->isBlindPurchase() || $offer->hasShopifyRecoveryHandle());
    }

    /**
     * @return list<string>
     */
    private function carriersThatCanBeAsked(): array
    {
        return array_values(array_filter(
            CarrierRegistry::carrierAccountCarrierNames(),
            fn (string $carrier): bool => $this->carrierRegistry->has($carrier)
                && $this->carrierRegistry->quotingAdapterFor($carrier) instanceof RecoversUnresolvedPurchase,
        ));
    }

    /**
     * A label exists: ship the package on it.
     *
     * Everything but the tracking number comes from the offer, which is what
     * was quoted and paid for — carrier, service, catalog service, price and
     * source — so the service is `confirmed`, as a purchase that replied
     * records it. There is no label image, so the package cannot be printed or
     * reprinted from here; it can be tracked, exported and voided.
     *
     * @throws PurchaseNotResolvableException
     */
    public function recordLabel(ShippingOffer $offer, string $trackingNumber, User $user, ?string $note = null): Package
    {
        return $this->underPurchaseLock($offer, fn (): Package => $this->record($offer, $trackingNumber, $user, $note, 'label_recorded'));
    }

    /**
     * Record a Shopify label that a manager printed from the Shopify admin
     * (`shopify-shipping-carrier/30`).
     *
     * Tracking number and carrier come from the live unrecorded fulfillment
     * Shopify shows — never from typing — and the service runs through
     * {@see ServiceInferrer} with cost left unknown and no label image, matching
     * any Shopify Shipping label.
     *
     * @throws PurchaseNotResolvableException
     */
    public function recordShopifyLabel(ShippingOffer $offer, User $user, ?string $note = null): Package
    {
        return $this->underPurchaseLock($offer, function () use ($offer, $user, $note): Package {
            $current = ShippingOffer::query()
                ->whereKey($offer->id)
                ->unaccounted()
                ->first()
                ?? throw PurchaseNotResolvableException::alreadyResolved();

            if (! $current->isBlindPurchase()) {
                throw PurchaseNotResolvableException::missingTrackingNumber();
            }

            $package = $current->package;
            $labelService = app(ShopifyShippingLabelService::class);
            $dataSource = $labelService->dataSourceForOffer($current);

            if (! $dataSource) {
                throw PurchaseNotResolvableException::shopifyCannotRecordWithoutConnection();
            }

            $fulfillmentOrderId = $labelService->fulfillmentOrderIdForOffer($current, $package);

            if (! $fulfillmentOrderId) {
                throw PurchaseNotResolvableException::shopifyCannotRecordWithoutFulfillmentOrder();
            }

            try {
                $inspection = $labelService->inspectFulfillmentOrder($package, $dataSource, $fulfillmentOrderId, $current->consumed_at);
            } catch (\Throwable $e) {
                throw $labelService->refusedConnection($e)
                    ? PurchaseNotResolvableException::shopifyRefusedConnectionForRecording()
                    : PurchaseNotResolvableException::shopifyCannotBeAskedForRecording();
            }

            if ($inspection->fulfillmentOrderMissing || $inspection->liveFulfillment === null) {
                throw PurchaseNotResolvableException::shopifyShowsNoLiveLabel();
            }

            $trackingNumber = $inspection->liveTrackingNumber();

            if ($trackingNumber === null) {
                throw PurchaseNotResolvableException::shopifyFulfillmentHasNoTrackingNumber();
            }

            $trackingCompany = $inspection->liveTrackingCompany();
            $fulfillmentId = filled($inspection->liveFulfillment['id'] ?? null)
                ? (string) $inspection->liveFulfillment['id']
                : null;

            [$carrierCode, $serviceCode] = app(ShopifyAdapter::class)->splitServiceCode((string) $current->service_code);
            $carrier = ShopifyAdapter::carrierNameFor($trackingCompany ?? $carrierCode);
            $honoredSelection = $serviceCode !== null && filled($trackingCompany)
                ? (string) $current->service_code
                : null;

            try {
                $inference = app(ServiceInferrer::class)->inferFrom(
                    $carrier,
                    $trackingNumber,
                    null,
                    $honoredSelection,
                );
            } catch (\Throwable $e) {
                logger()->error('Shopify label recorded from admin, but service inference failed', [
                    'package_id' => $package->id,
                    'carrier' => $carrier,
                    'error' => $e->getMessage(),
                ]);

                $inference = ServiceInference::inconclusive('inference failed');
            }

            $requestedService = $serviceCode === null ? null : $current->service_name;

            DB::transaction(function () use (
                $offer,
                $package,
                $trackingNumber,
                $trackingCompany,
                $carrier,
                $inference,
                $requestedService,
                $honoredSelection,
                $user,
            ): void {
                $locked = $this->lockUnaccounted($offer);

                if ($package->fresh()?->status !== PackageStatus::Unshipped) {
                    throw PurchaseNotResolvableException::packageAlreadyShipped();
                }

                $shippingLabelId = filled($locked->purchase_reference)
                    ? (string) $locked->purchase_reference
                    : null;

                $this->offerStore->recordPurchase($locked, $shippingLabelId ?? $trackingNumber);

                $package->markShipped(new ShipResponse(
                    success: true,
                    trackingNumber: $trackingNumber,
                    cost: null,
                    carrier: $carrier,
                    service: $inference->service,
                    requestedService: $requestedService,
                    serviceInferred: $inference->isResolved(),
                    labelData: null,
                    labelOrientation: 'portrait',
                    labelFormat: 'pdf',
                    shipDate: CarbonImmutable::parse($locked->consumed_at)->setTimezone(Location::timezone())->startOfDay(),
                    postageSource: PostageSource::PostageDataSource,
                    postageDataSourceId: $locked->postage_data_source_id,
                    sourceLabelReference: $shippingLabelId,
                    metadata: array_filter([
                        'shopify_shipping_label_id' => $shippingLabelId,
                        'shopify_tracking_company' => $trackingCompany,
                        'shopify_requested_service_code' => $locked->service_code,
                    ], fn (?string $value): bool => filled($value)) + [
                        'shopify_honored_selection' => $honoredSelection,
                    ],
                ), PostageSource::PostageDataSource, $user->id, null, announce: true, customsTerms: $locked->declared_customs_terms);
            });

            $this->audit($offer, $package, 'label_recorded', $user, $note, array_filter([
                'tracking_number' => $trackingNumber,
                'carrier' => $carrier,
                'fulfillment_id' => $fulfillmentId,
            ], fn (?string $value): bool => filled($value)));

            return $package->refresh();
        });
    }

    /**
     * A label exists and should not be used: record it, then void it through
     * the source that sold it — a cancel, or a refund request once it is past
     * cancelling — so the package can be bought again.
     *
     * The label is recorded whatever the void says. A refused void leaves it
     * recorded and active, to be voided again from the package page, rather
     * than leave a paid-for label nothing knows about. It is held from every
     * export path until then, and released only if the void was refused:
     * exporting first would fulfill the order on a label being voided.
     *
     * @throws PurchaseNotResolvableException
     */
    public function recordLabelAndVoid(ShippingOffer $offer, string $trackingNumber, User $user, ?string $note = null): LabelVoidResult
    {
        return $this->underPurchaseLock($offer, function () use ($offer, $trackingNumber, $user, $note): LabelVoidResult {
            $package = $this->record($offer, $trackingNumber, $user, $note, 'label_recorded_to_void', announce: false);

            return $this->releaseIfVoidRefused($package, $this->labels->voidLabel($package, $user));
        });
    }

    /**
     * A label exists and was already voided on the source's own site: record
     * it, then record the void without asking the source again.
     *
     * @throws PurchaseNotResolvableException
     */
    public function recordLabelAlreadyVoided(ShippingOffer $offer, string $trackingNumber, User $user, ?string $note = null): LabelVoidResult
    {
        return $this->underPurchaseLock($offer, function () use ($offer, $trackingNumber, $user, $note): LabelVoidResult {
            $package = $this->record($offer, $trackingNumber, $user, $note, 'label_recorded_already_voided', announce: false);

            // Never released: the label is dead at the source whether or not
            // recording the void succeeds.
            return $this->labels->recordVoid($package, $user);
        });
    }

    /**
     * Nothing was bought: settle the offer as failed, freeing the package to
     * be quoted again.
     *
     * Refused once a quoted source has said a label exists — it confirmed the
     * sale, or said it will not send the label again. That label exists
     * whatever a person finds, and the honest record is to record it and void
     * it.
     *
     * For a Shopify blind purchase, this is also the way out after voiding an
     * unsaved label in the Shopify admin. It verifies against Shopify first and
     * refuses while Shopify is still buying the label, holds a finished one
     * that was not voided, or shows a live unrecorded fulfillment. When Shopify
     * permanently cannot be asked (inactive or refused connection, deleted
     * order, or no fulfillment order ID) or a purchase has stayed pending for 24+ hours, a
     * manager may clear it behind explicit confirmation (`$confirmAdminChecked`)
     * that they checked the Shopify admin (`shopify-shipping-carrier/29`).
     * Passing network errors still refuse so the manager retries. When a voided
     * fulfillment was confirmed, the shipment is re-pointed off the closed
     * fulfillment order outside the transaction (`shopify-shipping-carrier/31`).
     *
     * @throws PurchaseNotResolvableException
     */
    public function recordNothingBought(ShippingOffer $offer, User $user, ?string $note = null, bool $confirmAdminChecked = false): void
    {
        $this->underPurchaseLock($offer, function () use ($offer, $user, $note, $confirmAdminChecked): void {
            $current = ShippingOffer::query()
                ->whereKey($offer->id)
                ->unaccounted()
                ->first()
                ?? throw PurchaseNotResolvableException::alreadyResolved();

            $clearance = $current->isBlindPurchase()
                ? $this->assertShopifyHasNoLiveUnrecordedLabel($current, $confirmAdminChecked)
                : ['shouldRepoint' => false, 'override' => null, 'overrideReason' => null];

            DB::transaction(function () use ($offer, $user, $clearance): void {
                $locked = $this->lockUnaccounted($offer);

                if ($locked->isBlindPurchase()) {
                    $reason = $clearance['override'] !== null
                        ? "Resolved by hand by {$user->name}: manager confirmed no active label in Shopify ({$clearance['overrideReason']})"
                        : "Resolved by hand by {$user->name}: no active label in Shopify";

                    $this->offerStore->recordSettledWithoutLabel($locked, $reason);

                    return;
                }

                if ($locked->isKnownSold()) {
                    throw PurchaseNotResolvableException::sourceConfirmedSale();
                }

                $this->offerStore->recordFailure($locked, "Resolved by hand by {$user->name}: no label was bought");
            });

            $this->audit($offer, $offer->package, 'nothing_bought', $user, $note, array_filter([
                'override' => $clearance['override'],
                'override_reason' => $clearance['overrideReason'],
            ], fn (?string $value): bool => $value !== null));

            if ($clearance['shouldRepoint']) {
                try {
                    app(ShopifyFulfillmentOrderReplacer::class)->repoint($offer->package);
                } catch (\Throwable $e) {
                    logger()->warning('Could not re-point Shopify fulfillment order after clearing a voided purchase', [
                        'package_id' => $offer->package_id,
                        'offer' => $offer->public_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });
    }

    /**
     * Confirm Shopify holds no live unrecorded fulfillment before clearing a
     * Shopify blind purchase. Runs under the package purchase lock, outside
     * the DB transaction so no row lock is held across the HTTP call.
     *
     * @return array{shouldRepoint: bool, override: ?string, overrideReason: ?string}
     *
     * @throws PurchaseNotResolvableException
     */
    private function assertShopifyHasNoLiveUnrecordedLabel(ShippingOffer $offer, bool $confirmAdminChecked): array
    {
        $labelService = app(ShopifyShippingLabelService::class);
        $package = $offer->package;

        $accepted = $this->shopifySettlesAcceptedPurchase($offer, $labelService, $confirmAdminChecked);

        if ($accepted !== null) {
            return $accepted;
        }

        $dataSource = $labelService->dataSourceForOffer($offer) ?? $labelService->dataSourceFor($package);
        $fulfillmentOrderId = $labelService->fulfillmentOrderIdForOffer($offer, $package);

        if (! $dataSource || ! $fulfillmentOrderId) {
            if ($offer->isKnownSold()) {
                $reasonKey = ! $dataSource ? 'connection_inactive' : 'no_fulfillment_order';
                $message = ! $dataSource
                    ? 'The Shopify connection is inactive or missing, so PolyBag cannot check whether this label was voided.'
                    : 'This purchase has no Shopify fulfillment order ID, so PolyBag cannot check whether this label was voided.';

                return $this->requireAdminConfirmation($confirmAdminChecked, 'shopify_unreachable', $reasonKey, $message);
            }

            return ['shouldRepoint' => false, 'override' => null, 'overrideReason' => null];
        }

        try {
            $inspection = $labelService->inspectFulfillmentOrder($package, $dataSource, $fulfillmentOrderId, $offer->consumed_at);
        } catch (\Throwable $e) {
            if ($offer->isKnownSold()) {
                return $this->confirmRefusedConnection(
                    $e,
                    $labelService,
                    $confirmAdminChecked,
                    PurchaseNotResolvableException::shopifyConfirmedSaleTemporarilyUnreachable(),
                );
            }

            return ['shouldRepoint' => false, 'override' => null, 'overrideReason' => null];
        }

        if ($inspection->fulfillmentOrderMissing) {
            if ($offer->isKnownSold()) {
                return $this->requireAdminConfirmation(
                    $confirmAdminChecked,
                    'shopify_unreachable',
                    'order_not_found',
                    'Shopify no longer returns this fulfillment order, so PolyBag cannot check whether this label was voided.',
                );
            }

            return ['shouldRepoint' => false, 'override' => null, 'overrideReason' => null];
        }

        if ($inspection->liveFulfillment !== null) {
            throw PurchaseNotResolvableException::shopifyShowsALabel($inspection->liveTrackingNumber());
        }

        return [
            'shouldRepoint' => $inspection->hasVoidedFulfillment(),
            'override' => null,
            'overrideReason' => null,
        ];
    }

    /**
     * Check an accepted Shopify purchase (`PURCHASE_RESULT_ID_KEY`).
     *
     * Returns clearance details when the accepted purchase itself settles the
     * question (failed, voided, unreachable with manager confirmation, or stuck
     * pending past {@see STUCK_PENDING_HOURS} with manager confirmation).
     * Returns null when there is no result ID or Shopify no longer returns the
     * result node, so the caller falls through to the fulfillment order check.
     *
     * @return array{shouldRepoint: bool, override: ?string, overrideReason: ?string}|null
     *
     * @throws PurchaseNotResolvableException while the purchase is running, finished with a label, or cannot be read
     */
    private function shopifySettlesAcceptedPurchase(
        ShippingOffer $offer,
        ShopifyShippingLabelService $labelService,
        bool $confirmAdminChecked,
    ): ?array {
        $resultId = $offer->purchase_context[ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY] ?? null;

        if (blank($resultId)) {
            return null;
        }

        $dataSource = $labelService->dataSourceForOffer($offer);

        if (! $dataSource) {
            return $this->requireAdminConfirmation(
                $confirmAdminChecked,
                'shopify_unreachable',
                'connection_inactive',
                'The Shopify connection is inactive or missing, so PolyBag cannot check whether this purchase finished.',
            );
        }

        try {
            $result = $labelService->purchaseResult($dataSource, (string) $resultId);
        } catch (\Throwable $e) {
            return $this->confirmRefusedConnection($e, $labelService, $confirmAdminChecked, PurchaseNotResolvableException::shopifyCannotBeAsked());
        }

        if ($result === null) {
            return null;
        }

        if (($result['status'] ?? null) === 'PURCHASE_FAILED') {
            return ['shouldRepoint' => false, 'override' => null, 'overrideReason' => null];
        }

        $fulfillmentOrderId = $labelService->fulfillmentOrderIdForOffer($offer, $offer->package);

        if (($result['status'] ?? null) !== 'PURCHASED') {
            if (! $this->isStuckPendingShopifyPurchase($offer)) {
                throw PurchaseNotResolvableException::shopifyStillBuying();
            }

            $voidedSeen = false;

            if ($fulfillmentOrderId !== null) {
                try {
                    $inspection = $labelService->inspectFulfillmentOrder($offer->package, $dataSource, $fulfillmentOrderId, $offer->consumed_at);
                } catch (\Throwable $e) {
                    return $this->confirmRefusedConnection($e, $labelService, $confirmAdminChecked, PurchaseNotResolvableException::shopifyCannotBeAsked());
                }

                if (! $inspection->fulfillmentOrderMissing && $inspection->liveFulfillment !== null) {
                    throw PurchaseNotResolvableException::shopifyShowsALabel($inspection->liveTrackingNumber());
                }

                $voidedSeen = $inspection->hasVoidedFulfillment();
            }

            if (! $confirmAdminChecked) {
                throw PurchaseNotResolvableException::shopifyStuckPendingConfirmRequired();
            }

            return [
                'shouldRepoint' => $voidedSeen,
                'override' => 'stuck_pending_purchase',
                'overrideReason' => 'pending_over_24h',
            ];
        }

        $trackingNumber = $result['shippingLabels'][0]['trackingInfo']['number'] ?? null;

        if ($fulfillmentOrderId === null) {
            return $this->requireAdminConfirmation(
                $confirmAdminChecked,
                'shopify_unreachable',
                'no_fulfillment_order',
                'This purchase has no Shopify fulfillment order ID, so PolyBag cannot check whether the finished label was voided.',
            );
        }

        try {
            $lookup = $labelService->lookUpFulfillments($dataSource, [$fulfillmentOrderId]);
        } catch (\Throwable $e) {
            return $this->confirmRefusedConnection($e, $labelService, $confirmAdminChecked, PurchaseNotResolvableException::shopifyCannotBeAsked());
        }

        if (isset($lookup->failures[$fulfillmentOrderId])) {
            throw PurchaseNotResolvableException::shopifyCannotBeAsked();
        }

        if (! array_key_exists($fulfillmentOrderId, $lookup->fulfillments)) {
            return $this->requireAdminConfirmation(
                $confirmAdminChecked,
                'shopify_unreachable',
                'order_not_found',
                'Shopify no longer returns this fulfillment order, so PolyBag cannot check whether the finished label was voided.',
            );
        }

        $fulfillments = $lookup->fulfillments[$fulfillmentOrderId];

        if ($labelService->isVoided($labelService->fulfillmentMatching($fulfillments, $trackingNumber))) {
            return ['shouldRepoint' => true, 'override' => null, 'overrideReason' => null];
        }

        throw PurchaseNotResolvableException::shopifyFinishedPurchase($trackingNumber);
    }

    private function isStuckPendingShopifyPurchase(ShippingOffer $offer): bool
    {
        return $offer->isBlindPurchase()
            && filled($offer->purchase_context[ShopifyShippingLabelService::PURCHASE_RESULT_ID_KEY] ?? null)
            && $offer->consumed_at !== null
            && $offer->consumed_at->lte(now()->subHours(self::STUCK_PENDING_HOURS));
    }

    /**
     * Shopify could not be read. A connection it refuses, because the app was
     * uninstalled or the store closed, never answers, so the manager may
     * confirm instead; anything else may pass, so they are told to try again.
     *
     * @return array{shouldRepoint: bool, override: string, overrideReason: string}
     *
     * @throws PurchaseNotResolvableException
     */
    private function confirmRefusedConnection(
        \Throwable $e,
        ShopifyShippingLabelService $labelService,
        bool $confirmAdminChecked,
        PurchaseNotResolvableException $temporary,
    ): array {
        if (! $labelService->refusedConnection($e)) {
            throw $temporary;
        }

        return $this->requireAdminConfirmation(
            $confirmAdminChecked,
            'shopify_unreachable',
            'connection_refused',
            'Shopify refused the connection, so PolyBag cannot check whether a label exists. The app may have been uninstalled, or the store closed.',
        );
    }

    /**
     * @return array{shouldRepoint: bool, override: string, overrideReason: string}
     *
     * @throws PurchaseNotResolvableException
     */
    private function requireAdminConfirmation(
        bool $confirmAdminChecked,
        string $override,
        string $overrideReason,
        string $message,
    ): array {
        if (! $confirmAdminChecked) {
            throw PurchaseNotResolvableException::shopifyCannotBeVerifiedConfirmRequired($message);
        }

        return [
            'shouldRepoint' => false,
            'override' => $override,
            'overrideReason' => $overrideReason,
        ];
    }

    /**
     * @throws PurchaseNotResolvableException
     */
    private function record(ShippingOffer $offer, string $trackingNumber, User $user, ?string $note, string $outcome, bool $announce = true): Package
    {
        $trackingNumber = trim($trackingNumber);

        if ($trackingNumber === '') {
            throw PurchaseNotResolvableException::missingTrackingNumber();
        }

        $package = $offer->package;

        DB::transaction(function () use ($offer, $package, $trackingNumber, $user, $announce): void {
            $locked = $this->lockUnaccounted($offer);

            if ($locked->isBlindPurchase()) {
                throw PurchaseNotResolvableException::blindPurchaseCannotBeRecordedByHand();
            }

            if ($locked->postage_source === PostageSource::PostageDataSource && $locked->postage_data_source_id === null) {
                throw PurchaseNotResolvableException::connectionGone();
            }

            if ($package->fresh()?->status !== PackageStatus::Unshipped) {
                throw PurchaseNotResolvableException::packageAlreadyShipped();
            }

            // Read before the stamp below: for Amazon this is the shipment ID
            // the sale was confirmed under.
            $sourceReference = $locked->purchase_reference;

            $this->offerStore->recordPurchase($locked, $trackingNumber);

            $package->markShipped(new ShipResponse(
                success: true,
                trackingNumber: $trackingNumber,
                cost: $locked->price === null ? null : (float) $locked->price,
                carrier: $locked->carrier,
                service: $locked->service_name,
                // The day it was bought, where the location keeps its days.
                shipDate: CarbonImmutable::parse($locked->consumed_at)->setTimezone(Location::timezone())->startOfDay(),
                carrierAccountId: $locked->carrier_account_id,
                postageSource: $locked->postage_source,
                postageDataSourceId: $locked->postage_data_source_id,
                sourceLabelReference: $sourceReference,
                // What voiding and tracking an Amazon label read, as a sale that
                // replied would have recorded it.
                metadata: $locked->postageDataSource?->source_type === AmazonSource::class
                    ? AmazonBuyShippingAdapter::labelMetadata($locked, $sourceReference)
                    : [],
            ), $locked->postage_source, $user->id, $locked->carrier_service_id, $announce, $locked->declared_customs_terms, $locked->rate_quote_id, billableWeight: $locked->billable_weight === null ? null : (float) $locked->billable_weight);

            // A recorded purchase marks its quote selected, as the purchase
            // path's own recording does (`release-polish/03`).
            $this->rateQuoteLogger->markSelected($locked);
        });

        $this->audit($offer, $package, $outcome, $user, $note, ['tracking_number' => $trackingNumber]);

        return $package->refresh();
    }

    /**
     * A label recorded to be voided is released to the channel only when the
     * source refused the void, so the package really is shipped on it. Not
     * when the source voided it and PolyBag failed to record that: the package
     * still reads as shipped, but on a label that no longer exists, and it
     * stays held from export until someone records the void.
     */
    private function releaseIfVoidRefused(Package $package, LabelVoidResult $result): LabelVoidResult
    {
        if (! $result->voidedAtSource) {
            $package->releaseForExport();
        }

        return $result;
    }

    /**
     * Settle under the same per-package lock as a purchase and as asking the
     * source, so a purchase still in flight cannot be settled underneath it.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $settle
     * @return TResult
     *
     * @throws PurchaseNotResolvableException
     */
    private function underPurchaseLock(ShippingOffer $offer, callable $settle): mixed
    {
        $lock = PurchaseLock::for($offer->package);

        if (! $lock->get()) {
            throw PurchaseNotResolvableException::purchaseInProgress();
        }

        try {
            return $settle();
        } finally {
            $lock->release();
            InvalidateDashboardCache::invalidateAll();
        }
    }

    private function lockUnaccounted(ShippingOffer $offer): ShippingOffer
    {
        return ShippingOffer::query()
            ->whereKey($offer->id)
            ->unaccounted()
            ->lockForUpdate()
            ->first()
            ?? throw PurchaseNotResolvableException::alreadyResolved();
    }

    /**
     * @param  array<string, mixed>  $entered
     */
    private function audit(ShippingOffer $offer, Package $package, string $outcome, User $user, ?string $note, array $entered = []): void
    {
        AuditLog::record(
            AuditAction::PurchaseResolvedByHand,
            $package,
            newValues: ['outcome' => $outcome, ...$entered],
            metadata: array_filter([
                'offer' => $offer->public_id,
                'carrier' => $offer->carrier,
                'service' => $offer->service_name,
                'price' => $offer->price,
                'attempted_at' => $offer->consumed_at?->toIso8601String(),
                'note' => filled($note) ? $note : null,
            ], fn (mixed $value): bool => $value !== null),
            userId: $user->id,
        );
    }
}
