# 06 — Single-implementation contracts and RuleTrace weight

Status: done

## Problem

Lower-urgency structural indirection worth reviewing once higher-value items are settled:

- **Single-implementation contracts:** Several interfaces in `app/Contracts/` have only
  one implementation — e.g. `PackageDraftWorkflow`, `PackageLabelWorkflow`,
  and single-impl capability markers (`DiscoversServices`, `DeclaresSellableServices`,
  `CreatesCarrierManifest`, `FollowsUpProductCatalogSync`, `ReconcilesSupersededRecords`,
  `UsesConnectionAccount`). Keep `PackageShippingWorkflow` and `AddressValidationPlan`,
  which tests replace with their own implementations.
- **`RuleTrace` & refusal-copy weight:** `UnattendedRateSelector.php` (1,025 lines, ~300
  lines of fine-grained refusal message builders), `ShippingRuleSimulator.php` (948
  lines), and 99 DTO classes in `app/DataTransferObjects/` (37 in `Shipping/`).

## Questions to answer

- Which remaining single-impl contracts are needed as test seams vs. pure indirection?
- Are all refusal-message permutations in `UnattendedRateSelector` distinct and useful to
  warehouse staff?

## Resolution

- **Removed dead `DiscoversServices` contract:** Deleted
  `app/Contracts/DiscoversServices.php` and removed its implementation and unused
  `observationSource()` method from `AmazonBuyShippingAdapter` (0 callers anywhere in
  `app/` or `tests/` since `carrier-catalog-reset/07` (`94b1f5fa`) made shipping rules
  name their postage source directly).
- **Kept the remaining single-implementation contracts:**
  - Capability markers (`DeclaresSellableServices`, `FollowsUpProductCatalogSync`,
    `ReconcilesSupersededRecords`, `UsesConnectionAccount`, `CreatesCarrierManifest`) are
    18–38 lines each and keep generic orchestrators (`CandidateServiceResolver`,
    `ProductCatalogSync`, `ShipmentImportService`, `CarrierRegistry`, `ManifestService`)
    free of concrete adapter/source `instanceof` checks. `BlindPurchaseSource` is mocked
    in 7 test files.
  - `PackageDraftWorkflow` (0 test seams) and `PackageLabelWorkflow` (mocked 3 times in
    `UnresolvedPurchaseResolutionTest`) are kept for symmetry with
    `PackageShippingWorkflow` (66 test seams); collapsing them would churn ~15–20 files
    to save ~86 lines.
- **Kept `RuleTrace`, refusal copy, `ShippingRuleSimulator`, and DTOs:**
  - `RuleTrace` / `RuleTraceEntry` / `RuleTraceEffect` (~536 lines total) actively drive
    three consumers: the Ship page rules panel, PII-scrubbed structured decision logs,
    and decline-banner rule summaries.
  - The refusal branches in `UnattendedRateSelector` and `UnattendedRateSelection` each
    map to a distinct root cause and operator/admin action (e.g. qualifying on-time rates
    capped by a price limit vs. genuinely no on-time rates, unreadable rule, content
    restriction, unverified duties terms, method allowance, inactive catalog).
  - `ShippingRuleSimulator` (948 lines) is an isolated admin dry-run backend for
    `TestShippingRules`, not on the hot shipping path.
  - The 97 DTOs in `app/DataTransferObjects/` average ~80 lines (~51 lines outside
    `Shipping/`) and are small typed `readonly` value objects replacing untyped arrays.

## Comments

- 2026-12-26: Audited all 30 contracts in `app/Contracts/`, `RuleTrace`,
  `UnattendedRateSelector`, `ShippingRuleSimulator`, and `app/DataTransferObjects/`.
  Deleted dead `DiscoversServices` + `AmazonBuyShippingAdapter::observationSource()` and
  kept the rest as justified. Verified with Amazon Buy Shipping / postage-source tests,
  Pint, and PHPStan.
