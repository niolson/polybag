# Evaluate dimensional / billable weight in Shipping Rules

Status: done
Category: enhancement
Repo: `polybag`

## Problem

Shipping Rules previously matched weight conditions only against the package's **actual
scale weight** (`WeightCondition` reads `Package::$weight`, falling back to summing item
product weights when there is no Package yet), evaluated once per package in
`RuleContext` before carrier rates are fetched.

While carrier rate shopping already handles straightforward "pick the cheaper carrier"
decisions (since returned carrier quotes already apply each carrier's contract DIM
divisor, USPS's `< 1 ft³` exemption, and Cubic pricing), pre-quote Shipping Rules still
need dimensional-weight awareness for cases rate shopping cannot solve:

- **Guardrails against oversized boxes (`Hold for a person`):** Catching parcels where a
  packer (or Batch Ship) put a light item in a large box before an automated label is
  purchased, without false-positiving on genuinely heavy orders.
- **Widening lean methods (`Also rate-shop`):** Ensuring bulky light parcels trigger
  weight-threshold rules that bring in additional carriers for rate shopping.
- **Blind postage & non-price routing (`Require` / `Prefer` / `Block`):** Keeping bulky
  light parcels off blind Shopify Shipping purchases or small-parcel services.

## Resolved design

1. **Two pre-quote conditions alongside existing `Package Weight`:**
   - **Effective Weight (`effective_weight`):** `max(actualWeight, referenceDimWeight)`
     using the shared `÷139` calculation (`App\Support\DimensionalWeight`). Falls back to
     actual weight (or summed item product weights when no Package exists yet) when
     dimensions are absent or the box uses flat-rate carrier packaging.
   - **DIM Weight Excess (`dim_excess`):** `max(0, referenceDimWeight - ceil(actualWeight))`
     matching the excess-pounds definition in `billable-weight/03`. Evaluates as `0` for
     flat-rate packaging; returns `NotMatched` (never `Unreadable`) when dimensions or a
     positive actual weight are absent so unpacked open Shipments do not decline as
     unreadable in `TestShippingRules` or pre-pack evaluations.
   - Existing `Package Weight` (`weight`) keeps its meaning, with one change: a Package
     whose weight is not yet recorded now falls back to summed item product weights (it
     previously counted as 0 lb). Purchases are unaffected, since buying requires a positive
     weight; the change shows in `TestShippingRules` for an unweighed Package Draft.
2. **Flat-rate packaging awareness:** `RuleContext::for()` eager-loads `boxSize` on the
   Package so `DimensionalWeight::fromDimensions()` respects `CarrierPackaging::isFlatRate()`.
3. **Dry-run simulator (`TestShippingRules` / `ShippingRuleSimulator`):**
   - Hypothetical mode accepts optional `Length`, `Width`, and `Height` (in) inputs via
     `HypotheticalPackageInput` and populates them on the in-memory `Package`.
   - Open-Shipment mode eager-loads `boxSize` on the active Package Draft.
   - The evaluated context summary displays `Dimensions` (with reference `÷139` DIM weight
     or `flat rate`) and `Effective weight` (including `+X lb DIM excess` when positive).

## Related issues

- `billable-weight/01` — Carrier-reported billable weight on rates and Labels.
- `billable-weight/02` — Shared `÷139` DIM weight calculation.
- `billable-weight/03` — Dimensional Weight report.

## Comments

- **2026-12-14:** Split out during `billable-weight/01` brainstorming so shipping-rule
  evaluation semantics can be designed separately without delaying Ship/Box/Report
  visibility.
- **2026-12-14 (review fixes):** Added explicit question/specification for when no
  Package or dimensions exist yet (contrasting with `WeightCondition`'s product-weight
  fallback).
- **2026-12-15:** Scoped to `Effective Weight` and `DIM Weight Excess` (avoiding a noisy
  `DIM > actual` boolean and redundant standalone DIM/volume duplicates since rate
  shopping already handles carrier-to-carrier price comparison), implemented with
  `TestShippingRules` simulator dimension support.
