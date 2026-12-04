# Add special service rule action

Status: ready-for-agent

> *Implements [PRD](../PRD.md) decision 2 (`Add special service` in Group A) and decision 3
> (Phase 1 special-service merge). Depends on
> [`01`](01-schema-action-registry-and-guardrails.md).*

## Goal

Allow Guardrails & Options rules to conditionally add wired delivery special services
(Signature Required, Adult Signature Required, Declared Value, Saturday Delivery) in either
*Required* or *When supported* mode—reusing `SpecialServiceResolver` and applying to both
automated and attended purchases.

## Fix

1. **Register `add_special_service` handler in `ShippingRuleActions`:**
   - Belongs to `ShippingRuleGroup::Guardrail` (can combine with other guardrail/option
     actions on the same rule, e.g., *Order ≥ \$300 → Require Signature + Add Declared
     Value*).
   - Target: exactly one active, non-compliance delivery `SpecialService` stored via
     `shipping_rule_action_targets.special_service_id` (`restrictOnDelete()`). Only active
     services with `category != 'compliance'` are offered in the picker (alcohol/hazmat stay
     product-driven).
   - Config: `mode` = `'required'` (*Required — exclude services that can't support it*) or
     `'default'` (*When supported — add where available*).
   - Sentence phrase: e.g., *"require Signature Required"* or *"add Declared Value when
     supported"*.
   - Update `SpecialService` deletion guard (if editable/deletable) to respect
     `shipping_rule_action_targets.special_service_id`.
2. **Phase 1 integration via `ShippingRulePlan` (evaluated once per Package):**
   - `RuleEvaluator::planFor()` collects all matching `add_special_service` actions into
     `ShippingRulePlan::$specialServices` (recording code, mode, rule ID, and rule name).
   - Update `SpecialServiceResolver::resolveByModeForPackage(Package $package, ?ShippingRulePlan $plan = null)`
     (and `resolveForPackage()` / `resolveForPackageAndRate()`) to merge `$plan`'s `required`
     and `default` codes with method-level special services and product compliance, then run
     existing `supersedeByMode()` (e.g., required Adult Signature supersedes plain Signature;
     a required code from a rule overrides a default code from the method and vice versa).
   - Ensure `RateRequest::fromPackage()`, `ShippingRateService`, `UnattendedRateSelector`,
     and `EloquentPackageShippingWorkflow` pass the **same** `ShippingRulePlan` into
     `SpecialServiceResolver` so rules are evaluated once per Package per operation and
     quoted special services, Offer fingerprints, and purchase requests always agree.
3. **Declared value & attended purchase semantics:**
   - `declared_value` reuses `SpecialServiceResolver::orderValueForPackage()` /
     `declaredValueForPackage()` (single-package shipment value; multi-package per-package
     item sum; converted to USD at the pinned ECB rate) and surfaces
     `MissingDeclaredValueException` when no value can be derived.
   - Rule-added special services apply to **attended Ship page purchases as well as
     automation**. Packers cannot remove any rule-added special service on the Ship page; to
     change it, an Admin edits or disables the rule.
   - Because special services enter `RateRequest::fromPackage()`, they are bound into the
     Offer fingerprint: editing or disabling a special-service rule between quote and
     purchase invalidates the cached Offer (intended behavior).
4. **Update `demo:provision`:** add a conditional Signature Required / Declared Value example
   rule (e.g., orders ≥ \$300 to residential addresses).

## Done when

- Tests cover:
  - rule adding `signature_required` (`required` mode) excludes carrier services that don't
    support it and sends signature on the rate + purchase request;
  - rule adding `declared_value` (`default` mode) sends per-package USD declared value
    (single-package shipment value and multi-package item sum) and doesn't exclude services
    that don't support declared value;
  - `supersedeByMode()` combining a method-level `signature_required` with a rule-level
    `adult_signature_required` (and vice versa);
  - multi-action rule adding both Signature and Declared Value on the same conditions;
  - compliance services (`alcohol`, `hazmat_*`) cannot be selected in the rule picker;
  - attended Ship purchase receives rule-added special services and editing the rule between
    quote and purchase invalidates the Offer fingerprint;
  - `RuleEvaluator::planFor()` is called once per Package per quote/auto-ship flow (no
    re-evaluation drift between `SpecialServiceResolver`, `ShippingRateService`, and
    `UnattendedRateSelector`).
