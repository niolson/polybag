# Dry-run "Test rules" simulator

Status: done

> *Implements [PRD](../PRD.md) decision 5 (Dry-run "Test rules" simulator). Depends on
> [`02`](02-service-routing-and-allowance.md) and [`03`](03-add-special-service-action.md).*

## Goal

Give Admins and Managers a zero-API-call way to test how their configured shipping rules
evaluate against either a real open Shipment or a hypothetical package—so they can verify
rule logic before running Batch Ship.

## Fix

1. **Simulator service (reads `ShippingRulePlan` — Phase 1 only, zero carrier calls):**
   - Build a small `ShippingRuleSimulator` service taking either:
     - an existing **Shipment** (loading its real method, client, validated destination,
       items, order value, channel, Amazon programs, and its active Package Draft's weight if
       one exists), **or**
     - **hypothetical inputs** (Shipping Method, optional Client in multi-client mode,
       Destination country/region/postal code, Address type, Package weight, Order value,
       Item count, Sales channel, Amazon program) constructed into an in-memory `RuleContext`
       without writing to the database.
   - Run `RuleEvaluator::planFor()` (the exact Phase 1 evaluation automation uses) and compute
     the resulting **candidate services that would be quoted** (method defaults + rule-added
     services filtered by active status, carrier capability for PO Box/military, and the
     method's allowed postage sources).
   - Never call any carrier rating API.
2. **UI entry points & access (`ShippingRulePolicy::viewAny` — Admin and Manager):**
   - Add a **Test rules** action/page accessible from both the **Shipping Rules** page and
     each **Shipping Method** page (pre-selecting that method when launched from a method).
   - Provide a clean two-mode input toggle: **Test an open Shipment** (searchable select of
     open Shipments) or **Enter hypothetical package** (remembering current inputs as you
     tweak values to compare outcomes).
3. **Clear Phase 1 output (explicitly stating no live prices):**
   - Header note stating clearly: *"Checks which rules apply without quoting carriers—live
     carrier prices and delivery dates aren't fetched here."*
   - Structured summary of the `ShippingRulePlan`:
     - **Automation status:** Ready to rate-shop / Held by `[Rule]` / Declined (unreadable
       rule)
     - **Special services added:** each code + mode (`Required` / `When supported`) + rule
       name. For hypothetical inputs (no real Package), `Declared Value` shows as *"Will be
       added (amount computed from package value at shipping)"*; for a real Shipment with a
       Package Draft, it shows the computed USD amount when available.
     - **Blocked:** hard blocks (*Everyone*) and automation-only blocks (*Automation only*),
       naming each rule.
     - **Price caps:** each matching `Price limit` (amount, targets, source, rule name).
     - **Service routing chain:** matching `Prefer` / `Require` rules in priority order with
       their targets and fallback behavior (`fall through` vs. `hold`), plus any stacked
       `Also rate-shop` rules.
     - **Services that will be quoted:** method default services + rule-introduced services
       (badged with which rule added them) and allowed postage sources.
     - **Rule-by-rule trace:** every rule in scope, whether it matched / didn't match / was
       unreadable, and the deciding condition on non-matching rules.

## Done when

- Tests cover:
  - simulating against an existing open Shipment matches `RuleEvaluator::planFor()` output
    (including Package Draft weight and computed USD declared value when present);
  - simulating with hypothetical inputs produces no database writes and zero HTTP/carrier
    calls;
  - hypothetical `Declared Value` renders *"Will be added (amount computed from package
    value at shipping)"* without throwing `MissingDeclaredValueException`;
  - output accurately reflects holds, unreadable rules, blocks, price caps, priority-ordered
    `Prefer`/`Require` chain, stacked `Also rate-shop` rules, special services, and filtered
    candidate services;
  - launching from a Shipping Method pre-selects that method;
  - both Admin and Manager can access **Test rules**; Packers cannot (403).

## Comments

### 2026-12-05 — Implemented

- Added typed Phase 1 simulation DTOs (`HypotheticalPackageInput`, `SimulatedCandidateService`, `SimulatedSpecialService`, `ShippingRuleSimulationResult`) and `App\Services\ShippingRules\ShippingRuleSimulator`.
  - `simulateShipment()` loads an existing open Shipment and its active unshipped Package Draft (when present), runs `RuleEvaluator::planFor()`, and computes USD declared value through `SpecialServiceResolver::declaredValueForPackage()` without throwing `MissingDeclaredValueException`.
  - `simulateHypothetical()` builds an unsaved in-memory `Shipment`, `ShipmentItem`, and `Package` for `RuleContext::for()` with zero database writes and zero HTTP/carrier calls, displaying *"Will be added (amount computed from package value at shipping)"* for `declared_value`.
  - Candidate services combine method defaults and rule-introduced services filtered by active status, carrier PO Box / military capability, and the method's allowed postage sources (Direct, Amazon Buy Shipping, and Shopify mapped services).
- Added the `TestShippingRules` Filament page (`app/Filament/Pages/TestShippingRules.php`, `resources/views/filament/pages/test-shipping-rules.blade.php`) gated by `ShippingRulePolicy::viewAny()` (Admin & Manager allowed; Packers receive 403), with a two-mode toggle (**Test an open Shipment** vs. **Enter hypothetical package** that retains inputs as values are tweaked), explicit Phase 1 no-live-prices notice, and full structured output (automation status, special services, hard/automation blocks, price caps, priority-ordered `Prefer`/`Require` chain + stacked `Also rate-shop` rules, candidate services + allowed postage sources, and rule-by-rule trace with deciding conditions).
- Wired **Test rules** header actions on `ListShippingRules`, `EditShippingMethod` (Admin), and `ViewShippingMethod` (Manager), passing `?shipping_method_id=<id>` from Shipping Method pages to pre-select that method and run immediately.
- Verified with Pest (`ShippingRuleSimulatorTest`, `TestShippingRulesTest`, `AuthorizationTest`), PHPStan, and Pint.

### 2026-12-05 — Review follow-ups

- Extracted `App\Services\Shipping\CandidateServiceResolver` and updated both `ShippingRateService` and `ShippingRuleSimulator` to share one candidate-service filtering path (active services, PO Box/military destination capability, source-kind narrowing, `DeclaresSellableServices`, and Shopify service mappings).
- Made `ShippingRuleSimulator` respect the Shipment's originating connection via `PostageSourceResolver` in real-Shipment mode (database/non-postage orders never claim Amazon Buy Shipping or Shopify will be asked, and Amazon orders exclude off-Amazon direct Amazon Shipping), stopped pinning Amazon Buy Shipping to individual catalog services (since Amazon discovers services dynamically at quote time), and labeled channel sources clearly as Shopify/Amazon-connection-only in hypothetical mode.
- Added `$pinRateDate = false` support to `ShipmentAmountConverter::convert()` and `SpecialServiceResolver::declaredValueForPackage()` so previewing non-USD declared value on a real Shipment never writes `customs_rate_date`.
- Cached the plain-array simulation snapshot (`simulationSnapshot`) on `TestShippingRules` so unrelated Livewire requests (such as searching open Shipments) do not re-run rule evaluation, and included a pre-selected inactive Shipping Method in the method select labeled `(Inactive)`.
- Fixed `docs/issues/README.md` to reflect `05` done (1 of 7 open).
- An Amazon Shipping service is listed only when an Amazon connection is scoped to sell it to the order (`PostageSourceResolver::offAmazonShippingSourceFor()` for a real Shipment; the hypothetical location and client otherwise, labeled *non-Amazon orders only*). `CandidateServiceResolver` keeps one `DeclaresSellableServices` check for both of its callers.
