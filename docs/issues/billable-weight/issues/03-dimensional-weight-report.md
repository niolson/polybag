# Dimensional Weight report for spotting oversized boxes

Status: done
Category: enhancement
Repo: `polybag`

## Problem

When packages regularly get billed on dimensional weight instead of actual weight, the
root cause is usually one of two operational issues:

1. **Packing / box selection habits:** Operators grab a convenient oversized box instead
   of right-sizing the parcel.
2. **Batch Ship box selection:** A batch run packs heterogeneous orders into one
   oversized box (see `batch-ship-box-by-contents/01`).

Or, if the packaging is already as tight as it can be, the warehouse needs hard numbers
showing what share of its UPS/FedEx volume is DIM-billed in order to stock better box
sizes or negotiate a higher DIM divisor with its carrier rep.

Today PolyBag has no report answering which boxes, users, batch runs, carriers, or
clients are generating DIM-billed labels.

## Depends on

- `billable-weight/01` — `package_labels.billable_weight` must be recorded on purchased
  Labels.

## What to build

A standalone Manager/Admin report under **Reports** (e.g., **Dimensional Weight** or
**Billable Weight**), following the conventions of the existing reports (`LocalDateRange`
using the default Location's timezone, active/unvoided Labels only, client filter when
multi-client is enabled):

- **Single consistent definition of a DIM-ed label:** A label where `billable_weight`
  is recorded and strictly exceeds the normal whole-pound rounded actual weight:
  `billable_weight > ceil(package.weight)`.
  - Using this single rule guarantees that every label counted in the DIM-ed count and %
    also contributes positive excess pounds (`billable_weight - ceil(package.weight) > 0`),
    with no discrepancy between count and excess-weight totals.
  - Labels with no recorded `billable_weight` (e.g., Shopify blind purchases, or labels
    bought before `01` shipped) are excluded from the DIM-rate denominator and noted
    clearly so percentages are not skewed.
- **Top summary metrics** for the selected period & filters:
  - Total labels with recorded billable weight vs. count and % that were DIM-billed
  - Total excess billed pounds (`sum(billable_weight - ceil(actual_weight))`)
  - Total postage spend on DIM-billed labels
- **Diagnostic breakdowns (Group by):**
  - **Box Size** — surfaces which boxes are causing the most DIM hits, average actual
    vs. average billed weight, excess lbs, and spend (helps identify missing intermediate
    box sizes). Include a "Custom box" bucket for packages with no `box_size_id`.
  - **User (label buyer)** — groups by `package_labels.purchased_by_user_id`. Note
    plainly in the UI that PolyBag tracks who bought the label (not separately who
    physically packed a Package), so for Batch Ship labels this is the user who ran the
    batch.
  - **Workflow source (Single Ship vs. Batch Ship)** — separates individually bought
    labels from Batch Ship labels so managers can tell whether the problem is at the
    pack/ship station or in batch box selection.
    - **Implementation detail:** Add a nullable `label_batch_id` foreign key
      (`nullOnDelete`) on `package_labels`, populated when `GenerateLabelJob` buys a
      label (and left `NULL` for Single Ship / Manual Ship). Because it lives on the
      `package_labels` row itself, voiding a Batch Ship label and re-buying on the Ship
      page leaves the new Label with `label_batch_id = null`, and the drilldown can link
      directly to the originating Batch Ship run.
  - **Carrier / Service** — quantifies DIM exposure per carrier (useful for negotiating
    a `166`/`194` divisor or switching services/USPS Cubic).
  - **Client** (when multi-client is enabled) — supports 3PL packaging reviews with
    clients.
- **Drilldown table of DIM-billed packages:** Filterable by box size, user, workflow
  source, carrier, and client; shows shipment/package link, box size, actual weight,
  billable weight, excess lbs (`+X lb`), carrier/service, source (Single Ship / Batch
  Ship, linking to the Label Batch when applicable), user, and label cost.
- **CSV export:** Include an `Export CSV` action matching the other reports
  (`App\Support\Csv`), supporting exporting the breakdown and drilldown views.

## Comments

- **2026-12-14:** Created from brainstorming `billable-weight/01`. Decided this should
  be its own standalone report rather than folded into Volume, specifically to separate
  box-selection habits at the pack station from Batch Ship box-selection issues.
- **2026-12-14 (review fixes):** Unified the DIM-ed label definition to
  `billable_weight > ceil(package.weight)` so count and excess-pound totals always
  agree; renamed "Packer" grouping to "User (label buyer)" because PolyBag does not
  separately store who packed a Package; noted that Batch Ship attribution must match
  the specific Label (not just `package_id`) so void-and-rebuy on Ship isn't mislabeled.
- **2026-12-15:** Decided to include CSV export matching the other reports and to add a
  nullable `label_batch_id` FK on `package_labels` for Batch Ship attribution.
