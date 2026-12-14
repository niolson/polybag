# Show billable weight beside actual weight and record it on Labels

Status: needs-triage
Category: enhancement
Repo: `polybag`

> *Originally generated from a demo walkthrough on 2026-12-13; expanded after brainstorming and review on 2026-12-14.*

## Problem

In the walkthrough, a 2 Day order on the Ship page was quoted FedEx 2Day at $97.35 and
2Day A.M. at $117.45 (produced by our `FedexSandboxRates` stand-in, where 2Day at 4 lb
DIM to a far residential zone is `(39 + 5.40 × 4) × 1.5 + 6.45 = $97.35`, versus
`$89.25` at 3 lb), while USPS Ground Advantage for a 2.55 lb package in the same batch
was $14.03. Most of the gap between FedEx 2Day and USPS Ground Advantage there is air
service vs. ground plus distance, but dimensional weight added ~$8 on top because the
2.55 lb package was in a large box rated at 4 lb DIM.

The Ship page shows only the actual weight, so a packer sees a 2.55 lb package and
cannot tell that the carrier priced it at 4 lb (or higher on larger light boxes) or that
a smaller box would have dropped the billable weight. Showing the carrier's billable
weight on the rate makes pricing transparent, and recording it on the purchased Label
makes it visible on Package/Label views and unlocks dimensional weight reporting
(`billable-weight/03`).

## What PolyBag knows today

- `RateResponse` has no billable or dimensional weight. Nothing on the rate, offer, or
  label path keeps one.
- The FedEx sandbox stand-in (`FedexSandboxRates::billableWeight()`) computes one
  itself (whole pounds, the greater of actual and `⌈L⌉×⌈W⌉×⌈H⌉ / 139`) and then
  discards it.
- Carrier API schemas that expose billing weight:
  - **Confirmed in vendored repo schemas:**
    - **UPS:** `RatedShipment.BillingWeight` on every rate (see
      `tests/Fixtures/Schemas/upsRating.json`).
    - **Amazon Shipping v2** (both Buy Shipping and off-Amazon): `rates[].billedWeight`
      (see `tests/Fixtures/Schemas/shippingV2.json`). **Unit gotcha:** Amazon normalizes
      to metric internally and returns `billedWeight` in kilograms (or grams) even when
      the request was sent in pounds (`amazon-buy-shipping/01`,
      `AmazonBuyShippingService.php`).
  - **Unconfirmed in repo — must verify via live API probes first:**
    - **FedEx:** Expected under `ratedShipmentDetails[].totalBillingWeight` and
      `ratedWeightMethod` (e.g., `ACTUAL`, `DIMENSION`), not yet confirmed in any
      vendored fixture.
    - **USPS Prices v3:** Expected to expose `dimensionalWeight` alongside `weight` and
      `rateIndicator` (which also distinguishes single-piece weight pricing from Cubic
      tiers), not yet confirmed in any vendored fixture. Effective July 12, 2026, USPS
      also uses a 139 divisor with ceiling rounding per fractional inch for parcels over
      1 cubic foot (1,728 in³).
  - **Shopify Shipping:** Blind purchase — returns no rate or billable weight.
- Probe each live carrier API (FedEx, USPS, UPS, Amazon) before relying on field paths,
  and keep raw captures in `.scratch/billable-weight/`.

## What to build

- **Carrier-reported billable weight on `RateResponse`:** Carry the carrier's reported
  billable weight normalized to pounds (nullable) and, where the carrier reports how it
  priced the parcel, a nullable pricing/weight basis (e.g., `actual`, `dimensional`,
  `cubic`, `flat_rate`).
  - **Unit conversion required in every adapter:** Every adapter must read the weight
    unit returned by the carrier (e.g., `LBS`/`LB`/`POUND`, `KGS`/`KG`/`KILOGRAM`,
    `GRAMS`, `OZS`/`OUNCE`) and convert to pounds before storing on `RateResponse`.
    Never assume pounds even when the request was sent in pounds (Amazon returns metric).
  - Do not invent a billable weight where the carrier is silent: divisors, thresholds,
    and negotiated contracts differ by carrier, account, and service, and a wrong number
    is worse than none.
- **Sandbox stand-in parity:** `FedexSandboxRates` reports the billable weight (and
  `dimensional` vs. `actual` basis) it already computes, so sandbox mode demonstrates
  the same UI behavior as production.
- **Offer and Label persistence:** Carry the quoted billable weight (in lbs) and basis
  from `RateResponse` onto `ShippingOffer`, and persist them onto `PackageLabel` at
  purchase time (`package_labels.billable_weight` nullable decimal, plus nullable
  `billing_weight_basis` if adopted). Store them on `PackageLabel` rather than `Package`
  so physical scale weight stays separate from carrier billing facts and survives
  void-and-rebuy cleanly.
- **Ship page & Manual Ship display:** On a rate row, show a quiet inline line when
  billed weight exceeds the rounded actual weight (i.e., `billableWeight > ceil(actualWeight)`),
  e.g. `Billed as 4 lb (dimensional)`. Keep rate rows uncluttered — do not add noisy
  badges on every rate row (direct USPS descriptions already name cubic tiers; only show
  a subtle cubic note if it fits cleanly without crowding existing rule/source badges).
  A rate whose carrier reports nothing shows nothing.
- **Package / Label view:** Show the Label's recorded billable weight beside actual
  weight when present and different.

## Related issues

- `billable-weight/02` — Reference `÷139` DIM math on Box Sizes and passive hints on
  Pack / box pickers.
- `billable-weight/03` — Standalone Dimensional Weight report built on
  `package_labels.billable_weight`.
- `billable-weight/04` — Future evaluation of dimensional/billable weight in Shipping
  Rules.

## Comments

- **2026-12-14 (brainstorm):** Confirmed storing `billable_weight` on `PackageLabel` in
  this slice so Label views and the follow-up report (`03`) have authoritative carrier
  data from day one. Keep Ship rate rows clean — show the billed-weight note only when
  DIM/billed weight exceeds actual weight (ignoring normal fractional-pound rounding up
  to `ceil(actual)`), and avoid adding heavy badges for USPS Cubic unless it sits
  quietly without cluttering the row.
- **2026-12-14 (review fixes):** Corrected the walkthrough example to note the `$97.35` /
  `$117.45` quotes came from `FedexSandboxRates` (~$8 of the gap was DIM, the rest air
  vs. ground + distance); added explicit unit-conversion requirement because Amazon
  returns `billedWeight` in kg/g even for pound requests; marked FedEx and USPS field
  paths plainly as unconfirmed in the repo pending live probes.
