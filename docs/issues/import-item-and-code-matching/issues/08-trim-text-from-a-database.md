# Trim the text a Database connection imports

Status: done
Category: bug
Repo: `polybag`

> *Found by importing from a synthetic, customer-style SQL Server ERP database.*

## Problem

A fixed-width column pads its values: `CHAR(20)` returns `HNG-00929` followed by 11 spaces. The
import stored them that way. SKUs, order references and postal codes were all padded.

On Pack, a scan or typed code is compared with the SKU exactly. An item whose Product has no
barcode can only be matched by its SKU, so it could not be packed by scanning or typing. Nothing
reported it. In the test database, all 1,498 products had a padded SKU and 599 open orders held a
product with no barcode.

## Decisions

- **Trim every text value a Database connection maps, except the two IDs.** `source_record_id` and
  `source_item_id` are compared exactly, and the record ID is sent back to the customer's queries.
- **With no `source_record_id`, the record ID is the reference as it was sent.** Only the displayed
  reference is trimmed, so stored Shipments still match and no order imports twice.
- **Database connections only.** Shopify and Amazon do not pad.
- **No backfill.** An open order's text is trimmed on the next import. A Product already stored
  with a padded SKU keeps it, since the SKU is what finds the Product.

## Tests

- A padded order is stored trimmed, and its items and mark-exported queries get the padded ID.
- A Shipment stored with its padding is updated, not duplicated.
- The two IDs, numbers and nulls pass through unchanged.

## Comments

- **2026-12-24**: Opened and built, in `FieldMapper`.
