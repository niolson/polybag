# Show billable weight beside actual weight and record it on Labels

Status: done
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
  - **Confirmed via live production API probes (2026-12-14, `.scratch/billable-weight/`):**
    - **FedEx:** Lives under `ratedShipmentDetails[0].shipmentRateDetail.totalBillingWeight`
      (not directly on `ratedShipmentDetails[0]`). Express returns whole pounds there,
      while Ground/Home Delivery returns 0.1 lb values in `totalBillingWeight` and the
      whole-pound rate-table bracket in `shipmentRateDetail.totalRateScaleWeight`. Reading
      `totalRateScaleWeight ?? totalBillingWeight` gives the exact whole-pound billed
      weight across all FedEx services, and `null` on One Rate (`dimDivisor: 0`).
    - **UPS:** `RatedShipment.BillingWeight` (`{UnitOfMeasurement: {Code}, Weight}`) on
      every rate (including Ground `03`), matching `RatedPackage.BillingWeight`.
    - **USPS Prices v3:** On non-DIM rates (`SP`, `PA`, `CP`, `P5`, flat-rate),
      `rates[0].weight` echoes our unrounded input weight and `dimensionalWeight` is `0`
      (no separate rounded billing weight is exposed). On DIM rates (> 1 ft³), USPS
      switches from `SP`/`PA` to `rateIndicator: "DR"` (Dimensional Rectangular) and
      `"DN"` (Dimensional Nonrectangular) and populates `rates[0].dimensionalWeight` with
      the billed DIM weight in pounds.
      - **Existing adapter bug found:** `UspsAdapter` did not admit `DR`, causing all
        USPS Ground Advantage / Priority Mail / Express / Parcel Select rates to be
        dropped for boxes > 1 ft³ that hit DIM weight. Admitting `DR` (while keeping `DN`
        excluded for rectangular parcels) fixes this alongside billable weight support.
  - **Confirmed in vendored repo schemas:**
    - **Amazon Shipping v2** (both Buy Shipping and off-Amazon): `rates[].billedWeight`
      (see `tests/Fixtures/Schemas/shippingV2.json`). **Unit gotcha:** Amazon normalizes
      to metric internally and returns `billedWeight` in kilograms (or grams) even when
      the request was sent in pounds (`amazon-buy-shipping/01`,
      `AmazonBuyShippingService.php`).
  - **Shopify Shipping:** Blind purchase — returns no rate or billable weight.

## What to build

- **Carrier-reported billable weight on `RateResponse`:** Carry the carrier's reported
  billable weight normalized to pounds (nullable). Drop `billing_weight_basis` — only
  FedEx exposes a separate method flag, and DIM vs. actual is inferred consistently from
  `billableWeight > ceil(actualWeight)`.
  - **Unit conversion required in every adapter:** Every adapter must read the weight
    unit returned by the carrier (e.g., `LBS`/`LB`/`POUND`, `KGS`/`KG`/`KILOGRAM`,
    `GRAM`/`GRAMS`, `OZ`/`OZS`/`OUNCE`) and convert to pounds before storing on
    `RateResponse`. Never assume pounds even when the request was sent in pounds (Amazon
    returns metric).
  - Do not invent a billable weight where the carrier is silent (e.g., non-DIM USPS rates
    where `dimensionalWeight` is `0`, FedEx One Rate, Shopify blind purchases): divisors,
    thresholds, and negotiated contracts differ by carrier, account, and service, and a
    wrong number is worse than none.
- **USPS `DR` (Dimensional Rectangular) support:** Admit `DR` in `UspsAdapter` for
  shipper-packaged Ground Advantage, Priority Mail, Priority Mail Express, and Parcel
  Select (keeping `DN` excluded so rectangular boxes are never quoted at the nonrectangular
  0.785× rate).
- **Sandbox stand-in parity:** `FedexSandboxRates` reports the billable weight it already
  computes, so sandbox mode demonstrates the same UI behavior as production.
- **Offer and Label persistence:** Carry the quoted `billable_weight` (in lbs, nullable
  `decimal(8, 2)`) from `RateResponse` onto `ShippingOffer`, and persist it onto
  `PackageLabel` at purchase time (covering Ship, Manual Ship, Batch Ship, Auto-ship, and
  `UnresolvedPurchaseResolver`; `rate_quotes` stays out of scope). Store it on
  `PackageLabel` rather than `Package` so physical scale weight stays separate from
  carrier billing facts and survives void-and-rebuy cleanly.
- **Ship page display:** On a rate row (used by both Ship and Manual Ship), show a quiet
  inline line when billed weight exceeds the rounded actual weight
  (`billableWeight > ceil(actualWeight)`), e.g. `Billed as 4 lb (dimensional)`. Keep rate
  rows uncluttered — no noisy badges and no extra USPS Cubic notes. A rate whose carrier
  reports nothing shows nothing.
- **Package / Label & list views:**
  - On `ViewPackage`, always show the recorded `billable_weight` alongside actual weight
    when present (helper text under Weight in `Dimensions` from `activeLabel`, plus a
    `Billed Weight` column in the `Labels` history table) so carrier rounding up
    (`1.1 lb` → `2 lb`) is visible too.
  - On list views that show package weight (`PackageResource`, `PackagesRelationManager`),
    show an info icon with a tooltip displaying the active Label's billed weight when
    present, matching the service-name tooltip pattern.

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
- **2026-12-14 (triage & live probes):** Dropped `billing_weight_basis` (inferred from
  `billableWeight > ceil(actualWeight)`); skipped metric tolerance unless real orders need
  it; decided to always show `billable_weight` on `ViewPackage` (plus info-bubble tooltip
  on weight columns in list views); confirmed quoted `ShippingOffer` as the sole
  persistence source (`rate_quotes` out of scope). Live production probes confirmed FedEx
  (`shipmentRateDetail.totalRateScaleWeight ?? totalBillingWeight`), UPS
  (`RatedShipment.BillingWeight`), and USPS (`rates[0].dimensionalWeight` on `DR`/`DN`
  rates, plus caught missing `DR` indicator support in `UspsAdapter`).
- **2026-12-14 (review):** USPS `dimensionalWeight` is the DIM weight, not the billed
  weight, so a `DR` rate records the greater of it and the actual weight rounded up to the
  pound (assumed USPS rounding; a heavy-parcel live probe would confirm). FedEx falls back
  to `totalBillingWeight` when `totalRateScaleWeight` is present but unusable; the sandbox
  stand-in reports no billed weight when the request has no package; a zero-weight package
  shows no dimensional note. **Open:** `DR` sits in `UNIVERSAL_RATE_INDICATORS`, so
  polybags and padded mailers over 1 ft³ are quoted at the rectangular DIM price too.
  Decide whether USPS treats soft packs as rectangular for DIM before restricting it to
  `BoxSizeType::BOX`.
