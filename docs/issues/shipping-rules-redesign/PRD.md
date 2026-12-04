# Shipping rules redesign

Status: reference

> *Supersedes [`archive/shipping-rules/PRD.md`](../archive/shipping-rules/PRD.md). Designed
> 2026-12-04 and revised the same day after an independent review: removes the `Only by
> rules` split, separates Guardrails & Options from Service Routing, adds special-service
> rules, makes rule effects visible on the Ship page and via a dry-run tester, and slices
> the work vertically.*

## Goal

Make shipping rules understandable in one place—without the `Only by rules` split,
overlapping actions, or hidden effects—while keeping the rule engine easy to extend.

## Today (at `18743e49`)

What already exists and should be **reused, not rebuilt**:

- **Condition engine:** `ShippingRuleCondition` contract, `ShippingRuleConditions` registry,
  `RuleContext` (with validated destination and US-territory normalization), tri-state
  `RuleConditionOutcome` (`Matched`, `NotMatched`, `Unreadable` with fail-safe decline), and
  the `{match: "all", conditions: [...]}` JSON envelope. Eight conditions are built:
  Destination, Postal code, Address type, Package weight, Order value, Item count, Sales
  channel, and Amazon program.
- **Trace, Ship highlighting, and declines:** `RuleTrace`, structured decision logging in
  `UnattendedRateSelector::recordDecision()`, decline messages naming the rule (Batch Ship
  and Pack banner), and Ship page highlighting driven by `UnattendedRateSelector::selectAmongQuoted()`.
- **Special services:** `SpecialServiceResolver` resolves method-level `required` and
  `default` special services plus product compliance, handles `supersedeByMode()` (adult
  signature over plain signature), and computes per-package USD `declared_value` via
  `orderValueForPackage()` / `declaredValueForPackage()` (single-package shipment value;
  multi-package item sum).
- **Permissions and delete guards:** Rules and method configuration are Admin-only to edit
  and Manager read-only (`warehouse-permissions/02`). `shipping_method_shipping_rule` and
  `client_shipping_rule` use `restrictOnDelete()` plus `ShippingRule::scopeScopedOnlyTo()`
  so deleting a method or client cannot widen a rule to "all".

What is **causing complexity and being replaced**:

- **The `Only by rules` split (ADR-0006 decision 7):** One intent (*"For Hawaii on Ground,
  use USPS Priority Mail"*) lives in two places—`excluded_from_rate_shopping` (*Bought by*)
  on `CarrierServicesRelationManager` and a rule on the Shipping Rules page. That forced a
  save-time modal (`OffersToListRuleServices`), Amazon-any-service modal caveats, live "Does
  nothing on X methods" warnings, orphaned-service **Remove** actions, and `Also compare` as
  a workaround.
- **Overloaded actions and mixed priority:** Five flat actions (`Never use`, `Don't buy
  automatically`, `Hold for a person`, `Try first`, `Also compare`) mix four cumulative
  actions with one priority-ordered action (`Try first`, reordered on a separate tab). Price
  caps hide inside `Don't buy automatically`, *"X or nothing"* takes two duplicate rules,
  Shopify's automatic choice hides behind an empty Services field, and every new action adds
  nullable columns and cross-field validation (`ShippingRule::incoherence()`).
- **Fragmented UI and buried effects:** `ShippingRuleForm` reads backward (*Where → What →
  Conditions*); `ApplicableShippingRulesRelationManager` is read-only; the Ship page hides
  rules in a collapsed panel mixed with non-matching rules and shows no per-rate rule badges;
  there is no dry-run tester.

No live tenant has rules yet. **This is a clean cutover:** existing rule rows are replaced
rather than converted, and `demo:provision` seeds updated examples.

## What rules are for

**A shipping method defines the baseline (default rate-shopped services, allowed postage
sources, delivery commitment, and late-rate fallback). Shipping rules adjust that behavior
for matching packages.**

Rules are for:
- **Guardrails & package options:** holding packages for a person, capping auto-buy label
  cost, blocking carriers/services/sources, and adding special services (signature, declared
  value insurance, Saturday delivery).
- **Service routing:** preferring or requiring specific services (or Shopify's automatic
  choice) for matching packages, or widening the method's rate-shopping pool conditionally.

Rules are not for:
- **Carrier capability & compliance.** PO Box (`can_ship_to_po_boxes`), military
  (`can_ship_to_military_addresses`), address-length limits, alcohol, and hazmat rules remain
  enforced automatically at rating.
- **Bypassing postage-source consent.** A rule never enables Direct, Amazon Buy Shipping, or
  Shopify postage on a method that doesn't allow that source, or on a connection that does
  not sell postage.
- **Carrier account billing, customs/duties terms, or packaging.** Owned by
  `CarrierAccountScope`, `CustomsTermsResolver`, and `BoxSize`.
- **Order-intake changes** (assigning a Shipping Method, assigning a Location, or holding an
  order before picking). Those belong to a future import-time automation feature.

Rules run **per Package**.

---

## Decisions

### 1. Drop `Only by rules` — redefine the allowance

**Rewrites ADR-0006 decision 7**, and updates the allowance definition in `CONTEXT.md` and
`AGENTS.md`.

- **New allowance definition:** For a given Package, a method's unattended allowance is:
  1. the method's **default listed services** (`shipping_method.carrierServices`), **plus**
  2. any active catalog services **introduced by matching Service Routing rules** for that
     Package,
  sold through the method's allowed **Postage Sources** (and connections that sell postage),
  plus any service on an Amazon Buy Shipping row configured for *any service*, and Shopify's
  own choice when the Shopify row allows it.
- **Method → Services becomes a flat default rate-shopping list.** Remove
  `excluded_from_rate_shopping`, the **Bought by** column/select, the save-time
  `OffersToListRuleServices` modal, orphaned-service **Remove** actions, and the
  Amazon-any-service listing caveat.
- **Quoting rule-introduced services:** When a matching Service Routing rule (`Prefer`,
  `Require`, or `Also rate-shop`) names a service not in the method's default list,
  `ShippingRateService` quotes it **for that matching package only**, passing through the
  same active-service, active-carrier, PO Box/military, address-length, and postage-source
  gates.
  - Note: UPS, FedEx, and USPS return all services in one rate call per carrier, so this
    avoids an extra carrier API call only when the introduced service's *carrier* isn't
    already on the method. The primary wins are single-place configuration, removing the
    `Only by rules` machinery, and keeping the Ship page free of services that don't apply to
    the package.
- **Auditability on the Method page:** Below the method's default Services list, show a
  read-only **"Also used by rules"** summary derived live from enabled Service Routing rules,
  naming each service and linking to the rule(s) that use it.
- **Replacing "listed for packers, never auto-bought":** Previously a service could be
  listed as *Only by rules* with no rule so packers saw it while automation skipped it. The
  explicit replacement is listing the service on the method plus an unconditional
  **Block (Automation only)** rule for that service.
- **Preventing cross-method leakage:** Every Service Routing rule **must specify at least
  one Shipping Method** (blank = "all methods" is disallowed). Guardrails & Options rules may
  leave Shipping Methods blank to apply across all methods.
  - Deleting a method that is a Routing rule's only method is blocked by the existing
    `restrictOnDelete()` FK and `scopeScopedOnlyTo` guard; the editor refuses saving a
    Routing rule with zero methods.

### 2. Two rule groups with clear, non-overlapping actions

Every rule belongs to one of two groups (`group`: `guardrail` | `routing`), making priority
semantics and method scope self-evident:

#### Group A: Guardrails & Options
- **Evaluation:** Every matching rule applies. Order does not matter (no priority or
  reordering).
- **Scope:** Zero or more Shipping Methods (blank = all methods) and zero or more Clients
  (blank = all clients, multi-client mode only).
- **Multi-action:** One Guardrails & Options rule may carry **one or more actions** (e.g.
  *When order value ≥ \$300 → Require Signature + Add Declared Value + Block USPS*), avoiding
  duplicated conditions.

| Action | What it does | Configuration |
|---|---|---|
| **Hold for a person** | Automation buys nothing for matching packages; names the rule in the decline reason and Ship banner. | — |
| **Price limit** | Automation skips rates whose quoted total exceeds `$X` USD (and unknown-price rates / blind purchases within its scope). Packers can still buy them. | Max price (USD > 0); optional filter: Services, Carriers, *Sold through* (blank = any rate). Shopify's own choice is always matched unless *Sold through* rules out Shopify. |
| **Block** *(Don't use)* | Excludes matching carriers, services, and/or *Sold through* source. | Services, Carriers, *Sold through* (at least one required); **Applies to:** *Automation only* (default — packers can still pick it) or *Everyone* (hidden on Ship page and refused at purchase). |
| **Add special service** | Adds a wired delivery special service (`signature_required`, `adult_signature_required`, `declared_value`, `saturday_delivery`) to the package's rate and label requests. | One active delivery Special Service; **Mode:** *Required* (exclude services that can't support it) or *When supported* (add where available). |

**Special-service behavior (affects packers as well as automation):**
- Rule-added special services merge into `SpecialServiceResolver::resolveByModeForPackage()`
  alongside method special services and product compliance, then run through
  `supersedeByMode()`.
- Because special services enter `RateRequest::fromPackage()`, they **apply to attended Ship
  page purchases as well as automation** (unlike Hold or Automation-only Block): packers see
  which rule added the special service and **cannot remove any rule-added special service on
  the Ship page** (to change it, edit or disable the rule). They also enter the Offer
  fingerprint, so editing a special-service rule between quote and purchase invalidates the
  cached Offer (intended behavior).
- `declared_value` reuses `SpecialServiceResolver::orderValueForPackage()` and
  `declaredValueForPackage()` (single-package shipment value; multi-package per-package item
  sum; converted to USD at the pinned ECB rate).
- Only active, non-compliance delivery special services are offered in the rule picker
  (alcohol and hazmat remain compliance-driven from products).

#### Group B: Service Routing
- **Cardinality:** **Exactly one action per Service Routing rule** (prevents mixing `Prefer`
  with `Also rate-shop` on one rule).
- **Scope:** **At least one Shipping Method required**; zero or more Clients (blank = all
  clients).
- **Targets:** **Services only** (no whole-carrier target), OR an explicit **"Shopify's
  automatic choice"** target when a method in scope allows Shopify's own choice.
  - Because carrier targets are excluded from Service Routing, **unmapped Amazon Buy
    Shipping services cannot be routed by a rule** (intended; map the service to the catalog
    to route it—unmapped offers still compete in rate shopping when the method's Amazon row
    allows *any service*).
- **Sold through:** Shown only when at least one method in scope allows Amazon Buy Shipping
  or Shopify postage. *Any* ranks priced offers only (never blind purchases).
  - **Source-mismatch warning:** If a routing rule targets *Shopify's automatic choice* or a
    specific *Sold through* source on a method that doesn't allow that source (e.g., mixed
    methods in scope where only some allow Shopify), the editor and Method Playbook show a
    clear inline warning naming the affected method(s).
- **Actions & fallback order:**

| Action | Priority | What it does |
|---|---|---|
| **Prefer** *(try first)* | **Priority-ordered** (shared priority list with *Require*) | Buys the cheapest **on-time** surviving offer among its services (or Shopify's automatic choice, which is undated and bought regardless of due-by). When none qualifies (not quoted, blocked, late, or held for duties terms), **continues to the next matching Prefer/Require rule in priority order**. |
| **Require** *(only these)* | **Priority-ordered** (shared priority list with *Prefer*) | Buys the cheapest **on-time** surviving offer among its services (or Shopify's automatic choice). When none qualifies, **stops and holds for a person** naming the rule—never continues to lower-priority routing rules or rate shopping. |
| **Also rate-shop** | **Additive** (every matching rule stacks; no priority order) | Quotes and includes its services in the method's rate-shopping pool (and in the fallback pool if every matching *Prefer* falls through). Priced sources only (never Shopify). |

- **Why `Prefer` falls through to the next matching routing rule:** If a broad `Prefer`
  (*Hawaii → USPS Priority*) is ranked above a narrow `Require` (*≥10 lb → UPS Ground*), a
  12 lb Hawaii package where Priority is unavailable or late continues to the `Require` rule
  instead of silently jumping straight to rate shopping. Only when every matching rule in the
  priority list was `Prefer` and fell through (or none matched) does automation fall back to
  rate shopping (method defaults + stacked `Also rate-shop` services).
- **Guardrails always win over Service Routing:** A Hold, Block, or Price limit always
  overrides a matching `Prefer`, `Require`, or `Also rate-shop` rule.
- **Priority visibility:** Only `Prefer` and `Require` rules can be dragged into priority
  order. `Also rate-shop` rules are listed in their own subsection below them so users never
  wonder why dragging affects some rules and not others.

### 3. Schema, FK-backed targets, Action Registry, and 3-phase evaluation

- **Schema:**
  - `shipping_rules`: `id`, `name`, `group` (`guardrail` | `routing`), `priority` (used by
    `Prefer`/`Require` only), `conditions` JSON (`{match: 'all'|'any', conditions: [...]}`),
    `enabled`, timestamps.
  - `shipping_method_shipping_rule` and `client_shipping_rule`: unchanged (`restrictOnDelete()`
    on method/client).
  - `shipping_rule_actions`: `id`, `shipping_rule_id` (FK cascade), `type` (string handler
    key), `config` JSON (scalar options only: `price_limit`, `sold_through`, `applies_to`,
    `special_service_mode`, `shopify_auto`), `sort_order`.
  - `shipping_rule_action_targets`: real SQL foreign keys using nullable typed columns
    (matching the existing `shipping_rule_targets` pattern):
    - `id`
    - `shipping_rule_action_id` (FK cascade)
    - `carrier_service_id` (nullable FK `restrictOnDelete()`)
    - `carrier_id` (nullable FK `restrictOnDelete()`)
    - `special_service_id` (nullable FK `restrictOnDelete()`)
    - Unique indexes per `(shipping_rule_action_id, <fk>)`.
    - A MySQL `CHECK` constraint requiring **exactly one** of the three FK columns to be
      non-null on every row.
    Keeping entity references in real FK columns prevents silent dangling IDs from raw DB
    deletes, while keeping scalar options in `config JSON` avoids migrations for future
    scalar settings.
- **Action Registry (`ShippingRuleActionHandler`):**
  - One class per action type: `key()`, `group()`, `label()`, `description()`,
    `formSchema()`, `validate()`, `phrase()`.
  - Each action validates that it belongs to the rule's `group` (and Routing rules allow
    exactly one action).
  - An unregistered or malformed action type is treated as **unreadable** and fails safe
    (automation declines and names the rule), matching unreadable conditions.
- **Condition matching (`all` / `any`):**
  - Extend `RuleEvaluator` to read `match: 'all'` or `match: 'any'` from the existing
    `conditions` JSON envelope:
    - `all`: one `NotMatched` decides `NotMatched` even if another is `Unreadable`; otherwise
      any `Unreadable` makes the rule unreadable.
    - `any`: one `Matched` decides `Matched` even if another is `Unreadable`; otherwise any
      `Unreadable` makes the rule unreadable.
    - Empty conditions match every shipment in scope.
- **3-Phase Shipping Evaluation Pipeline (evaluated once per Package per operation):**
  Phase 1 evaluates rules **once** for a Package and produces a single immutable
  `ShippingRulePlan` DTO (holds, added special services, extra candidate services, blocks,
  price limits, ordered routing rules, unreadable rules, and initial trace). Every consumer
  (`SpecialServiceResolver`, `ShippingRateService`, `UnattendedRateSelector`, the Ship page,
  and the dry-run tester) reads that same plan so quoted special services, quoted candidate
  services, selection, and UI trace can never disagree or drift mid-request.

  1. **Phase 1 — Pre-quote Plan** *(before carrier API calls)*:
     - Evaluate in-scope enabled rules against `RuleContext`.
     - Any unreadable condition or action → fail safe (automation declines).
     - Collect **Holds** (unattended paths decline without quoting; Ship page still quotes so
       a packer can choose a rate).
     - Collect **Added special services** (`required` / `default`) → merge into
       `SpecialServiceResolver`.
     - Collect **Extra candidate services** from matching `Prefer`, `Require`, and `Also
       rate-shop` rules → pass to `ShippingRateService` alongside method defaults.
  2. **Phase 2 — Offer Filtering & Per-Rate Annotations** *(after quotes return)*:
     - Hard `Block` (*Everyone*) → remove offers from Ship page and automation, recording
       hidden counts and rule names; re-checked at attended purchase.
     - Soft `Block` (*Automation only*) and `Price limit` → keep offers visible for packers,
       attaching structured per-rate annotations (`ruleId`, `ruleName`, `reason`).
  3. **Phase 3 — Selection**:
     - If held → decline automation, highlight nothing on Ship page, show hold banner.
     - Walk matching `Prefer` / `Require` rules in priority order:
       - Buy cheapest on-time surviving offer among the rule's targets (or matching blind
         offer).
       - If none qualifies on `Prefer` → record fallback in trace and continue to next
         matching routing rule.
       - If none qualifies on `Require` → decline automation naming the rule (packers can
         still pick on Ship).
     - Otherwise → rate-shop surviving offers across method defaults + stacked `Also
       rate-shop` services, applying the method's on-time / late-rate and OTDR policies.
     - Attach winning annotation (`Selected by: [rule]` or `Cheapest on-time`) and structured
       `RuleTrace` for the Ship page, Batch Ship, and decision logs.

### 4. Authoring UX: `IF → THEN` and single-place setup

- **`IF → THEN` form flow:**
  1. **When (IF):** Shipping methods (required for Service Routing; optional for Guardrails &
     Options), Clients (multi-client mode), `Match all / any`, Condition blocks.
  2. **Then (THEN):** Action(s) with only valid fields shown—no empty-field tricks.
  3. **Live summary & Name:** A live plain-English sentence updates as the admin edits.
     **Name** is auto-suggested from a concise default if left blank, or custom editable
     (decline reasons still show the rule's name).
- **Editable from both entry points:**
  - **Shipping Rules page** (top-level nav, Admin edit / Manager view): Two clear tabs—
    **Guardrails & Options** and **Service Routing** (with drag-to-reorder on
    `Prefer`/`Require` rules, and `Also rate-shop` listed cleanly below).
  - **Shipping Method page — Automation Playbook:** Replaces the read-only *Rules that apply
    here* tab with a unified view showing, in execution order:
    1. Guardrails & Options applying to this method (inline **+ Add** and **Edit** for
       method-scoped rules; links to global rules)
    2. Service Routing rules for this method (inline **+ Add**, **Edit**, **Delete**, and
       priority ordering)
    3. Default rate-shopped services + read-only **"Also used by rules"** summary
    4. Postage Sources / OTDR requirements and Late-rate policy summary
  - **Client page** (multi-client mode): Read-only **Shipping Rules** tab listing every rule
    scoped to that client, with a shortcut to create a rule for that client.
- **Optional Rule Templates (Slice `07`):** One-click starters on `+ Add rule` (*Hold orders
  for review*, *Cap label price*, *Require signature / insurance*, *Route region or weight*,
  *Block carrier or service*, *Start from scratch*) that pre-populate the standard form.

### 5. Unmistakable visibility: Ship Page & Dry-Run Tester

- **Ship page inline annotations:**
  - Highlighted rate card shows a badge: `Selected by: [Rule Name]` or `Cheapest on-time`.
  - Rule-introduced rate cards show `Added by: [Rule Name]`.
  - Automation-skipped rates (soft `Block` or `Price limit`) show
    `Skipped by automation: [Rule Name]`.
  - Rule-added special services show which rule requested them (e.g., `Signature Required —
    via High-Value Orders`).
  - If a hard `Block` (*Everyone*) hid quoted offers, show a compact notice directly below
    the rate list (*"2 rates hidden by rule: Never OnTrac"*) with details expandable.
  - The **Shipping rules** panel shows **matched rules by default**, with a toggle to show
    non-matching rules.
- **Dry-run "Test rules" simulator** (accessible from Shipping Rules and Shipping Method
  pages; **Phase 1 only — zero carrier API calls, no live prices**):
  - Pick an existing open **Shipment** (loading its real data and package weight if a Package
    Draft exists) **or** enter hypothetical inputs (Method, Client, Destination
    country/region/postal code, Address type, Weight, Order value, Item count, Channel, Amazon
    program).
  - Clearly states that it checks **which rules apply, not which rate wins on price** (since
    no carriers are quoted), and displays the resulting `ShippingRulePlan`:
    - **Automation status:** Ready to rate-shop / Held by `[Rule]` / Declined (unreadable)
    - **Special services added:** e.g., `Signature Required (Required)`, `Declared Value
      (When supported)` — for hypothetical inputs without a real Package, `Declared Value`
      shows as *"Will be added (amount computed from package value at shipping)"* rather than
      a dollar amount; for a real Shipment with a Package Draft, it shows the computed USD
      amount when available.
    - **Blocked:** hard blocks and automation-only blocks
    - **Price cap:** e.g., `$40.00 max (any rate)`
    - **Service routing:** matching `Prefer` / `Require` chain in priority order + fallback
      behavior
    - **Services that will be quoted:** method defaults + rule-introduced services (filtered
      by method's allowed postage sources)
    - **Rule-by-rule trace:** matched rules and the deciding condition on non-matching rules.

---

## Example rules

| Group | Rule |
|---|---|
| Guardrails & Options | On Economy: when destination is international → **Hold for a person** |
| Guardrails & Options | For every shipment → **Price limit:** skip rates over \$40.00 |
| Guardrails & Options | When order value ≥ \$300 AND address is residential → **Add special service:** Signature Required (Required) + **Add special service:** Declared Value (When supported) |
| Guardrails & Options | For Client X: for every shipment → **Block:** OnTrac (Everyone) |
| Service Routing | On Ground: when destination is AK, HI, or PR → **Prefer:** USPS Priority Mail (fall through if unavailable/late) |
| Service Routing | On Ground: when package weight ≥ 10 lbs → **Require:** UPS Ground (hold if unavailable/late) |
| Service Routing | On Ground: when package weight ≥ 5 lbs → **Also rate-shop:** UPS Ground |
| Service Routing | On Economy: when channel is Shopify → **Prefer:** Shopify's automatic choice |

---

## Deferred

- **Order Intake rules** (assign Shipping Method, assign fulfillment Location, hold orders
  before picking/packing). Adding a `stage` column and Shipment-only evaluation context when
  that feature is built is straightforward.
- **Price limit as `% of order value`** (new option on the `PriceLimit` action handler).
- **"Quote other services" escape hatch** on the Ship page for packers wanting an off-method
  service on a non-matching package.
- **Additional conditions:** package dimensions / longest side / volume, PO Box & Military
  address types, product tags / SKUs, package item value vs. order value, Location scope.
- **Manager sign-off workflow** on holds; nested `AND`/`OR` condition groups; audit-log
  entries per package decision.

---

## Slices

| Issue | Scope | Depends on |
|---|---|---|
| [`01`](issues/01-schema-action-registry-and-guardrails.md) | **New schema + Guardrails end-to-end + drop `Only by rules`:** clean-cutover migration (`shipping_rules` with `group`, `shipping_rule_actions`, FK-backed `shipping_rule_action_targets` with single-FK `CHECK` constraint, drop `excluded_from_rate_shopping`), Action Registry, `all`/`any` condition matching, `ShippingRulePlan` evaluated once per Package per operation, `Hold`, `Price limit`, and `Block` (Automation only / Everyone) handlers, remove `Bought by` / `OffersToListRuleServices` / orphan cleanup, update `RuleEvaluator` + `UnattendedRateSelector` for guardrails, new `IF → THEN` authoring form + `ShippingRulesTable` (Guardrails & Options tab), and seed guardrail-only `demo:provision` examples *(Service Routing arrives in `02`)* | — |
| [`02`](issues/02-service-routing-and-allowance.md) | **Service Routing + allowance update:** `Prefer`, `Require`, and `Also rate-shop` handlers (one action per Routing rule, ≥1 method required, explicit Shopify auto target, source-mismatch warnings); priority fall-through from `Prefer` to next matching rule and hold on `Require`; wire Phase 1 rule-introduced services into `ShippingRateService`; Service Routing tab + add routing examples to `demo:provision`; rewrite ADR-0006 decision 7, `CONTEXT.md`, and `AGENTS.md` | `01` |
| [`03`](issues/03-add-special-service-action.md) | **`Add special service` action:** handler for wired delivery special services (`Required` / `When supported`), Phase 1 wiring into `SpecialServiceResolver` and `RateRequest::fromPackage()` (affecting attended & unattended purchases and Offer fingerprints), and UI support in Guardrails & Options | `01` |
| [`04`](issues/04-method-automation-playbook-and-client-tab.md) | **Method Automation Playbook & Client Rules tab:** inline create/edit/delete/reorder on the Shipping Method page with unified Automation Playbook + read-only *"Also used by rules"* summary on Services; read-only Shipping Rules tab on Client page (multi-client mode) | `02` |
| [`05`](issues/05-ship-page-rule-visibility.md) | **Ship page visibility:** per-rate annotations and inline badges (`Selected by`, `Added by`, `Skipped by automation`), rule-credited special-service labels, compact hidden-rates notice for hard blocks, and matched-first rules panel | `02`, `03` |
| [`06`](issues/06-dry-run-rule-tester.md) | **Dry-run "Test rules" simulator:** zero-API simulator on Shipping Rules and Shipping Method pages accepting an existing open Shipment or hypothetical package inputs, displaying the full Phase 1 plan, policy summary, services to be quoted, and per-rule trace | `02`, `03` |
| [`07`](issues/07-rule-templates.md) | *(Optional)* **Rule Templates:** one-click starters on `+ Add rule` (hold review, price cap, signature/insurance threshold, region/weight routing, block carrier/service, custom) pre-populating the standard form | `02`, `03` |
