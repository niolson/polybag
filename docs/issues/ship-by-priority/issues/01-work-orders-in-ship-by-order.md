# Work orders in ship-by order and highlight late shipments

Status: needs-triage
Category: enhancement
Repo: `polybag`

See [`../PRD.md`](../PRD.md) for overall direction and deferred scope.

## Problem

`ship_by` is the date an order must leave the warehouse. Amazon measures a seller's late
shipment rate against it, and Shopify's `fulfillBy` means the same thing. PolyBag imports
it and shows it on the Shipments list (with a due-today / past-due filter), but nothing in
the picking, pack-slip, packing, or exception-alert workflows acts on it yet:

- **Pick batches** (`PickBatchService::autoGenerate()`) and the **pack-slip queue**
  (`PackSlipQueue`) order oldest first by `shipments.created_at` (import time). An order
  due today or already late waits behind older orders with later or unset ship-by dates,
  and an import delay shifts an order's place behind newer orders even though `ordered_at`
  is already stored.
- **The Pack page header** (`Pack`) shows the reference, recipient name, and city, but not
  the `ship_by` date or a warning when it is due today or past (`ui-review` finding P6).
- **The Shipments list** (`ShipmentResource`) colors `ship_by` red when overdue, but gives
  no warning when an open Shipment is due to ship today, and the Ship By column is hidden
  by default (`isToggledHiddenByDefault`), so neither color is seen unless someone turns
  the column on.
- **The Print Pack Slips table** (`PrintPackSlips`) shows `created_at` and omits `ship_by`,
  so operators cannot see why an order sits at the top of the queue.
- **Printed 4×6 pack slips** (`resources/views/pack-slips/slips.blade.php`) give no
  visual cue on paper when an order is due today or already late.
- **`ExceptionsWidget`** counts other operational blockers, but does not count open
  Shipments past their `ship_by` date.

Rate selection is deliberately left alone: `ship_by` is about when a parcel leaves the
warehouse, while rate selection uses `deliver_by` and the shipping method's delivery
commitment.

## Design

### 1. Shared urgency-bucketed queue order

Extract one shared ordering scope or helper used by both `PickBatchService::autoGenerate()`
and `PackSlipQueue` (`notPrinted`, `next`, and `run` within each Client):

1. **Bucket 1 — Past ship-by:** `ship_by < today`, ordered by `ship_by` ascending
2. **Bucket 2 — Due today:** `ship_by = today`
3. **Bucket 3 — Everything else:** `ship_by > today` or `ship_by IS NULL`, together
4. **Then, in every bucket:** order time `COALESCE(ordered_at, created_at)` ascending,
   then `id` ascending

Every Shipment in bucket 1 has a `ship_by` by definition, so the `ship_by` sort there
never meets an undated Shipment. In bucket 2 all share the same date, and bucket 3 does not
sort by `ship_by` at all.

Why buckets instead of raw `ship_by ASC NULLS LAST`: Amazon almost always sets `ship_by`,
while Shopify usually leaves `fulfillBy` null. Sorting raw `ship_by` puts an Amazon order
not due until next week ahead of an older undated Shopify order in an unfiltered batch.
Bucketing promotes only genuinely urgent orders (past due and due today) ahead of undated
work, while keeping everything else in fair first-ordered, first-out order.

Why order time and not import time: a channel with same-day handling must ship what was
placed before its cutoff. Amazon encodes that in `ship_by`, but a channel or Database
import without `ship_by` has only the channel's order time (`ordered_at`). `created_at`
stands in only when the source gives none. A pre-order keeps its original order time and
so sorts early. That is right once it may ship; holding one that arrives earlier is
[`pre-order-holds/01`](../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md).

"Today" is the calendar date in `Location::timezone()` (the default Location), matching
`Shipment::scopeDueToShip()` and `Shipment::scopeShipByToday()`. Compute it once in PHP and
bind it into the `CASE` expression so the SQL stays portable between MySQL and SQLite.

This replaces the default queue order outright. It is not a toggle or a setting (PRD
principle 2).

Nothing indexes `ship_by` or `ordered_at`, so the `CASE` / `COALESCE` order sorts every
open, pending Shipment on each batch and each queue page. That is expected to be cheap,
but check it at pre-order-drop volume before calling it done.

### 2. Late and due-today highlighting

- **Pack page header (`Pack`):** Show `"Ship by Tue, Nov 24"` when `ship_by` is set,
  styled `warning` when `ship_by = today`, `danger` when `ship_by < today`, and neutral
  for future dates. Show nothing when `ship_by` is null.
- **Shipments list (`ShipmentResource`):** Show the Ship By column by default, and color
  it `warning` for open Shipments with `ship_by = today` as well as `danger` for
  `ship_by < today`.
- **Print Pack Slips (`PrintPackSlips`):** Add a `Ship By` column (same `warning` /
  `danger` styling for open Shipments) and show `Ordered` (`COALESCE(ordered_at,
  created_at)`) in place of import time, so the queue order is visible.
- **Printed 4×6 pack slips (`resources/views/pack-slips/slips.blade.php`):** Print the
  absolute date, `SHIP BY DEC 7`, whenever `ship_by` is set. Render it as a solid dark,
  thermal-printer-safe callout when the order is due or past due at print time, and as
  plain text otherwise. No relative wording (`SHIP TODAY`, `LATE`): paper outlives the
  day it was printed, and a slip printed this afternoon for an order due tomorrow would
  otherwise say nothing tomorrow. Keep contrast high (solid fill or heavy border; QZ Tray
  drops pale tones).
- **`ExceptionsWidget`:** Add a **Past Ship-By** card counting
  `Shipment::dueToShip(false)` (open, non-draft Shipments with `ship_by < today`), styled
  `danger` when > 0 and `success` when 0, like the widget's other cards. It links to the
  Shipments list through a new typed helper,
  `ShipmentResource::openShipmentsUrl(shipByDue: 'overdue')`. That produces
  `status_tab=open&filters[ship_by_due][value]=overdue`; the list does not read bare
  `ship_by_due=` parameters. [`02`](02-dashboard-open-shipments-breakdowns.md) extends the
  same helper with Channel, Shipping Method, and Client. Bump the widget cache key to
  `widget:exceptions:v5`.

## Acceptance criteria

- [ ] `PickBatchService::autoGenerate()` and `PackSlipQueue` share the same
      urgency-bucketed order: past `ship_by` (earliest `ship_by` first), then due today,
      then future/undated, each bucket then by `COALESCE(ordered_at, created_at)` and `id`
- [ ] A future-dated Shipment (e.g., `ship_by` 3 days from now) does not jump ahead of an
      older undated Shipment
- [ ] A Shipment with an earlier `ordered_at` is ordered ahead of one imported earlier
      with a later `ordered_at`; one with no `ordered_at` falls back to `created_at`
- [ ] The Pack page header shows `"Ship by …"` styled `warning` today and `danger` past
      due, and shows nothing when `ship_by` is null
- [ ] The Shipments list shows Ship By by default and colors due-today `warning` and
      overdue `danger`
- [ ] `PrintPackSlips` shows `Ship By` (styled) and `Ordered` (`ordered_at ?? created_at`)
- [ ] Printed 4×6 pack slips show `SHIP BY <date>` when `ship_by` is set, as a
      high-contrast callout when due or past due at print time, with no relative wording
- [ ] `ExceptionsWidget` shows the **Past Ship-By** count, which equals the Shipments
      list's `"Past ship-by date"` filter, and links to it through
      `ShipmentResource::openShipmentsUrl()`
- [ ] `"Today"` uses `Location::timezone()` everywhere, with tests covering timezone
      boundaries
- [ ] Batch generation and the Not Printed queue page stay responsive with a pre-order
      drop's worth of open, pending Shipments

## Out of scope

- Using `ship_by` in rate selection or automation (continues to use `deliver_by` and
  `commitment_days`)
- Holding or blocking a Shipment past its `ship_by` date
- Rush flags or shipping method priority groups (see [`../PRD.md`](../PRD.md))
- A configurable queue order, and late indicators on the Pick Batches list (deferred in
  [`../PRD.md`](../PRD.md))
- Holding pre-orders until they may ship:
  [`pre-order-holds/01`](../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md)
- Flagging Amazon orders long past `ship_by` as missed cancellations:
  [`pii-retention/04`](../../pii-retention/issues/04-find-old-open-shipments.md)
- Other Pack header gaps from P6 (shipping method, channel, link to Shipment) unless they
  come along cleanly

## Comments

- 2026-12-07 — Refined during brainstorming and paired with [`../PRD.md`](../PRD.md),
  [`02`](02-dashboard-open-shipments-breakdowns.md), and
  [`03`](03-wave-filters-for-picking-and-pack-slips.md). Switched from raw `ship_by ASC
  NULLS LAST` to urgency buckets (past due → due today → future/undated) with
  `COALESCE(ordered_at, created_at)` tie-breaking so future-dated Amazon orders don't
  starve undated Shopify orders, and expanded highlighting to `PrintPackSlips`, printed
  pack slips, and the Shipments list due-today state.
- 2026-12-07 — Review against the code. Fixed the `ExceptionsWidget` link (the list reads
  `filters[ship_by_due][value]`, not `ship_by_due=`) and moved it behind a typed helper.
  Settled the past-due bucket on `ship_by` first, and rejected a sort setting because
  only Shipments with a `ship_by` reach that bucket. Kept channel order time over import
  time for channels with same-day handling and no `ship_by`. Printed slips now carry the
  absolute date, not `SHIP TODAY`. The Ship By column is shown by default. Dropped the
  Pick Batches list indicator.
