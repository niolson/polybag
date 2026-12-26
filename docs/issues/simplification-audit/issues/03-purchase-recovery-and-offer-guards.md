# 03 — Parallel unanswered-purchase recovery paths

Status: done

## Problem

The purchase path had grown large (`EloquentPackageShippingWorkflow.php`,
`ShopifyShippingLabelService.php`, `OfferStore.php`, `UnresolvedPurchaseResolver.php`)
and maintained two separate unanswered-purchase tracking and recovery tracks:

- `shipping_offers` + `UnresolvedPurchaseResolver` + `settleEarlierPurchases()` /
  `recoverPurchase()` in `EloquentPackageShippingWorkflow`
- A parallel set of `packages.metadata` markers (`shopify_purchase_attempted_at`,
  `shopify_purchase_result_id`, `shopify_shipping_label_id`), recovery methods in
  `ShopifyShippingLabelService` (`hasUnansweredAttempt`, `refuseAfterUnansweredAttempt`,
  `recordUnansweredAttemptAsNotBought`, `rememberPurchaseAttempt` /
  `rememberPurchaseResult`), a separate `ResolveUnansweredShopifyPurchaseAction` callout,
  and a separate `Ship::unfinishedShopifyPurchaseNotice()`.

Inspection also showed three real gaps caused by the split:

1. `EloquentPackageShippingWorkflow::settleEarlierPurchases()` only queried
   `shipping_offers`, so a package holding an unanswered, in-flight, or unrecorded
   Shopify purchase did not block buying a second label on USPS/UPS/FedEx/Amazon.
2. Unanswered/stuck Shopify purchases were invisible to `ExceptionsWidget`, the
   `PackageResource` sidebar badge, and the *Unfinished Label Purchase* filter.
3. Stuck `shopify_purchase_result_id` / `shopify_shipping_label_id` states had no
   package-page recovery action or manager escape hatch once Shopify Shipping stopped
   being offered (or if the label was voided in the Shopify admin before `markShipped()`).

Notes:
- Kept `SourceEnvironment` offer checks (useful during development).
- Kept `carrier_account_fingerprint`, `quote_fingerprint`, and pre-claim validation
  guards (`accountNoLongerResolves`, rules, packaging, customs, report printer) — each
  earns its keep.

## Resolution

- **Purchase-time `ShippingOffer` for blind purchases:** Quote-time `BlindPurchaseOffer`
  stays stateless (ADR-0003 decisions 5 & 6). Right before sending a Shopify purchase
  mutation, `EloquentPackageShippingWorkflow::buyPostage()` issues and consumes a
  priceless `ShippingOffer` via `OfferStore::issueAndRedeemBlind()`.
  - Unanswered mutation → `consumed_at` set, `purchase_reference` null,
    `purchase_failed_at` null.
  - Accepted async purchase → `shopify_purchase_result_id` stored in
    `shipping_offers.purchase_context`.
  - Label bought before download/save → `shipping_offers.purchase_reference` stamped with
    the Shopify label GID (and document URLs in `purchase_context`, dropping the
    superseded result ID).
  - Definite declines (`userErrors`, `PURCHASE_FAILED`, `ShopifyDeclaredWeightException`,
    4xx non-408, non-internal GraphQL errors) settle the offer as failed; ambiguous or
    in-flight failures throw `ShopifyLabelPurchaseException(..., purchaseMayExist: true)`
    and leave the offer unaccounted.
- **Unified recovery (`RecoversUnresolvedPurchase`):** `ShopifyAdapter` now implements
  `RecoversUnresolvedPurchase` and is returned by `PostageSourceDispatcher::sellerFor()`
  for Shopify offers. `settleEarlierPurchases()` and `checkEarlierPurchases()` now block
  all carriers (including direct/Amazon) behind unaccounted Shopify offers, resume
  polling (`shopify_purchase_result_id`), re-download purchased labels
  (`purchase_reference`), and check `unrecordedFulfillment()` on unanswered mutations.
- **Unified manual resolution and UI:**
  - Deleted `ResolveUnansweredShopifyPurchaseAction`, `OfferStore::holdsBlindPurchase()`,
    `ShopifyAdapter::whereHoldsPurchase()`, `Ship::unfinishedShopifyPurchaseNotice()`,
    and `ShopifyShippingLabelService`'s `PURCHASE_ATTEMPT_KEY`, `hasUnansweredAttempt()`,
    `refuseAfterUnansweredAttempt()`, `recordUnansweredAttemptAsNotBought()`, and
    metadata attempt/result markers.
  - Removed `shopify_purchase_result_id` and `shopify_purchase_attempted_at` from
    `Package::LABEL_METADATA_KEYS` (`shopify_shipping_label_id` remains on shipped
    packages for `PackageExportService`).
  - `UnresolvedPurchaseResolver` and `ResolveUnaccountedPurchaseAction` now handle
    Shopify blind offers directly: showing them in `ExceptionsWidget`, the sidebar badge,
    and the Packages filter; offering *Ask Shopify again* for in-flight/purchased handles
    only; refusing by-hand label recording/voiding; and checking
    `ShopifyShippingLabelService::unrecordedFulfillment()` before settling as no active
    label (including a Stage 3 label voided in the Shopify admin).
  - `ShopifyAdapter::shipmentAlreadyBoughtALabel()` now queries sibling packages'
    unaccounted Shopify `shipping_offers` via `Package::shippingOffers()` instead of
    `JSON_EXTRACT` predicates on `packages.metadata`.

## Comments

- 2026-12-25: Folded Shopify unanswered/in-flight/unrecorded purchase tracking into
  `shipping_offers` + `RecoversUnresolvedPurchase` + `UnresolvedPurchaseResolver`.
  Verified with full Pest suite, PHPStan, and Pint.
- 2026-12-25: Review fixes, each with regression tests. A failure before the mutation is
  sent (access token, declared-weight read) settles the offer instead of blocking every
  carrier. *No label was bought* polls the stored result ID and is refused while Shopify is
  still buying, has bought a label that was not voided, or cannot be asked.
  `unrecordedFulfillment()` ignores fulfillments made before the attempt (`createdAt`, with
  five minutes allowed for clock differences), so a merchant's own partial fulfillment is
  not taken for the lost label.
  The rest of the review is filed as `shopify-shipping-carrier/28`–`31`.
