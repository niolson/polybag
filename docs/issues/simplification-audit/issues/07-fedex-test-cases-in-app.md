# 07 — FedEx certification test-case runner in `app/`

Status: needs-triage

## Problem

`app/Services/FedexTestCases/` (`FedexTestCaseRunner`, `FedexTestCaseNormalizer`,
`FedexTestCaseRepository`), `app/DataTransferObjects/FedexTestCases/` (2 DTOs), and
`app/Console/Commands/FedexRunTestCases.php` (~780 lines in `app/`, plus fixtures under
`resources/data/`) live permanently in the production application namespace even though
they are one-off FedEx certification tooling.

## Questions to answer

- Is FedEx certification finished? If so, can these classes and command be deleted (or
  moved out of `app/` if needed again later)?
