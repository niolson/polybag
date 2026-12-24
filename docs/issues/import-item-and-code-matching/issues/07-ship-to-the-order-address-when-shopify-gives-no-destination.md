# Ship to the order's address when Shopify gives no destination

Status: done
Category: bug
Repo: `polybag`

> *Found by importing real orders from a development store, while checking `04`'s custom items.*

## Problem

A Shopify order created through the API with no email and no phone gets a fulfillment order whose
`destination` is null, though the order has a complete shipping address. The import reads only
`destination`, so it refuses the order: "Missing address line 1, Missing city". Trying again never
helps. The order stays out until someone re-saves its address in Shopify.

Probed 2026-12-24 with three orders to one address:

| Items | Email at creation | `destination` |
|---|---|---|
| Custom item and catalog item | no | null |
| Custom item and catalog item | yes | filled |
| Catalog item | no | null |

So the missing contact is the cause, not the custom item. Adding an email later did not fill it;
re-saving the address with a phone did. The 5,144 other open fulfillment orders in that store all
had an email and a destination.

Not probed: an order with a phone and no email, and orders made in the Shopify admin or by another
sales channel.

## Decisions

- **Use the order's shipping address when `destination` is null.** All of it or none: a destination
  Shopify gives is never mixed with the order's address, since it can be a different place.
- **Not for `PICK_UP` or `PICKUP_POINT`.** Those goods do not go to the buyer's address, so such an
  order with no destination is still refused.

## Tests

- An order with no destination imports with the order's shipping address, as codes for the state
  and country.
- A pickup order with no destination does not.
- A destination with a gap in it is not filled from the order.

## Comments

- **2026-12-24**: Opened and built, in `ShopifySource::destinationOf()`.
