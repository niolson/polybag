# Ship-by Priority and Fulfillment Visibility

Status: reference
Repo: `polybag`

## Context

`ship_by` is the calendar date an order must leave the warehouse. Amazon scores late
shipment rate against it, Shopify's `fulfillBy` expresses the same deadline, and Database
imports can map it. PolyBag imports `ship_by` and shows a filter on the Shipments list,
but picking, pack slips, the Pack workstation, and the Dashboard do not act on it yet.

Warehouses also rarely work from a single universal priority queue across every channel:

- Different channels carry different consequences (Amazon enforces strict same-day cutoffs
  and late-shipment penalties; owned Shopify stores typically do not).
- Order shape varies sharply by channel (e.g., 100 single-unit Amazon orders fit on one
  pick cart, while multi-SKU Shopify orders need smaller batches).
- Floor leads know their channel cutoffs and want to see how much work is open and how old
  the oldest waiting order is per channel or shipping method, then pull waves by slice.

## Design principles

1. **Visibility and slice filters over a heavy global priority engine.** Rather than adding
   cutoff schedules, priority-group configuration, or universal queue rules, give floor
   staff clear live breakdowns of open work and expressive wave filters on picking and pack
   slips.
2. **One simple, fair default order inside any slice.** Both `PickBatchService` and
   `PackSlipQueue` use the same urgency-bucketed ordering: past `ship_by` (earliest
   `ship_by` first), then due today, then everything else (future-dated and undated
   together). Within a bucket, ties break by order time, `COALESCE(ordered_at,
   created_at)`, then `id`. Bucketing prevents future-dated Amazon orders (e.g., due next
   week) from starving older undated Shopify orders in unfiltered runs. Only the past-due
   bucket sorts by `ship_by`, and every Shipment in it has one by definition, so undated
   Shipments never meet a `ship_by` comparison.
   - **Order time is the channel's, not the import's.** `ordered_at` is when the order
     was placed on the channel (Amazon `createdTime`, Shopify `processedAt`, a mapped
     Database column). A channel with same-day handling ships what was placed before its
     cutoff. Amazon encodes that cutoff in `ship_by`, but a channel or Database import
     with no `ship_by` has only the order time to go on. `created_at` (import time)
     stands in only when the source gives no order time. This deliberately differs from
     the Fulfillment Speed report, which measures time since PolyBag had the order.
   - **Pre-orders:** a pre-order carries its original order time, so it sorts ahead of
     newer undated work. Once it may ship, that is right: it is the oldest promise, and a
     released drop holds its channel's "Oldest Waiting" in the past only until it is
     cleared. Shopify's own pre-orders reach PolyBag only when released (the import skips
     `SCHEDULED` and `ON_HOLD` fulfillment orders). The risk is a pre-order that arrives
     *before* it may ship: an Amazon pre-order, or one from a Shopify pre-order app that
     doesn't use selling plans. PolyBag cannot hold those yet; see
     [`pre-order-holds/01`](../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md).
   - **Not configurable.** A per-tenant sort setting and a re-sortable queue page were
     considered and rejected. The Print Pack Slips table and "Print next N" must read
     one order, and principle 1 argues against queue configuration.
3. **Every open Shipment counts as waiting.** Dashboard counts and "Oldest Waiting"
   timestamps include all open (non-draft) Shipments—including ones already in progress or
   stuck—so nothing disappears from the backlog. Stage breakdowns (picking status or pack
   slip state) show progress within open work, and alert/warning widgets surface stuck
   orders with direct links to resolve them.
4. **Packers see the operational breakdowns.** Because Packers can generate pick batches
   and print pack slips, the open-shipments breakdowns (by Channel, by Shipping Method, and
   by Client when multi-client is enabled) are visible to Packer and above, not only
   Managers. `ExceptionsWidget` opens to Packers too, showing only the open-shipment cards
   (`Past Ship-By`, `Undeliverable Shipments`, `Needs Shipping Method`) while keeping
   post-shipping Package cards and Manager-only cards off the Packer dashboard, rather than
   adding a second alert widget.
5. **Every count links to the Shipments it counts.** A breakdown row for Shipments with no
   Channel or no Shipping Method links to the Shipments list filtered to exactly those
   Shipments. Links are built through typed URL helpers, never hand-written query strings.
6. **"Today" is the default Location's calendar date** (`Location::timezone()`, as in
   `Shipment::scopeDueToShip()`). A multi-location tenant whose Locations span timezones
   sees every Location's "today" in the default Location's zone. That is an existing
   limitation, not one this work changes.
7. **Rate selection stays separate.** `ship_by` governs when a parcel leaves the warehouse;
   rate selection and automation continue to use `deliver_by` and the shipping method's
   delivery commitment.

## Explicitly deferred

- **Rush / priority flags** on Shipments (manual or imported from tags/columns).
- **Shipping method priority groups** or per-channel cutoff schedules in settings.
- **Order-shape breakdowns on the dashboard** (kept as filters on Generate Pick Batch and
  Print Pack Slips only).
- **Holding or blocking** a Shipment past its `ship_by` date.
- **Holding a pre-order until it may ship**, in
  [`pre-order-holds/01`](../../pre-order-holds/issues/01-hold-pre-orders-until-they-may-ship.md).
- **Configurable queue order**, whether a per-tenant setting or a per-page sort (see
  principle 2).
- **Late-order indicators on the Pick Batches list.** A batch in progress is already being
  worked, so the flag would not change what anyone does next.

## Issues

1. [`01-work-orders-in-ship-by-order.md`](issues/01-work-orders-in-ship-by-order.md) —
   Shared urgency-bucketed queue ordering (`PickBatchService` and `PackSlipQueue`),
   late/due-today highlighting (Pack header, Shipments list, Print Pack Slips; not the
   customer-facing printed slip), and the `ExceptionsWidget` Past Ship-By card.
2. [`02-dashboard-open-shipments-breakdowns.md`](issues/02-dashboard-open-shipments-breakdowns.md) —
   Packer+ dashboard widgets for open Shipments by Channel, by Shipping Method, and by
   Client (multi-client), including stage breakdowns, due-today/past-ship-by counts,
   oldest-waiting timestamps, and quick links into wave pages. Adds a "No channel" filter
   and a typed URL helper to the Shipments list, and opens `ExceptionsWidget` to Packers.
3. [`03-wave-filters-for-picking-and-pack-slips.md`](issues/03-wave-filters-for-picking-and-pack-slips.md) —
   Multi-select Channel and Shipping Method, Ship-By filter, Order Shape filter
   (single-unit / single-SKU / multi-SKU), URL query pre-fill from dashboard widgets, and a
   live match summary on Generate Pick Batch.

**Build order: 01 → 03 → 02.** `01` introduces `ShipmentResource::openShipmentsUrl()`.
`03` builds on it for the wave pages' own URL helpers. `02`'s breakdown rows link through
both, so it lands last. `02` could ship earlier only without its wave links.
