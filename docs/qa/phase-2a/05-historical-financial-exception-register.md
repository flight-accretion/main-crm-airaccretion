# 05 · Historical financial exception register (Accounts / Owner approval)

Source: read-only query of the local development copy `webaccertionaviationdb`, cutoff 2026-11-23 12:12. **Production values must be re-exported read-only and compared before any decision.** No record was changed.

Approval columns are blank on purpose: Accounts and the Owner fill them in.

## FIN-01 · Voucher `2bf6a097-02f8-4ec9-a2a8-b68890acec0a` / invoice `INV-2026-06-0015`

| Field | Value |
|---|---|
| Lead | `95fc7768-5c04-4211-9ce5-1e33341d8033`; booking snapshot `6b237935…` ₹4,82,000 (latest status 5, Ride Completed) |
| Customer cash | Approved payments ₹4,82,000; first approved paid date 2026-05-09 (P&L cohort: **May 2026**). No customer refunds. |
| Voucher rows | 6 parents created at the same second (2026-06-08 18:41:25), **two per vendor**. Each pair is shown below. |
| Vendor `8be1483e…` | Parent `7d6ba226…` customer ₹6,000 / vendor ₹5,000, **paid ₹5,000** (status paid). Parent `76894781…` duplicate ₹6,000 / ₹5,000, unpaid. |
| Vendor `d85d10dd…` | Parent `bcfd6b91…` ₹0 / ₹500, unpaid. Parent `54926ec7…` duplicate ₹0 / ₹500, **paid ₹500**. |
| Vendor `ea6545d4…` | Parents `0acf0147…` and `b088aa54…`, both ₹4,76,000 / ₹4,34,000, both unpaid. |
| Invoice | `37659972…` = `INV-2026-06-0015`, status 2 (finalized), `finalized_date` NULL, **no saved version**. The invoice list and live total show ₹9,64,000 (double). |
| Financial effect | Customer amount doubled: ₹9,64,000 vs ₹4,82,000. Vendor cost doubled: ₹8,79,000 vs ₹4,39,500. **Booking Profit −₹3,97,000** instead of about +₹42,500. Outstanding vendor payable appears as ₹8,73,500 against a real ₹4,34,000, so the **excess shown is ₹4,39,500** and there is a double-payment risk. |
| Included in | P&L (per booking and May 2026 period), Owner Dashboard Booking Profit (May 2026), P&L report export, invoice list (`InvoiceController::index`, not guarded), vendor payable views. |
| Guards | Voucher save refuses duplicate parents ([VoucherController.php](../../../app/Http/Controllers/VoucherController.php) `duplicateParentVendorIds`). Invoice generate, regenerate, GST, PDF, download and preview are refused ([InvoiceController.php](../../../app/Http/Controllers/InvoiceController.php) `ensureVoucherCanRenderInvoice`). **Not guarded:** invoice list display, vendor payment entry against a duplicate parent. |
| Proposed correction | Accounts confirms the real vendor invoices (expected ₹5,000, ₹500 and ₹4,34,000). Remove the duplicate liability of each pair through an approved, audit-logged correction that **keeps the parent that holds the payment** (`7d6ba226`, `54926ec7`, and one of the `ea6545d4` pair). Then generate a saved invoice V1 for ₹4,82,000 and record the approver. |
| Authorization | Owner + Accounts written approval |
| Backup / verification | Fresh backup ([04](04-backup-restore-rehearsal-plan.md)). Before/after snapshot of the 6 parents, vendor payments and invoice. After the correction: duplicate-parent count is 0, Booking Profit is about ₹42,500, and the invoice total is ₹4,82,000. |
| Approved by / date | |

## FIN-02 · Orphan vendor payments (parent liability deleted), total ₹36,000

| Payment ID | Missing parent | Amount | Paid date | Created | Receipt path stored |
|---|---|---:|---|---|---|
| `6bd39e7c-eb3a-4ee5-8153-6c8f897c9ace` | `14c2f2a5…` | ₹6,200 | 2026-03-28 | 2026-03-29 11:51 | yes |
| `dc3a4406-815e-4851-91ad-e188e15a9ccb` | `12601034…` | ₹15,500 | 2026-04-11 | 2026-04-11 14:58 | yes |
| `5fa53bfe-b8d3-43de-8b70-b3bcb5a45329` | `ea755606…` | ₹9,300 | 2026-05-30 | 2026-05-30 17:29 | yes |
| `8d43836e-2d57-4b50-bcda-e65bb6f5342a` | `de6052ef…` | ₹5,000 | 2026-10-29 | 2026-10-29 17:36 | yes |

- **Financial effect:** money paid to vendors no longer linked to any booking liability or voucher, so per-booking vendor cost and P&L **exclude** it.
- **Included in:** Accounts "vendor paid" and Owner Dashboard **Paid Out** for March, April, May and October 2026 (`AccountsHomeService::cashForMonth` sums all vendor payments).
- **Origin:** `8d43836e` was orphaned by a voucher re-save 10 minutes after payment (vendor `35f506f4`). The other three predate audit logging.
- **Guard:** the voucher history guard now moves payments to new parents and refuses removing paid vendors, so no new orphans can be created.
- **Proposed correction:** Accounts matches each receipt to a booking and vendor statement, then re-links it through an approved, audit-logged correction, or records it as an approved write-off or advance. Never delete.
- **Authorization:** Owner + Accounts. Production receipts are needed (only one exists locally).
- **Approved by / date:**

## FIN-04 · Orphan vendor refund

| Refund ID | Lead | Vendor | Missing parent | Amount | Status | Created |
|---|---|---|---|---:|---|---|
| `d47c077f-1d44-4d4f-81a5-efc318a958d1` | `c3d0c30d…` | `35f506f4…` | `de6052ef…` (same missing parent as payment `8d43836e`) | ₹0.00 | 2 | 2026-08-21 |

- **Effect:** none on totals (₹0). Only the history link is broken.
- **Proposed correction:** re-link together with `8d43836e` after Accounts confirms.
- **Authorization:** Accounts.
- **Approved by / date:**

## FIN-03 · Voucher customer total differs from booking snapshot

A broader comparison than the earlier audit (sum of voucher customer rows vs the latest booking pricing snapshot, excluding FIN-01) finds **38 vouchers**:

- **11 where the voucher is higher than the booking** (the earlier "10" population). The invoice may overstate the amount.
- **27 where the voucher is lower.** These may have legitimate causes: refunds, partial cancellations, extras not on the voucher, or vendor-only rows.

The differences are not necessarily errors, and each needs classification.

| Voucher | Lead | Booking ₹ | Voucher ₹ | Diff ₹ | Approved paid ₹ | Invoice (status, saved versions) |
|---|---|---:|---:|---:|---:|---|
| `61bfe1cd…` | `0203b96b…` | 84,000 | 0 | −84,000 | 84,000 | INV-2026-06-0014 (2, 0) |
| `9856239f…` | `530cd7bf…` | 5,40,000 | 4,84,000 | −56,000 | 5,40,000 | INV-2026-05-0008 (2, 0) |
| `1dc0abfd…` | `674ce523…` | 28,000 | 10,000 | −18,000 | 10,000 | — |
| `d65b665d…` | `86b7950d…` | 2,58,800 | 2,42,000 | −16,800 | 2,58,800 | INV-2026-05-0010 (2, 0) |
| `2295d34c…` | `a9d987da…` | 45,000 | 31,000 | −14,000 | 31,000 | — |
| `1bfefea0…` | `db938d9d…` | 23,000 | 11,500 | −11,500 | 23,000 | — |
| `6ac1c812…` | `19b85309…` | 29,994 | 19,996 | −9,998 | 19,996 | — |
| `0b13e7e4…` | `53940251…` | 9,998 | 19,996 | +9,998 | 19,996 | — |
| `a79fa939…` | `c4d5ce1b…` | 9,998 | 19,996 | +9,998 | 19,996 | INV-2025-12-0095 (2, 0) |
| `3f22ca91…` | `02d014df…` | 40,500 | 32,000 | −8,500 | 40,500 | INV-2026-04-0030 (2, 0) |
| `4c00be2b…` | `b9982af4…` | 1,02,240 | 94,240 | −8,000 | 1,02,240 | INV-2026-04-0004 (2, 0) |
| `4253e2ed…` | `ce545396…` | 25,000 | 18,000 | −7,000 | 16,000 | — |
| `ab0a9971…` | `09344f53…` | 41,500 | 35,000 | −6,500 | 41,500 | INV-2026-01-0056 (2, 0) |
| `599ca9b9…` | `c9f32777…` | 41,500 | 35,000 | −6,500 | 41,500 | INV-2026-01-0012 (2, 0) |
| `cdfabb1a…` | `a7423e88…` | 38,200 | 33,200 | −5,000 | 38,200 | INV-2025-0011 (1, 0) |
| `ce358e9f…` | `c18d600e…` | 9,998 | 4,999 | −4,999 | 9,998 | INV-2025-0026 (2, 0) |
| `53455b07…` | `361b365b…` | 9,998 | 4,999 | −4,999 | 9,998 | INV-2025-0004 (2, 0) |
| `8e713d0c…` | `9b2700a9…` | 57,750 | 53,550 | −4,200 | 57,750 | INV-2026-06-0034 (2, 0) |
| `204578dd…` | `7c4a94f9…` | 35,000 | 38,900 | +3,900 | 40,000 | — |
| `91a577d8…` | `139312ab…` | 28,684 | 32,450 | +3,766 | 31,184 | — |
| `23d1bd07…` | `0f098e57…` | 31,500 | 35,000 | +3,500 | 31,500 | INV-2025-12-0035 (2, 0) |
| `50085f16…` | `cf3bf77e…` | 34,000 | 31,000 | −3,000 | 34,000 | INV-2026-02-0143 (2, 0) |
| `e851c4af…` | `22863a36…` | 7,000 | 4,000 | −3,000 | 7,000 | — |
| `5a34eb13…` | `df3f67a9…` | 43,000 | 40,000 | −3,000 | 43,000 | — |
| `1b658dfe…` | `9bc0123c…` | 1,69,600 | 1,72,000 | +2,400 | 1,69,600 | INV-2025-12-0154 (2, 0) |
| `393902b8…` | `e6a0f07f…` | 33,000 | 35,000 | +2,000 | 33,000 | — |
| `d833c50b…` | `6c7560c2…` | 49,000 | 50,800 | +1,800 | 50,800 | — |
| `1e3d44e7…` | `19656dc5…` | 6,500 | 5,000 | −1,500 | 5,000 | INV-2025-0021 (2, 0) |
| `dd774c52…` | `814d049a…` | 12,000 | 10,500 | −1,500 | 12,000 | INV-2025-12-0077 (2, 0) |
| `be146eb6…` | `ab1e947c…` | 17,500 | 18,500 | +1,000 | 17,500 | INV-2026-02-0153 (2, 0) |
| `490751de…` | `be2b66a9…` | 38,500 | 37,500 | −1,000 | 38,500 | INV-2025-12-0155 (2, 0) |
| `783eea8a…` | `fc2819b2…` | 33,000 | 32,000 | −1,000 | 33,000 | INV-2025-0007 (2, 0) |
| `71038677…` | `37ffc3c0…` | 36,000 | 35,200 | −800 | 36,000 | INV-2026-06-0005 (2, 0) |
| `dd3918d2…` | `fc815bfa…` | 8,000 | 7,500 | −500 | 8,000 | INV-2026-05-0038 (2, 0) |
| `3877774c…` | `5a0bdd8c…` | 59,000 | 59,500 | +500 | 59,000 | INV-2025-12-0139 (2, 0) |
| `31fac2f4…` | `a2c82129…` | 7,200 | 7,500 | +300 | 7,200 | INV-2026-05-0019 (2, 0) |
| `1ecbae96…` | `648c6dab…` | 6,750 | 6,615 | −135 | 6,750 | INV-2026-02-0128 (2, 0) |
| `9c901025…` | `364745a7…` | 31,950 | 31,818 | −132 | 31,950 | INV-2025-0006 (2, 0) |

- **Included in:** invoice list and live invoice PDFs (they use voucher rows). P&L and Booking Profit use the booking snapshot, so **P&L is not affected**; invoices are.
- **Guards:** none specific. Regenerating one of these invoices would re-render a different amount.
- **Proposed correction:** classify each row (refund, extra, vendor-only, discount, data error). Only "data error" rows go to an approved correction or credit note. Freeze regeneration of these invoices until classified.
- **Authorization:** Accounts (classification); Owner + Accounts (any correction).
- **Approved by / date:**

## Common rules

- No automatic correction. Use only the existing audit-logged correction and invoice-version workflows.
- Take a backup before any change, keep before/after snapshots, and store the approver and reason with each change.
- Re-run the queries in [04](04-backup-restore-rehearsal-plan.md) §5 afterwards and record the totals.
