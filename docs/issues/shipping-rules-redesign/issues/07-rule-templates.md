# Rule Templates (optional)

Status: needs-triage

> *Optional polish slice from [PRD](../PRD.md) decision 4. Depends on
> [`02`](02-service-routing-and-allowance.md) and [`03`](03-add-special-service-action.md).
> Revisit after `01`–`06` ship to see whether the new `IF → THEN` form already feels fast
> enough on its own.*

## Goal

Offer one-click starter templates when creating a new shipping rule so admins don't start
from a blank form for the most common warehouse patterns.

## Fix

1. **Template picker on `+ Add rule` (Shipping Rules page and Method Playbook):**
   - Clicking **New shipping rule** (or **Start from a template**) offers six concise
     starters plus **Start from scratch**:
     - **Hold orders for review** — Guardrails & Options, Destination = International (or
       Order value ≥ \$500) → `Hold for a person`.
     - **Cap automated label price** — Guardrails & Options, every shipment → `Price limit`
       (\$40.00).
     - **Require signature or insurance over a value** — Guardrails & Options, Order value ≥
       \$250 → `Add special service` (`Signature Required`, Required).
     - **Route region or weight to a service** — Service Routing, Destination = AK/HI (or
       Weight condition) → `Prefer`.
     - **Block a carrier or service** — Guardrails & Options, `Block` (Automation only —
       also covers the "visible to packers, never auto-bought" setup).
     - **Start from scratch** — blank standard form.
   - Selecting a template simply pre-populates the standard `ShippingRuleForm` state;
     nothing special-cased is persisted once saved.
   - When launched from a Shipping Method Playbook, the template also pre-selects that
     method.

## Done when

- Tests cover each template pre-filling the expected group, conditions, and action(s) in
  `ShippingRuleForm`, saving cleanly as a normal rule, and pre-selecting the owner method
  when launched from a Method Playbook.
