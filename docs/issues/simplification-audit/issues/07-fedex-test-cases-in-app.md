# 07 — FedEx certification test-case runner in `app/`

Status: done

## Problem

`app/Services/FedexTestCases/` (`FedexTestCaseRunner`, `FedexTestCaseNormalizer`,
`FedexTestCaseRepository`), `app/DataTransferObjects/FedexTestCases/` (2 DTOs),
`app/Console/Commands/FedexRunTestCases.php`, the US-specific certification commands
(`FedexRunConsolidationTestCase`, `FedexRunEtdTestCase`), seven certification-only
FedEx Saloon requests, and the fixtures under `resources/data/carrier-test-cases/fedex/`
lived permanently in the production application namespace even though US, Canada, and
Latin America certification was complete.

## Resolution

Deleted the certification runner, commands, certification-only requests, fixtures, and
tests from `main`:

- Deleted `app/Services/FedexTestCases/`, `app/DataTransferObjects/FedexTestCases/`,
  `app/Console/Commands/FedexRunTestCases.php`,
  `app/Console/Commands/FedexRunConsolidationTestCase.php`, and
  `app/Console/Commands/FedexRunEtdTestCase.php`.
- Deleted the seven certification-only Saloon requests with zero production callers:
  `CreateFreightShipment`, `CreateConsolidation`, `AddConsolidationShipment`,
  `ConfirmConsolidation`, `GetConsolidationResults`, `UploadEtdImage`, and
  `UploadEtdDocument` (plus the unused `services.fedex.document_base_url` /
  `document_sandbox_url` config keys).
- Deleted `resources/data/carrier-test-cases/` and updated `AGENTS.md`.
- Deleted `tests/Unit/Services/FedexTestCases/`,
  `tests/Feature/Console/FedexRunTestCasesCommandTest.php`,
  `tests/Feature/FedexRunConsolidationTestCaseCommandTest.php`,
  `tests/Feature/FedexRunEtdTestCaseCommandTest.php`, the `UploadEtdImage` /
  `UploadEtdDocument` URL test in `tests/Unit/Integrations/FedexConnectorTest.php`,
  the certification-command guard test in `tests/Feature/CarrierValidationLoggingTest.php`,
  and the three corresponding entries in `phpstan-baseline.neon`.
- Kept the `fedex-validation` log channel (`FedexAdapter` and `FedexMfaAuditService`
  still use it).

### Future regional certification (EMEA / APAC)

If certifying another region later, restore the generic JSON runner onto a temporary
branch from the parent commit of this removal:

```bash
git checkout <parent-commit> -- \
  app/Services/FedexTestCases \
  app/DataTransferObjects/FedexTestCases \
  app/Console/Commands/FedexRunTestCases.php \
  app/Http/Integrations/Fedex/Requests/CreateFreightShipment.php
```

`fedex:run-test-cases --fixture=path/to/region.json` runs arbitrary fixture files without
needing `SUPPORTED_REGIONS` changes.

## Comments

- 2026-12-25: Confirmed US/CA/LAC certification is done and chose full removal (pulling
  the generic runner back from git onto a scratch branch if certifying EMEA/APAC later).
  Verified FedEx tests, Pint, and PHPStan.
