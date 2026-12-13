# Tech Debt Remediation Plan

Source: `/engineering:tech-debt` audit run 2026-07-21. Priority = (Impact + Risk) × (6 − Effort), each 1–5.

**Context that is NOT debt (don't re-audit):** CI is strong — Pint, PHPStan (level 5), `composer audit`, `npm audit`, Grype image scan with `fail-build`, SHA-pinned actions, Docker build verification, browser tests. `composer audit` is clean. Most dependency/infrastructure debt is already handled.

## Status

- [x] **#1 — USPS `resolveDeliveredAt` defects** — DONE 2026-07-21. Turned out to be 4 defects (false-positive delivery dates on out-for-delivery/delivered-to-agent scans, timestamp-less delivered event, dead code, and TrackingService wiping good dates), plus a follow-up code-43 "Picked Up" status-mapping fix from review. Fixed in `UspsAdapter.php` + `TrackingService.php`; removed one PHPStan baseline entry (327→326). The USPS PTR event-code semantics behind it: codes 01/43/60/59, and predicted dates must never be read as `delivered_at`.

Remaining items below, highest priority first.

- [x] **#6 — Dependency drift** — DONE 2026-07-21 on branch `chore/dependency-updates`. composer→filament 5.7.1, laravel 13.21.1, scout 11.4, socialite 5.29, sail 1.64, phpstan 2.2.5, rector 2.5.7, pest 4.7.5, sentry 4.27, collision 8.9.5, libphonenumber 9.0.35, boost 2.4.13. npm→vite 8.1.5, tailwind + @tailwindcss/vite 4.3.3, laravel-vite-plugin 3.1.3; `concurrently` held at 9.2.4 by its `^9` caret (10.x not crossed). Constraints already permitted every target — only lock files + Filament's republished public assets moved, no `composer.json`/`package.json` edits. All 1179 tests pass, `npm run build` clean, both audits clean. Bonus: the bumps resolved 3 stale `CarrierAccount.php` PHPStan baseline entries (326→323).

---

## Phase 1 (remaining) — this sprint

- [x] **#4 — Coverage measurement in CI** — DONE 2026-07-21 on branch `chore/dependency-updates` (commit 166f717). Switched setup-php `coverage: none`→`pcov`; main feature/unit run now uses `--coverage --coverage-clover=coverage.xml`, with the clover file uploaded as a `coverage-clover` artifact (upload-artifact v4.6.2, SHA-pinned). No `--min` floor — report-only, as planned. Browser-test run left uncovered (Playwright/HTTP, pcov won't capture it). **Phase 2 gate:** read the coverage % off the first green CI run's log and set the floor from that baseline.

**Phase 1 complete.** Both remaining items (#6, #4) done. PR #82.

### Coverage baseline (from PR #82 CI, 2026-07-21) — **total 70.9%**
⚠️ **This contradicts the #2/#3 premise.** The plan said the import + workflow classes have "zero test references" — true for *dedicated* tests, but they're exercised transitively by feature tests and are already well-covered:
- EloquentPackageDraftWorkflow **95.2%**, ShipmentBatchWriter **98.2%**, ShipmentItemImporter **94.6%**, ImportReferenceResolver **87.3%**, ShipmentRowPreparer **85.4%**.
- Real gaps in those packages: **EloquentPackageLabelWorkflow 64.0%**, EloquentPackageShippingWorkflow 70.7%, DatabaseSource **59.4%**, AmazonSource 80.6%.
- Worst in repo (unrelated to #2/#3): **SshTunnel 19.6%**, ShippingRateService 76.1%, ShipDateService 78.3%.

**Rethink Phase 2:** the "no safety net" framing is wrong — the net exists (indirect). Dedicated tests still add regression clarity and pin behavior, but ROI is lower than P=27 implied, and effort should target the actual low-coverage lines (label/shipping workflows, DatabaseSource) rather than the already-covered writers. Suggested floor if/when gated: **70%** (just under baseline, avoids flakiness).

---

## Phase 2 — targeted coverage of low-coverage, high-risk classes (~3–4 days)

**Reframed 2026-07-21 after the #4 coverage baseline (70.9%).** The original #2/#3 assumed the import + workflow classes were untested; the coverage report proved most are already 85–98% via feature tests. So the work is no longer "cover whole packages" — it's **add dedicated tests for the specific low-coverage lines in the high-risk paths**, worst-first. Skip the already-covered writers (`ShipmentBatchWriter` 98.2%, `ShipmentItemImporter` 94.6%, `EloquentPackageDraftWorkflow` 95.2%, `ImportReferenceResolver` 87.3%, `ShipmentRowPreparer` 85.4%, `ShopifySource` 93.0%) — pinning them adds little.

Priority = coverage gap × business risk. Read the uncovered line ranges straight off the CI coverage table (the numbers after each class name in the log).

**Progress 2026-07-21:** dedicated tests added for #2, #3, #11 (below). All green locally (55 tests across the 5 files). No local coverage driver — read the new % off the next CI run.

### #2 — `DatabaseSource` 59.4% · highest priority · ~1d · Test — DONE
Added to `tests/Unit/Services/ShipmentImport/DatabaseSourceTest.php`: fetchShipments (equality + whereIn filters, client-column carry-over, custom query + audit), fetchShipmentItems (default table + custom parameterized query), validateConfiguration (healthy / no-connection / unreachable), validateExportConfiguration (disabled / no-query / healthy), exportPackage (no-query throw + parameter filtering). Covers the previously-uncovered 45..52, 76..79, 95..96, 109..116, 197..225.

### #2 (original note) — `DatabaseSource` 59.4%
`app/Services/ShipmentImport/Sources/DatabaseSource.php` — biggest gap among the data-writing classes, and it runs custom SQL against external DBs to pull customer orders. Uncovered ranges from CI: 45..52, 76..79, 95..96, 109..116, 197..225, 320..382, 394..400. Target the query-building / row-mapping / error paths. `RawSqlGuard` (93.8%) already guards the injection boundary; this covers the surrounding logic.

### #3 — Package label + shipping workflows · high priority · ~1–1.5d · Test — DONE (error paths)
The two low-coverage nodes on the money path:
- `EloquentPackageLabelWorkflow` **64.0%** (uncovered 25, 29, 43..48, 55) — **covered**: not-shipped guard, missing-tracking guard, void RuntimeException/RequestException/generic-Exception catches, reprint not-available guard, manager-reprint-for-others path.
- `EloquentPackageShippingWorkflow` **70.7%** (uncovered 46..48, 62, 72, 78..82, 116..208, 233..265) — **covered the ship() error handling** (carrier-reject failure, RequestTimeOutException → Carrier Timeout, RequestException → Carrier Error, RuntimeException → stateConflict, generic Exception → Shipping Error). **Left uncovered:** the prepareRates special-service / late-rate branches (62, 72, 78..82) and the customs-weight-override path (116..121) — both need heavy fixture setup (SpecialService records + resolver, or an international shipment) for lower ROI; pick up opportunistically under #12.
- Leave `EloquentPackageDraftWorkflow` (95.2%) alone.

### #11 — `SshTunnel` 19.6% · medium priority · ~0.5d · Test — DONE (testable seams)
`app/Services/SshTunnel.php` — lowest coverage in the repo (uncovered 38..91, 105..153, 157, 166). **Testability assessment:** `open()` → `proc_open('ssh …')` → `waitForTunnel()` (socket poll) is not unit-testable without a live bastion — leaving 53..92 and 177..208 uncovered by design. Covered the process-free seams via reflection: `fromConfig` (38..48), `findAvailablePort` (122..130), `prepareKnownHostsFile` all three branches — temp file, configured path, existing file, missing-key throw (132..161), `cleanupKnownHostsFile` (163..170), and `close()`-when-never-opened (99..101). Capped effort here per the plan note; the socket/proc path stays integration-only.

### #12 — opportunistic mid-coverage · low priority · ongoing · Test
Pick up while adjacent: `AmazonSource` 80.6%, `ShippingRateService` 76.1%, `ShipDateService` 78.3`%`. Not worth a dedicated slot — cover when a change touches them.

**Gate for Phase 2:** hold the line at the **70%** floor (just under the 70.9% baseline). Ratchet up only after #2/#3 land. Not a hard CI gate yet — still report-only per #4.

---

## Phase 3 — following sprint (~4 days)

### #5 — Carrier adapter duplication · P=21 · ~4d · Code — DONE 2026-07-22 (branch `refactor/carrier-adapter-dedup`)
Extracted three `Concerns/` **traits** instead of the planned `AbstractCarrierAdapter` base class — traits match house style (10 traits in `app/`, 1 base class, that one framework-provided), keep the single-inheritance slot free (adapters already mix in 2 traits), let `FakeCarrierAdapter` opt out cleanly, and support à-la-carte overlap (the duplication isn't uniform: `decodeJsonSafely` is USPS+UPS, `resolveAccountNumber` is UPS+FedEx, `resolveAccount` is all three).

- **`ResolvesCarrierAccount`** (all 3) — `resolveAccount()` + `isConfigured()`, keyed off the existing `getCarrierName()` interface contract (no new abstract hook).
- **`DecodesJsonResponses`** (USPS+UPS) — `decodeJsonSafely()`.
- **`ResolvesDeliveredAt`** (all 3) — template method with abstract `isDeliveredEvent()` + `deliveredAtFallback()` hooks. The abstract fallback is the guardrail: a carrier can't compile without declaring its summary-status stance (USPS returns null on purpose), so the exact bug-#1 omission is now structurally impossible. **Deliberate behavior change:** unifying on USPS's timestamp-guard propagates the #1 fix to UPS/FedEx — a delivered scan event with a null timestamp now falls through to the summary fallback instead of short-circuiting to null. Pinned by 2 new alignment tests.
- **Left carrier-specific:** `mapTrackingStatus` (legitimate per-carrier keyword tuning, not accidental omission — a shared shape would be a leaky abstraction) and `resolveAccountNumber` (one-line UPS+FedEx dup, below the trait-worth threshold).
- **#8 folded in:** the shared `decodeJsonSafely` now decodes via `json_decode` (mixed) so its `is_array` guard is a genuine check, not always-true — eliminating the error at the source and clearing **both** stale `is_array` baseline entries (UPS + USPS). Baseline 323→321.
- Net ~250 LOC of duplication removed; +3 tests; all 1213 tests green, Pint + PHPStan clean.

**Original audit notes (for reference):** 3,592 LOC across `FedexAdapter` (1432), `UspsAdapter` (1131), `UpsAdapter` (1029). 14 identical public method signatures + 5 identical private ones. Some byte-identical:
- `resolveAccount()` — same body in all three, only the carrier-name string differs.
- `decodeJsonSafely()` — identical in USPS and UPS.
- `resolveDeliveredAt`/`mapTrackingStatus` are legitimately carrier-specific — **and that divergence is exactly how the #1 USPS bug happened** (FedEx fallback written, USPS left half-finished, no shared structure made the gap visible).
- **Sequencing:** originally gated behind "#2/#3 give a safety net" — but the coverage baseline shows the tracking/validation paths already have a net (`TrackingService` 91.7%, `UspsAddressValidator` 87.4%, `GoogleAddressValidator` 88.1%). **Before starting, run the coverage table for the three adapter classes** (`FedexAdapter`/`UspsAdapter`/`UpsAdapter` weren't in the Phase 1 log tail) — if any are low, add characterization tests for the shared methods *first*, then extract. If they're already well-covered, this can start in parallel with Phase 2 rather than after it.
- Extract `AbstractCarrierAdapter`: `resolveAccount()` (carrier name as abstract property), `decodeJsonSafely()`, and a template-method `resolveDeliveredAt()` forcing each subclass to declare its summary-status fallback.
- Fold in #8 opportunistically: clear each adapter's PHPStan baseline entries (USPS 6, FedEx 6, UPS 4) as you touch them rather than re-baselining. Baseline is now **323** (down from 326 — 3 `CarrierAccount.php` entries cleared in Phase 1).

### #8 — PHPStan level 5 + baseline (326 entries) · P=12 · ongoing · Code
Top identifiers: `property.notFound` (55, mostly Filament magic-property noise — ignore), `method.nonObject` (51), `return.unusedType` (37), `nullsafe.neverNull` (34). The nullability ones are real signal and mostly mechanical. `ClientBillingReport.php` alone holds 23 entries — worth a dedicated pass since it touches billing. Not a standalone project; clear entries opportunistically when touching a file.

---

## Phase 4 — opportunistic, no dedicated sprint

### #7 — One browser test for whole ship flow · P=15 · ~2d · Test
Only `tests/Browser/ShippingFlowTest.php` exists. Add coverage for pack + manual-ship + batch-ship happy paths.

### #9 — ~1,200 lines of untestable inline JS in Blade · P=12 · ~5d · Arch
Largest, least urgent. `device-settings.blade.php` (659), `qz-tray.blade.php` (283), `scale-script.blade.php` (231), etc. Hardware integration code is stable and rarely changes — only extract to testable modules when you next need to modify QZ Tray or scale behavior.

### #10 — `SetupWizard` god-class · P=10 · ~3d · Code
`app/Filament/Pages/SetupWizard.php` — 931 LOC, 31 methods. Runs once per install so churn is low. Split by wizard step when convenient.

---

## Standing rule worth adopting
Any PR touching `app/Services/ShipmentImport/` or `app/Services/PackageDrafts/` must add or update a test. That's what keeps #2 and #3 from reappearing.

---

## December 2026 Health Audit — Deferred Scaling & Opportunistic Refactors

Source: five-angle health audit run 2026-12-12. Immediate bugs, data-loss traps, workstation/hardware defects, retry/queue hazards, CSV formula injection, Pest `arch()` boundary tests, and widened `--group=mysql` coverage landed in the four follow-up PRs (#725, #726, #727, and the tracking/retries/CSV/guardrails PR). The items below are deliberately parked until volume, multi-client growth, or adjacent feature work justifies touching them.

### Deferred scaling & operational hardening (trigger on volume / multi-client growth)

- [ ] **#13 — Unbounded Scout `keys()->all()` searches** — `SCOUT_DRIVER` now defaults to `database`, avoiding the `collection` OOM path, but `PackageResource` and `ProductResource` still call `::search($search)->keys()->all()` with no cap (short queries like `"94"` or `"1Z"` generate huge `WHERE id IN (...)` clauses). Cap results or replace with indexed prefix/fulltext predicates when package/product counts grow.
- [ ] **#14 — Report SQL scaling & memory bounds** — Several report queries do full-table work that is fine at current volumes but will degrade past 100k+ packages:
  - `ClientBillingReport`: `buildPackageSubquery()` and `buildItemSubquery()` aggregate unfiltered historical rows before joining, and `streamDetailCsv()` uses `->get()` instead of `->lazy()`.
  - `UserShipmentsReport`: aggregates all `package_items` unfiltered, wraps `packages.ship_date` in `whereDate()`, and scans unindexed `package_labels.voided_at`.
  - `PrepaidDutiesReport::ddpInUse()`: full-scans `package_labels` on unindexed JSON `customs_terms->duties_terms` every 5 minutes from sidebar `canAccess()` on non-DDP installs.
  - `FulfillmentSpeedReport` and `DeliveryPerformanceReport`: load every row in the selected date range into PHP memory to compute exact percentiles with no max range cap.
- [ ] **#15 — Missing composite indexes & `whereDate()` index defeat** — Replace `whereDate()` on indexed `DATE`/`TIMESTAMP` columns with sargable range comparisons (`Shipment`, `EndOfDay`, `PackageResource`, `ShipmentResource`, `UserShipmentsReport`, `AuditLogResource`, `ExchangeRateConverter`). Add targeted composite indexes when slow-query logs warrant (`package_labels(voided_at)`, `package_labels(purchased_at)`, `packages(status, created_at)`, `packages(status, ship_date)`, `packages(status, tracking_status, shipped_at)`, `shipments(status, created_at)`, `shipments(status, deliverability)`, `shipments(ordered_at)`, `audit_logs(auditable_type, auditable_id)`, `label_batch_items(status, created_at)`, `notifications(created_at)`).
- [ ] **#16 — Active label document blobs on `packages` (respecting ADR-0004 decision 6)** — `label_data` and `customs_form_data` (`longText`), alongside `metadata`, `carrier_request_payload`, and `tracking_details`, sit on `packages`. Per **ADR-0004 decision 6**, label documents are deliberately excluded from `package_labels` and nulled on void — do **not** move them into `package_labels` or introduce document history without a concrete operational need. When row width starts churning the InnoDB buffer pool or PHP memory (100k+ packages):
  1. First, exclude blob columns via explicit column projections in list, export, and sync queries that never need label bytes (`PackageResource`, `PackageExportService`, `ShopifyFulfillmentSynchronizer`, `ShopifyLabelCostRecorder`).
  2. Only if InnoDB page bloat remains a measured bottleneck, amend ADR-0004 to offload active-only document bytes to a 1:1 `package_documents` sibling table or disk storage while preserving null-on-void and PII purge semantics.
- [ ] **#17 — MySQL & Docker operational tuning & table pruning** —
  - Tune `innodb_buffer_pool_size` and binlog retention in `infra/shared/mysql.cnf` (follow `infra/README.md` so encryption-at-rest remains intact).
  - Add Docker log rotation (`max-size`/`max-file`) across compose services and pin the `composer` build-stage image by SHA-256 in `Dockerfile`.
  - Schedule `queue:prune-failed` and `queue:prune-batches`, and establish retention pruning for `label_batches`, `pick_batches`, and `manifests`. (Per **ADR-0004 decision 7**, `shipments:archive` intentionally cascades `package_labels` without adding a labels CSV.)
- [ ] **#18 — Queue timeout alignment, OAuth refresh locking & 3PL import contention** —
  - `RebuildDailyShippingStats`: `$timeout = 120` exceeds Redis `retry_after = 90`; because 7 of 8 columns in `daily_shipping_stats`'s `UNIQUE` key are nullable (`NULL != NULL` in MySQL), overlapping runs can insert duplicate rows. Align timeout / `retry_after` or serialize per-date rebuilds with a lock.
  - Multi-client `import-queue` contention: a single worker lets one slow ERP import block other clients for up to 30 minutes; `DatabaseSource::fetchShipmentItems()` per-shipment ERP calls inside the local MySQL transaction are tracked in `docs/issues/database-items-batching/`, and `ShipmentImportService` still writes one `AuditLog` row per shipment.
  - OAuth refresh locks & 401 token invalidation: `USPSConnector` and `UpsConnector` hold `lock(10)->block(5)` around a 30s HTTP call while reading stale in-memory `$account` credentials; `AmazonSpApiConnector` and `ShopifyConnector` lack refresh locks; only `FedexConnector` invalidates cached tokens on 401. `AmazonRequestPacer` rate state is process-local across `app`, `import-queue`, and `label-queue` workers.
  - Tracking refresh throughput cap: `packages:refresh-tracking --limit=100` every 4 hours caps refreshes at 600/day; raise or make configurable when active-in-transit volume approaches that ceiling.
- [ ] **#19 — Deferred security & batch-print hardening** —
  - Enforce location isolation consistently in `ShipmentPolicy`, `PackagePolicy`, and `LabelPrintController` (matching `Pack` and `Ship`).
  - Restrict `QzSignController::isLocalPrintJob()` away from `type: 'html'` once verified unused.
  - Attach `PiiRedactionTap` to the `single`, `daily`, and `stderr` logging channels (currently attached only to the four `*-validation` channels).
  - Batch Ship printing (`ViewLabelBatch`): avoid pushing up to 100 base64 labels in one Livewire event, add a double-click lock and abort control, and bound sequential printer timeouts.

### Opportunistic structural refactors & verification hygiene (pick up when touching adjacent code)

- [ ] **#20 — Extract `DatabaseConnectionTester` from `DataSourceForm`** — `DataSourceForm` (~1,547 LOC) currently opens raw TCP sockets (`stream_socket_client`), launches `SshTunnel`, mutates runtime `config('database.connections.*')`, calls `DB::purge()`, and executes raw PDO queries directly inside a Filament Form schema.
- [ ] **#21 — Make `ShippingRateService` stateless with constructor DI** — `ShippingRateService` (~1,517 LOC) carries 10 mutable instance fields reset per call (requiring `ratedPackageId` guards) and 23 `app()` service-locator calls. Return an immutable `RateShoppingResult` DTO and inject dependencies via the constructor.
- [ ] **#22 — Decompose carrier adapters & `EloquentPackageShippingWorkflow` / `UnattendedRateSelector`** —
  - `UspsAdapter` (~2,509 LOC), `UpsAdapter` (~2,245 LOC), and `FedexAdapter` (~2,104 LOC) have nearly doubled since #5; split customs/DDP/EU-ID payload builders and tracking mappers when next modifying each carrier. Resolve `CarrierRegistry::get()` through the container instead of `new $adapterClass`, and plumb `carrierAccount` onto `ShipRequest` (matching `RateRequest`) ahead of multi-account rate shopping.
  - `EloquentPackageShippingWorkflow` (~2,155 LOC): split Ship-page view-model projection and unresolved-purchase recovery from `buyPostage()`, and unify duplicated auto-ship UI orchestration across `Pack::autoShip()`, `ManualShip::autoShip()`, and `ViewPackage::buyAndPrintLabel()`.
  - `UnattendedRateSelector` (~947 LOC): simplify `decide()`'s by-reference closures, refusal prose, and mutable `$recording` flag.
  - Trim fat models (`Package`, `Shipment`, `DataSource`) and introduce a marketplace postage source registry before adding a third marketplace postage source.
- [ ] **#23 — Inline Blade JS extraction (extends #9)** — Inline hardware/UI scripts have grown to ~2,700 LOC across `pack.blade.php`, `qz-tray.blade.php`, `device-settings.blade.php`, and `scale-script.blade.php`. Move to Vite ES modules with ESLint and JS unit tests when next modifying hardware flows.
- [ ] **#24 — Test speed, MySQL locking coverage & repo hygiene** —
  - Detach pure `tests/Unit` files (~65 of 114 don't touch the DB) from global `RefreshDatabase` + seeding in `tests/Pest.php`.
  - Add `vendor/bin/pint --test` to `.githooks/pre-push`; add tests for `EncryptTablesCommand`; expand `--group=mysql` further to `lockForUpdate()` concurrency paths when touched.
  - Reconcile stale open-issue counts in `docs/issues/README.md`, update `ADR-0007`/`ADR-0008` status headers (`Proposed` → `Accepted` where shipped), and clean up empty `tests/External/` scripts if unused.
  - Continue opportunistic PHPStan baseline burn-down under #8 (down from 326 to 221 entries).
