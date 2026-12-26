<?php

namespace App\Services;

use App\DataTransferObjects\ShipmentImport\ShopifyFulfillmentOrderIdentity;
use App\DataTransferObjects\Shipping\AddressData;
use App\DataTransferObjects\Shipping\ShipRequest;
use App\DataTransferObjects\Shipping\ShopifyFulfillmentInspection;
use App\DataTransferObjects\Shipping\ShopifyFulfillmentLookup;
use App\DataTransferObjects\Shipping\ShopifyPurchasedLabel;
use App\Enums\PostageSource;
use App\Exceptions\Carriers\ShopifyLabelPurchaseException;
use App\Exceptions\LabelNotRecoverableException;
use App\Exceptions\ShopifyAccessTokenException;
use App\Exceptions\ShopifyDeclaredWeightException;
use App\Http\Integrations\Shopify\Requests\GraphQL;
use App\Http\Integrations\Shopify\ShopifyConnector;
use App\Models\Carrier;
use App\Models\DataSource;
use App\Models\Package;
use App\Models\ShippingOffer;
use App\Services\Carriers\ShopifyAdapter;
use App\Services\PostageSources\OfferStore;
use App\Services\PostageSources\PostageSourceResolver;
use App\Services\ShipmentImport\Sources\ShopifySource;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Saloon\Exceptions\Request\RequestException;

/**
 * Buys shipping labels through Shopify Shipping.
 *
 * Shopify's 2026-07 Admin API exposes exactly one write operation for this —
 * `shippingLabelPurchase` — and no way to quote a rate first, read what a label
 * cost, or void one afterwards. The purchase is asynchronous: the mutation
 * enqueues a job and returns a result node that has to be polled until it
 * reaches PURCHASED or PURCHASE_FAILED.
 *
 * Credentials come from the Shopify `DataSource` the shipment was imported
 * from, which is also the only place a fulfillment order ID exists — labels
 * can't be bought for a shipment that didn't come from Shopify.
 */
class ShopifyShippingLabelService
{
    /**
     * Shopify's carrier codes for `preferredRateSelection`, and the carrier each
     * one means. FedEx is absent because Shopify refuses FedEx purchases through
     * this API.
     *
     * The names matter as much as the codes: `trackingInfo.company` on a
     * `ShippingLabel` returns the *code*, not a carrier name, so the carrier of
     * record has to be translated before anything tries to resolve it. USPS is
     * the trap — its code and its name are the same string, so a USPS label
     * resolves by coincidence and hides that the others do not.
     */
    public const CARRIER_NAMES = [
        'usps' => Carrier::USPS,
        'ups_shipping' => Carrier::UPS,
        'dhl_express' => 'DHL Express',
        'canada_post' => 'Canada Post',
    ];

    /**
     * Scopes `shippingLabelPurchase` needs, on top of the import scopes in
     * ShopifySource::REQUIRED_SCOPES. Deliberately kept separate:
     * a connection that only imports orders must not be blocked from
     * importing or syncing locations because it cannot buy postage.
     *
     * The staff user also needs the `buy_shipping_labels` permission, which is
     * not an OAuth scope and cannot be checked through the API.
     *
     * `read_products` is here for {@see DECLARED_ITEM_WEIGHT_QUERY}, which
     * traverses `lineItem.variant` to read what Shopify will declare in customs.
     * Imports now need it too, so it is also in
     * `ShopifySource::REQUIRED_SCOPES`; it stays
     * listed here because this list states what purchase needs on its own.
     * Nothing enforces this list as a gate; it reaches the connect-time scope
     * parameter, and the purchase path degrades rather than fails when the
     * scope is absent.
     */
    public const REQUIRED_SCOPES = ['write_orders', 'write_merchant_managed_fulfillment_orders', 'read_products'];

    public function __construct(
        private readonly PostageSourceResolver $postageSourceResolver,
        private readonly ShopifyGoodsFingerprint $goods,
        private readonly StoreWriteGuard $storeWrites,
        private readonly OfferStore $offerStore,
    ) {}

    /**
     * Re-reads a label already bought, so a purchase that succeeded at Shopify
     * but failed on our side can be recovered instead of bought twice.
     */
    private const SHIPPING_LABEL_QUERY = <<<'GRAPHQL'
        query ShopifyShippingLabel($id: ID!) {
          shippingLabel(id: $id) {
            id
            trackingInfo { company number url }
            shippingDocuments { documentType format url }
          }
        }
        GRAPHQL;

    private const PURCHASE_MUTATION = <<<'GRAPHQL'
        mutation PurchaseShippingLabel($input: ShippingLabelPurchaseInput!) {
          shippingLabelPurchase(shippingLabelPurchase: $input) {
            shippingLabelPurchaseResult {
              id status done
              errors { code message }
            }
            userErrors { field code message }
          }
        }
        GRAPHQL;

    private const PURCHASE_STATUS_QUERY = <<<'GRAPHQL'
        query ShippingLabelPurchaseStatus($id: ID!) {
          node(id: $id) {
            ... on ShippingLabelPurchaseResult {
              id status done
              errors { code message }
              shippingLabels {
                id
                trackingInfo { company number url }
                shippingDocuments { documentType format url }
              }
            }
          }
        }
        GRAPHQL;

    /**
     * Everything Shopify will tell us about a label after it was bought.
     *
     * Two questions, one read. Shopify has no "was this label voided" query,
     * so the void answer comes from the fulfillment the purchase created:
     * voiding a label in the admin moves it to a LABEL_VOIDED display status,
     * and cancelling the fulfillment outright sets its status to CANCELLED. The
     * same `displayStatus` carries the delivery lifecycle once the parcel moves,
     * which is the only tracking we are entitled to for postage bought on
     * Shopify's account (ADR-0002).
     *
     * `events` is the scan-level detail `displayStatus` summarizes. Shopify
     * writes movement events for the shipments it tracks itself — nine for one
     * test label in `shopify-shipping-carrier/17`, six of them IN_TRANSIT while
     * `displayStatus` stayed IN_TRANSIT — so they are read on every poll, not
     * only when the status moves. A fulfillment with more than fifty keeps its
     * first fifty; `displayStatus` still carries where it got to.
     */
    private const FULFILLMENT_FRAGMENT = <<<'GRAPHQL'
        fragment FulfillmentState on Fulfillment {
          id
          status
          displayStatus
          createdAt
          inTransitAt
          deliveredAt
          estimatedDeliveryAt
          trackingInfo { number company url }
          events(first: 50) {
            nodes {
              id
              status
              happenedAt
              message
              city
              province
              zip
              country
            }
          }
        }
        GRAPHQL;

    /**
     * Many fulfillment orders' fulfillments in one request
     * (`shopify-shipping-carrier/27`).
     *
     * Shopify prices `nodes(ids:)` by its shape, not by how many IDs it names:
     * 58 points requested for 1 ID or 250 on the development store
     * (2026-10-14), under the 1,000-point cap on one query, and 33 points
     * actually charged for 250 IDs returning 144 fulfillments, against a
     * 20,000-point bucket restoring 1,000 a second.
     */
    private const FULFILLMENT_STATES_QUERY = <<<'GRAPHQL'
        query ShopifyFulfillmentStates($ids: [ID!]!) {
          nodes(ids: $ids) {
            ... on FulfillmentOrder {
              id
              fulfillments(first: 20) {
                pageInfo { hasNextPage endCursor }
                nodes { ...FulfillmentState }
              }
            }
          }
        }
        GRAPHQL."\n".self::FULFILLMENT_FRAGMENT;

    /**
     * The rest of one fulfillment order's fulfillments, when the batch's first
     * page did not hold them all.
     */
    private const FULFILLMENT_STATES_PAGE_QUERY = <<<'GRAPHQL'
        query ShopifyFulfillmentStatesPage($id: ID!, $cursor: String) {
          fulfillmentOrder(id: $id) {
            fulfillments(first: 20, after: $cursor) {
              pageInfo { hasNextPage endCursor }
              nodes { ...FulfillmentState }
            }
          }
        }
        GRAPHQL."\n".self::FULFILLMENT_FRAGMENT;

    /** Bad token, frozen store, access withdrawn, store gone. */
    private const REFUSED_CONNECTION_STATUSES = [401, 402, 403, 404];

    /** `nodes(ids:)` takes at most 250 IDs, and its cost does not grow with them. */
    public const FULFILLMENT_LOOKUP_BATCH_SIZE = 250;

    /**
     * The order's fulfillment orders, for finding the one that replaced a
     * fulfillment order a void closed.
     *
     * `supportedActions` carries the whole filter: `CREATE_FULFILLMENT` is the
     * honest test of whether a label can still be bought against a fulfillment
     * order, and it is what separates the replacement from the husk the void
     * left behind. Status alone would not do it — a fulfillment order can be
     * open and still unfulfillable, on hold or assigned to a third-party
     * fulfillment service — and it does not need to, since a closed one carries
     * no supported actions at all.
     *
     * **There is no `includeClosed` here.** That argument belongs to the
     * query-root `fulfillmentOrders` connection, which the import uses;
     * `Order.fulfillmentOrders` takes `displayable`, `reverse` and `query` and
     * rejects `includeClosed` outright — *"Field 'fulfillmentOrders' doesn't
     * accept argument 'includeClosed'"*. Sending it made this whole query throw,
     * so every re-point after a void failed silently into
     * `ShopifyFulfillmentSynchronizer`'s warning branch and left the shipment
     * naming the dead fulfillment order. Closed fulfillment orders therefore
     * come back and are filtered here, which is where the real test always was.
     *
     * The line items come too, because fulfillable and at the right location is
     * not enough to make one a replacement: an order split at a single location
     * has siblings that pass both tests and are somebody else's goods.
     *
     * Fifty fulfillment orders rather than the import's twenty, because closed
     * ones now count toward the page and an order accumulates one on every
     * void. Neither connection is paginated, and **both** report whether they
     * were truncated: an order carrying more than fifty fulfillment orders, or
     * one of them more than forty line items, is far outside anything a void
     * has to be resolved against, and a partial page cannot be told apart from
     * a complete one by looking at it. `hasNextPage` is what stops it being
     * read as complete — a truncated page is no answer rather than a wrong one,
     * and the import, which does paginate, resolves it on the next run.
     */
    private const ORDER_FULFILLMENT_ORDERS_QUERY = <<<'GRAPHQL'
        query ShopifyOrderFulfillmentOrders($id: ID!) {
          order(id: $id) {
            id
            fulfillmentOrders(first: 50) {
              pageInfo { hasNextPage }
              nodes {
                id
                status
                supportedActions { action }
                assignedLocation { location { id } }
                lineItems(first: 40) {
                  pageInfo { hasNextPage }
                  nodes {
                    sku remainingQuantity requiresShipping
                    variant { id }
                  }
                }
              }
            }
          }
        }
        GRAPHQL;

    /**
     * The weight Shopify will put on the customs form, item by item — asked for
     * twice, because the better answer is the one that can be refused.
     *
     * `inventoryItem.measurement.weight` is the live catalog value and the
     * one preferred. `FulfillmentOrderLineItem.weight`, which the import
     * already reads, is a snapshot taken when the order was placed. The two
     * normally agree, and the difference is the whole point: the declaration is
     * built at purchase time from the catalog, so a merchant who corrects a
     * product weight in response to a refusal has to be able to retry
     * successfully, and the snapshot alone would keep refusing.
     *
     * **The live value carries a scope the snapshot does not.** Reaching it
     * traverses `lineItem.variant`, which Shopify gates behind `read_products`
     * — see {@see REQUIRED_SCOPES}. Imports refuse to run without that scope,
     * but a connection used only for postage may not have granted it, and
     * asking for it alone would turn a missing scope into a failed purchase on
     * every international label. Both fields ride on one request precisely so the
     * snapshot survives a denied traversal: the check degrades to order-time
     * weights instead of disappearing, and {@see declaredItemWeight()} treats
     * the errors as advisory rather than fatal.
     *
     * Forty line items, matching the import's proven page size, and
     * `hasNextPage` is reported so a truncated page can be treated as no answer
     * rather than as a smaller sum — under-counting here would let through
     * exactly the purchase this exists to withhold.
     */
    private const DECLARED_ITEM_WEIGHT_QUERY = <<<'GRAPHQL'
        query ShopifyDeclaredItemWeight($id: ID!) {
          fulfillmentOrder(id: $id) {
            id
            lineItems(first: 40) {
              pageInfo { hasNextPage }
              nodes {
                remainingQuantity
                weight { value unit }
                lineItem {
                  variant {
                    inventoryItem {
                      measurement { weight { value unit } }
                    }
                  }
                }
              }
            }
          }
        }
        GRAPHQL;

    /**
     * How far below Shopify's declared weight a scale reading may fall before
     * it stops being measurement and starts being a data defect, in pounds.
     *
     * Physically a packed box outweighs its contents, so any shortfall at all
     * is somebody being imprecise. Within 0.1 lb — 1.6 oz — that somebody is
     * the scale: the reading is rounded to two decimals, scales resolve to
     * tenths of an ounce at best and twentieths of a pound at worst, and the
     * carrier rounds up to the next ounce regardless, so declaring the sum
     * instead of the reading costs nothing and says nothing meaningfully
     * untrue. A wider gap than that is not the scale being imprecise, it is the
     * catalog describing goods that are not in the box, and no amount of
     * arithmetic here makes that true.
     */
    public const DECLARED_WEIGHT_TOLERANCE = 0.1;

    /**
     * Keys stored inside {@see ShippingOffer::$purchase_context} while a
     * Shopify purchase is in flight or awaiting label download.
     */
    public const PURCHASE_RESULT_ID_KEY = 'shopify_purchase_result_id';

    /**
     * The fulfillment order a purchase attempt was made against. Kept before
     * the mutation leaves because a void closes it and the next import moves
     * the shipment to its replacement, while any fulfillment stays on this one.
     */
    public const FULFILLMENT_ORDER_ID_KEY = 'shopify_fulfillment_order_id';

    public const LABEL_DOCUMENT_URL_KEY = 'shopify_label_document_url';

    public const CUSTOMS_FORM_URL_KEY = 'shopify_customs_form_url';

    /**
     * How far this server's clock may run ahead of Shopify's before a
     * fulfillment made after a purchase attempt would read as older than it.
     */
    private const CLOCK_SKEW_MINUTES = 5;

    /** Fulfillment states that mean the label PolyBag holds is no longer live. */
    private const VOIDED_STATES = ['LABEL_VOIDED', 'CANCELED', 'CANCELLED'];

    /**
     * Buy a label for the package's Shopify fulfillment order.
     *
     * Recovery of an earlier unanswered, in-flight, or unrecorded purchase runs
     * through {@see ShopifyAdapter::recoverPurchase()} before a new purchase is
     * attempted; this method issues a single new purchase mutation and stamps
     * progress onto `$offer` as Shopify answers.
     *
     * @param  string|null  $carrierCode  Shopify carrier code, or null to let Shopify choose the rate
     * @param  string|null  $serviceCode  Carrier-defined service code, required when $carrierCode is given
     *
     * @throws ShopifyLabelPurchaseException
     * @throws ShopifyDeclaredWeightException
     */
    public function purchase(
        Package $package,
        ShipRequest $request,
        ?string $carrierCode = null,
        ?string $serviceCode = null,
        ?ShippingOffer $offer = null,
    ): ShopifyPurchasedLabel {
        $dataSource = $this->dataSourceFor($package);

        if (! $dataSource) {
            throw new ShopifyLabelPurchaseException(
                'This shipment did not come from an active Shopify connection, so no Shopify Shipping label can be bought for it.'
            );
        }

        $fulfillmentOrderId = $this->fulfillmentOrderId($package);

        if (! $fulfillmentOrderId) {
            throw new ShopifyLabelPurchaseException(
                'This shipment has no Shopify fulfillment order ID, so no Shopify Shipping label can be bought for it.'
            );
        }

        // Rating already withholds the offer, and the purchase re-derives it,
        // so this is the last word rather than the first: nothing reaches the
        // mutation below for a live store in Demo, whoever sent it
        // (`live-store-demo/02`).
        if (! $this->storeWrites->allowsWritesTo($dataSource)) {
            throw new ShopifyLabelPurchaseException(ShopifyAdapter::DEMO_LIVE_STORE_MESSAGE);
        }

        // The offer is already claimed, and an unsettled one blocks every
        // carrier. Whatever fails before the mutation is sent bought nothing,
        // so it settles the offer.
        try {
            $connector = $this->connectorFor($dataSource);

            // Fetches the access token now, not while sending the mutation,
            // where failing to get one would read as an unanswered purchase.
            $connector->headers();

            $totalWeight = $this->totalWeightFor($package, $request, $connector, $fulfillmentOrderId);
            $input = $this->buildPurchaseInput($fulfillmentOrderId, $request, $carrierCode, $serviceCode, $dataSource, $totalWeight);
        } catch (\Throwable $e) {
            if ($offer !== null) {
                $this->offerStore->recordFailure($offer, $e->getMessage());
            }

            throw $e;
        }

        // Sent once. The connector retries a failed request, and this one
        // has no idempotency key: a retry after a lost reply is a second
        // purchase. USPS and UPS purchases are sent once for the same reason.
        $mutation = new GraphQL(self::PURCHASE_MUTATION, ['input' => $input]);
        $mutation->tries = 1;

        // Keep which fulfillment order this attempt targeted before it leaves,
        // so unanswered-attempt recovery and by-hand clearing still ask the
        // right one if an import later moves or clears the shipment's ID.
        if ($offer !== null) {
            $this->offerStore->updatePurchaseContext($offer, [
                self::FULFILLMENT_ORDER_ID_KEY => $fulfillmentOrderId,
            ]);
        }

        try {
            // Sent once, a failed reply comes back rather than thrown.
            $json = $connector->send($mutation)->throw()->json();
        } catch (RequestException $e) {
            // A 4xx is Shopify refusing the request before running it. A
            // timeout (408) or a 5xx may have run it, so the offer stays
            // unresolved for recovery / by-hand resolution.
            if ($offer !== null && $e->getResponse()->clientError() && $e->getResponse()->status() !== 408) {
                $this->offerStore->recordFailure($offer, $e->getMessage());
            }

            throw $e;
        }

        // A reply that says nothing was started settles the attempt. An
        // internal error or timeout is not that reply: Shopify may have
        // started before failing.
        $this->assertNoGraphQLErrors($json, purchaseMayExist: ! $this->refusedBeforeRunning($json));

        $payload = $json['data']['shippingLabelPurchase'] ?? [];

        if (! empty($payload['userErrors'])) {
            throw new ShopifyLabelPurchaseException($this->describeErrors($payload['userErrors']));
        }

        $result = $payload['shippingLabelPurchaseResult'] ?? null;
        $resultId = $result['id'] ?? null;

        if (! $resultId) {
            throw new ShopifyLabelPurchaseException(
                'Shopify accepted the label purchase but returned no result to track it with.',
                purchaseMayExist: true,
            );
        }

        // Persist before the first poll: from here on Shopify owns a purchase we
        // would otherwise have no way to find again.
        if ($offer !== null) {
            $this->rememberPurchaseResult($offer, (string) $resultId, $fulfillmentOrderId);
        }

        return $this->awaitLabel($connector, (string) $resultId, $result, $offer)
            ?? throw new ShopifyLabelPurchaseException(
                'Shopify reported the label as purchased but returned no label.',
                purchaseMayExist: true,
            );
    }

    /**
     * Resume polling an accepted purchase whose result ID was recorded on an
     * earlier attempt. Returns null when the purchase finished but the label
     * was already voided in the Shopify admin.
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function resumePurchase(
        DataSource $dataSource,
        string $resultId,
        ShippingOffer $offer,
        ?Package $package = null,
    ): ?ShopifyPurchasedLabel {
        logger()->info('Resuming a Shopify label purchase left in flight', [
            'package_id' => $offer->package_id,
            'offer' => $offer->public_id,
            'purchase_result_id' => $resultId,
        ]);

        return $this->awaitLabel(
            $this->connectorFor($dataSource),
            $resultId,
            null,
            $offer,
            checkVoided: $package !== null,
            dataSource: $dataSource,
            package: $package,
        );
    }

    /**
     * Where Shopify says an accepted purchase stands, read once without
     * waiting for it, or null when Shopify no longer returns it.
     *
     * @return array<string, mixed>|null
     *
     * @throws ShopifyLabelPurchaseException when Shopify cannot say
     */
    public function purchaseResult(DataSource $dataSource, string $resultId): ?array
    {
        $json = $this->connectorFor($dataSource)
            ->send(new GraphQL(self::PURCHASE_STATUS_QUERY, ['id' => $resultId]))
            ->json();

        $this->assertNoGraphQLErrors($json, purchaseMayExist: true);

        return $json['data']['node'] ?? null;
    }

    /**
     * Re-read a label an earlier attempt already bought, so a failed download
     * or save is recovered rather than bought twice. Returns null when the
     * label was already voided in the Shopify admin.
     *
     * @throws LabelNotRecoverableException when Shopify no longer returns the label
     * @throws ShopifyLabelPurchaseException on a transient error or failed download
     */
    public function recoverPurchasedLabel(
        DataSource $dataSource,
        string $labelId,
        ?Package $package = null,
        ?ShippingOffer $offer = null,
    ): ?ShopifyPurchasedLabel {
        logger()->info('Recovering a Shopify label bought by an earlier attempt', [
            'package_id' => $package?->id,
            'shipping_label_id' => $labelId,
        ]);

        $json = $this->connectorFor($dataSource)
            ->send(new GraphQL(self::SHIPPING_LABEL_QUERY, ['id' => $labelId]))
            ->json();

        $this->assertNoGraphQLErrors($json, purchaseMayExist: true);

        $label = $json['data']['shippingLabel'] ?? null;

        if (! $label) {
            // Never fall through to a fresh purchase here. We know a label was
            // bought; buying another would charge the shop twice for one parcel.
            throw new LabelNotRecoverableException(
                "A Shopify label ({$labelId}) was already bought for this package but can no longer be read. "
                .'Check the order in the Shopify admin.'
            );
        }

        if ($offer !== null
            && $package !== null
            && $this->isRecoveredLabelVoided($dataSource, $offer, $package, $label['trackingInfo']['number'] ?? null)) {
            return null;
        }

        return $this->buildLabelFromNode($label);
    }

    /**
     * Whether a label recovered from Shopify was voided in the Shopify admin
     * before PolyBag saved it (`shopify-shipping-carrier/28`).
     *
     * Checks the fulfillment order the purchase targeted (kept under
     * {@see FULFILLMENT_ORDER_ID_KEY}), not the shipment's current one, because
     * a void closes it and an import may already have moved the shipment onto
     * its replacement. Throws when Shopify cannot say, so recovery does not
     * ship a parcel on a label whose liveness could not be confirmed.
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function isRecoveredLabelVoided(
        DataSource $dataSource,
        ShippingOffer $offer,
        Package $package,
        ?string $trackingNumber,
    ): bool {
        $fulfillmentOrderId = $this->fulfillmentOrderIdForOffer($offer, $package);

        if ($fulfillmentOrderId === null || blank($trackingNumber)) {
            return false;
        }

        $lookup = $this->lookUpFulfillments($dataSource, [$fulfillmentOrderId]);

        if (isset($lookup->failures[$fulfillmentOrderId])) {
            throw new ShopifyLabelPurchaseException(
                $lookup->failures[$fulfillmentOrderId],
                purchaseMayExist: true,
            );
        }

        if (! array_key_exists($fulfillmentOrderId, $lookup->fulfillments)) {
            throw new ShopifyLabelPurchaseException(
                'Shopify did not return the fulfillment order.',
                purchaseMayExist: true,
            );
        }

        $fulfillment = $this->fulfillmentMatching($lookup->fulfillments[$fulfillmentOrderId], $trackingNumber);

        return $this->isVoided($fulfillment);
    }

    /**
     * The active Shopify connection that an offer was attempted on, or null
     * when the connection is gone or inactive. Never falls back to another
     * connection (`ADR-0002`).
     */
    public function dataSourceForOffer(ShippingOffer $offer): ?DataSource
    {
        $offer->loadMissing('postageDataSource');

        $source = $offer->postageDataSource;

        return ($source && $source->active && $source->source_type === ShopifySource::class)
            ? $source
            : null;
    }

    /**
     * Whether Shopify refused the connection itself, so asking again will not
     * help: the app was uninstalled, or the store is closed or frozen. A
     * timeout, a rate limit or a server error may pass and is not a refusal.
     *
     * The token endpoint answers a missing app with a 400, which on the API
     * itself would mean a bad request instead.
     */
    public function refusedConnection(\Throwable $e): bool
    {
        if ($e instanceof ShopifyAccessTokenException) {
            return in_array($e->status, [400, ...self::REFUSED_CONNECTION_STATUSES], true);
        }

        return $e instanceof RequestException
            && in_array($e->getResponse()->status(), self::REFUSED_CONNECTION_STATUSES, true);
    }

    private function connectorFor(DataSource $dataSource): ShopifyConnector
    {
        return ShopifyConnector::fromSettings(
            array_merge($dataSource->settings ?? [], $dataSource->secret_settings ?? [])
        );
    }

    /**
     * The fulfillment Shopify holds for this package's label, or null when
     * there is no answer to be had.
     *
     * Null covers three different unknowns deliberately: a shipment that never
     * came from Shopify, a fulfillment order Shopify no longer returns (deleted,
     * or moved to another location), and — the one that matters — an order
     * fulfilled in several shipments, whose other fulfillments belong to other
     * packages. Reading one of those as ours would un-ship a parcel in transit
     * or record another package's delivery against this one, so every caller
     * treats null as "don't know", never as a state.
     *
     * @return array<string, mixed>|null
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function fulfillmentFor(Package $package): ?array
    {
        $dataSource = $this->postageSourceFor($package);
        $fulfillmentOrderId = $this->fulfillmentOrderId($package);

        if (! $dataSource || ! $fulfillmentOrderId || ! $package->tracking_number) {
            return null;
        }

        $lookup = $this->lookUpFulfillments($dataSource, [$fulfillmentOrderId]);

        if (isset($lookup->failures[$fulfillmentOrderId])) {
            throw new ShopifyLabelPurchaseException($lookup->failures[$fulfillmentOrderId]);
        }

        return $this->fulfillmentMatching($lookup->fulfillments[$fulfillmentOrderId] ?? null, $package->tracking_number);
    }

    /**
     * Every fulfillment of each of these fulfillment orders, many to a request.
     *
     * A whole request that fails throws, since it answers nothing. A fulfillment
     * order whose later pages fail is reported in the lookup's failures instead,
     * so the others in the batch still get their answer.
     *
     * @param  list<string>  $fulfillmentOrderIds  at most {@see FULFILLMENT_LOOKUP_BATCH_SIZE}
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function lookUpFulfillments(DataSource $dataSource, array $fulfillmentOrderIds): ShopifyFulfillmentLookup
    {
        $connector = ShopifyConnector::fromSettings(
            array_merge($dataSource->settings ?? [], $dataSource->secret_settings ?? [])
        );

        $json = $connector->send(new GraphQL(self::FULFILLMENT_STATES_QUERY, ['ids' => $fulfillmentOrderIds]))->json();

        $this->assertNoGraphQLErrors($json);

        $nodes = $json['data']['nodes'] ?? null;

        if (! is_array($nodes)) {
            throw new ShopifyLabelPurchaseException('Shopify returned no fulfillment orders.');
        }

        $fulfillments = [];
        $failures = [];

        // A deleted fulfillment order comes back null, and one that is not a
        // fulfillment order comes back without an ID: either is no answer.
        foreach ($nodes as $node) {
            $id = is_array($node) ? (string) ($node['id'] ?? '') : '';

            if ($id === '' || ! is_array($node['fulfillments'] ?? null)) {
                continue;
            }

            try {
                $fulfillments[$id] = $this->allFulfillments($connector, $id, $node['fulfillments']);
            } catch (\Exception $e) {
                $failures[$id] = $e->getMessage();
            }
        }

        return new ShopifyFulfillmentLookup($fulfillments, $failures);
    }

    /**
     * The fulfillment among these that carries this tracking number, or null.
     *
     * Matched on the number because an order fulfilled in several shipments
     * carries other packages' fulfillments too, and none of them answer for
     * this one.
     *
     * @param  list<array<string, mixed>>|null  $fulfillments
     * @return array<string, mixed>|null
     */
    public function fulfillmentMatching(?array $fulfillments, ?string $trackingNumber): ?array
    {
        if ($fulfillments === null || ! filled($trackingNumber)) {
            return null;
        }

        return collect($fulfillments)->first(
            fn (array $fulfillment): bool => ($fulfillment['trackingInfo'][0]['number'] ?? null) === $trackingNumber
        );
    }

    /**
     * One fulfillment order's fulfillments, fetching the pages after the first.
     *
     * Without them a package whose fulfillment is the twenty-first on its order
     * would never be found, and so never tracked nor seen voided.
     *
     * @param  array<string, mixed>  $connection  the first page
     * @return list<array<string, mixed>>
     *
     * @throws ShopifyLabelPurchaseException
     */
    private function allFulfillments(ShopifyConnector $connector, string $fulfillmentOrderId, array $connection): array
    {
        $fulfillments = array_values(array_filter($connection['nodes'] ?? [], 'is_array'));
        $cursor = ($connection['pageInfo']['hasNextPage'] ?? false) ? ($connection['pageInfo']['endCursor'] ?? null) : null;

        while ($cursor !== null) {
            $json = $connector->send(new GraphQL(self::FULFILLMENT_STATES_PAGE_QUERY, ['id' => $fulfillmentOrderId, 'cursor' => $cursor]))->json();

            $this->assertNoGraphQLErrors($json);

            $connection = $json['data']['fulfillmentOrder']['fulfillments'] ?? null;

            if (! is_array($connection)) {
                throw new ShopifyLabelPurchaseException('Shopify returned no fulfillments.');
            }

            array_push($fulfillments, ...array_values(array_filter($connection['nodes'] ?? [], 'is_array')));
            $cursor = ($connection['pageInfo']['hasNextPage'] ?? false) ? ($connection['pageInfo']['endCursor'] ?? null) : null;
        }

        return $fulfillments;
    }

    /**
     * Whether the label PolyBag holds for this package has been voided or
     * cancelled on Shopify's side.
     *
     * Returns false whenever the answer can't be established, so that an
     * ambiguous reply never un-ships a package that is genuinely in transit.
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function isVoidedInShopify(Package $package): bool
    {
        return $this->isVoided($this->fulfillmentFor($package));
    }

    /**
     * Whether an already-fetched fulfillment reports the label as gone.
     *
     * Takes the fulfillment rather than the package so one poll can answer both
     * "was it voided?" and "how far along is it?" — LABEL_VOIDED is the signal
     * for the first and disqualifies the second.
     *
     * @param  array<string, mixed>|null  $fulfillment
     */
    public function isVoided(?array $fulfillment): bool
    {
        if ($fulfillment === null) {
            return false;
        }

        return in_array($fulfillment['displayStatus'] ?? '', self::VOIDED_STATES, true)
            || in_array($fulfillment['status'] ?? '', self::VOIDED_STATES, true);
    }

    /**
     * The fulfillment orders this package's order could still have a label
     * bought against, at the location the shipment was imported for, each with
     * the goods it is for.
     *
     * Exists because a void does not reopen anything. Shopify closes the
     * fulfillment order the voided label was bought against permanently and
     * creates a replacement for the same line items, and there is no edge
     * saying which replaced which — the order's own list of what is still
     * fulfillable is the only way to find it.
     *
     * Deliberately stops at "could": which of these is *this shipment's* work
     * is a question about the goods, and the caller answers it against what the
     * shipment records. Returning identities rather than IDs is what makes that
     * possible without a second request.
     *
     * `null` is "cannot ask" — not a Shopify shipment, no stored order, an order
     * Shopify no longer returns, or one with more fulfillment orders than the
     * query asked for — and must never be read as "none", per the same
     * discipline {@see fulfillmentFor()} keeps. An empty list is a real answer:
     * nothing on this order is fulfillable here any more.
     *
     * @return list<ShopifyFulfillmentOrderIdentity>|null
     *
     * @throws ShopifyLabelPurchaseException
     */
    public function fulfillableFulfillmentOrders(Package $package): ?array
    {
        $dataSource = $this->postageSourceFor($package);

        $package->loadMissing('shipment');
        $orderId = $package->shipment?->metadata['shopify_order_id'] ?? null;
        $locationId = $package->shipment?->metadata['shopify_location_id'] ?? null;

        if (! $dataSource || blank($orderId)) {
            return null;
        }

        $connector = ShopifyConnector::fromSettings(
            array_merge($dataSource->settings ?? [], $dataSource->secret_settings ?? [])
        );

        $json = $connector->send(
            new GraphQL(self::ORDER_FULFILLMENT_ORDERS_QUERY, ['id' => (string) $orderId])
        )->json();

        $this->assertNoGraphQLErrors($json);

        $order = $json['data']['order'] ?? null;

        if ($order === null) {
            return null;
        }

        // A page that did not hold the whole order is not a shorter answer, it
        // is no answer: the replacement may be on the next one, and so may a
        // second candidate that would have made this ambiguous.
        if (data_get($order, 'fulfillmentOrders.pageInfo.hasNextPage', false)) {
            return null;
        }

        return collect($order['fulfillmentOrders']['nodes'] ?? [])
            ->filter(fn (array $node): bool => collect($node['supportedActions'] ?? [])->contains(
                fn (mixed $action): bool => is_array($action) && ($action['action'] ?? null) === 'CREATE_FULFILLMENT',
            ))
            // A fulfillment order assigned somewhere else is somebody else's
            // work, however fulfillable it is: this package is at the location
            // the shipment was imported for.
            ->when(
                filled($locationId),
                fn (Collection $nodes): Collection => $nodes->filter(
                    fn (array $node): bool => data_get($node, 'assignedLocation.location.id') === $locationId,
                ),
            )
            ->map(fn (array $node): ShopifyFulfillmentOrderIdentity => new ShopifyFulfillmentOrderIdentity(
                fulfillmentOrderId: (string) $node['id'],
                orderId: (string) $orderId,
                locationId: data_get($node, 'assignedLocation.location.id'),
                goodsFingerprint: $this->goodsFor($node),
            ))
            ->values()
            ->all();
    }

    /**
     * The goods a fulfillment order node is for, or null when they cannot be
     * read in full — a line-item page that did not fit is evidence of nothing.
     *
     * @param  array<string, mixed>  $node
     */
    private function goodsFor(array $node): ?string
    {
        if (data_get($node, 'lineItems.pageInfo.hasNextPage', false)) {
            return null;
        }

        return $this->goods->forLineItems(data_get($node, 'lineItems.nodes', []), 'remainingQuantity');
    }

    /**
     * The Shopify data source that bought this package's postage.
     *
     * Once a package records channel postage, this is the recorded source or it
     * is nothing. There is deliberately no fallback to the shipment's import
     * source: those are the same record at purchase time, but a shipment can be
     * re-pointed afterwards, and reading a label bought on source A through
     * source B's credentials is exactly the drift the provenance column exists
     * to prevent. Answering "don't know" costs one skipped poll; answering with
     * the wrong shop's fulfillments could un-ship a parcel in transit.
     *
     * An inactive or non-Shopify recorded source is likewise no answer rather
     * than a reason to look elsewhere.
     *
     * Before a package ships there is no provenance to honor, so the purchase
     * path still resolves through the shipment's import source — which is where
     * the fulfillment order it will buy against lives.
     */
    public function postageSourceFor(Package $package): ?DataSource
    {
        if ($package->postage_source !== PostageSource::PostageDataSource) {
            return $this->dataSourceFor($package);
        }

        $package->loadMissing('postageDataSource');

        $source = $package->postageDataSource;

        return ($source && $source->active && $source->source_type === ShopifySource::class)
            ? $source
            : null;
    }

    /**
     * The active Shopify data source a package's shipment was imported from.
     *
     * The binding itself is not Shopify's rule but the general one for channel
     * postage — ADR-0002 decision 9 — so it is asked of `PostageSourceResolver`
     * rather than reimplemented here. All that remains particular to this
     * service is that a source of another driver is no answer: an Amazon
     * account sells postage too, and cannot sell it through this mutation.
     */
    public function dataSourceFor(Package $package): ?DataSource
    {
        $source = $this->postageSourceResolver->channelSourceFor($package);

        return $source?->source_type === ShopifySource::class ? $source : null;
    }

    public function fulfillmentOrderId(Package $package): ?string
    {
        $package->loadMissing('shipment');

        $id = $package->shipment?->metadata['shopify_fulfillment_order_id'] ?? null;

        return filled($id) ? (string) $id : null;
    }

    /**
     * The fulfillment order an earlier offer targeted, falling back to the
     * shipment's current ID for offers created before the ID was stored.
     */
    public function fulfillmentOrderIdForOffer(ShippingOffer $offer, Package $package): ?string
    {
        $recorded = $offer->purchase_context[self::FULFILLMENT_ORDER_ID_KEY] ?? null;

        return filled($recorded) ? (string) $recorded : $this->fulfillmentOrderId($package);
    }

    /**
     * Whether a package can have a Shopify Shipping label bought for it at all.
     */
    public function canPurchaseFor(Package $package): bool
    {
        return $this->dataSourceFor($package) !== null && $this->fulfillmentOrderId($package) !== null;
    }

    /**
     * The total weight to buy this label at, having reconciled the scale
     * against what Shopify will declare in customs.
     *
     * Shopify requires `totalWeight` to be at least the sum of the item weights
     * on its own customs declaration, and reports a violation as
     * `UNKNOWN_ERROR` after the purchase has been enqueued — which also closes
     * the fulfillment order and forces a repoint (issue `18`). So the
     * comparison happens here, before the mutation, where a refusal costs
     * nothing.
     *
     * Three outcomes, and only the middle one changes what is sent:
     *
     * - the box weighs at least as much as the goods, which is the normal case
     *   and the physically expected one — send the scale reading;
     * - it falls short by no more than {@see DECLARED_WEIGHT_TOLERANCE} — send
     *   the declared sum, because the disagreement is measurement rather than
     *   data, and Shopify will not take the reading;
     * - it falls short by more than that — refuse, unless the operator has
     *   already been shown both numbers and asked for the attempt anyway, in
     *   which case the reading is sent unchanged and Shopify is left to say no.
     *
     * Domestic purchases never get here: no customs declaration means no item
     * weights to contradict, which is why this went unseen until the first
     * international label.
     *
     * @throws ShopifyDeclaredWeightException
     */
    private function totalWeightFor(
        Package $package,
        ShipRequest $request,
        ShopifyConnector $connector,
        string $fulfillmentOrderId,
    ): float {
        $scaleWeight = round($request->packageData->weight, 2);

        if (! $request->toAddress->requiresCustomsDeclaration()) {
            return $scaleWeight;
        }

        $declared = $this->declaredItemWeight($connector, $fulfillmentOrderId);

        if ($declared === null || $declared <= $scaleWeight) {
            return $scaleWeight;
        }

        if ($declared - $scaleWeight <= self::DECLARED_WEIGHT_TOLERANCE) {
            // Rounded up, never to nearest: the two decimals Shopify is sent
            // have to stay at or above the sum they are standing in for, and a
            // sum reached through a unit conversion lands just under it as
            // often as just over.
            $nudged = ceil(round($declared * 100, 6)) / 100;

            logger()->info('Buying a Shopify label at its declared item weight rather than the scale reading', [
                'package_id' => $package->id,
                'scale_weight' => $scaleWeight,
                'declared_weight' => $nudged,
            ]);

            return $nudged;
        }

        if (! $request->overrideDeclaredWeight) {
            throw new ShopifyDeclaredWeightException($declared, $scaleWeight);
        }

        logger()->warning('Attempting a Shopify purchase below its declared item weight at the operator\'s request', [
            'package_id' => $package->id,
            'scale_weight' => $scaleWeight,
            'declared_weight' => $declared,
        ]);

        return $scaleWeight;
    }

    /**
     * What Shopify's catalog says this fulfillment order's goods weigh, in
     * pounds, or null when that cannot be established.
     *
     * Null is "cannot ask", never "nothing" — a fulfillment order Shopify no
     * longer returns, or a line-item page that did not fit — and the caller
     * proceeds on it rather than withholding, keeping the same discipline
     * {@see fulfillableFulfillmentOrders()} does. Refusing a purchase on the
     * strength of an unread page would ground shipments over a paging limit.
     *
     * **Alone among this class's reads, this one does not throw on a GraphQL
     * error.** Every other query here is load-bearing: without it there is no
     * label, or no way to find one already bought. This one is advisory — it
     * decides whether to *withhold* a purchase — so a failure to read it must
     * cost at most the check itself. Throwing would turn a missing
     * `read_products` grant, or a throttle, into a failed purchase on every
     * international label: worse than the defect the check exists to prevent,
     * and failing in the same place, after the box is taped shut. Errors are
     * logged and whatever data came back is used, which for a denied
     * `lineItem.variant` traversal is still the order-time snapshot.
     *
     * Per line item the live catalog weight is preferred and the snapshot is
     * the fallback. A line item with neither contributes nothing, which is what
     * Shopify itself declares for it.
     */
    private function declaredItemWeight(ShopifyConnector $connector, string $fulfillmentOrderId): ?float
    {
        $json = $connector->send(
            new GraphQL(self::DECLARED_ITEM_WEIGHT_QUERY, ['id' => $fulfillmentOrderId])
        )->json();

        if (! empty($json['errors'])) {
            logger()->warning('Shopify would not fully report what it will declare in customs', [
                'fulfillment_order_id' => $fulfillmentOrderId,
                'errors' => $json['errors'],
                'hint' => 'Reading the live catalog weight needs the read_products scope; '
                    .'without it the order-time snapshot is used instead.',
            ]);
        }

        $lineItems = $json['data']['fulfillmentOrder']['lineItems'] ?? null;

        if ($lineItems === null || data_get($lineItems, 'pageInfo.hasNextPage', false)) {
            return null;
        }

        return collect($lineItems['nodes'] ?? [])->sum(function (array $node): float {
            $live = ShopifySource::poundsFrom(
                data_get($node, 'lineItem.variant.inventoryItem.measurement.weight')
            );

            $unitWeight = $live ?? ShopifySource::poundsFrom($node['weight'] ?? null);

            return ($unitWeight ?? 0.0) * (int) ($node['remainingQuantity'] ?? 0);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPurchaseInput(
        string $fulfillmentOrderId,
        ShipRequest $request,
        ?string $carrierCode,
        ?string $serviceCode,
        DataSource $dataSource,
        ?float $totalWeight = null,
    ): array {
        $package = $request->packageData;
        $totalWeight ??= round($package->weight, 2);

        // Shopify rejects a shipping date in the past, and a date-only ship date
        // resolves to midnight — which is already past by the time packing starts.
        $shipDate = $request->shipDate?->toDateTime();
        $shippingDatetime = ($shipDate && $shipDate > now())
            ? $request->shipDate->toIso8601String()
            : now()->addMinutes(5)->toIso8601String();

        $input = [
            'fulfillmentOrderId' => $fulfillmentOrderId,
            'shippingDatetime' => $shippingDatetime,
            'notifyCustomer' => (bool) ($dataSource->settings['notify_customer'] ?? false),
            'packageInfo' => [
                'customPackage' => [
                    'dimensions' => [
                        'length' => round($package->length, 2),
                        'width' => round($package->width, 2),
                        'height' => round($package->height, 2),
                        'unit' => 'INCHES',
                    ],
                    // PolyBag weighs the packed box, so the empty-package weight
                    // Shopify would otherwise add is already included in the total.
                    'weight' => ['value' => 0.0, 'unit' => 'POUNDS'],
                    'type' => 'BOX',
                ],
            ],
            'totalWeight' => ['value' => $totalWeight, 'unit' => 'POUNDS'],
            'originAddress' => $this->mailingAddress($request->fromAddress),
        ];

        if ($carrierCode !== null && $serviceCode !== null) {
            $input['preferredRateSelection'] = [
                'carrierCode' => $carrierCode,
                'serviceCode' => $serviceCode,
            ];
        }

        return $input;
    }

    /**
     * @return array<string, string>
     */
    private function mailingAddress(AddressData $address): array
    {
        return array_filter([
            'firstName' => $address->firstName,
            'lastName' => $address->lastName,
            'company' => $address->company,
            'address1' => $address->streetAddress,
            'address2' => $address->streetAddress2,
            'city' => $address->city,
            'provinceCode' => $address->stateOrProvince,
            'zip' => $address->postalCode,
            'countryCode' => $address->country,
            'phone' => $address->phone,
        ], fn (?string $value): bool => filled($value));
    }

    /**
     * Poll the purchase result until Shopify finishes buying the label.
     *
     * @param  array<string, mixed>|null  $initialResult
     *
     * @throws ShopifyLabelPurchaseException
     */
    private function awaitLabel(
        ShopifyConnector $connector,
        string $resultId,
        ?array $initialResult,
        ?ShippingOffer $offer,
        bool $checkVoided = false,
        ?DataSource $dataSource = null,
        ?Package $package = null,
    ): ?ShopifyPurchasedLabel {
        $attempts = (int) config('services.shopify.label_poll_attempts', 20);
        $intervalMs = (int) config('services.shopify.label_poll_interval_ms', 1500);

        $result = $initialResult;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $status = $result['status'] ?? null;

            if ($status === 'PURCHASE_FAILED') {
                // Terminal: no label was bought, so the caller settles the
                // offer as declined and the package is free to buy again.
                throw new ShopifyLabelPurchaseException(
                    empty($result['errors'])
                        ? 'Shopify could not buy the label and gave no reason.'
                        : $this->describeErrors($result['errors']),
                    purchaseMayExist: false,
                );
            }

            // The mutation's own result never carries labels, so a PURCHASED
            // status is only actionable once a polled result brings them along.
            if ($status === 'PURCHASED' && isset($result['shippingLabels'])) {
                return $this->buildLabel($result, $offer, $checkVoided, $dataSource, $package);
            }

            if ($attempt > 0) {
                usleep($intervalMs * 1000);
            }

            $json = $connector->send(new GraphQL(self::PURCHASE_STATUS_QUERY, ['id' => $resultId]))->json();
            $this->assertNoGraphQLErrors($json, purchaseMayExist: true);

            $result = $json['data']['node'] ?? null;

            if (! $result) {
                throw new ShopifyLabelPurchaseException(
                    'Shopify stopped reporting on the label purchase before it finished.',
                    purchaseMayExist: true,
                );
            }
        }

        // The result ID stays on the offer deliberately: the purchase is still
        // running at Shopify, and the next attempt resumes it instead of buying
        // a second label.
        throw new ShopifyLabelPurchaseException(
            'Shopify is still buying the label. Try again in a moment — this will pick up the purchase already in progress rather than buying another.',
            purchaseMayExist: true,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     *
     * @throws ShopifyLabelPurchaseException
     */
    private function buildLabel(
        array $result,
        ?ShippingOffer $offer,
        bool $checkVoided = false,
        ?DataSource $dataSource = null,
        ?Package $package = null,
    ): ?ShopifyPurchasedLabel {
        $label = $result['shippingLabels'][0] ?? null;

        if (! $label) {
            throw new ShopifyLabelPurchaseException(
                'Shopify reported the label as purchased but returned no label.',
                purchaseMayExist: true,
            );
        }

        // Record the purchase before downloading anything. Shopify has charged
        // for this label already; if the download fails, the package stays
        // unshipped but the label ID survives on the offer, so the next attempt
        // recovers it instead of buying a second one.
        if ($offer !== null) {
            $this->rememberPurchase($offer, $label);
        }

        if ($checkVoided
            && $offer !== null
            && $dataSource !== null
            && $package !== null
            && $this->isRecoveredLabelVoided($dataSource, $offer, $package, $label['trackingInfo']['number'] ?? null)) {
            return null;
        }

        return $this->buildLabelFromNode($label);
    }

    /**
     * Inspect a fulfillment order for fulfillments belonging to an unaccounted
     * purchase attempt: distinguishes a missing/deleted fulfillment order from
     * a live unrecorded fulfillment and a voided unrecorded fulfillment.
     *
     * @throws ShopifyLabelPurchaseException on a transient transport, GraphQL, or paging error
     */
    public function inspectFulfillmentOrder(
        Package $package,
        DataSource $dataSource,
        string $fulfillmentOrderId,
        ?CarbonInterface $attemptedAt,
    ): ShopifyFulfillmentInspection {
        $lookup = $this->lookUpFulfillments($dataSource, [$fulfillmentOrderId]);

        if (isset($lookup->failures[$fulfillmentOrderId])) {
            throw new ShopifyLabelPurchaseException($lookup->failures[$fulfillmentOrderId]);
        }

        if (! array_key_exists($fulfillmentOrderId, $lookup->fulfillments)) {
            return new ShopifyFulfillmentInspection(fulfillmentOrderMissing: true);
        }

        $recorded = DB::table('package_labels')
            ->whereIn('package_id', Package::query()->select('id')->where('shipment_id', $package->shipment_id))
            ->pluck('tracking_number')
            ->filter()
            ->all();

        $earliest = $attemptedAt?->toImmutable()->subMinutes(self::CLOCK_SKEW_MINUTES);

        $candidates = collect($lookup->fulfillments[$fulfillmentOrderId])->filter(
            fn (array $fulfillment): bool => ! ($earliest !== null
                && filled($fulfillment['createdAt'] ?? null)
                && CarbonImmutable::parse($fulfillment['createdAt'])->lessThan($earliest))
                && ! in_array($fulfillment['trackingInfo'][0]['number'] ?? null, $recorded, true),
        );

        return new ShopifyFulfillmentInspection(
            fulfillmentOrderMissing: false,
            liveFulfillment: $candidates->first(fn (array $fulfillment): bool => ! $this->isVoided($fulfillment)),
            voidedFulfillment: $candidates->first(fn (array $fulfillment): bool => $this->isVoided($fulfillment)),
        );
    }

    /**
     * A live fulfillment on the fulfillment order that no Label of this
     * shipment records, or null when there is none.
     *
     * One made before the attempt is not what it bought: a merchant can ship
     * part of an order from the Shopify admin and leave the rest for PolyBag.
     *
     * @return array<string, mixed>|null
     *
     * @throws ShopifyLabelPurchaseException when Shopify cannot say
     */
    public function unrecordedFulfillment(
        Package $package,
        DataSource $dataSource,
        string $fulfillmentOrderId,
        ?CarbonInterface $attemptedAt,
    ): ?array {
        $inspection = $this->inspectFulfillmentOrder($package, $dataSource, $fulfillmentOrderId, $attemptedAt);

        if ($inspection->fulfillmentOrderMissing) {
            throw new ShopifyLabelPurchaseException('Shopify did not return the fulfillment order.');
        }

        return $inspection->liveFulfillment;
    }

    /**
     * Whether a reply to the purchase mutation says Shopify started nothing:
     * the mutation's own validation errors, or a GraphQL error other than an
     * internal one.
     *
     * @param  array<string, mixed>  $json
     */
    private function refusedBeforeRunning(array $json): bool
    {
        if (! empty($json['data']['shippingLabelPurchase']['userErrors'])) {
            return true;
        }

        $errors = $json['errors'] ?? [];

        return is_array($errors) && $errors !== [] && collect($errors)->doesntContain(
            fn (mixed $error): bool => in_array(data_get($error, 'extensions.code'), ['INTERNAL_SERVER_ERROR', 'TIMEOUT'], true),
        );
    }

    /**
     * Record the in-flight purchase on the offer so recovery can resume
     * polling rather than leave the attempt unanswered.
     */
    private function rememberPurchaseResult(ShippingOffer $offer, string $resultId, string $fulfillmentOrderId): void
    {
        $this->offerStore->updatePurchaseContext($offer, [
            self::PURCHASE_RESULT_ID_KEY => $resultId,
            self::FULFILLMENT_ORDER_ID_KEY => $fulfillmentOrderId,
        ]);
    }

    /**
     * Record the purchased Shopify label ID as the offer's purchase reference
     * and drop the superseded purchase-result ID.
     *
     * @param  array<string, mixed>  $label
     */
    private function rememberPurchase(ShippingOffer $offer, array $label): void
    {
        if (filled($label['id'] ?? null)) {
            $this->offerStore->recordPurchase($offer, (string) $label['id']);
        }

        $documents = collect($label['shippingDocuments'] ?? []);

        $this->offerStore->updatePurchaseContext(
            $offer,
            array_filter([
                self::LABEL_DOCUMENT_URL_KEY => $documents->firstWhere('documentType', 'LABEL')['url'] ?? null,
                self::CUSTOMS_FORM_URL_KEY => $documents->firstWhere('documentType', 'CUSTOMS_FORM')['url'] ?? null,
            ], fn (?string $value): bool => filled($value)),
            removeKeys: [self::PURCHASE_RESULT_ID_KEY],
        );
    }

    /**
     * @param  array<string, mixed>  $label
     *
     * @throws ShopifyLabelPurchaseException
     */
    private function buildLabelFromNode(array $label): ShopifyPurchasedLabel
    {
        $documents = collect($label['shippingDocuments'] ?? []);
        $labelDocument = $documents->firstWhere('documentType', 'LABEL');

        if (! $labelDocument) {
            throw new ShopifyLabelPurchaseException(
                'Shopify returned the purchase without a label document to print.',
                purchaseMayExist: true,
            );
        }

        $customsDocument = $documents->firstWhere('documentType', 'CUSTOMS_FORM');

        return new ShopifyPurchasedLabel(
            shippingLabelId: (string) $label['id'],
            trackingNumber: $label['trackingInfo']['number'] ?? null,
            trackingCompany: $label['trackingInfo']['company'] ?? null,
            labelData: $this->download($labelDocument['url'] ?? null),
            // Reported, never requested: `ShippingLabelPurchaseInput` has no
            // format field. `ShippingEnumsFileFormat` is PDF or ZPL, but the
            // shop's label format setting selects a paper size (Thermal 4x6,
            // Letter, A4), all three are PDF, and it is applied when the admin
            // renders for printing rather than to the document behind this URL.
            // So nothing merchant-facing reaches the ZPL value, and what we
            // download is a 4x6 PDF whatever that setting says. PDF is what a
            // label with no stated format has to be.
            labelFormat: strtolower((string) ($labelDocument['format'] ?? 'pdf')),
            customsFormData: $this->downloadCustomsForm($customsDocument['url'] ?? null),
            customsFormUrl: $customsDocument['url'] ?? null,
            labelDocumentUrl: $labelDocument['url'] ?? null,
        );
    }

    /**
     * Download the customs form, or give up on it without losing the purchase.
     *
     * Unlike the label, a failure here is not fatal. The label is bought, paid
     * for and in hand; refusing the purchase over the second document would
     * leave a package unshipped against postage the merchant has been billed
     * for, when the remedy — printing the form from the Shopify admin, which is
     * what `shopify_customs_form_url` is kept for — is the workflow this
     * replaces rather than a new problem.
     */
    private function downloadCustomsForm(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        try {
            return $this->download($url);
        } catch (\Throwable $e) {
            logger()->warning('Shopify label bought, but its customs form could not be downloaded', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function download(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $response = Http::timeout(30)->get($url);

        if (! $response->successful()) {
            throw new ShopifyLabelPurchaseException(
                "Shopify bought the label but it could not be downloaded (HTTP {$response->status()}). Reprint it from the Shopify admin.",
                purchaseMayExist: true,
            );
        }

        return base64_encode($response->body());
    }

    /**
     * @param  array<string, mixed>  $json
     *
     * @throws ShopifyLabelPurchaseException
     */
    private function assertNoGraphQLErrors(array $json, bool $purchaseMayExist = false): void
    {
        if (empty($json['errors'])) {
            return;
        }

        $messages = array_map(
            fn (array $error): string => (string) ($error['message'] ?? 'Unknown GraphQL error'),
            $json['errors'],
        );

        throw new ShopifyLabelPurchaseException(
            'Shopify GraphQL error: '.implode('; ', $messages),
            purchaseMayExist: $purchaseMayExist,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function describeErrors(array $errors): string
    {
        return implode('; ', array_map(
            fn (array $error): string => (string) ($error['message'] ?? $error['code'] ?? 'Unknown error'),
            $errors,
        ));
    }
}
