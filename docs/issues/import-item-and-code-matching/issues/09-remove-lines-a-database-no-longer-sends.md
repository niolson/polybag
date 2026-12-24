# Remove lines a Database connection no longer sends

Status: done
Category: bug
Repo: `polybag`

> *Found by importing from a synthetic, customer-style SQL Server ERP database.*

## Problem

A customer deletes a line from an open order in their ERP. The next import updated the order but
kept the deleted line, so it would still be picked and shipped. Nothing reported it: in the test
database this happened to 20 of 20 such orders. Shopify and Amazon imports already removed these
lines.

## Decisions

- **Every connection removes a line its source no longer sends**, while the Shipment has no
  Package. The items query returns the whole order on every run, so a missing line is a deleted one.
- **The existing safeguards apply.** Nothing is removed when the source returns no products, or
  when a line could not be matched to a Product.
- **A comment line does not count as unmatched.** It has no SKU and no quantity. Otherwise an order
  with one would never lose a deleted line.
- **No line added by hand is at risk.** An imported Shipment's items are read-only in PolyBag
  ([`manual-ship-contents/02`](../../archive/manual-ship-contents/issues/02-enter-shipment-items-in-manual-ship.md)).

## Tests

- A line no longer sent is removed, for each kind of connection.
- It stays once the Shipment has a Package, or when a line with a quantity has no SKU.
- A comment line does not stop the removal.

## Comments

- **2026-12-24**: Opened and built, in `ShipmentItemImporter`. `hasAuthoritativeShipmentItems()` is
  gone, since it would be true for every connection.
