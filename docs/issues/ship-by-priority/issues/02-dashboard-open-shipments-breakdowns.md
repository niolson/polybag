# Dashboard breakdowns of open shipments and stuck-order alerts

Status: needs-triage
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
   Shipments (inactive methods included, since open work can still carry one), plus a
   `"No shipping method"` row, highlighted as a warning, when any open Shipments have
   `shipping_method_id IS NULL`.
3. **Open Shipments by Client (`OpenShipmentsPerClientWidget`, enhanced)** — dedicated
   widget shown only when `multi_client_enabled` is on, opened up from Manager+ to
   **Packer+**. Guard the Client-edit link behind edit permission (`Role::Manager` /
   `ClientPolicy`) so Packers don't hit a 403; link the open count to the filtered
   Shipments list for everyone. Today the widget lists only active Clients, so an
   inactive Client's open Shipments vanish from it. List active Clients plus any inactive
   Client that still has open Shipments, marked inactive, as the Shipping Method table
   does.

#### Shipments list: "No channel" filter and one URL helper

- Add a `no_channel` toggle filter to `ShipmentResource`, mirroring the existing
  `needs_shipping_method` toggle (open Shipments with `channel_id IS NULL`).
- Extend the helper [`01`](01-work-orders-in-ship-by-order.md) introduces,
  `ShipmentResource::openShipmentsUrl()`, with named arguments for Channel, Shipping
  Method, Client, and `shipByDue`. A "none" value for Channel or Shipping Method maps to
  `no_channel` / `needs_shipping_method`; an ID maps to `filters[channel][value]` /
  `filters[shipping_method][value]`. Every link in this issue goes through it, and
  `needsShippingMethodUrl()` and `OpenShipmentsPerClientWidget`'s hand-built query string
  become calls to it.

#### Columns on each breakdown widget

Keep the three tables consistent in shape:

- **Name:** Channel / Shipping Method / Client
- **Open:** Total open Shipments, linking to the Shipments list filtered to that row
  (including the "No channel" and "No shipping method" rows)
- **Workflow stage breakdown** (shown based on enabled features, so operators see what is
  untouched vs. already in flight without hiding in-progress orders from the total):
  - When `picking_enabled` is on: counts by picking status (`Pending`, `Batched`,
    `Picked`)
  - When `picking_enabled` is off and `pack_slips_enabled` is on: `Slip Not Printed`
    (never printed + out of date) and `Slip Printed`
  - When both are off: omit extra stage columns
- **Past Ship-By:** Count of open Shipments with `ship_by < today` (`danger` badge when
  `> 0`, muted/dash when `0`), linking to the Shipments list filtered to that row and
  `ship_by_due=overdue`
- **Due Today:** Count of open Shipments with `ship_by = today` (`warning` badge when
  `> 0`, muted/dash when `0`), linking to the Shipments list filtered to that row and
  `ship_by_due=today`
- **Oldest Waiting:** `MIN(COALESCE(ordered_at, created_at))` across all open Shipments
  in that row (the channel's order time; see PRD principle 2), formatted in
  `Location::timezone()` with date and time (e.g., `Today, 11:42 AM` or `Dec 4, 3:15 PM`,
  full timestamp in a tooltip), **linking to that exact Shipment** so a stuck outlier is
  one click away. Find the Shipment with `ROW_NUMBER() OVER (PARTITION BY …)` (MySQL 8.4
  and SQLite both support it) or one extra query per widget, not one per row.
- **Wave links:** compact links on each row into the wave pages, pre-filtered through
  [`03`](03-wave-filters-for-picking-and-pack-slips.md)'s URL helpers:
  - **Generate Pick Batch** (when `picking_enabled` is on), labeled with the row's
    `Pending` count and hidden when it is 0. The row counts every open Shipment, but a
    batch takes only `Pending` ones, so a bare link could lead from "40 due today" to "0
    match".
  - **Print Pack Slips** (when `pack_slips_enabled` is on), labeled with the row's
    queue-printable count and hidden when it is 0. This matches
    `PackSlipQueue::notPrinted()`: unprinted or out-of-date slips **not in an in-progress
    pick batch** (so when both `picking_enabled` and `pack_slips_enabled` are on, a row
    whose unprinted Shipments are all in active pick batches does not advertise a count
    that opens an empty queue).
  - In multi-client mode, Channel and Shipping Method rows count across Clients, so their
    links carry no Client and the operator chooses one. Client rows carry their Client.
  - The "No channel" and "No shipping method" rows get no wave links. The wave pages
    cannot select "none", and an order with no shipping method cannot have a label bought
    until it is mapped anyway.

Order rows by Past Ship-By descending, then Due Today descending, then Open descending,
then name. Compute counts and oldest timestamps in grouped SQL aggregates, one query per
widget, with no per-row N+1 queries.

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
  on target `canAccess()` / policy: Packers can still open `PackageResource` directly, but
  post-shipping Package exceptions (**Tracking Exceptions**, **Stuck Pre-Transit**,
  **Unfinished Label Purchases**) and Manager-only cards (**Failed Batch Items**,
  **Unmapped Shipping References**) are not useful on the Packer dashboard and stay off it.
- Due-today counts stay in the breakdown columns. They are a plan for today, not an
  exception.
- Fix the Undeliverable card's mismatch while here: it counts the last 90 days, but its
  link (`deliverability_tab=no`) shows every open undeliverable Shipment. Align both to
  the same 90-day calendar-date boundary (`whereDate('created_at', '>=', $cutoffDate)` to
  match `ShipmentResource`'s `created_at` filter, instead of `now()->subDays(90)`'s
  exact timestamp), and include that date in the card's link so the count and the list
  agree even on day 90.

## Acceptance criteria

- [ ] Packers, Managers, and Admins all see **Open Shipments by Channel** and **Open
      Shipments by Shipping Method** on the Dashboard
- [ ] When `multi_client_enabled` is on, Packers also see the enhanced **Open Shipments
      by Client** widget without broken Manager-only links, and inactive Clients with
      open Shipments still appear in it
- [ ] Every open (non-draft) Shipment is included in the counts and `"Oldest Waiting"`
      timestamp, including Shipments that are batched, picked, or stuck
- [ ] Open Shipments with no Channel or no Shipping Method appear in explicit rows, and
      those rows' counts link to Shipments list views showing exactly those Shipments
- [ ] The Shipments list has a `no_channel` filter, and every link in this issue is built
      by `ShipmentResource::openShipmentsUrl()`
- [ ] Picking-status counts (`Pending` / `Batched` / `Picked`) display when
      `picking_enabled` is on; pack-slip counts (`Not Printed` / `Printed`) display when
      `picking_enabled` is off and `pack_slips_enabled` is on
- [ ] `"Oldest Waiting"` uses `COALESCE(ordered_at, created_at)` in `Location::timezone()`
      and links directly to the oldest open Shipment in that row
- [ ] Past Ship-By and Due Today counts match `Shipment::scopeDueToShip(false)` and
      `Shipment::scopeShipByToday()` and link to the matching Shipments list filters
- [ ] Wave links show the row's pickable (`Pending`) or queue-printable (`PackSlipQueue::notPrinted()`,
      excluding active pick batches) count, are hidden at 0, carry no Client from Channel
      or Method rows in multi-client mode, and are absent on the "No channel" and "No
      shipping method" rows
- [ ] Rows are ordered Past Ship-By, Due Today, Open (each descending), then name
- [ ] Packers see `ExceptionsWidget` with only **Past Ship-By**, **Undeliverable
      Shipments**, and **Needs Shipping Method** (post-shipping Package cards and
      Manager-only cards stay off the Packer dashboard without restricting `PackagePolicy`);
      Managers and Admins see every card as before
- [ ] The Undeliverable card and its filtered Shipments list link use the same 90-day
      calendar-date boundary so their counts always match
- [ ] Dashboard queries aggregate in SQL (no per-row N+1 queries) and exclude Draft
      Shipments

## Out of scope

- Order-shape breakdowns (single-unit / single-SKU / multi-SKU) on the Dashboard — kept
  as wave filters in [`03`](03-wave-filters-for-picking-and-pack-slips.md)
- Configurable per-channel cutoff times or SLA clocks in Settings
- A "none" choice for Channel or Shipping Method on the wave pages
- Rush / priority flags (deferred in [`../PRD.md`](../PRD.md))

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
