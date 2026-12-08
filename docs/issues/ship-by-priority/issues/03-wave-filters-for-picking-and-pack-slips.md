# Wave filters and live preview for picking and pack slips

Status: done
Category: enhancement
Repo: `polybag`

See [`../PRD.md`](../PRD.md) for overall direction and deferred scope.

Depends on [`01`](01-work-orders-in-ship-by-order.md) (`ShipmentResource::openShipmentsUrl()`,
which this issue's URL helpers match). [`02`](02-dashboard-open-shipments-breakdowns.md)
depends on this issue.

## Problem

Today `GeneratePickBatch` and `PrintPackSlips` only allow filtering by a single Client, a
single Channel, and a single Shipping Method. That creates friction for common warehouse
waves:

- **Combining methods into one wave:** Pulling both `Overnight` and `2-Day` orders in one
  pick batch or pack-slip run requires two separate runs (or an unfiltered run that mixes
  in `Ground`), because shipping method is single-select.
- **Separating order shapes for cart capacity:** A picker can fit 100 single-unit Amazon
  orders on one cart, whereas multi-SKU orders need smaller carts. `Shipment` already has
  `scopeWithUnitCount()` and `scopeWithSingleProduct()`, but they are only exposed on the
  Shipments list, not on `GeneratePickBatch` or `PrintPackSlips`.
- **Pulling only urgent dates:** Operators cannot filter a pick batch or pack-slip run to
  only `Past ship-by` or `Due today` orders.
- **Sizing a batch blind:** On `GeneratePickBatch`, the operator picks a batch size
  without seeing how many pending orders match the current filters or how old the oldest
  matching order is.
- **Jumping from the Dashboard:** Clicking a Channel, Shipping Method, or Client row on
  the new Dashboard backlog widgets
  ([`02`](02-dashboard-open-shipments-breakdowns.md)) has no way to land on
  `GeneratePickBatch` or `PrintPackSlips` with that slice already selected.

## Design

### 1. Expanded filters on `GeneratePickBatch` and `PrintPackSlips`

Both pages apply one filter object through one scope, so the two cannot drift apart:

- A `WaveFilters` DTO replaces `PackSlipQueueFilters`: one optional Client ID, lists of
  Channel and Shipping Method IDs, an optional Ship By and an optional Order Shape.
- `Shipment::scopeInWave(WaveFilters)` applies it. `PackSlipQueue` and
  `PickBatchService::autoGenerate(int $batchSize, WaveFilters $filters, User $user)` both
  call it in place of their own `where` clauses. The batch's Client comes from the
  filters' Client ID, as it does from `$clientId` today.
- Ship By and Order Shape are small backed enums with their labels and query. The
  Shipments list's `ship_by_due` filter uses the same Ship By enum, so the three pages
  offer the same choices by construction.

The filters:

- **Client:** stays single-select, since a pick batch holds one Client and a pack-slip
  run is grouped by Client already. Required on `GeneratePickBatch` in multi-client mode,
  as today; optional on `PrintPackSlips`.
- **Channel (multi-select):** zero, one, or many channel IDs (empty = all channels).
- **Shipping Method (multi-select):** zero, one, or many shipping method IDs (empty = all
  methods).
- **Ship By:** single select, labels as on the Shipments list:
  - All (default)
  - `today` — Due to ship today (`scopeShipByToday()`)
  - `overdue` — Past ship-by date (`scopeDueToShip(false)`)
  - `today_or_overdue` — Today or past due (`scopeDueToShip(true)`)
- **Order Shape:** single select reusing existing `Shipment` scopes (kept on these two
  pages, not on the Dashboard):
  - Any (default)
  - `single_unit` — Single unit (`scopeWithUnitCount(1, 1)`)
  - `single_sku` — Single SKU (`scopeWithSingleProduct(true)`)
  - `multi_sku` — Multiple SKUs (`scopeWithSingleProduct(false)`)

  A Shipment with no items matches only Any. One with two lines of the same product is
  Single SKU but not Single unit, since its units add up to 2.

**Options.** Client, Channel and Shipping Method each list active records plus any
inactive record that still has open Shipments, marked inactive, through one shared
helper on both pages. Work assigned to a retired method, channel or Client can still be
pulled, and every Dashboard row ([`02`](02-dashboard-open-shipments-breakdowns.md))
lists only records with open Shipments, so its link always resolves. Today
`GeneratePickBatch` lists only active Clients and methods but every channel, and
`PrintPackSlips` lists every Client, channel and method; this rule adds the inactive
ones with open work where they were missing and drops the inactive ones without.

On `PrintPackSlips`, the table and the `"Print next N"` action must continue to read the
exact same filter object so they can never disagree. The new filters are `SelectFilter`s
whose own `query()` does nothing, as today, and `queueFilters()` builds the `WaveFilters`
from their state. A multiple `SelectFilter` keeps its state under `values`, not `value`.

Neither page adds a "none" choice for Channel or Shipping Method; the Dashboard's
"No channel" and "No shipping method" rows link to the Shipments list instead
([`02`](02-dashboard-open-shipments-breakdowns.md)).

### 2. Live match preview on `GeneratePickBatch`

Make the `GeneratePickBatch` filter fields reactive (`live()`) and show a concise live
summary above the `Generate Batch` action reflecting the current filters (for open,
`PickingStatus::Pending` Shipments). Batch Size does not change the summary and is not
reactive.

- Total matching pending Shipments (e.g., `84 pending orders match`)
- Breakdown of past ship-by and due-today counts within that match (when non-zero)
- Oldest matching order timestamp (`MIN(COALESCE(ordered_at, created_at))`, shown in
  `Location::timezone()`)

All three come from one aggregate query. In multi-client mode, when `client_id` is empty
(such as after opening a cross-client Channel or Method link), prompt
`"Select a client to preview matching orders"` instead of querying a cross-client total.
The summary does not repeat the Client; the required Client select sits directly above it.

If 0 Shipments match, show that clearly before the operator submits.

Before merging, time the summary with each Order Shape against the scratch benchmark
database. It holds 50,000 pending Shipments but no items, so add items first; the
correlated shape subqueries are the part not yet measured.

### 3. URL query pre-fill (Dashboard deep links)

Support URL query parameters on both `GeneratePickBatch` and `PrintPackSlips` so links
from the Dashboard breakdown widgets ([`02`](02-dashboard-open-shipments-breakdowns.md))
open with the target slice pre-populated:

A link carries what a Dashboard row is: at most one Client, one Channel and one Shipping
Method. 02 sends no Ship By or Order Shape, so links carry neither.

- `GeneratePickBatch`: pre-fill `client_id`, `channel_ids` and `shipping_method_ids` in
  `mount()` from the query string.
- `PrintPackSlips`: bind the table's filter state to the URL (`filters[channel][values][]`
  and so on), the same shape the Shipments list reads, rather than mapping separate query
  parameters. The page has no URL binding for filters today; it needs
  `#[Url(as: 'filters')] public ?array $tableFilters = null;`, as Filament's
  `ListRecords` declares it.

Provide a static URL helper on each page, `waveUrl(?int $clientId = null, ?int $channelId
= null, ?int $shippingMethodId = null)`, matching `ShipmentResource::openShipmentsUrl()`
from [`01`](01-work-orders-in-ship-by-order.md) in style, so Dashboard widgets build links
through one typed API instead of hand-coding query strings. The helper writes each ID in
the multi-select form (`values[]`).

A pre-fill never widens the wave. Both pages follow one rule:

- An ID in the link that no longer resolves (deleted, or not offered) **stays in the
  filter**, so the filter matches nothing rather than everything. Nothing in the code
  path may drop it, including casting or filtering out empty values.
- A **persistent warning** above the form or table (not only a transient notification)
  says the link's filter could not be applied. On `PrintPackSlips` it carries a
  `"Reset filters"` action, since `"Print next N"` is one click away.
- On `GeneratePickBatch`, the preview shows 0 matches and `Generate Batch` is refused:
  the Select's own options validation rejects the unknown ID when the form is submitted.

With the options rule above, this happens only for a record deleted since the Dashboard
loaded or a hand-edited link.

**Default Client.** In multi-client mode, `GeneratePickBatch` fills in the default Client
only when the page is opened with no filter parameters, as from the Pick Batches list's
Generate button. A link that carries any filter but no Client leaves the required Client
field empty, so the operator chooses: links from Channel and Shipping Method rows count
across Clients and carry none.

## Acceptance criteria

- [x] One `WaveFilters` DTO, applied by `Shipment::scopeInWave()`, replaces
      `PackSlipQueueFilters` and `autoGenerate()`'s separate filter arguments
- [x] `GeneratePickBatch` and `PrintPackSlips` support multi-select Channels,
      multi-select Shipping Methods, Ship By (`today`, `overdue`, `today_or_overdue`), and
      Order Shape (`single_unit`, `single_sku`, `multi_sku`); Client stays single-select
- [x] `"Print next N"` and the `PrintPackSlips` table read the same `WaveFilters`
- [x] Ship By uses one enum shared with the Shipments list's `ship_by_due` filter, with
      the Shipments list's labels
- [x] Order Shape matches `Shipment::scopeWithUnitCount(1, 1)`,
      `scopeWithSingleProduct(true)` and `scopeWithSingleProduct(false)`: a two-line
      same-product order is Single SKU but not Single unit, and a zero-item order matches
      only Any
- [x] `GeneratePickBatch` displays a live preview of matching pending count, past
      ship-by / due-today counts and oldest matching order timestamp as filters change,
      from one query; when `client_id` is empty in multi-client mode, it prompts to
      select a Client instead of showing a cross-client total
- [x] Client, Channel and Shipping Method options on both pages include inactive ones
      that still have open Shipments, marked inactive, and leave out inactive ones without
- [x] `GeneratePickBatch::waveUrl()` and `PrintPackSlips::waveUrl()` pre-fill Client,
      Channel and Shipping Method from Dashboard links
- [x] An unresolvable ID in a link never widens the wave: it stays in the filter, the page
      shows 0 matches and a persistent warning (with "Reset filters" on
      `PrintPackSlips`), and `GeneratePickBatch` refuses to generate
- [x] In multi-client mode, `GeneratePickBatch` fills in the default Client on a plain
      visit, and leaves it empty for a link that carries filters but no Client
- [x] Existing callers and tests are updated, with feature tests covering multi-select,
      order shape, ship-by, live preview, options, and URL pre-fill

## Out of scope

- Saved wave presets or named shipping-method priority groups
- Order-shape breakdowns on Dashboard widgets (explicitly kept on picking/pack-slip
  pages only)
- Rush flags or changing the queue sort order defined in
  [`01`](01-work-orders-in-ship-by-order.md)

## Comments

- 2026-12-07 — Review against the code. Pre-fill no longer silently drops an unknown ID
  (that widened the wave to "All") or fills in the default Client on a cross-client link.
  Inactive methods and channels with open work stay selectable, since `GeneratePickBatch`
  listed only active methods. `PrintPackSlips` binds its filter state to the URL rather
  than mapping separate parameters. No "none" choice on the wave pages; those rows link to
  the Shipments list.
- 2026-12-07 — Follow-up review fixes. Clarified that `PrintPackSlips` must keep an
  unresolved URL filter non-widening (0 rows + persistent banner with reset) rather than
  clearing it to "All" ahead of one-click `"Print next N"`, and that `GeneratePickBatch`
  shows a persistent inline warning and prompts for a Client in the live preview when
  multi-client `client_id` is blank.
- 2026-12-08 — Triage review against the code after `01` merged.
  - One `WaveFilters` DTO and `Shipment::scopeInWave()` serve both pages, and Ship By and
    Order Shape are enums. Ship By is shared with the Shipments list, whose labels the
    issue's choices did not match.
  - Links carry only Client, Channel and Shipping Method, since `02` sends nothing else.
  - An unresolvable ID now stays in the filter on both pages. Clearing it on
    `GeneratePickBatch` turned the field into "All" and widened the batch.
  - The default Client is filled in only on a plain visit. Read literally, the earlier
    wording also dropped it for the Pick Batches list's Generate button.
  - The inactive-with-open-work rule covers Clients too. `02` lists inactive Clients
    with open work, and `GeneratePickBatch` offered active Clients only. The rule shortens
    the channel lists and `PrintPackSlips`'s lists, which listed every record.
  - The preview no longer repeats the Client, and zero-item and same-product orders have
    a stated Order Shape.
- 2026-12-08 — Implemented.
  - The preview timing is done. The benchmark database got 280,000 items across its
    200,000 orders (half single unit, a fifth one product in several units, the rest two
    or three products). Against its 50,000 pending orders, the preview takes about
    0.18 s unfiltered and 0.41–0.49 s with any Order Shape.
  - Single unit first took 0.76 s, because `scopeWithUnitCount(1, 1)` compared the
    correlated sum twice and checked for items as well. An exact count is now one
    comparison, and only an unbounded range checks for items; a Shipment with no items
    sums to NULL, which fails every bound. The Shipments list's Total Units filter
    shares the scope, and its tests pass unchanged.
  - Filament's multi-select keeps an ID it has no option for: it shows the raw ID as a
    removable badge and leaves it in the state, so a link to a deleted record shows 0
    matches and `Generate Batch` refuses it, as designed.
- 2026-12-08 — Review fixes.
  - `PrintPackSlips` ignores a Client a link carries when multi-client is off. Its
    Client filter is hidden then, so nothing on the page showed it, and "Reset
    filters" could not clear it.
  - `PrintPackSlips::mount()` reads a link's Client, Channel and Shipping Method IDs
    through `WaveFilters` before Filament's option casts see them. Those casts dropped a
    value that was not a list of whole numbers (`filters[channel][values]=abc`), which
    left the filter at "All".
  - The option lists are read once per request. They also use an `IN` subquery of open
    Shipments' keys, not `whereHas()`. MySQL answered the correlated EXISTS from the
    status index, reading every open Shipment for each inactive record (0.65 s for five
    retired channels against 50,000 open orders, against 0.13 s now).
  - The warning no longer assumes a link: an inactive option also disappears when its
    last open order closes.
  - Left for later, and already on `main`: "Print next N" ignores the Reference search
    box, so with a search typed in it prints more than the table shows.
