# Method Automation Playbook and Client Rules tab

Status: done

> *Implements [PRD](../PRD.md) decision 1 ("Also used by rules" summary) and decision 4
> (editable from both Shipping Rules and Shipping Method, plus Client Rules tab). Depends on
> [`02`](02-service-routing-and-allowance.md).*

## Goal

Make a Shipping Method page the complete, single-place view of how that method ships—with
inline rule creation, editing, deletion, and priority ordering—and give multi-client
operators a read-only rules view on each Client page.

## Fix

1. **Method Services tab — "Also used by rules" summary:**
   - Below the method's editable default rate-shopping services table in
     `CarrierServicesRelationManager`, display a read-only **"Also used by rules"** section
     derived live from enabled Service Routing rules targeting this method that name services
     not in the default list.
   - Show each service (carrier + name) and link to the enabled rule(s) using it (with client
     scope in multi-client mode). Hidden when no rule introduces extra services.
2. **Method Automation Playbook (replaces read-only `ApplicableShippingRulesRelationManager`):**
   - Present the method's automation behavior in clear execution order on the Shipping Method
     Edit page (and read-only on the Manager's View page):
     1. **Guardrails & Options** applying to this method:
        - Lists both method-scoped and all-method rules (all-method rules clearly badged as
          *All methods* and linking to edit on Shipping Rules so an admin doesn't accidentally
          change a global rule thinking it's local).
        - Inline **+ Add guardrail**, **Edit**, **Toggle enabled**, and **Delete** actions
          for rules scoped to this method (pre-populating this Shipping Method on create).
     2. **Service Routing** for this method:
        - Shows `Prefer` / `Require` rules in priority order with inline **+ Add routing
          rule**, **Edit**, **Delete**, and **drag-to-reorder** priority (for Admin), plus
          any `Also rate-shop` rules listed in a clearly labeled additive subsection below.
        - Shows inline source-mismatch warnings where a rule's *Sold through* or *Shopify's
          automatic choice* isn't permitted by this method's postage sources.
     3. **Baseline policy summary** (read-only recap right inside the playbook):
        - Default rate-shopped services count/list, allowed Postage Sources (including Amazon
          *any service* and OTDR protection requirements), and delivery commitment /
          late-rate fallback setting—so an operator can read the whole decision chain on one
          screen.
   - Respect `ShippingRulePolicy` throughout: Managers see the full Playbook read-only with
     no create/edit/delete/toggle/reorder controls; Admins have full inline management.
3. **Client page — read-only Shipping Rules tab (multi-client mode):**
   - Add a `ClientShippingRulesRelationManager` on `ClientResource` (visible when
     `multi_client_enabled` is on and the user can `viewAny` `ShippingRule`).
   - Lists every rule scoped to that client (showing group, sentence, methods, enabled state,
     linked to edit/view) plus an Admin-only **+ Add rule for [Client]** shortcut opening the
     Shipping Rules create page pre-filled with that client.

## Done when

- Tests cover:
  - Method Services tab shows **"Also used by rules"** for active Service Routing targets not
    in the method's default list, omits default services, and disappears when the rule is
    disabled or deleted;
  - Admin can create (pre-scoped to the method), edit, toggle, delete, and reorder Routing
    rules directly from the Shipping Method Playbook;
  - all-method guardrails appear in the Playbook clearly marked *All methods* and link out
    rather than silently editing globally from a method modal;
  - source-mismatch warnings show in the Playbook for methods lacking Shopify/Amazon
    postage sources;
  - Manager sees the Playbook read-only with all mutation actions hidden/disabled;
  - Client Rules tab lists rules scoped to that client in multi-client mode, is hidden when
    multi-client is off, and provides the pre-filled shortcut for Admins.

## Comments

### 2026-12-05 — Implemented

- Extended `ShippingRuleForm::configure()` with optional `lockedGroup` and `defaultMethodId` parameters plus atomic `createFromFormData()` and `updateFromFormData()` helpers for inline Playbook modals, and updated `CreateShippingRule::fillForm()` to pre-fill `clients` from `?client=<id>` when `multi_client_enabled` is on.
- Added the read-only **"Also used by rules"** summary below the default services table in `CarrierServicesRelationManager` (`resources/views/filament/resources/shipping-methods/also-used-by-rules.blade.php`), showing active catalog services (with active carriers) introduced by enabled Service Routing rules targeting that method with links to each rule (and client scope in multi-client mode), hidden when empty.
- Replaced `ApplicableShippingRulesRelationManager` with `AutomationPlaybookRelationManager` on `ShippingMethodResource`, presenting execution order in three parts:
  1. `MethodGuardrailRulesTable`: method-scoped and all-method Guardrails & Options; all-method rules badged *All methods* and linked out to Shipping Rules (no inline edit/toggle/delete); method-scoped rules have inline **Add guardrail** (pre-scoped to the method), **Edit**, **Toggle enabled**, and **Delete** plus Shopify price-limit warnings.
  2. `MethodRoutingRulesTable` + `MethodAlsoRateShopRulesTable`: `Prefer` / `Require` rules in priority order with inline **Add routing rule**, **Edit**, **Toggle enabled**, **Delete**, drag-to-reorder priority (preserving unrelated methods' relative order), source-mismatch warnings, and an additive **Also rate-shop** subsection below.
  3. Read-only **Baseline Policy** summary (`resources/views/filament/resources/shipping-methods/baseline-policy-summary.blade.php`) recapping default rate-shopped services, allowed Postage Sources (including Amazon *any service* and OTDR protection requirements), and delivery commitment / late-rate fallback.
- Enforced `ShippingRulePolicy` across the Playbook so Managers see the entire Playbook read-only with all mutation controls hidden/disabled.
- Added read-only `ClientShippingRulesRelationManager` on `ClientResource` (visible when `multi_client_enabled` is on and user can `viewAny` `ShippingRule`), listing client-scoped rules with group, sentence, methods, enabled state, and an Admin-only **Add rule for [Client]** shortcut pre-filling `CreateShippingRule`.
- Verified with Pint, PHPStan, and Pest (`MethodAutomationPlaybookTest`, `ShippingRuleResourceTest`, `AuthorizationTest`, `ClientResourceTest`, `MethodAsksAmazonTest`, `ServiceRoutingTest`).
