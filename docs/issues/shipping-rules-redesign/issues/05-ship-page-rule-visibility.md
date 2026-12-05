# Ship page rule visibility

Status: done

> *Implements [PRD](../PRD.md) decision 5 (Ship page inline annotations & matched-first
> panel). Depends on [`02`](02-service-routing-and-allowance.md) and
> [`03`](03-add-special-service-action.md).*

## Goal

Make the effects of shipping rules unmistakable directly on the Ship page—so packers and
managers can immediately see why a rate is highlighted, added, skipped, or hidden, and which
rule requested a special service, without digging through a collapsed list of non-matching
rules.

## Fix

1. **Structured per-rate annotations on `PackageShippingOptions` (from `ShippingRulePlan`):**
   - Attach lightweight, structured rule annotations to each rate (and blind offer) returned
     by `EloquentPackageShippingWorkflow::prepareRates()`, derived from the same
     `ShippingRulePlan` used for quoting and selection:
     - **Selected / highlighted:** `Selected by: [Rule Name]` (when chosen by a `Prefer` or
       `Require` rule) or `Cheapest on-time` (when chosen by rate shopping).
     - **Rule-introduced:** `Added by: [Rule Name]` when the rate's service is not in the
       method's default list and was brought in by a matching `Prefer`, `Require`, or `Also
       rate-shop` rule.
     - **Automation-skipped:** `Skipped by automation: [Rule Name]` when withheld by an
       automation-only `Block` or a `Price limit` rule (packers can still select and buy it).
   - Carry hidden-offer summary counts from hard `Block` (*Everyone*) rules (e.g., total
     hidden offers + the rule name(s) that hid them).
   - Carry rule attribution for special services applied to the package (e.g.,
     `Signature Required — via High-Value Orders`).
2. **Ship page rate cards & special-service labels (`ship.blade.php`):**
   - Render concise inline Filament badges on each rate card and blind-offer card for
     `Selected by`, `Added by`, and `Skipped by automation`.
   - Where special services are displayed on the Ship page, show the rule name beside each
     rule-added special service (and clearly indicate it comes from a rule—packers cannot
     remove it on the Ship page).
   - When a hard `Block` (*Everyone*) hid one or more quoted offers, display a compact
     one-line notice directly beneath the rate list (e.g., *"2 rates hidden by rule: Never
     OnTrac"*) with a link/button that opens or scrolls to the Shipping rules panel for
     details.
3. **Matched-first Shipping rules panel:**
   - Replace the current collapsed dump of every rule in scope with a cleaner **Shipping
     rules** section:
     - Shows **matched rules (and any unreadable rules)** by default, with each rule's
       sentence and effect summary.
     - Hides non-matching rules behind a compact **"Show N non-matching rules"** toggle
       (expanding them on click shows the deciding condition that didn't match).
     - When zero rules matched, the section starts collapsed with a concise summary (*"No
       shipping rules matched this package — N rules checked"*).

## Done when

- Tests cover:
  - highlighted rate shows `Selected by: [Rule Name]` when picked by `Prefer`/`Require`, and
    `Cheapest on-time` when picked by rate shopping;
  - rate introduced by a `Prefer`/`Also rate-shop` rule shows `Added by: [Rule Name]`, while
    a default method service does not;
  - rate skipped by `Block (Automation only)` or `Price limit` remains selectable by a
    packer and displays `Skipped by automation: [Rule Name]`;
  - hard `Block (Everyone)` hides the rate from the list and renders the compact hidden-rate
    notice naming the rule;
  - rule-added special service displays its source rule on the Ship page;
  - Shipping rules panel lists matched rules by default and keeps non-matching rules behind
    the toggle.

## Comments

### 2026-12-05 — Implemented

- Added `selectedByRuleId` / `selectedByRuleName` attribution on `UnattendedRateSelection` (populated in `UnattendedRateSelector::decide()` when a `Prefer` or `Require` routing rule wins) and added `introducingRulesFor()`, `introducingRulesForBlindOffer()`, `automationSkippingRulesFor()`, `automationSkippingRulesForBlindOffer()`, `hardBlockingRulesFor()`, and `hardBlockingRulesForBlindOffer()` helpers on `ShippingRulePlan`.
- Extended `RuleTraceEntry` (and `RuleEvaluator::planFor()`) with `addedSpecialServices` so matched `Add special service` rules summarize what they added in the Shipping rules panel.
- Extended `PackageShippingOptions` with `hiddenOffers` and `specialServices` and updated `EloquentPackageShippingWorkflow::prepareRates()` to derive per-rate and per-blind-offer `ruleAnnotations` (`selected`, `addedBy`, `skippedByAutomation`), deterministic hard-block hidden-offer summaries, and rule attribution on both package-level and per-rate special services (without breaking the existing `specialServices['applied']` / `['stripped']` string arrays).
- Updated `App\Filament\Pages\Ship` and `resources/views/filament/pages/ship.blade.php`:
  - Inline Filament badges on rate cards and blind-offer cards for `Selected by: [Rule Name]` / `Cheapest on-time` (or `Cheapest available` on late fallback), `Added by: [Rule Name]`, and `Skipped by automation: [Rule Name]`.
  - Rule-credited special service labels (`[Service] — via [Rule Name]` with lock icon and tooltip) in both Package Details (with a note that rule-added services cannot be removed on the Ship page) and per-rate special-service badges.
  - Compact hidden-rates notice directly beneath the rate list naming the hard-block rule(s) with a **View shipping rules** button that opens and scrolls to the Shipping rules panel.
  - Matched-first **Shipping rules** panel: expanded by default when any rule matched or is unreadable, hiding non-matching rules behind a **Show N non-matching rules** toggle (`toggleNonMatchingRules`), and starting collapsed with *"No shipping rules matched this package — N rules checked"* when zero rules matched.
- Verified with Pint, PHPStan (0 errors), and Pest (`ShipPageRuleVisibilityTest`, `ShipPageClarityTest`, `AddSpecialServiceRuleTest`, `ServiceRoutingTest`, `ShippingRuleSourceTest`, `PackageShippingWorkflowTest`, `BlindPurchaseTest`, `RuleTraceTest`).

### 2026-12-05 — Review follow-ups

- Fixed the accidental triple hidden-rates notice in `resources/views/filament/pages/ship.blade.php` (keeping only the single notice directly beneath the rate list) and asserted `substr_count(..., 'data-testid="hidden-rates-notice"') === 1` in `ShipPageRuleVisibilityTest`.
- Hardened `ShippingRulePlan::introducingRulesFor()` and `introducingRulesForBlindOffer()` to accept `?ShippingMethod $method` and check `allowsForMethod($method)` plus `! $method->allowsUnlistedServices($rate->sourceKind())`, preventing false `Added by` badges for rules that do nothing on the method or sources that already allow unlisted services.
- Distinguished `Cheapest` (no deliver-by date) from `Cheapest on-time` (with a deliver-by date) and `Cheapest available` (late fallback).
- Extracted `ShippingMethod::activeDefaultCarrierServiceIds()` (shared by `UnattendedRateSelector` and `EloquentPackageShippingWorkflow`) and `SpecialServiceResolver::resolveDetailsForPackage()` (eliminating duplicate method/product queries and inline normalization in `prepareRates()`).
- Simplified `RuleEvaluator`'s per-rule special-service collection and extracted `resources/views/filament/pages/partials/ship-rule-trace-item.blade.php` to remove the three duplicated trace-row markup blocks in `ship.blade.php`.
