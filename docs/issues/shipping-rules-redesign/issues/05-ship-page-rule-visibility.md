# Ship page rule visibility

Status: ready-for-agent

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
