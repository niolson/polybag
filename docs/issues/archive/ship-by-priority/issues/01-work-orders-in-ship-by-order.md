# Work orders in ship-by order and highlight late shipments

Status: done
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
- **`ExceptionsWidget`** counts other operational blockers, but does not count open
  Shipments past their `ship_by` date.

Rate selection is deliberately left alone: `ship_by` is about when a parcel leaves the
warehouse, while rate selection uses `deliver_by` and the shipping method's delivery
commitment.

## Design

### 1. Shared urgency-bucketed queue order

Extract one shared `Shipment` query scope (e.g. `scopeInWorkOrder()`) used by both
`PickBatchService::autoGenerate()` and `PackSlipQueue` (`notPrinted`, `next`, and `run`
within each Client). Qualify its columns (`shipments.ship_by`, …), because
`PackSlipQueue` queries with joins:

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
[`pre-order-holds/01`](../../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md).

"Today" is the calendar date in `Location::timezone()` (the default Location), matching
`Shipment::scopeDueToShip()` and `Shipment::scopeShipByToday()`. Compute it once in PHP and
bind it into the `CASE` expression so the SQL stays portable between MySQL and SQLite.

This replaces the default queue order outright. It is not a toggle or a setting (PRD
principle 2).

A pick batch assigns tote codes in selection order, so `T01` goes to the most urgent
Shipment in the batch.

`ship_by` has an index and `ordered_at` has none, but no index helps an `ORDER BY` on a
`CASE` / `COALESCE` expression: the order sorts every open, pending Shipment on each batch
and each queue page. That is expected to be cheap, but check it at pre-order-drop volume
before calling it done.

### 2. Late and due-today highlighting

- **Pack page header (`Pack`):** Show `"Ship by Tue, Nov 24"` when `ship_by` is set,
  styled `warning` when `ship_by = today`, `danger` when `ship_by < today`, and neutral
  for future dates. Show nothing when `ship_by` is null.
- **Shipments list (`ShipmentResource`):** Show the Ship By column by default, and color
  it `warning` for open Shipments with `ship_by = today` as well as `danger` for
  `ship_by < today`.
- **Print Pack Slips (`PrintPackSlips`):** Add a `Ship By` column (same `warning` /
  `danger` styling for open Shipments) and show `Ordered` (`COALESCE(ordered_at,
  created_at)`) in place of import time, so the queue order is visible. Like the table's
  other columns, neither is sortable: the table and "Print next N" read one order.
- **`ExceptionsWidget`:** Add a **Past Ship-By** card counting
  `Shipment::dueToShip(false)` (open, non-draft Shipments with `ship_by < today`), styled
  `danger` when > 0 and `success` when 0, like the widget's other cards. It is counted by
  the same scope as the Shipments list's `"Past ship-by date"` filter, and it is cached
  for 5 minutes like the other cards, so it may lag the list by up to that long, including
  across local midnight. The widget stays Manager-only here; opening it to Packers is
  [`02`](02-dashboard-open-shipments-breakdowns.md).
  The card links to the Shipments list through a new typed helper,
  `ShipmentResource::openShipmentsUrl(shipByDue: 'overdue')`. That produces
  `status_tab=open&filters[ship_by_due][value]=overdue`; the list does not read bare
  `ship_by_due=` parameters. This issue adds only the `shipByDue` argument and leaves the
  widget's other links (`needsShippingMethodUrl()`, the hand-written Undeliverable query
  string) as they are; [`02`](02-dashboard-open-shipments-breakdowns.md) extends the
  helper with Channel, Shipping Method, and Client. Bump the widget cache key to
  `widget:exceptions:v5`.

`ship_by` is not printed on the 4×6 pack slip. The slip goes in the box, and `ship_by` is
an internal deadline: a parcel can leave after it for reasons that are not the
warehouse's fault, and a customer who reads a date that has passed will complain about
it. The packer sees the date on the Pack page when scanning the slip, and the queue
prints the most urgent slips first.

## Acceptance criteria

- [x] `PickBatchService::autoGenerate()` and `PackSlipQueue` share the same
      urgency-bucketed order: past `ship_by` (earliest `ship_by` first), then due today,
      then future/undated, each bucket then by `COALESCE(ordered_at, created_at)` and `id`
- [x] A future-dated Shipment (e.g., `ship_by` 3 days from now) does not jump ahead of an
      older undated Shipment
- [x] A Shipment with an earlier `ordered_at` is ordered ahead of one imported earlier
      with a later `ordered_at`; one with no `ordered_at` falls back to `created_at`
- [x] The Pack page header shows `"Ship by …"` styled `warning` today and `danger` past
      due, and shows nothing when `ship_by` is null
- [x] The Shipments list shows Ship By by default and colors due-today `warning` and
      overdue `danger`
- [x] `PrintPackSlips` shows `Ship By` (styled) and `Ordered` (`ordered_at ?? created_at`),
      neither sortable
- [x] The printed pack slip does not show `ship_by`
- [x] `ExceptionsWidget` shows managers the **Past Ship-By** count, counted by the same
      scope as the Shipments list's `"Past ship-by date"` filter (`dueToShip(false)`), and
      links to that filter through `ShipmentResource::openShipmentsUrl()`
- [x] `"Today"` uses `Location::timezone()` everywhere, with tests covering timezone
      boundaries (`Location::timezone()` is cached for an hour, so the tests clear that
      cache or set the default Location before it is first read)
- [x] Batch generation and the Not Printed queue page stay responsive with a pre-order
      drop's worth of open, pending Shipments

## Out of scope

- Using `ship_by` in rate selection or automation (continues to use `deliver_by` and
  `commitment_days`)
- Holding or blocking a Shipment past its `ship_by` date
- Rush flags or shipping method priority groups (see [`../PRD.md`](../PRD.md))
- A configurable queue order, and late indicators on the Pick Batches list (deferred in
  [`../PRD.md`](../PRD.md))
- Holding pre-orders until they may ship:
  [`pre-order-holds/01`](../../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md)
- Flagging Amazon orders long past `ship_by` as missed cancellations:
  [`pii-retention/04`](../../../pii-retention/issues/04-find-old-open-shipments.md)
- Other Pack header gaps from P6 (shipping method, channel, link to Shipment) unless they
  come along cleanly
- Printing `ship_by` on the customer-facing pack slip (see Design)
- Opening `ExceptionsWidget` to Packers: [`02`](02-dashboard-open-shipments-breakdowns.md)
- Changing the widget's other card links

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
- 2026-12-07 — Decided before implementation. Dropped `SHIP BY <date>` from the printed
  pack slip: it goes in the box, and an internal deadline the customer sees passed causes
  complaints, whoever made the parcel late. That also settles whether a `ship_by` change
  should make a printed slip out of date: nothing on the slip depends on it. The Past
  Ship-By card is counted by the list filter's scope and may lag it by the widget's
  5-minute cache. It stays Manager-only until `02`. `openShipmentsUrl()` lands with only
  `shipByDue`, and the widget's other links are left alone. The shared order is a `Shipment`
  scope with qualified columns. Corrected the index note: `ship_by` is indexed,
  `ordered_at` is not, and neither helps the expression sort.
- 2026-12-07 — Done. `Shipment::scopeInWorkOrder()` orders both queues and
  `Shipment::shipByColor()` styles the Pack header, the Shipments list and Print Pack
  Slips. Timed on MySQL 8.4 in a scratch database with 200,000 Shipments, 50,000 of them
  open and pending (60% with a `ship_by` from three days late to a week ahead, the rest
  undated); median of 7 runs, old `created_at` order → new order:
  batch selection of 25 / 100 / 500, 877 / 827 / 914 ms → 393 / 434 / 438 ms;
  `autoGenerate(100)` end to end, 680 ms; Not Printed page 1 and page 40 (count plus 25
  rows), 974 / 1,018 ms → 590 / 628 ms; `next(100)`, 214 ms. The plan reads the `status`
  index and filesorts the matching rows, as expected; no new index.
