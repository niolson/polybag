# 05 — Shopify service inference

Status: needs-triage

Parked until there is real Shopify label volume to measure which rungs pull their weight.

## Problem

`app/Services/ServiceInference/` (~850 lines across `ServiceInferrer`,
`LabelTextExtractor`, `ImpbTrackingNumber`, `Ups1zTrackingNumber`, and `ServiceRuleset`,
plus JSON rulesets in `resources/data/`) parses PDF label text and decodes barcode
service-type codes to guess which service Shopify bought on blind purchases — even though
ADR-0003 keeps inferred services separate from confirmed ones.

## Questions to answer (once real volume exists)

- Which rungs actually pull their weight in reports/UI vs. add maintenance burden
  (especially PDF text extraction in `LabelTextExtractor` and cross-rung disagreement
  handling)?
- Is tracking-number prefix + `shopify_honored_selection` enough?
