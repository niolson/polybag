# Dashboard breakdowns of open shipments and stuck-order alerts

Status: done
Category: enhancement
Repo: `polybag`

See [`../PRD.md`](../PRD.md) for overall direction and deferred scope.

Depends on [`01`](01-work-orders-in-ship-by-order.md) (`ShipmentResource::openShipmentsUrl()`,
the Past Ship-By card) and [`03`](03-wave-filters-for-picking-and-pack-slips.md) (the wave
pages' URL helpers). Build it last.

## Problem

Warehouses frequently pull picking and pack-slip waves one channel or shipping method at
a time—for example, clearing Amazon orders placed before a same-day cutoff before moving
to Shopify, or pulling overnight/2-day methods first.

Today the Dashboard gives floor staff almost no operational view of the open backlog:

- Packers see only a single `Open Shipments` total in `StatsOverview` (plus
  `DeviceStatusWidget`). Even though Packers can generate pick batches and print pack
  slips, they cannot see how open orders break down by channel, shipping method, or
  client.
- Managers see `OpenShipmentsPerClientWidget` (when `multi_client_enabled` is on), which
  only shows one total count per client, and `ExceptionsWidget`, which Packers cannot see.
- Nowhere on the Dashboard can anyone see the **oldest open order timestamp** per channel
  or shipping method—the core signal floor leads use to tell whether they have picked past
  a channel's daily cutoff.
- Stuck open orders (e.g., undeliverable addresses, missing shipping methods, or orders
  past `ship_by`) are invisible to Packers on the Dashboard, making it hard to tell why an
  oldest-order timestamp is pinned in the past.
- The Shipments list cannot show open Shipments with no Channel: it has a
  `needs_shipping_method` filter for the missing-method case but nothing for a missing
  Channel.

## Design

### 1. Open Shipments breakdown widgets (visible to Packer+)

Add Dashboard table widgets visible to **Packer, Manager, and Admin** (`Role::Packer` and
above), all counting **all open (non-draft) Shipments** (`status = ShipmentStatus::Open`):

1. **Open Shipments by Channel** — one row per Channel with open Shipments, plus a
   `"No channel"` row when any open Shipments have `channel_id IS NULL`.
2. **Open Shipments by Shipping Method** — one row per Shipping Method with open
   Shipments, plus a `"No shipping method"` row, highlighted as a warning, when any open
   Shipments have `shipping_method_id IS NULL`.
3. **Open Shipments by Client (`OpenShipmentsPerClientWidget`, enhanced)** — shown only
   when `multi_client_enabled` is on, opened up from Manager+ to **Packer+**. One row per
   Client with open Shipments. Today it lists every active Client, including those with
   none open, and leaves out inactive Clients, so an inactive Client's open Shipments
   vanish from it. `shipments.client_id` is required, so there is no "No client" row.

All three list only records with open Shipments, read from the open Shipments rather than
from the Channel, Method and Client tables, so a retired record with open work still has
a row. An inactive record's name is marked `(inactive)`, as `WaveFilterOptions` marks it
on the wave pages, where every such row's links resolve.

The Client name links to the Client's edit page only when `ClientResource::canEdit($record)`
allows it. `ClientResource` and `ClientPolicy` are Admin-only, so today's unconditional
link already gives Managers a 403.

#### Shipments list: "No channel" filter and one URL helper

- Add a `no_channel` toggle filter to `ShipmentResource`, mirroring the existing
  `needs_shipping_method` toggle (open Shipments with `channel_id IS NULL`), through a
  `Shipment` scope as `needs_shipping_method` uses `scopeNeedingShippingMethod()`.
- Extend `ShipmentResource::openShipmentsUrl()` from [`01`](01-work-orders-in-ship-by-order.md)
  into one typed helper for every link to the open Shipments list:

  ```php
  openShipmentsUrl(
      ?int $clientId = null,
      ?int $channelId = null,
      ?int $shippingMethodId = null,
      ?ShipByDue $shipByDue = null,
      ?Deliverability $deliverability = null,
      bool $withoutChannel = false,
      bool $withoutShippingMethod = false,
  )
  ```

  An ID maps to `filters[client|channel|shipping_method][value]`, `shipByDue` to
  `filters[ship_by_due][value]`, `deliverability` to `deliverability_tab`, and the two
  flags to the `no_channel` / `needs_shipping_method` toggles. `shipByDue` becomes the
  enum instead of 01's `value-of<ShipByDue>` string; update its callers.
- Every link to the Shipments list in this issue goes through it, and these become calls
  to it:
  - `needsShippingMethodUrl()` (keep it as a one-line wrapper or replace its callers)
  - `OpenShipmentsPerClientWidget`'s hand-built query string
  - `ExceptionsWidget`'s Undeliverable card (`deliverability_tab`)
  - `StatsOverview`'s two hand-built `?status_tab=open` links (the Packer card and the
    Manager card)

#### Columns on each breakdown widget

Keep the three tables the same shape. A stage count doubles as the link into its wave
page, so no number appears twice on a row:

- **Name:** Channel / Shipping Method / Client, marked `(inactive)` where it is
- **Open:** Total open Shipments, linking to the Shipments list filtered to that row
  (including the "No channel" and "No shipping method" rows)
- **Picking stage** (when `picking_enabled` is on): counts of `Pending`, `Batched` and
  `Picked`. The **Pending** count links to Generate Pick Batch
  (`GeneratePickBatch::waveUrl()`) for the row. A batch takes only `Pending` Shipments,
  so this is the number of orders the link can batch.
- **To Print** (when `pack_slips_enabled` is on, whatever `picking_enabled` is): the
  row's Print Pack Slips queue, `PackSlipQueue::notPrinted()`: never printed or out of
  date, and **not in an in-progress pick batch**. Links to Print Pack Slips
  (`PrintPackSlips::waveUrl()`) for the row. There is no "Slip Printed" column.
- **Past Ship-By:** Count of open Shipments with `ship_by < today` (`danger` badge when
  `> 0`, muted/dash when `0`), linking to the Shipments list filtered to that row and
  `ShipByDue::Overdue`
- **Due Today:** Count of open Shipments with `ship_by = today` (`warning` badge when
  `> 0`, muted/dash when `0`), linking to the Shipments list filtered to that row and
  `ShipByDue::Today`
- **Oldest Waiting:** `MIN(COALESCE(ordered_at, created_at))` across all open Shipments
  in that row (the channel's order time; see PRD principle 2), formatted in
  `Location::timezone()` with date and time (e.g., `Today, 11:42 AM` or `Dec 4, 3:15 PM`,
  full timestamp in a tooltip), **linking to that exact Shipment** so a stuck outlier is
  one click away. Find it with `ROW_NUMBER() OVER (PARTITION BY … ORDER BY
  COALESCE(ordered_at, created_at), id)` in the widget's aggregate query (MySQL 8.4 and
  SQLite both support it); ties break by `id`, as in the work order.

Wave links:

- A Pending or To Print count of 0 shows as a muted dash with no link, so a row never
  links to a wave page that has nothing to take.
- In multi-client mode, Channel and Shipping Method rows count across Clients, so their
  links carry no Client and the operator chooses one. Generate Pick Batch then asks for a
  Client before it shows a count, and shows only that Client's share; the row's Pending
  count is the cross-client total. Print Pack Slips needs no Client, so its count matches.
  Client rows carry their Client, and both counts match.
- The "No channel" and "No shipping method" rows show their Pending and To Print counts
  without links. The wave pages cannot select "none", and an order with no shipping
  method cannot have a label bought until it is mapped anyway.

Order rows by Past Ship-By descending, then Due Today descending, then Open descending,
then name.

#### Counting and caching

The wave-link counts must be the counts the wave pages use, or a "40" link can open a
page that shows 38. `PickBatchService::preview()` and `PackSlipQueue::notPrinted()` each
answer for one wave, so calling them per row would be one query per row. Add grouped
counterparts built on the same private queries instead:

- the pending count per row, on `PickBatchService`'s `pendingInWave()` query
- `PackSlipQueue::notPrintedCounts(string $column)`, on the same query as `notPrinted()`
  (its states and the in-progress pick batch exclusion), without the work-order sort

Each widget runs a fixed number of queries, none per row: one grouped aggregate (Open,
picking stages, Past Ship-By, Due Today, Oldest Waiting and its Shipment) and, when pack
slips are on, one grouped To Print count. Tests assert each row's Pending equals
`preview()` for the row's wave and its To Print equals `notPrinted()->count()`.

Each widget polls every 60 seconds for every user with the Dashboard open. Against the
scratch benchmark database (50,000 open Shipments), the grouped aggregate took 0.27 s
(0.56 s with `ROW_NUMBER()`) and the grouped pack-slip count 0.20 s. Cache each widget's
rows for 60 seconds under a versioned key shared by every user (the counts do not depend
on role), build the table from the cached rows (`$table->records()`), and add the keys
to `InvalidateDashboardCache`. Re-time the widgets there before merging.

While adding keys to `InvalidateDashboardCache`, fix its stale StatsOverview entry: it
lists `widget:stats_overview:v2`, but `StatsOverview` reads `widget:stats_overview:v5`
and `widget:stats_overview:packer:v1`, so a shipped package never clears them.

### 2. Stuck-order alerts: `ExceptionsWidget` for Packers

Stuck open orders stay counted inside the breakdown totals and `"Oldest Waiting"`
timestamps above so nothing silently drops out of the backlog. They also surface on
`ExceptionsWidget`, which opens to **Packer+** instead of gaining a second, Packer-only
alert widget:

- `canView()` becomes Packer+.
- Show Packers only the three open-shipment cards they need to understand what has to ship
  or why an order is stuck: **Past Ship-By** (from
  [`01`](01-work-orders-in-ship-by-order.md)), **Undeliverable Shipments**, and **Needs
  Shipping Method**. Gate the other cards explicitly to Manager+ rather than relying only
  on target `canAccess()` / policy: Packers can still open `PackageResource` directly
  (`PackagePolicy::viewAny()` is open to every role), but post-shipping Package exceptions
  (**Tracking Exceptions**, **Stuck Pre-Transit**, **Unfinished Label Purchases**) and
  Manager-only cards (**Failed Batch Items**, **Unmapped Shipping References**) are not
  useful on the Packer dashboard and stay off it.
- The counts stay shared across roles in one cache entry; only which cards render
  depends on the role.
- Due-today counts stay in the breakdown columns. They are a plan for today, not an
  exception.
- Fix the Undeliverable card's mismatch while here: it counts open undeliverable
  Shipments created in the last 90 days, but its link (`deliverability_tab=no`) shows
  every open undeliverable Shipment. Drop the 90-day window so the card counts every open
  undeliverable Shipment, exactly what its link shows. The window was added as a guard
  against full-table scans (commit `8e88d017`), not as a product choice, and the query
  is already bounded to open Shipments: on the benchmark database it took 0.025 s
  without the window and 0.078 s with it. The window also hid the oldest stuck orders,
  the ones that pin "Oldest Waiting" in the past. Update the card's description and bump
  the cache key to `widget:exceptions:v6`, here and in `InvalidateDashboardCache`.

## Acceptance criteria

- [x] Packers, Managers, and Admins all see **Open Shipments by Channel** and **Open
      Shipments by Shipping Method** on the Dashboard
- [x] When `multi_client_enabled` is on, Packers also see the enhanced **Open Shipments
      by Client** widget; the Client name links to its edit page only for users
      `ClientResource::canEdit()` allows (Admins)
- [x] All three widgets list exactly the records with open Shipments, inactive ones
      marked `(inactive)`
- [x] Every open (non-draft) Shipment is included in the counts and `"Oldest Waiting"`
      timestamp, including Shipments that are batched, picked, or stuck
- [x] Open Shipments with no Channel or no Shipping Method appear in explicit rows, and
      those rows' counts link to Shipments list views showing exactly those Shipments
- [x] The Shipments list has a `no_channel` filter, and every link to the Shipments list
      in this issue, `needsShippingMethodUrl()`, the Undeliverable card and
      `StatsOverview`'s links are built by `ShipmentResource::openShipmentsUrl()`
- [x] `Pending` / `Batched` / `Picked` display when `picking_enabled` is on; `To Print`
      displays when `pack_slips_enabled` is on; there is no separate wave-link column
- [x] Each row's Pending equals `PickBatchService::preview()` for the row's wave, and its
      To Print equals `PackSlipQueue::notPrinted()` for it (excluding in-progress pick
      batches)
- [x] Pending and To Print link to `GeneratePickBatch::waveUrl()` and
      `PrintPackSlips::waveUrl()`, show no link at 0, carry no Client from Channel or
      Method rows in multi-client mode, and have no link on the "No channel" and "No
      shipping method" rows
- [x] `"Oldest Waiting"` uses `COALESCE(ordered_at, created_at)` in `Location::timezone()`
      and links directly to the oldest open Shipment in that row
- [x] Past Ship-By and Due Today counts match `Shipment::scopeDueToShip(false)` and
      `Shipment::scopeShipByToday()` and link to the matching Shipments list filters
- [x] Rows are ordered Past Ship-By, Due Today, Open (each descending), then name
- [x] Each widget runs a fixed number of queries, none per row, excludes Draft Shipments,
      and caches its rows for 60 seconds under a key `InvalidateDashboardCache` clears
- [x] Packers see `ExceptionsWidget` with only **Past Ship-By**, **Undeliverable
      Shipments**, and **Needs Shipping Method** (post-shipping Package cards and
      Manager-only cards stay off the Packer dashboard without restricting `PackagePolicy`);
      Managers and Admins see every card as before
- [x] The Undeliverable card counts every open undeliverable Shipment, with no date
      window, so it always matches its link
- [x] `InvalidateDashboardCache` lists the cache keys `StatsOverview` and
      `ExceptionsWidget` actually read

## Out of scope

- Order-shape breakdowns (single-unit / single-SKU / multi-SKU) on the Dashboard — kept
  as wave filters in [`03`](03-wave-filters-for-picking-and-pack-slips.md)
- Configurable per-channel cutoff times or SLA clocks in Settings
- A "none" choice for Channel or Shipping Method on the wave pages
- Rush / priority flags (deferred in [`../PRD.md`](../PRD.md))
- "Print next N" on Print Pack Slips ignoring the Reference search box (noted in
  [`03`](03-wave-filters-for-picking-and-pack-slips.md)'s Comments)

## Comments

- 2026-12-07 — Review against the code. Corrected the Shipments list links (the list reads
  `filters[…][value]` and `deliverability_tab`, not bare `ship_by_due=` / `deliverability=`)
  and routed them through one typed helper. Added a `no_channel` filter so the "No
  channel" row has somewhere to link. Replaced the Packer "Open Order Alerts" widget with
  `ExceptionsWidget` opened to Packers and filtered per card by link access; the
  proposed widget repeated the breakdown columns. Wave links now show the pickable or
  printable count and carry no Client from cross-client rows. Defined row order.
- 2026-12-07 — Follow-up review fixes. Gated `ExceptionsWidget` cards explicitly for
  Packers (showing only Past Ship-By, Undeliverable Shipments, and Needs Shipping Method)
  because `PackagePolicy::viewAny()` is open to all roles and post-ship Package exceptions
  do not belong on the Packer dashboard. Aligned the Undeliverable 90-day count to the
  same `whereDate` boundary as `ShipmentResource`'s `created_at` filter. Defined the Print
  Pack Slips wave link count as queue-printable (`PackSlipQueue::notPrinted()`, excluding
  active pick batches).
- 2026-12-07 — Recorded the build order (after `01` and `03`) and kept inactive Clients
  with open work in the Client breakdown, which listed only active Clients.
- 2026-12-08 — Triage review against the code after `01` and `03` merged.
  - The Pending count is now the Generate Pick Batch link, and one To Print column (the
    Print Pack Slips queue) replaces "Slip Not Printed" / "Slip Printed" and the separate
    link column. Pending repeated the link's label, and with picking off the row showed
    two different "not printed" counts: the stage counted Shipments in in-progress pick
    batches, the queue does not.
  - `preview()` and `notPrinted()` answer for one wave, so reusing them per row was an
    N+1. Grouped counterparts on the same queries keep the counts identical with a fixed
    number of queries per widget.
  - The widgets cache their rows for 60 seconds: each polls every minute for every open
    Dashboard, at 0.2–0.6 s a query on the benchmark database.
  - The Undeliverable card drops its 90-day window instead of aligning it. The window was
    a performance guard the open-status bound already provides, and it hid the oldest
    stuck orders.
  - The Client widget lists only Clients with open work, like the other two, and all
    three mark inactive records.
  - The Client edit link is Admin-only (`ClientResource`, `ClientPolicy`), not Manager;
    Managers get a 403 from it today.
  - `openShipmentsUrl()` takes typed arguments (`ShipByDue`, `Deliverability`, two
    "without" flags) and also builds the Undeliverable card's and `StatsOverview`'s links.
  - `InvalidateDashboardCache` cleared `widget:stats_overview:v2`, a key nothing reads
    since `StatsOverview` moved to `v5`; fixed here since this issue edits that list.
- 2026-12-08 — Implemented.
  - `OpenShipmentsBreakdown` builds the three tables' rows from one aggregate per
    grouping (`ROW_NUMBER()` in a derived table, grouped outside it), the records' names,
    and `PickBatchService::pendingCounts()` and `PackSlipQueue::notPrintedCounts()` on
    the wave pages' own queries: four queries per widget whatever its row count.
  - Against the benchmark database (50,000 open Shipments) one widget takes about
    0.6 s uncached with pack slips on (aggregate 0.37–0.41 s, To Print 0.17 s), plus
    0.17 s for Pending when picking is on. The rows are cached for 60 seconds, shared by
    every user, as plain arrays: the cache will not unserialize objects
    (`serializable_classes` is off), so a cached DTO came back broken on every hit after
    the first. The array cache store in tests does not serialize; a test now turns it on.
  - The tables poll through `->poll('60s')`. A table widget ignores `$pollingInterval`,
    so the old per-Client widget never refreshed.
  - `InvalidateDashboardCache` now reads each widget's own key constant. Besides
    `widget:stats_overview:v2`, it was clearing `widget:cost_trend:v2` while the widget
    read `v3`.
  - A generated pick batch or printed run does not clear the breakdowns, so for up to a
    minute a Pending or To Print link can open a page with less to take, as the 60-second
    cache allows.
