# Service Routing (Prefer, Require, Also rate-shop) and new allowance

Status: done

> *Implements [PRD](../PRD.md) decisions 1 (routing & allowance half), 2 (Group B), and 3
> (Phase 1 extra services & Phase 3 routing selection). Depends on
> [`01`](01-schema-action-registry-and-guardrails.md).*

## Goal

Add the **Service Routing** rule group (`Prefer`, `Require`, `Also rate-shop`) with
rule-introduced quoting, priority fall-through from `Prefer` to the next matching routing
rule, strict hold on `Require`, explicit Shopify automatic choice, and rewritten allowance
documentation.

## Fix

1. **Service Routing action handlers (registered in `ShippingRuleActions`):**
   - Enforce **exactly one action** per `Routing` rule, and **at least one Shipping Method**
     on every `Routing` rule (form validation + model guard; existing `EditShippingMethod`
     `scopeScopedOnlyTo` + `restrictOnDelete()` blocks deleting a Routing rule's last method).
   - Register three `Routing` handlers (targets are **services only**, never carriers):
     - `prefer` — services (1+) OR `config.shopify_auto = true` (explicit *"Shopify's
       automatic choice"*, shown only when at least one scoped method allows Shopify's own
       choice); optional `config.sold_through` (shown only when scoped methods allow Amazon or
       Shopify; *Any* ranks priced offers only; Shopify + services allows at most 1 service).
     - `require` — same target/source rules as `prefer`, but holds for a person instead of
       falling through when no target qualifies.
     - `also_rate_shop` — services (1+), `config.sold_through` (`any`, `direct`, or `amazon`
       — never Shopify).
   - Source-mismatch warning: if a rule targets *Shopify's automatic choice* or a specific
     *Sold through* on a scoped method whose postage-source rows don't allow that source, show
     an inline warning in the editor naming the affected method(s).
2. **Phase 1 — Rule-introduced candidate services (`ShippingRulePlan` → `ShippingRateService`):**
   - `RuleEvaluator::planFor()` populates `ShippingRulePlan` with:
     - ordered matching `Prefer` / `Require` rules (sorted by `priority`, then `id`);
     - all matching `Also rate-shop` rules (stacked, order ignored);
     - `extraCarrierServiceIds`: the union of target service IDs from matching `Prefer`,
       `Require`, and `Also rate-shop` rules.
   - Pass `ShippingRulePlan` into `ShippingRateService` so `getActiveCarrierServices()` loads
     the union of the method's default `carrierServices` and `$plan->extraCarrierServiceIds`,
     still applying `active()`, `withActiveCarrier()`, `can_ship_to_po_boxes`,
     `can_ship_to_military_addresses`, address-length limits, and `assignServices()` against
     the method's allowed postage sources.
   - Update `RateSelector::selectForAutomation()` allowance check so rates for services in
     `$plan->extraCarrierServiceIds` (matching the rule's allowed `sold_through`) are within
     the package's allowance.
3. **Phase 3 — Routing selection & fall-through (`UnattendedRateSelector`):**
   - Walk matching `Prefer` / `Require` rules in priority order (using the same
     `ShippingRulePlan`—never re-evaluating rules):
     - For each rule, select the cheapest **on-time** surviving offer among its targets (or
       its surviving blind offer for Shopify, which is undated and bought regardless of
       due-by, subject to duties-terms hold and price limits).
     - If an offer qualifies → buy it and record `Selected` in `RuleTrace`.
     - If none qualifies on `Prefer` → record fallback reason in `RuleTrace` and **continue
       to the next matching `Prefer` / `Require` rule**.
     - If none qualifies on `Require` → **stop and decline** (`Held for a Person`, naming the
       rule and why its targets didn't qualify; packers can still buy from Ship).
   - If every matching routing rule was `Prefer` and fell through (or none matched) →
     rate-shop surviving offers across the method's default services plus all stacked `Also
     rate-shop` services, under the method's on-time / late-rate and OTDR policies.
   - Guardrails (`Hold`, `Block`, `Price limit`) always apply before routing selection.
   - Unmapped Amazon services remain unroutable by Service Routing rules (they continue to
     compete in rate shopping when the method's Amazon row allows *any service*).
4. **Shipping Rules UI & `demo:provision`:**
   - Add the **Service Routing** tab on `ShippingRulesTable`:
     - `Prefer` and `Require` rules share one drag-to-reorder priority list (new or switched
       rules append to the bottom).
     - `Also rate-shop` rules appear cleanly separated below (non-reorderable, labeled as
       additive).
   - Update `ShippingRuleForm` to allow choosing group (`Guardrails & Options` vs. `Service
     Routing`) cleanly with dynamic method requirement and single-action UI for Routing.
   - Add Service Routing examples to `demo:provision` (e.g., AK/HI/PR → Prefer USPS Priority
     on Ground; ≥5 lbs → Also rate-shop UPS Ground; ≥10 lbs → Require UPS Ground).
5. **Docs rewrite:**
   - Rewrite **ADR-0006 decision 7** (`docs/adr/0006-carriers-are-carriers-sources-are-policy.md`),
     `CONTEXT.md`, and `AGENTS.md` to state the new allowance definition (*method default
     services + active services introduced by matching Service Routing rules, through the
     method's allowed postage sources*) and the two-group rule model.

## Done when

- Tests cover:
  - rule-introduced service (not on method's default list) is quoted and bought when rule
    matches, and **not** quoted when rule does not match;
  - rule-introduced service still respects PO Box, military, inactive service/carrier,
    address-length limits, and method postage-source / connection consent;
  - priority fall-through: broad `Prefer` ranked above narrow `Require` falls through to
    `Require` when `Prefer` has no on-time target (never silently skipping `Require`);
  - `Prefer` → `Prefer` → rate shopping fall-through chain;
  - `Require` holding for a person when its target is unavailable, late, blocked, or over
    price cap (while packers can still buy on Ship);
  - `Also rate-shop` stacking across multiple matching rules and expanding the fallback pool
    when `Prefer` falls through;
  - explicit *Shopify's automatic choice* on `Prefer` and `Require`, plus source-mismatch
    warning on mixed methods;
  - Routing rules refusing save with zero methods, refusing >1 action, and blocking deletion
    of their last method;
  - interaction coverage: `excludes_late_rates` both ways, Amazon OTDR protection,
    source-terms holds, Batch Ship (`GenerateLabelJob`), and Manual Ship auto-ship.
- `ADR-0006`, `CONTEXT.md`, and `AGENTS.md` reflect the new allowance and rule model.

## Comments

### 2026-12-04 — Implemented

- Added the three Service Routing action handlers (`PreferAction`, `RequireAction` via shared `RoutingChoiceAction`, and `AlsoRateShopAction`), registered them in `ShippingRuleActions`, and added model scope guards (`ShippingRule::syncShippingMethods()`, `assertScopeIsValid()`, `scopePrioritizedRouting()`, `scopeAlsoRateShop()`, `nextRoutingPriority()`) and `ShippingRuleFactory` helpers.
- Added `RoutingRule` and `AlsoRateShopRule` DTOs and updated `RuleEvaluator::planFor()` to populate `routingRules` (priority-ordered), `alsoRateShopRules`, and `extraCarrierServiceIds` while failing safe as unreadable if a Routing rule has zero shipping methods.
- Wired Phase 1 `ShippingRulePlan` into `PostageSourceResolver::resolve()`, `ShippingRateService` (`getShippingRates()`, `blindPurchaseOffersFor()`, `getActiveCarrierServices()`, `assignServices()`, `sellersForShipment()`), `EloquentPackageShippingWorkflow`, `BatchLabelService`, and `RateSelector::selectForAutomation()` allowance checks so rule-introduced active services are quoted and allowed only for matching packages while enforcing active, PO Box/military, address-length, and postage-source consent gates.
- Implemented Phase 3 routing selection in `UnattendedRateSelector` (`Prefer` priority fall-through to the next matching routing rule, `Require` stop-and-decline `Held for a Person` naming the rule and reason, explicit Shopify automatic choice and Shopify single-service blind routing, `Also rate-shop` fallback expansion, OTDR protection via `PreferFallback::NoneProtected`, and `RuleTrace` recording).
- Updated `ShippingRuleForm` with rule-group switching, dynamic method requirement, single-action Routing UI, explicit *Shopify's automatic choice* toggle, and inline source-mismatch warnings; added the **Service Routing** tab on `ListShippingRules` / `ShippingRulesTable` with drag-to-reorder `Prefer`/`Require` and the non-reorderable `AlsoRateShopRulesTable` widget separated below; surfaced routing source-mismatch warnings in `ApplicableShippingRulesRelationManager`; and added Service Routing examples to `demo:provision`.
- Rewrote ADR-0006 decision 7, `CONTEXT.md`, and `AGENTS.md` for the new package-level allowance and two-group rule model.
- Verified with PHPStan (0 errors), Pint, and Pest across new `ServiceRoutingTest`, `ShippingRuleResourceTest`, `ShippingRuleTest`, `DemoProvisionTest`, and the full test suite.

### 2026-12-04 — Review follow-ups

- Added `RuleTraceEffect::Passed` (`"passed to the next routing rule: <reason>"`) so a `Prefer` rule falling through to another matching `Prefer`/`Require` rule no longer reports `"fell back to rate shopping"`; `RuleTraceEffect::FellBack` is recorded only on the final matching `Prefer` before rate shopping.
- Extended `RoutingChoiceAction::sourceMismatchWarningForMethods()` to warn when `Sold through: Any` targets a method allowing neither Direct nor Amazon Buy Shipping (e.g., Shopify-only), and reused it with the already-loaded `ShippingMethod` in `ApplicableShippingRulesRelationManager` to avoid an extra query per row.
- Updated stale doc comments on `RuleTraceEffect` and `OfferRequirements::requiringOnTime()`.
