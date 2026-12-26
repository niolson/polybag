# Simplification audit

Status: reference

Follow-up to the 2026-12-24 import write-path simplification (`00cfc28a`) and the review
guardrails in `AGENTS.md`. Tracks concrete areas that look overengineered, carry leftover
workarounds, or hold dead/experimental code — one bounded slice at a time, so each area
can be judged on its real-world value and either simplified or explicitly closed as
justified.

## Guardrails

- **Keep what earns its keep.** If an inspection shows complexity is justified by a real
  production failure mode or deployment constraint, document why and close the issue as
  `wontfix` rather than forcing a rewrite.
- **Keep `SourceEnvironment` offer checks.** Checking whether sandbox mode changed between
  quoting and buying is useful during development and cheap to keep.
- **No spirals.** Audit only the bounded area named in each issue; file anything unrelated
  at `needs-triage`.

## Lock/unlock baseline (audited 2026-12-24)

Every `lockForUpdate` and `Cache::lock` in `app/` was reviewed. Most are short,
single-purpose, and worth keeping as-is:

- `PurchaseLock` and `withBlindPurchaseLock` (fail-fast Redis locks; prevent double-buys,
  cannot deadlock)
- OAuth token refresh locks (`OAuthService`, `FedexConnector`, `USPSConnector`, `UpsConnector`)
- `ScheduledAddressValidation`, `PickBatchService`, `ManifestService`
- Single-package label projection updates (`Package::clearShipping`, `markLabelPrinted`,
  `recordInferredService`, `ShopifyLabelCostRecorder::write`)

Only `BatchLabelService` and `ProductCatalogSync` warranted follow-up in `01`.

## Issues

1. `01-batch-ship-and-catalog-sync-locking.md` (`done`) — Batch Ship's `forceIndex('PRIMARY')`
   pre-lock replaced with `DB::transaction(..., attempts: 3)`, and its drafts
   read their items after the lock; Product Catalog Sync verified and stale comments
   cleaned up
2. `02-dead-and-shadow-address-validation.md` (`done`) — Removed unused UPS validator,
   FedEx shadow A/B validation scaffolding, and `ValidationQualityReport` CLI command
   (kept live FedEx validation and `address_changed_at` chain-resumption tracking)
3. `03-purchase-recovery-and-offer-guards.md` (`done`) — Folded Shopify's unanswered,
   in-flight, and unrecorded purchase tracking into purchase-time `shipping_offers` +
   `RecoversUnresolvedPurchase` + `UnresolvedPurchaseResolver`, removing
   `ResolveUnansweredShopifyPurchaseAction` and the parallel `packages.metadata` attempt
   track (fixing cross-carrier blocking, Exceptions/filter visibility, and stuck-purchase
   recovery); kept existing offer guards as justified
4. `04-pack-slip-receipts-and-staged-runs.md` (`wontfix`) — 220 self-contained lines;
   signed receipts preserve late-ack timestamp ordering
5. `05-shopify-service-inference.md` (`needs-triage`, parked) — Wait for real Shopify
   label volume before trimming inference rungs
6. `06-single-impl-contracts-and-rule-trace.md` (`done`) — Removed dead
   `DiscoversServices` contract and unused `AmazonBuyShippingAdapter::observationSource()`;
   kept remaining capability markers, `PackageDraftWorkflow`/`PackageLabelWorkflow`,
   `RuleTrace`, refusal-copy branches, `ShippingRuleSimulator`, and DTOs as justified
7. `07-fedex-test-cases-in-app.md` (`done`) — Removed `FedexTestCases` runner,
   `FedexRunTestCases` / `FedexRunConsolidationTestCase` / `FedexRunEtdTestCase`, seven
   certification-only FedEx Saloon requests, US/CA/LAC fixtures, and their tests (US/CA/LAC
   certification complete; generic runner can be checked out from git for future regions)
8. `08-import-code-leftovers.md` (`done`) — Removed `bytea`/`DOUBLE` runtime ID handling
   (moved to `docs/data-sources/database.md`), replaced `StoredOrderCheck`'s post-write
   DB re-read with in-memory missing/unknown-SKU warnings in `ShipmentItemImporter`, and
   cleaned up unused `ShipmentWriteOutcome` members, duplicated `forRecord()`, and the
   redundant inner transaction in `ShipmentItemImporter`
