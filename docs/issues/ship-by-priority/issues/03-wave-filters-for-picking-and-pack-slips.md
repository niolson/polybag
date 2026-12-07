# Wave filters and live preview for picking and pack slips

Status: needs-triage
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

Add the same wave filter set to both `PickBatchService::autoGenerate()` /
`GeneratePickBatch` and `PackSlipQueueFilters` / `PackSlipQueue` / `PrintPackSlips`:

- **Channel (multi-select):** Accept zero, one, or many channel IDs (empty = all
  channels).
- **Shipping Method (multi-select):** Accept zero, one, or many shipping method IDs
  (empty = all methods). Today `GeneratePickBatch` lists only active methods. List active
  methods plus any inactive method that still has open Shipments, marked inactive, so
  work assigned to a retired method can still be pulled and a Dashboard link to it
  resolves. Channels follow the same rule.
- **Ship By:** Single select with options matching `ShipmentResource`:
  - `All` (default)
  - `Past ship-by` (`scopeDueToShip(false)`)
  - `Due today` (`scopeShipByToday()`)
  - `Today or past due` (`scopeDueToShip(true)`)
- **Order Shape:** Single select reusing existing `Shipment` scopes (kept strictly on
  these two pages, not on the Dashboard):
  - `Any` (default)
  - `Single unit (qty 1)` — `scopeWithUnitCount(1, 1)`
  - `Single SKU` — `scopeWithSingleProduct(true)`
  - `Multi-SKU` — `scopeWithSingleProduct(false)`

On `PrintPackSlips`, the table and the `"Print next N"` action must continue to read the
exact same `PackSlipQueueFilters` object so they can never disagree. A multiple
`SelectFilter` keeps its state under `values`, not `value`, so `queueFilters()` changes
with it.

Neither page adds a "none" choice for Channel or Shipping Method; the Dashboard's
"No channel" and "No shipping method" rows link to the Shipments list instead
([`02`](02-dashboard-open-shipments-breakdowns.md)).

### 2. Live match preview on `GeneratePickBatch`

Make the `GeneratePickBatch` filter fields reactive (`live()`) and show a concise live
summary above the `Generate Batch` action reflecting the current filters (for open,
`PickingStatus::Pending` Shipments):

- Total matching pending Shipments (e.g., `84 pending orders match`)
- Breakdown of `Past ship-by` and `Due today` counts within that match (when non-zero)
- Oldest matching order timestamp (`MIN(COALESCE(ordered_at, created_at))` in
  `Location::timezone()`)
- In multi-client mode, the Client the batch will be for, since a batch holds one Client.
  When `client_id` is empty (such as after opening a cross-client Channel or Method link),
  prompt `"Select a client to preview matching orders"` instead of querying a cross-client
  total.

If 0 Shipments match, show that clearly before the operator submits.

### 3. URL query pre-fill (Dashboard deep links)

Support URL query parameters on both `GeneratePickBatch` and `PrintPackSlips` so links
from the Dashboard breakdown widgets ([`02`](02-dashboard-open-shipments-breakdowns.md))
open with the target slice pre-populated:

- `GeneratePickBatch`: pre-fill `client_id`, `channel_ids`, `shipping_method_ids`, and
  `ship_by_due` in `mount()` from validated query parameters.
- `PrintPackSlips`: bind the table's filter state to the URL (`filters[channel][values][]`
  and so on), the same shape the Shipments list reads, rather than mapping separate query
  parameters.

Provide static URL helper methods on both pages (matching
`ShipmentResource::openShipmentsUrl()` from [`01`](01-work-orders-in-ship-by-order.md))
so Dashboard widgets build links through one typed API instead of hand-coding query
strings.

A pre-fill must never quietly widen the wave:

- On `GeneratePickBatch`, an ID that does not resolve (deleted, or not offered) leaves
  that field unselected and displays a **persistent inline warning** above the form (not
  only a transient notification) stating that the link's filter could not be applied.
- On `PrintPackSlips`, because `"Print next N"` is one click away, an unresolved URL
  filter must **never** be stripped into an empty ("All") filter. Keep the filter
  non-widening (returning 0 matching rows if no requested ID resolved) and show a
  persistent warning banner with a `"Reset filters"` action.
- In multi-client mode, a link that carries no Client leaves `GeneratePickBatch`'s
  required Client field empty, rather than filling in the default Client, so the
  operator chooses. Links from Channel and Shipping Method rows count across Clients and
  carry none.

## Acceptance criteria

- [ ] `PickBatchService::autoGenerate()` and `GeneratePickBatch` support multi-select
      Channels, multi-select Shipping Methods, Ship-By (`overdue`, `today`,
      `today_or_overdue`), and Order Shape (`single_unit`, `single_sku`, `multi_sku`)
- [ ] `PackSlipQueue` and `PrintPackSlips` support the same filters, and `"Print next N"`
      and the table query use identical filter logic
- [ ] Order shape filters match `Shipment::scopeWithUnitCount(1, 1)`,
      `scopeWithSingleProduct(true)`, and `scopeWithSingleProduct(false)` accurately
      (including multi-line same-SKU orders and zero-item orders)
- [ ] `GeneratePickBatch` displays a live preview of matching pending count, past
      ship-by / due-today counts, oldest matching order timestamp, and (multi-client) the
      Client, as filters change; when `client_id` is empty in multi-client mode, it
      prompts to select a Client instead of showing a cross-client total
- [ ] Channel and Shipping Method options include inactive ones that still have open
      Shipments, marked inactive
- [ ] Static URL helpers on `GeneratePickBatch` and `PrintPackSlips` pre-fill filters
      from Dashboard links: an unresolvable ID shows a persistent inline warning on
      `GeneratePickBatch` and stays non-widening (0 matches + warning banner with reset)
      on `PrintPackSlips`, and a link with no Client leaves the multi-client Client field
      empty
- [ ] Existing single-channel / single-method callers and tests are updated cleanly, with
      feature tests covering multi-select, order shape, ship-by, live preview, and URL
      pre-fill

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
