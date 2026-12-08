# Amazon set

For the Amazon Selling Partner Appstore listing: square images, in this order. The same
recipes work at other ratios for the website or LinkedIn.

Scene: `scenes/amazon.json`. Recipes: `sets/amazon/`.

| # | Recipe | Must show | Why it is in the set |
|---|---|---|---|
| 1 | `01-pack-happy-path` | A multi-item Prime order on Pack: box scanned with its dimensions, every item checked off, live scale weight. | The "one screen, scanner in hand" workflow. |
| 2 | `02-pack-mis-scan` | The full-screen red **Wrong item** stop alert. | Item verification made visible; works on G2 and LinkedIn too. |
| 3 | `03-ship-rates` | Buy Shipping offers with **via Amazon** and **Protected if late** / **Not protected** beside direct USPS/UPS/FedEx quotes, plus a rule badge (**Selected by: …**, or **Cheapest on-time** / **Skipped by automation: …**). | Amazon protection and transparent rule-driven automation in one frame. |
| 4 | `04-shipping-rules` | The **Test rules** dry run of a heavy, $342 Prime parcel: special services added, OnTrac blocked, the price limit, the Service Routing chain requiring UPS Ground, and the rule-by-rule trace. | Control, and proof of what the rules will do, without touching live shipping. |
| 5 | `05-pack-transparency` | Pack with the Transparency column and the code prompt open on top. | The Transparency workflow for brand-registered sellers. |
| 6 | `06-shipments-contents` | Open Amazon orders with Prime badges, the Ship By column, and the **Contents** panel open showing identical orders grouped. | Batch-labelling identical orders at a glance. |

## Scene notes

- Order `114-3941826-7731452` (five lines, Prime, due today) is the Pack order for
  shots 1 and 2. `112-5068213-4419027` carries the Transparency line, last so the code
  prompt does not cover it. `111-4417760-3368102` is the heavy parcel that trips
  *Heavy packages (10+ lbs): UPS Ground*; its deliver-by leaves room for five-day
  ground, so its direct rates read on time. `114-9073318-6624519` is the $329 order for
  *High-value residential*.
- The tumbler orders (×3) and the towel orders (×2) exist to fill the Contents panel.
- `FakeCarrierAdapter`'s ground services quote five business days, and the fake Amazon
  offers three (protected) or six (unprotected). An order whose deliver-by is under five
  business days shows its direct rates as **Late**.

## Framing

Run the whole set with the same flags; the recipes carry their own widths:

```bash
for r in .claude/skills/screenshots/sets/amazon/*.mjs; do
  node .claude/skills/screenshots/browser/capture.mjs "$r" --ratio=1:1 --out=.scratch/screenshots/amazon/1x1
done
```

- Shots 1, 2 and 5 are Pack pages: 1080 wide with the sidebar collapsed, so the item
  table fills the square and the Transparency column fits.
- Shot 3 fits at 1440 with the sidebar open.
- Shot 4 scrolls past the test form to the results; the form itself is not the point.
- Shot 6 collapses the sidebar and hides Company, Deliver By and Pack Slip so the
  Amazon (Prime) column fits at 1440.
