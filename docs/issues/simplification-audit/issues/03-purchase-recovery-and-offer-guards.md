# 03 — Parallel unanswered-purchase recovery paths

Status: needs-triage

## Problem

The purchase path has grown very large (`EloquentPackageShippingWorkflow.php` at 2,212
lines, `ShopifyShippingLabelService.php` at 1,496 lines, `OfferStore.php` at 385 lines,
`UnresolvedPurchaseResolver.php` at 334 lines) and maintains two separate
unanswered-purchase tracking/recovery tracks:

- `shipping_offers` + `UnresolvedPurchaseResolver` + `settleEarlierPurchases()` /
  `recoverPurchase()` in `EloquentPackageShippingWorkflow`
- A parallel set of unanswered-attempt markers and recovery methods in
  `ShopifyShippingLabelService` (`hasUnansweredAttempt`, `refuseAfterUnansweredAttempt`,
  `recordUnansweredAttemptAsNotBought`, `rememberPurchaseAttempt` /
  `rememberPurchaseResult`)

Notes:
- Keep `SourceEnvironment` offer checks (useful during development).
- Keep `carrier_account_fingerprint` (`ResolvesCarrierAccount` uses it for purchase
  recovery and voids too, so dropping the purchase check saves very little).

## Questions to answer

- Can Shopify's unanswered-attempt tracking fold into one mechanism instead of running
  parallel to `UnresolvedPurchaseResolver`, or is the split required by blind purchases?
