# 06 — Single-implementation contracts and RuleTrace weight

Status: needs-triage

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
