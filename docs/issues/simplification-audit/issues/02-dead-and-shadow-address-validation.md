# 02 — Dead and shadow address-validation code

Status: needs-triage

## Problem

Several address-validation components appear unused in production or left over from an
evaluation experiment:

- `app/Services/Validation/UpsAddressValidator.php` (269 lines) has no production callers
  anywhere in `app/` — only test references (`AGENTS.md` notes it is not part of the
  default validation plan).
- FedEx shadow validation scaffolding:
  - `app/Jobs/ShadowValidateAddress.php` (138 lines, including a `lockForUpdate()` transaction
    to mirror `address_changed_at` onto shadow rows)
  - `app/Services/Validation/ShadowFedexAddressValidator.php` (64 lines)
  - `app/Services/Validation/ValidationQualityReport.php` (226 lines)
  - `app/Console/Commands/ReportAddressValidationQuality.php` (89 lines)
  - Live dispatch hook in `app/Services/AddressValidationService.php`

## Questions to answer

- Is the FedEx shadow comparison still actively used or planned for production?
- Is `UpsAddressValidator` planned to be wired into `ShipmentValidationPlan`, or is it
  dead code that can be removed (along with its Saloon request and log channel)?
