# New schema, Action Registry, Guardrails end-to-end, and drop Only by rules

Status: done

> *Implements [PRD](../PRD.md) decisions 1 (removal half), 2 (Group A), 3, and 4 (Shipping
> Rules page). Depends on nothing; `02`–`07` build on this.*

## Goal

Replace the single-action `shipping_rules` schema with the extensible Action Registry and
FK-backed targets table, drop `Only by rules` (`excluded_from_rate_shopping`) cleanly so no
orphaned rows remain between slices, introduce the single-evaluation `ShippingRulePlan` DTO,
and ship **Guardrails & Options** (*Hold for a person*, *Price limit*, *Block*) end-to-end
with the new `IF → THEN` authoring form. *(Service Routing arrives in [`02`](02-service-routing-and-allowance.md).)*

## Fix

1. **Clean-cutover migration:**
   - Delete existing `shipping_rules` rows (no live tenant has rules yet).
   - Drop `shipping_rule_targets`, and drop `action`, `sold_through`, and `price_limit` from
     `shipping_rules`; add `group` (`string(32)`, `'guardrail'` or `'routing'`). Keep `name`,
     `priority`, `conditions`, `enabled`, and the `shipping_method_shipping_rule` /
     `client_shipping_rule` pivots (`restrictOnDelete()`).
   - Create `shipping_rule_actions`: `id`, `shipping_rule_id` (FK cascade), `type`
     (`string(64)`), `config` (`json`, nullable), `sort_order` (`unsignedInteger`, default 0),
     timestamps.
   - Create `shipping_rule_action_targets`:
     - `id`, `shipping_rule_action_id` (FK cascade);
     - `carrier_service_id` (nullable FK `restrictOnDelete()`);
     - `carrier_id` (nullable FK `restrictOnDelete()`);
     - `special_service_id` (nullable FK `restrictOnDelete()`);
     - unique index per `(shipping_rule_action_id, <fk>)`;
     - MySQL `CHECK` constraint enforcing `(carrier_service_id IS NOT NULL) + (carrier_id IS NOT NULL) + (special_service_id IS NOT NULL) = 1`.
   - Drop `excluded_from_rate_shopping` from `carrier_service_shipping_method`.
2. **Remove `Only by rules` machinery:**
   - Remove `OffersToListRuleServices`, `ServiceListingOffer`, the **Bought by** select column
     and attach field, the **Rules** column, and the orphan **Remove** action on
     `CarrierServicesRelationManager` (back to a clean default rate-shopping list).
   - Remove `excluded_from_rate_shopping` / `serviceIdsExcludedFromRateShopping()` /
     `onlyByRulesServices()` / `servicesNoRuleBuys()` / `listingOffers()` /
     `partitionByRateShoppingExclusion()` / `reservedForRules` from `ShippingMethod`,
     `MethodSourceAllowance`, `RateSelector`, and `UnattendedRateSelector`.
3. **Action Registry (`ShippingRuleActionHandler` + `ShippingRuleActions`):**
   - Contract with `key()`, `group()`, `label()`, `description()`, `formSchema()`,
     `validate(array $config, array $targets)`, `phrase(ShippingRuleActionModel $action)`.
   - Register the three Guardrail handlers in this slice (`ShippingRuleGroup` enum:
     `Guardrail`, `Routing`):
     - `hold_for_person` — no config, no targets.
     - `price_limit` — `config.price_limit` (USD > 0), optional `config.sold_through`
       (`any`/`direct`/`shopify`/`amazon`), optional service/carrier targets (blank = any
       rate; Shopify's own choice always matched unless `sold_through` excludes Shopify).
     - `block` — `config.applies_to` (`automation` default, or `everyone`),
       `config.sold_through`, service/carrier targets (at least one of targets or
       `sold_through != any`).
   - Validate on save that every action on a rule matches the rule's `group`, and that a rule
     has at least one action.
   - Update `EditCarrier` and `EditCarrierService` delete guards (and `ShippingRule` scopes)
     to check `shipping_rule_action_targets`.
4. **Top-level `all` / `any` condition matching & `ShippingRulePlan`:**
   - Update `ShippingRule::conditionList()` / envelope helpers and `RuleEvaluator` to accept
     `match: 'all'` or `match: 'any'` (anything else stays unreadable).
     - `all`: one `NotMatched` wins over `Unreadable`; otherwise any `Unreadable` is
       unreadable.
     - `any`: one `Matched` wins over `Unreadable`; otherwise any `Unreadable` is unreadable.
   - Treat an unregistered or malformed `shipping_rule_actions.type` / `config` as an
     **unreadable rule** (fail-safe: automation declines and names the rule).
   - Introduce an immutable `ShippingRulePlan` DTO built **once per Package per operation** by
     `RuleEvaluator::planFor(Shipment, ?Package)` containing: holds, hard blocks (`everyone`),
     automation blocks (`automation`), price limits, unreadable rules, empty slots for
     routing rules and special services (populated in `02` and `03`), and the initial
     `RuleTrace`.
   - Thread `ShippingRulePlan` through `EloquentPackageShippingWorkflow` and
     `UnattendedRateSelector` (keeping existing Ship-page highlighting, hard-block purchase
     re-check, decline reasons naming the rule, and decision logging intact).
5. **Authoring UI (`ShippingRuleForm` & `ShippingRulesTable`):**
   - Reorder `ShippingRuleForm` to **`IF → THEN`**:
     1. **When (IF):** Shipping methods (optional for Guardrails), Clients (multi-client
        mode), `Match all / any` toggle, Condition blocks.
     2. **Then (THEN):** Action repeater for Guardrails & Options (1+ actions per rule; only
        fields valid for each chosen action are shown).
     3. **Live summary & Name:** live plain-English sentence updated from form state; Name
        auto-suggested from a concise summary when blank, custom editable.
   - Update `ShippingRulesTable` to show the **Guardrails & Options** tab (no drag-to-reorder;
     `02` adds the **Service Routing** tab), preserving Admin edit / Manager read-only policy
     checks.
   - Update `ShippingRuleFactory` and `demo:provision` to seed guardrail-only example rules
     (international hold on Economy, \$40 price limit, client carrier block).

## Done when

- Migration runs cleanly up/down; MySQL `CHECK` constraint rejects rows in
  `shipping_rule_action_targets` with 0 or 2+ FKs set; `restrictOnDelete()` blocks deleting
  a carrier or service referenced by a rule action.
- `Only by rules` / `Bought by` / `OffersToListRuleServices` are completely removed with no
  dead code or stale warnings.
- Tests cover:
  - `all` and `any` condition matching, including `Unreadable` precedence in both modes;
  - unreadable/unregistered action types failing safe (automation declines naming the rule);
  - multi-action Guardrails rule (e.g., Price limit + Block on one rule);
  - `Block (Everyone)` hiding offers on Ship and refusing attended purchase; `Block
    (Automation only)` skipping automation while allowing attended purchase;
  - `Price limit` with and without targets, including Shopify's own choice and `sold_through`;
  - `Hold for a person` declining automation and clearing Ship default highlight;
  - single evaluation of `ShippingRulePlan` per Package per operation;
  - `IF → THEN` form create/edit/auto-name and Admin vs. Manager permissions.

## Comments

### 2026-12-04 — Implemented

- Added clean-cutover migration `2026_12_04_194500_redesign_shipping_rules_schema.php`: clears `shipping_rules`, drops `shipping_rule_targets` and legacy `action`/`sold_through`/`price_limit` columns, adds `shipping_rules.group`, creates `shipping_rule_actions` and FK-backed `shipping_rule_action_targets` (with `restrictOnDelete()` on `carrier_service_id`/`carrier_id`/`special_service_id`, short unique indexes, and single-FK enforcement via MySQL/MariaDB `CHECK` constraint + SQLite `BEFORE INSERT`/`BEFORE UPDATE` triggers), and drops `carrier_service_shipping_method.excluded_from_rate_shopping`.
- Removed `Only by rules` machinery (`OffersToListRuleServices`, `ServiceListingOffer`, `AutomationSelectionMode`, `RuleComparison`, `RulePreference`, `RuleEvaluationResult`, legacy `App\Enums\ShippingRuleAction`, **Bought by** / **Rules** / orphan **Remove** on `CarrierServicesRelationManager`, `serviceIdsExcludedFromRateShopping()`, `onlyByRulesServices()`, `servicesNoRuleBuys()`, `listingOffers()`, `partitionByRateShoppingExclusion()`, and `reservedForRules`).
- Implemented the Action Registry (`ShippingRuleActionHandler`, `ShippingRuleActions`, `ShippingRuleGroup`, `ShippingRuleBlockScope`, `ShippingRuleAction` and `ShippingRuleActionTarget` models) and the three Guardrail handlers (`hold_for_person`, `price_limit`, `block`) with group/cardinality validation and updated `EditCarrier`/`EditCarrierService` delete-guard scopes (`scopeNamingCarrier`, `scopeNamingService`, `scopeNamingSpecialService`).
- Updated `ShippingRule` condition envelopes and `RuleEvaluator::planFor()` to support `match: 'all'` and `match: 'any'` with `Unreadable` precedence, fail-safe handling for unreadable/unregistered/malformed actions, and immutable once-per-package `ShippingRulePlan` threaded through `EloquentPackageShippingWorkflow` and `UnattendedRateSelector` (with unattended Holds short-circuiting before carrier quoting and multi-action trace support).
- Reordered `ShippingRuleForm` to `IF → THEN → Summary & Name` (optional methods for Guardrails, `Match all / any` toggle, action repeater showing only valid fields per handler, live plain-English summary, auto-suggested editable Name), updated `ShippingRulesTable` / `ListShippingRules` to the non-reorderable **Guardrails & Options** tab preserving Admin/Manager permissions, and updated `ShippingRuleFactory` and `demo:provision` to seed guardrail-only example rules (international hold on International Economy, \$40 price limit, OnTrac carrier block on default client).
- Verified with PHPStan (0 errors), Pint, and Pest across unit, model, evaluator, workflow, Filament, authorization, demo provisioning, and cross-feature suites.

### 2026-12-04 — Review follow-ups

- Tagged the single-FK `CHECK` constraint, `restrictOnDelete()`, and migration down/up tests in `ShippingRuleTest` with `->group('mysql')` so CI's MySQL 8.4 job exercises them directly (with safe transaction re-open after DDL for `RefreshDatabase`).
- Removed dead code (`MethodSourceAllowance`, `ShippingRule::scopeNamingSpecialService`, `RuleTrace::routing()`) and unreachable hold/blind-offer branches in `UnattendedRateSelector::decide()`. Retained `PreferFallback` and the routing cases in `RuleTraceEffect` intentionally for slice `02` (documented on the enums).
- Hardened `ShippingRuleForm` so `dehydrate()` preserves an existing record's `group` rather than defaulting to `guardrail`, and `hydrate()` keeps unregistered actions in the repeater so validation fails explicitly instead of silently deleting them on save.
- Cleaned up stale old-action wording in doc comments and `PackageShippingWorkflowTest` names.
- Note for pre-existing demo tenants: tenants provisioned before this slice retain USPS Priority Mail attached to `Standard Ground` (previously excluded via `excluded_from_rate_shopping`); resetting the demo or detaching it restores the ground-only list until slice `02` restores the Hawaii/Alaska routing rule.
