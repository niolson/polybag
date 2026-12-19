# Show who changed a Shipment, and when

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Opened 2026-12-19 while triaging
> [`shipment-holds/04`](../../archive/shipment-holds/issues/04-post-import-validation-gate-and-auto-hold.md).*

## Problem

A Manager can fix a Shipment's address in PolyBag, and a later import can write the
source's address back over it. Which one wins is the connection's existing-imports
setting, and that is by design. But the Manager has no way to see that it happened: the
address just changes back, and with `shipment-holds/04` the Shipment may be held again
for the same address problem. This is mostly a training issue, but the Shipment page
gives no evidence to train from.

## What exists

- **Imports** write a `ShipmentUpdated` audit entry for every Shipment they rewrite
  (`ImportRunRecorder::recordShipmentEvent()`), but with no old or new values, so it can't
  show what changed. It is also written when nothing in the row changed under the
  `update` existing-imports setting.
- **`EditShipment`** writes a `ShipmentUpdated` entry only when the status changes. An
  address edit by a Manager is not recorded at all.
- **Holds and releases** are already audited by `ShipmentHoldService`.
- **The Shipment page** shows no history; a person must go to the Audit Log list and
  filter by type.

## Sketch

- Record which address fields changed, and who or what changed them (a person in
  `EditShipment`, or an import from a named connection), from both paths.
- Show a short history on `ViewShipment`: edits, imports that changed something, holds,
  and releases. For example, *"Address edited by a Manager, 10:02"* then *"Address
  updated by import from the Shopify connection, 10:15"*.

## Constraints to settle in triage

- **PII retention.** Audit entries outlive `PurgePiiCommand`'s purge of the Shipment. An
  entry that stores the old and new address would keep a customer's address after the
  Shipment's own copy is gone. Either record only which fields changed (what
  `Shipment::addressChanges()` already returns), or have the purge clear those values
  too.
- **Volume.** Imports rewrite many Shipments on every run. Recording only rows whose
  address actually changed, instead of every rewritten row, keeps the log useful and
  small.
