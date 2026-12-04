# Dry-run "Test rules" simulator

Status: ready-for-agent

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
