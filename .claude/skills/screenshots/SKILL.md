---
name: screenshots
description: Produce or refresh marketing screenshots of PolyBag (polybag.app, app-store and marketplace listings, social posts) from a scratch instance with fake carriers and curated data. Use when asked for screenshots, product images, listing images, or to regenerate an existing screenshot set at a new aspect ratio.
---

# Marketing screenshots

Screenshots come from a **scratch PolyBag instance**: its own database, `FAKE_CARRIERS=true`,
and curated data loaded from a scene file. Never take them from a real tenant, the local dev
database, or a demo tenant with prospect data in it.

Three parts:

| Part | Where | What it is for |
|---|---|---|
| Scene | `scenes/<name>.json`, loaded by `php artisan demo:screenshot-data` | Products, orders, shipped history and settings chosen for the pictures. Order dates are relative to now. `amazon.json` is an Amazon seller's store; `generic.json` sells through its own channels on direct USPS/UPS/FedEx accounts, with no Amazon or Shopify in sight. |
| Recipes | `sets/<set>/NN-name.mjs` | Drive one page into the state to capture: scan, weigh, open a panel. |
| Sets | `sets/<set>.md` | The brief for one destination: `amazon` (Appstore listing), `review-sites` (G2, Capterra), `website` (polybag.app, briefed by the site's own catalog). |
| Runner | `browser/capture.mjs` | Signs in (TOTP included), fakes the scale and names a label and a document printer, hides the QZ banner, makes the frosted topbar opaque so scrolled content does not smudge through it, sets ratio and pixel density, runs a recipe. |

The recipes are a starting point, not a contract. Expect to adjust them: the app changes,
and a new ratio or audience changes what belongs in the frame.

## Workflow

1. **Instance.** If `.scratch/screenshots/instance.env` exists and its `SHOTS_URL` answers,
   use it. Otherwise follow [environment.md](environment.md). The instance needs its server
   running (`php artisan serve --port=8010` in its directory).
2. **Data.** Load or refresh the scene. It is idempotent, and re-running it moves due dates
   forward to "today" again:
   `php artisan demo:screenshot-data .claude/skills/screenshots/scenes/amazon.json`
   (run in the instance's directory). New pages may need new scene content; add it to
   the scene file, not to the database by hand, so the next run reproduces it.
   A scene's `history` is bought once, with the clock set back; to move it forward,
   rebuild the database (environment.md steps 3–5).
3. **Brief.** Read the set file (`sets/<set>.md`) for what each shot has to prove. If
   the user gave a shot list, treat it as the brief and update the set file to match.
   For polybag.app the brief is `../polybag.app/docs/screenshots.md`; start at
   `sets/website.md`, which maps its shot IDs to recipes.
4. **Capture.** For each shot:
   `node .claude/skills/screenshots/browser/capture.mjs .claude/skills/screenshots/sets/<set>/<recipe>.mjs --ratio=1:1 --out=.scratch/screenshots/<set>/1x1`
5. **Look at every image** with the Read tool before calling it done. Check it against
   the review list below, fix the recipe or the scene, and capture again.
6. **Report** the output paths and anything you could not get right.

## Ratios and framing

The app is responsive, so pick the viewport to suit the ratio rather than cropping a
wide capture down. When one page frames best at its own width, put that in the recipe,
`export const widths = { '1:1': 1080 };`, so a whole set runs with the same flags;
`--width` still overrides it. A recipe made for one frame only can name its ratio too,
`export const ratio = '5:4';`, and `--ratio` still overrides that.

Each scene has its own instance. `--instance=generic` points the runner at
`.scratch/screenshots/instance-generic.env` instead of `instance.env`; see
environment.md, "A second instance".

| Target | Suggested flags | Notes |
|---|---|---|
| Amazon listing (square) | `--ratio=1:1` | 1440 for tables and long pages; short pages such as Pack set `widths = { '1:1': 1080 }` in their recipe, with the sidebar collapsed. |
| polybag.app | none: each `sets/website/` recipe carries its frame | The site's catalog fixes each shot's aspect and crop. See `sets/website.md`. |
| Website hero (new shot) | `--ratio=16:10 --width=1440` | |
| G2 / Capterra | `--ratio=16:9 --width=1440` | Neither site publishes a pixel size (checked 2026-12-08). G2 takes JPG, PNG or GIF under 5 MB; Capterra, Software Advice and GetApp take five screenshots. See `sets/review-sites.md`. |
| LinkedIn / social card | `--ratio=1.91:1 --width=1440` | |
| Detail crop | any ratio + `shot(name, { selector, padding })` | Crops to one panel, such as the rate list. |
| Page without app chrome | `shot(name, { content: true, aspect: '5:4' })` | Crops away the sidebar and topbar, then trims to the aspect. Pick a viewport tall enough that the trim falls below what matters. |

`--scale=2` (default) gives 2× pixels: a 1200-wide square is a 2400 × 2400 PNG. Use
`--theme=dark` for dark-mode variants. Output goes under `.scratch/screenshots/`, which is
gitignored; hand finished images to the user rather than committing them.

## Review list

- Names, addresses, SKUs and prices come from the scene: no `TEST`, no Faker names, no
  misspelled CASS test addresses, no real customer data.
- No developer chrome: no "(sandbox mode)" or "(demo mode)" badge, no QZ Tray banner,
  no error toast, no debug bar, no browser scrollbar cutting through content.
- The point of the shot is visible without explanation (the badge, the alert, the
  panel), and is not cut off at the frame edge. Hide columns that crowd it out.
- Dates read sensibly against each other (ship-by today or tomorrow, delivery dates
  after them). Re-load the scene if the instance has sat for days.
- Fonts are DM Sans. A fallback font means the font CSS did not load.
- Same user, client name and look across a set.
- A page that scrolls is framed on its point: scroll to it in the recipe (see the
  Amazon set's Test rules shot), and do not end the frame on a heading with nothing
  under it.

## Runner helpers

A recipe's default export gets:

| Helper | Does |
|---|---|
| `go(path)` | Open an app path and wait for Livewire to settle. |
| `freshPack(reference)` | Discard a Shipment's Package Drafts and return its ID, so Pack starts empty. Use it for every Pack recipe: drafts are resumable, and an earlier run's draft changes what a scan does. |
| `shipmentId(reference)` | A Shipment's ID, without touching its drafts. |
| `php(code)` | Run PHP in the instance (`artisan tinker`) and return what it echoes. Look up IDs with it; never rely on fixed IDs. |
| `scan(code)` | Type into the scan field and press Enter, as a keyboard-wedge scanner does. `%B<id>` is a box. |
| `scale(pounds)` | Put that weight on the fake WebHID scale. |
| `sidebar('collapsed' \| 'open')` | Collapse the panel sidebar to icons, or open it. Room for a wide table, or a larger page in a small frame. |
| `columns({ show, hide })` | Toggle a Filament table's toggleable columns by name. |
| `settle()` | Wait for the network and Livewire morphs. |
| `shot(name, { selector, padding, fullPage, content, aspect })` | Save `<out>/<name>.png`: cropped to `selector` (plus `padding`), or with `content` to the page pane without sidebar and topbar; `aspect` (`'2:1'`) then trims the crop from the bottom, or the right. |
| `page` | The Playwright page, for anything else. |

Livewire components: find one with `window.Livewire.all().find((c) => c.name.endsWith('ListShipments'))`
and use `$wire` to read state or `$wire.call(...)` to act. Do not test a property with
`$wire.x !== undefined`: the proxy answers for any name.

To explore a page before writing its recipe, the Playwright MCP server works too, but it
runs at 1× and without the fake scale: capture finals with the runner.

## Faking things the app cannot show here

Prefer data over trickery: a scene order, a rule, a setting, or a service added to a
method's list with the scene's `method_services` (`{"2 Day": [{"carrier": "UPS", "service_code": "02"}]}`). Amazon Buy Shipping comes
from the fixture connection (`FakeAmazonSpApi`): three offers, two OTDR-protected. Direct
USPS/UPS/FedEx rates come from `FakeCarrierAdapter`, which also tracks by the clock: in
transit four hours after shipping, delivered after the service's quoted transit days. If a shot needs something neither can
produce, change the fake or the scene and say so; do not edit the page's DOM to invent UI
the product does not have.
