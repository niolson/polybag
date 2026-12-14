# Evaluate dimensional / billable weight in Shipping Rules

Status: needs-triage
Category: enhancement
Repo: `polybag`

## Problem

Shipping Rules currently match weight conditions against the package's **actual scale
weight** (`WeightCondition` reads `Package::$weight`, falling back to summing item
product weights when there is no Package yet), evaluated once per package in
`RuleContext` before carrier rates are fetched.

In practice, when a light item ships in a large box (for example, a 1.5 lb item in a
`10 × 8 × 6` box with 4 lb DIM weight), the billable weight often matters more than the
scale weight for routing and guardrail decisions — such as steering high-DIM parcels to
USPS (where packages under 1 ft³ avoid DIM weight or qualify for Cubic pricing),
holding parcels whose DIM weight vastly exceeds actual weight for a person to check the
box, or applying weight thresholds that match carrier billing tiers.

## Design questions to resolve during triage

Because `ShippingRulePlan` evaluates **before** carrier rating (ADR-0006 /
`shipping-rules-redesign`):

1. **Pre-quote reference weight vs. post-quote carrier weight:**
   - Pre-quote conditions can only know the **reference DIM weight** (e.g., `÷139` from
     dimensions, `billable-weight/02`) and cubic volume (`in³` / `ft³`), not each
     carrier's contract-specific billed weight.
   - Should we add new pre-quote condition fields (such as **Dimensional weight (÷139)**,
     **Effective weight (`max(actual, DIM)`)**, **Volume (cu ft)**, or **DIM exceeds
     actual weight**), rather than silently changing the meaning of the existing
     **Weight** condition? (Preserving the existing `Weight` condition's meaning avoids
     surprising existing rules.)
2. **Behavior when no Package or dimensions exist yet:**
   - Unlike `WeightCondition` (which falls back to summing `ShipmentItem` product
     weights when `$context->package === null`), a shipment with no Package yet (for
     example, open-Shipment mode in `TestShippingRules`, or a Package with missing
     dimensions) has no box dimensions to compute DIM weight or volume from.
   - Define the behavior explicitly:
     - Pure dimensional/volume conditions (`Dimensional weight`, `Volume`, `DIM > actual`):
       cannot match when dimensions are absent (evaluates `false` / does not match,
       matching how other missing-attribute conditions fail closed in `RuleContext`).
     - An `Effective weight` condition (if added): decide whether it falls back to
       actual/item weight when dimensions are absent or also requires dimensions.
3. **Interaction with `TestShippingRules` simulator:** Any new pre-quote condition must
   work cleanly in the zero-API `ShippingRuleSimulator` (both hypothetical-package mode
   with typed dimensions and open-Shipment mode where dimensions may be absent).
4. **USPS vs. UPS/FedEx asymmetry:** A box under 1 ft³ has a `÷139` DIM weight for
   UPS/FedEx but bills actual weight (or Cubic) on USPS — which is actually one of the
   most common rules people want to write ("if `DIM > actual` and volume ≤ 1 ft³, prefer
   USPS").

## Related issues

- `billable-weight/01` — Carrier-reported billable weight on rates and Labels.
- `billable-weight/02` — Shared `÷139` DIM weight calculation.

## Comments

- **2026-12-14:** Split out during `billable-weight/01` brainstorming so shipping-rule
  evaluation semantics can be designed separately without delaying Ship/Box/Report
  visibility.
- **2026-12-14 (review fixes):** Added explicit question/specification for when no
  Package or dimensions exist yet (contrasting with `WeightCondition`'s product-weight
  fallback).
