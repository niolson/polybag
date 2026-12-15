# Show DIM math on Box Sizes and reference DIM weight on box pickers

Status: done
Category: enhancement
Repo: `polybag`

## Problem

Even when the Ship page shows carrier-billed dimensional weight (`billable-weight/01`),
that feedback arrives *after* the parcel is already packed and taped. Two earlier moments
have no DIM visibility at all:

1. **Box Size setup (`BoxSizeResource`):** When an operator defines a `10 × 8 × 6` box,
   nothing shows its cubic volume or that UPS/FedEx/Amazon will bill it at 4 lb DIM.
   Similarly, a box with a fractional dimension like `10.25"` silently rounds up to `11"`
   under UPS, FedEx, and USPS rounding rules and can jump a whole pound without anyone
   noticing.
2. **Selecting a box (`Pack`, `ManualShip`, Batch Ship box modal):** Packers and
   managers choosing a box see only dimensions and label names, with no indication of
   the dimensional weight floor they are locking in relative to the scale weight.

## Carrier rule context (as of late 2026)

- **Standard commercial divisor:** **139** across UPS Daily rates, FedEx domestic/express,
  Amazon Shipping, and USPS (USPS dropped from 166 to 139 on July 12, 2026).
- **Dimension rounding:** UPS, FedEx (since Aug 2025), and USPS (since July 2026) all
  round each fractional inch **up** (`ceil`) before multiplying:
  `ceil(⌈L⌉ × ⌈W⌉ × ⌈H⌉ / 139)`.
- **USPS threshold & Cubic:** USPS only applies DIM weight when volume exceeds **1 cubic
  foot (1,728 in³)**. Smaller boxes bill on actual weight or USPS Cubic tiers (weight
  cap **20 lb**, longest side expanded from 18" to **22"** in 2026):
  - **Priority Mail Cubic:** up to **0.5 ft³** (tiers 0.1–0.5)
  - **USPS Ground Advantage Cubic:** up to **1.0 ft³** (tiers 0.1–1.0)
- **Carrier-supplied packaging nuance:** Only **flat-rate** packaging is inherently
  exempt from dimensional weight — specifically the nine USPS Flat Rate cases on
  `CarrierPackaging` (and FedEx One Rate / UPS Simple Rate when that specific pricing
  option is selected at rate time). Other `CarrierPackaging` entries — FedEx Pak, Tube,
  and Box sizes, and UPS Pak, Tube, and Express Boxes — are still weight-rated and can
  incur DIM weight (`fedex-api-reference.md` notes FedEx packaging "may be subject to
  dimensional-weight pricing").
- **Negotiated divisors (deferred):** High-volume UPS/FedEx accounts sometimes have
  custom divisors (e.g., 166, 194, 200). Use the standard `139` divisor for now and note
  that negotiated contracts may differ; per-`CarrierAccount` custom divisors can be
  added later if a high-volume customer needs them.

## What to build

- **Flat-rate classification on `CarrierPackaging`:** Add
  `CarrierPackaging::isFlatRate(): bool` returning `true` only for packaging that is
  always flat/fixed-rate: the nine USPS Flat Rate cases plus `Fedex10kgBox` and
  `Fedex25kgBox` (international fixed-rate zone boxes up to 10 kg / 25 kg, never
  DIM-billed). Do **not** treat `carrier_packaging !== null` as universally DIM-exempt.
- **Shared reference DIM calculator:** A dedicated `App\Support\DimensionalWeight` helper
  (with thin convenience helpers on `BoxSize`) computing:
  - Rounded dimensions (`ceil` per side), cubic inches, and cubic feet
  - Reference DIM weight at `÷139` (`ceil(cubicInches / 139)`), returning `null` only
    for flat-rate packaging (`$box->carrier_packaging?->isFlatRate()`) or incomplete
    dimensions
  - Whether the box exceeds the 1 ft³ (1,728 in³) USPS DIM threshold
- **Box Sizes form (`BoxSizeResource::form()`):** A live-updating informational summary
  under the Dimensions section (`live(onBlur: true)` on dimensions, `live()` on
  `carrier_packaging`) showing:
  - For **own packaging**:
    - The DIM math: e.g. `10 × 8 × 6 = 480 in³ (0.28 ft³)` (calling out rounded-up sides
      when any dimension is fractional)
    - Standard commercial DIM (`÷139`): e.g. `4 lb DIM weight for UPS, FedEx & Amazon`
      (with a brief note that negotiated carrier contracts may use a higher divisor)
    - USPS note: under 1 ft³ → billed by actual weight (or Cubic pricing where eligible);
      over 1 ft³ → USPS DIM applies (`÷139`)
  - For **flat-rate packaging** (USPS Flat Rate envelopes/boxes, and FedEx 10kg / 25kg
    Boxes with their 10 kg / 25 kg weight limits): note that flat-rate packaging is not
    billed by dimensional weight.
  - For **other carrier-supplied packaging** (FedEx Pak/Box/Tube, UPS Express Boxes,
    etc.): still show the `÷139` DIM math, noting that standard weight-based rates on
    carrier packaging may still apply DIM weight unless flat-rate pricing (e.g. FedEx
    One Rate) is chosen.
- **Box Sizes table (`BoxSizeResource::table()`):** Add a `DIM (÷139)` column showing
  the reference DIM weight (e.g., `4 lb`, or `Flat rate` for flat-rate packaging)
  so operators can scan their catalog for DIM jumps.
- **Box pickers & barcode sheet (`ManualShip`, Batch Ship modal in `ShipmentResource`,
  and `PrintBoxSizeBarcodes`):**
  - Share one picker label format across `ManualShip` and Batch Ship:
    `Label (L" × W" × H" · 4 lb DIM)`, omitting the DIM suffix for flat-rate packaging.
  - Append `· 4 lb DIM` to the dimensions line on `PrintBoxSizeBarcodes` (the packer's
    actual box selector for Scan & Pack), omitting it for flat-rate packaging.
- **Passive inline DIM hint (`Pack` and `ManualShip`):** Keep this purely passive
  (no blocking, no modal). When a non-flat-rate box (or custom dimensions) is entered
  alongside a scale/typed weight and the reference `÷139` DIM weight exceeds
  `ceil(actualWeight)`, show a subtle inline hint beside the weight/box (e.g.,
  `DIM 15 lb (÷139)`) so the packer can see at a glance when UPS/FedEx will bill higher
  than the scale weight. At or under 1 ft³ (1,728 in³), where USPS bills by actual
  weight, the hint reads `DIM 4 lb (÷139, not USPS)`.

## Out of scope

- Per-`CarrierAccount` custom DIM divisors (deferred until a high-volume customer needs
  it).
- Blocking or warning gates on Pack (passive visibility only).
- Automatic box recommendation / bin-packing (see `batch-ship-box-by-contents/01`).

## Comments

- **2026-12-14:** Created from brainstorming `billable-weight/01`. Decided to use the
  standard `139` divisor for now, keep Pack feedback passive, and handle USPS's 1 ft³
  threshold / Cubic distinction cleanly in the Box Size math summary.
- **2026-12-14 (review fixes):** Narrowed the DIM exemption from all
  `carrier_packaging !== null` to flat-rate packaging only (`CarrierPackaging::isFlatRate()`),
  since FedEx Pak/Box/Tube and UPS Express Boxes are still weight/DIM-rated unless One
  Rate / Simple Rate is chosen. Re-verified USPS 2026 Cubic limits (Priority Mail Cubic
  ≤ 0.5 ft³, Ground Advantage Cubic ≤ 1.0 ft³, 20 lb max weight, longest side expanded
  from 18" to 22").
- **2026-12-14 (implemented):** Added `CarrierPackaging::isFlatRate()` (9 USPS Flat Rate
  cases plus `Fedex10kgBox` and `Fedex25kgBox`), `App\Support\DimensionalWeight`, and
  `BoxSize` convenience helpers (`dimensionsWithDimLabel()`, `pickerLabel()`). Added the
  live-updating DIM math summary and `DIM (÷139)` table column to `BoxSizeResource`,
  shared reference DIM labels across `ManualShip`, Batch Ship (`ShipmentResource`), and
  `PrintBoxSizeBarcodes`, and added passive inline `DIM X lb (÷139)` hints on both `Pack`
  and `ManualShip` (omitted for flat-rate packaging or when `dimWeight <= ceil(weight)`).
- **2026-12-15 (review fixes):** The passive hint now says `not USPS` at or under 1 ft³,
  so USPS shippers are not told about a charge USPS won't make. The browser half of the
  hint lives once in `<x-dimensional-weight-script>` (shared by Pack and Manual Ship) and
  mirrors `DimensionalWeight::passiveHint()`.
