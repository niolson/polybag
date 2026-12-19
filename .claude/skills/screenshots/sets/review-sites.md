# Review-sites set

For software review listings (G2, Capterra, Software Advice, GetApp): widescreen images
of the workflows any warehouse uses, on direct USPS, UPS and FedEx accounts. Nothing in
them is Amazon or Shopify: no marketplace column, Prime badge, "via Amazon" rate or
store connection. The same recipes work at 16:10 for the website.

Scene: `scenes/generic.json`, in its own database (see environment.md, "A second
instance"). Recipes: `sets/review-sites/`.

## What the sites take

Checked 2026-12-08. Neither site publishes a pixel size or aspect ratio.

- G2 ([documentation.g2.com/docs/screenshots](https://documentation.g2.com/docs/screenshots.md)):
  JPG, PNG or GIF, each under 5 MB, with an optional description buyers see when they
  open one. Capterra, Software Advice and GetApp are managed from the same my.G2 screen
  and take **five** screenshots; G2's own profile takes more.
- Both say to show the real product and nothing sensitive about customers.

So the set is 16:9 at 2×: 2880 × 1620 PNGs from 1440-wide pages, 3200 × 1800 from the
recipes that frame better at 1600, each 200–400 KB. Shot 6 is the one Capterra and
its sister sites leave out.

| # | Recipe | Must show | Why it is in the set |
|---|---|---|---|
| 1 | `01-pack` | A five-line order on Scan & Pack: box scanned with its dimensions, every item packed, live scale weight. | The one-screen, scanner-in-hand packing workflow. |
| 2 | `02-ship-rates` | USPS, FedEx and UPS quotes side by side, the rule badge **Selected by: Heavy packages (10+ lbs): UPS Ground**, and the shipping rules that matched. | Rate shopping across carriers, with automation that says why it chose. |
| 3 | `03-shipping-rules` | The **Test rules** dry run of a heavy, $342 residential parcel: signature and declared value added, OnTrac blocked, the price limit, the Service Routing chain requiring UPS Ground. | Control, and proof of what the rules will do before they touch live shipping. |
| 4 | `04-batch-ship` | Today's finished label batch: 12 labels, none failed, the total cost, and the per-label carrier, service and tracking number across USPS, FedEx and UPS. | Labels for a whole wave in one action. |
| 5 | `05-pick-batch` | Generate Pick Batch filtered to Web Store, Standard Ground, due today, with the live preview of how many orders match and how many are due. | Wave picking without guessing what the batch will hold. |
| 6 | `06-dashboard` | Shipped today / 7 days / 30 days with trends, open shipments, shipping cost this week, and the shipped-per-day chart. | Visibility for the manager. G2 only. |

## Scene notes

- Products are outdoor gear (`OT-` SKUs), so the set does not look like the Amazon
  set's kitchen store. Channels are Web Store, Wholesale and Phone Orders.
- `SO-20412` (five lines, due today) is the Pack order. `SO-20415` (Dutch oven and two
  mugs, 12.8 lb) is the Ship order: it trips *Heavy packages (10+ lbs): UPS Ground*,
  and its deliver-by leaves room for five-day ground, so every rate is on time.
  `SO-20418` is the $329 tent for *High-value residential*; `SO-20414` goes to
  Honolulu for the USPS Priority routing rule.
- `history` buys about two months of weekday orders through Batch Ship, one batch per
  day at 2:30 PM (today's 45 minutes ago), with the clock set back. It uses the real
  purchase path rather than factories so the Labels, quotes, Label Batches and the
  `daily_shipping_stats` rollup are the rows a real purchase writes, and so the carrier
  mix comes from the rules, not from a table. With the fake's fixed prices, Standard Ground buys USPS
  Ground Advantage, the heavy rule buys UPS Ground, 2 Day buys FedEx 2Day (Priority
  Mail's three days miss a two-day deliver-by) and Overnight buys Priority Mail Express.
- `packages_per_weekday` starts at today and runs back in time; its first few entries
  are higher than the next few, so the Dashboard's seven-day trend points up. Today's
  12 is the batch in shot 4.
- History is bought once. If the instance has sat for days, rebuild its database
  rather than reloading the scene.

## Framing

Run the whole set with the same flags; recipes that frame better wider carry their own
width:

```bash
for r in .claude/skills/screenshots/sets/review-sites/*.mjs; do
  node .claude/skills/screenshots/browser/capture.mjs "$r" --ratio=16:9 --instance=generic --out=.scratch/screenshots/review-sites/16x9
done
```

- Shot 1 is 1600 wide with the sidebar collapsed: at 1440 the frame ends inside the
  item table.
- Shot 2 is 1600 wide with the sidebar open, so the rates and the matched rules fit
  and the navigation shows the rest of the product.
- Shot 3 scrolls past the test form to the results, as in the Amazon set.
- Shot 4 is 1600 wide; the header keeps **Print Labels (12)** in frame and the first
  rows show all three carriers.
- Shot 5 opens with the channel and method in the URL, as a Dashboard row's link
  does, then sets Ship By; the frame ends on **Generate Batch**.
- Shot 6 is 1600 wide and scrolls to the open-orders-by-method table so the two charts
  below it fit. The charts are lazy: the recipe scrolls to the bottom first, and sets
  Packages Shipped to Last 30 days. The cost-per-package trend is left out: the fake's
  fixed prices make it a flat line.
