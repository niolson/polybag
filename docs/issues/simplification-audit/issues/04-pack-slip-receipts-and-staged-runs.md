# 04 — Pack slip receipts and staged print runs

Status: wontfix

## Problem

`app/Services/PackSlips/PackSlipReceipts.php` seals `(userId, microsecond issuedAt,
expiresAt, itemsVersions)` with `Crypt::encryptString`, and
`app/Services/PackSlips/PackSlipPrintRuns.php` stages random-keyed cache runs for chunked
print jobs.

## Comments

- 2026-12-24: Closed `wontfix` on review. Both classes together are ~220 self-contained
  lines, and replacing signed receipts with a plain `(shipment_id, items_version)` check
  would lose timestamp ordering for late or duplicate acknowledgments.
