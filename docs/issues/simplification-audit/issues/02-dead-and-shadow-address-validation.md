# 02 — Dead and shadow address-validation code

Status: done

## Problem

Several address-validation components were unused in production or left over from an
internal quality-comparison experiment (`address-validation-routing/10` and `11`):

- `app/Services/Validation/UpsAddressValidator.php` and
  `app/Http/Integrations/Ups/Requests/ValidateAddress.php` had no production callers
  anywhere in `app/` — only test references.
- FedEx shadow validation scaffolding (off by default, never enabled):
  - `app/Jobs/ShadowValidateAddress.php` (including a `lockForUpdate()` transaction to
    mirror `address_changed_at` onto shadow rows)
  - `app/Services/Validation/ShadowFedexAddressValidator.php`
  - `AddressValidationService` dispatch hook and `services.fedex.shadow_address_validation`
    / `ADDRESS_VALIDATION_FEDEX_SHADOW` config
- Internal CLI quality report (`ValidationQualityReport` + `ReportAddressValidationQuality`
  + the four `*_changed` part flags in `Shipment::addressChanges()` /
  `AddressValidationAnswer::CHANGED_PARTS`).

## Resolution

Removed all three pieces while keeping live FedEx validation (`FedexAddressValidator`,
`ShipmentValidationPlan`, `AddressValidationCountries`) and live
`address_validation_answers` tracking (`address_changed_at` stays so scheduled runs know
when an address edit invalidates earlier inconclusive answers):

- Deleted `UpsAddressValidator`, `Ups/Requests/ValidateAddress`, `ShadowValidateAddress`,
  `ShadowFedexAddressValidator`, `ValidationQualityReport`,
  `ReportAddressValidationQuality`, and their three test files (`UpsAddressValidatorTest`,
  `FedexShadowCheckTest`, `ValidationQualityReportTest`).
- Removed `AddressValidator::Ups`, `AddressValidationAnswer::scopeLive()` /
  `shadowedAnswer()` / `CHANGED_PARTS`, `AddressValidationAnswerFactory::shadowOf()`,
  `FedexAddressValidator::persist()`, `Shipment::addressChanges()`, and
  `ADDRESS_VALIDATION_FEDEX_SHADOW`.
- Simplified `Shipment::addressChanged()` and `Shipment::stampAddressChanged(int $shipmentId)`
  (and `ShipmentBatchWriter`).
- Added forward migration
  `2026_12_24_224000_drop_shadow_and_part_change_columns_from_address_validation_answers_table.php`
  to drop the 10 dead shadow and part-change columns while keeping `address_changed_at`.
- Kept `ups-validation` log channel (`UpsAdapter` still uses it).

## Comments

- 2026-12-24: Confirmed `ADDRESS_VALIDATION_FEDEX_SHADOW` was never enabled and chose full
  removal (can be re-added later if needed). Verified all address-validation tests,
  `ShipmentImportServiceTest`, Pint, and PHPStan.
