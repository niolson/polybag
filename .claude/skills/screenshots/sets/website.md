# Website set

For polybag.app. The brief is the site's own catalog,
`../polybag.app/docs/screenshots.md` (from this repo's root): it lists every product image the
site uses, its target path, aspect, and what it has to show so the captions and `alt` text
stay true. Read it first. Where it and this file disagree about what a shot must show, the
catalog wins; where the product has changed under the catalog, capture what the product
does now and tell the user which catalog entry needs rewriting (see "Catalog drift").

Recipes: `sets/website/<id>.mjs`, one per catalog ID, and each saves `<id>.png`, so the
output file is already named as its target. Each recipe sets its own ratio, width and crop:
run them with no framing flags.

## Shots

Two scenes, so two instances (environment.md, "A second instance"). The Shopify page
shares `scan-pack` and `rate-shopping` with the home page, so those must show no Amazon at
all; they come from the generic scene with the dashboard and label batch.

| ID | Scene / instance | Target in `polybag.app` | Frame | Recipe does |
|---|---|---|---|---|
| `scan-pack` | generic | `src/assets/screenshots/scan-pack.png` | 1120 wide, sidebar collapsed, content pane, 5:4 | `SO-20412` part-packed: box, weight, bottle, socks 1 of 2, headlamp; Packed beside Not Packed; Auto Ship off |
| `rate-shopping` | generic | `src/assets/screenshots/rate-shopping.png` | 1600 wide, rate card | `SO-20413` (2 Day): FedEx 2Day selected as **Cheapest on-time**, UPS 2nd Day Air beside it, the cheaper Priority Mail marked **Late** |
| `label-batch` | generic | `src/assets/screenshots/label-batch.png` | 1256 wide, content pane, 4:3 | Today's history batch on View Label Batch, its labels acknowledged as printed |
| `dashboard` | generic | `public/assets/screenshots/dashboard.png` | 1400 × 1000, whole frame with sidebar | Dashboard's **Analytics** tab: cost stat cards, Packages Shipped (last 30 days), Carrier Breakdown |
| `amazon-otdr-rates` | amazon | `src/assets/screenshots/amazon-otdr-rates.png` | 1600 wide, rate card | `114-3941826-7731452` (Prime, deliver-by three business days): Protected / Not protected / Late, UPS Ground direct and via Amazon |
| `amazon-pack-transparency` | amazon | `src/assets/screenshots/amazon-pack-transparency.png` | 1760 wide, content pane, 2:1 | `112-5068213-4419027`: first tumbler packed with a code, second scanned, code prompt open, row reads **1 of 2 packed** |
| `amazon-method-otdr` | amazon | `src/assets/screenshots/amazon-method-otdr.png` | modal | Standard Ground → Postage Sources → edit Amazon Buy Shipping: **Prime orders** ticked under *Only Buy OTDR-Protected Labels For* |

Not made here: `scan-pack-video` and `scan-pack-poster` are rendered by `remotion-video/`
in the site repo, and `og-image` is a designed card. Say so if asked to "regenerate all".

## Running it

Load both scenes first (workflow step 2, once per instance), then from this repo's root:

```bash
S=.claude/skills/screenshots
for id in scan-pack rate-shopping label-batch dashboard; do
  node $S/browser/capture.mjs $S/sets/website/$id.mjs --instance=generic --out=.scratch/screenshots/website
done
for id in amazon-otdr-rates amazon-pack-transparency amazon-method-otdr; do
  node $S/browser/capture.mjs $S/sets/website/$id.mjs --out=.scratch/screenshots/website
done
```

To refresh some shots, run only their IDs. Then look at every image against its catalog
entry and the review list in SKILL.md.

## Handing over

Once the images pass review, copy them into `../polybag.app` at their target paths. Do not
commit or push them there; the site's owner reviews and builds them.

- `src/assets/screenshots/*.png` can be overwritten in place: Astro hashes its output.
- `public/assets/**` (`dashboard.png`) is served without a hash and cached for a week.
  Ask before overwriting it in place; the catalog's other option is a new filename plus
  updated references, which is the site owner's change, not ours.
- The runner writes real PNGs, which also fixes the catalog's "JPEG with a `.png`
  extension" notes.
- Tell the user which catalog rows' **Status / Notes** to update, and that `npm run build`
  in `polybag.app` is the check that Astro takes the new files.

## Scene notes

- Load the Amazon scene during the Location's working day (America/Los_Angeles). Its
  orders are dated from the server's clock in UTC, so after 4 PM Pacific they land a day
  ahead: a Friday-evening load reads "Ship by Sat". The generic scene counts in the
  Location's timezone and is not affected.
- `rate-shopping` uses the 2 Day order because every fake ground service quotes five
  days, so a Standard Ground order is either all on time or all late. On a 2-day
  deliver-by, Priority Mail (three days) is late and FedEx 2Day is the cheapest on-time
  rate. The generic scene's `method_services` lists UPS 2nd Day Air on 2 Day, so all three
  carriers quote; it costs more than FedEx 2Day, so the history still buys FedEx.
- `scan-pack` turns Auto Ship off for every user on the instance (it is a per-user
  preference). With it off the primary button reads **Choose a Rate**.
- `label-batch` acknowledges the batch's labels through `PackageLabelWorkflow`, as the
  print bridge would. Unprinted, the page puts a "ready to print" notice above the
  summary, which leaves only three labels in frame.
- `amazon-otdr-rates` uses the five-line Pack order, not the heavy order the Amazon set's
  Ship shot uses: its default three-day deliver-by makes the direct ground quotes **Late**
  and the six-day unprotected Amazon offer late too, which is what the catalog asks for.
- The Transparency code typed in `amazon-pack-transparency` is synthetic; the page only
  checks its length (29–38 characters) and never shows it.

## Catalog drift

Product changes the catalog has not caught up with, as of 2026-12-19. Report these rather
than faking the old UI:

- `amazon-method-otdr`: the **Automated Purchases** section is gone. The late-rate choice
  is now the method's *Delivery Deadline* radio, "If no rate arrives on time
  (automation)", and the OTDR requirement is *Only Buy OTDR-Protected Labels For* on the
  method's Amazon Buy Shipping postage source. The shot is the postage-source modal,
  about 1.5:1, not 2.3:1, and the site's `alt` text and caption need rewording.
- `rate-shopping`: three rates, so the card is about 1.9:1, not ~10:9.
- `label-batch`: a printed batch's button is **Reprint All (12)** (unprinted, **Print
  Labels (12)**), and a 4:3 frame shows five of its 12 labels, not ten rows.
- `scan-pack`: the primary button is **Choose a Rate** with Auto Ship off, not **Ship**.
- `dashboard`: the Dashboard has Operations and Analytics tabs. The charts the catalog
  names are on Analytics, whose stat cards are Shipping Cost This Week, Shipping Cost
  Last 30 Days and Avg Cost Per Package (7d). Pending and Shipped Today/7/30 days are on
  Operations, without the charts.
