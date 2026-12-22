# Keep Label history when a Package is deleted

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Part of [`package-label-history`](../PRD.md). Reopens ADR-0004 decision 7. Found while
> triaging [`audit-log-coverage/01`](../../audit-log-coverage/issues/01-audit-conventions-and-hand-edits-to-shipments.md).*

## Problem

`package_labels.package_id` cascades on delete, and so does `packages.shipment_id`. Once
a Package's Label is voided, the Package is unshipped and the delete guards let it go,
taking every Label row it ever had with it. Deleting its Shipment does the same.

ADR-0004 decision 7 accepted this on 2026-09-14 because "nothing today asks for it".
Since then, several things read voided Label rows and silently lose them on a delete:

- **End of Day.** `package_labels.manifest_id` is kept after a void so a voided Label
  stays on its SCAN form (`end-of-day-audit/01`). Delete the Package and the Label
  disappears from a past manifest's slide-over, even though it is still on the USPS
  form.
- **Reports.** Voided Labels (`reports-review/08`), the voids column in Packages by User,
  and the voided filter in Prepaid Duties read `package_labels.voided_at`. A deleted
  Package's voids drop out of past periods.
- **Tracking lookup.** Global search resolves a voided Label's tracking number through
  `package_labels.tracking_number` (`05`). After a delete it resolves to nothing.
- **Refund reconciliation.** The ADR's own consequence: "a carrier invoice line for a
  voided label has a row to reconcile against". A delete removes that row while the
  refund may still be pending at the carrier.

The `PackageCancelled` audit row (`01`) keeps a snapshot of the voided Label, and
`audit-log-coverage/01` now lists the Packages a Shipment delete takes with it. That
makes the loss traceable but does not stop it, and none of the readers above reads the
Audit Log.

Draft Shipment cleanup already takes the stronger position: `DeleteAbandonedDraftShipments`
never deletes a draft whose Packages have any Label (`whereDoesntHave('packages.labels')`).

## Proposal

The alternative decision 7 rejected, and the one it says a revisit takes: **guards, not
a schema change.** A Package with any Label row, voided or not, cannot be deleted by
hand, and neither can a Shipment that has such a Package. `shipments:archive` stays the
one path that removes Label rows, after retention, as it removes everything else.

| Delete path | Today | Change |
|---|---|---|
| `EditPackage` `DeleteAction` | Refuses a shipped Package or an unresolved purchase | Also refuse a Package with any Label: "This package has label history. It can't be deleted." |
| `PackagesRelationManager` `DeleteAction` and `DeleteBulkAction` | Same two guards | Same new guard. Bulk refuses the whole selection, as it does for shipped |
| `EditShipment` `DeleteAction` | Refuses shipped Packages or an unresolved purchase | Also refuse when any Package has a Label, and say to cancel the Shipment instead (status **Cancelled**) |
| `GenerateLabelJob` and `EloquentPackageShippingWorkflow::cleanupPackage()` failure cleanups | Cannot reach a Package with history today (ADR-0004 decision 7) | Skip a Package with any Label, so a later change to who opts into cleanup cannot reintroduce the loss |
| `DeleteAbandonedDraftShipments` | Already skips drafts with Label history | None |
| `shipments:archive` | Deletes Packages, and their Labels cascade | None |

Put the check in one place as a query scope on `Package`, such as
`hasLabelHistory()` (`whereHas('labels')`), so each guard is one `exists()` query rather
than a loop over Packages: `$shipment->packages()->hasLabelHistory()->exists()` for a
Shipment, and `Package::whereKey($ids)->hasLabelHistory()->exists()` for a bulk
selection. A single Package asks `$package->labels()->exists()`. The draft cleanup can
use the scope through `whereDoesntHave('packages', fn ($q) => $q->hasLabelHistory())`, or
keep its `whereDoesntHave('packages.labels')`, which says the same thing.

Out of scope: whether the archive CSV gains a labels file (decision 7 left it out, and
nothing here needs it), and changing the foreign key. The cascade stays, so the archive
and test tooling keep working unchanged.

When this lands, amend ADR-0004 decision 7 to say Labels outlive ordinary deletion and
only the archive removes them. That option's entry under **Options considered**
("Labels survive deletion; only the archive removes them") moves into the decision.

## Decision needed

This reverses an accepted ADR decision, so it needs a maintainer's yes. The cost is the
four guards above and one less way for a Manager to get rid of a Shipment: one with a
voided Label is cancelled, not deleted. The cost of leaving it is the four silent losses
in Problem.

## Tests

- Deleting a Package with a voided Label is refused, from `EditPackage`, the relation
  manager's row action, and its bulk action, and the Label row survives.
- Deleting a Shipment whose Package has a voided Label is refused and names Cancelled as
  the way out. A Shipment whose Packages have no Labels still deletes.
- A failed batch or Manual Ship purchase on a Package with an earlier voided Label
  leaves the Package and its Labels in place.
- `shipments:archive` still removes Packages and their Labels.
- `DeleteAbandonedDraftShipments` behaves as before.

## Comments

- **2026-12-22**: Opened while triaging `audit-log-coverage/01`, whose Shipment delete
  row now lists the Packages a delete cascades to.
- **2026-12-22 (review)**: The shared check is a query scope, so the Shipment and bulk
  guards make one query each. Named ADR-0004's **Options considered** section correctly.
  Added to the PRD's Sequence.
