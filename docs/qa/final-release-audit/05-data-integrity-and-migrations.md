# 05 · Data integrity and migrations

All queries ran on the local development copy (`webaccertionaviationdb`) inside `BEGIN … SET TRANSACTION READ ONLY … ROLLBACK`. Production data was not accessed. **No zero-data-loss claim is made**: no production backup or restore evidence exists.

## Known historical records — confirmed unchanged on 2026-11-23

| Record | Current state | Risk | Guard in candidate |
|---|---|---|---|
| Voucher `2bf6a097-02f8-4ec9-a2a8-b68890acec0a` (lead `95fc7768-…`) | 6 vendor-payment parents (two per vendor), customer rows 9,64,000, vendor rows 8,79,000. Customer paid 4,82,000 (booking 4,82,000) | Doubled invoice, doubled vendor payable (vendor may be paid twice), Booking Profit −3,97,000 in the May 2026 cohort | Voucher save rejected ([VoucherController.php:1864-1889](../../../app/Http/Controllers/VoucherController.php#L1864-L1889)); invoice generate/regenerate/GST/PDF/download/preview rejected ([InvoiceController.php:67-79](../../../app/Http/Controllers/InvoiceController.php#L67-L79)) |
| Invoice `INV-2026-06-0015` | status 2 (finalized), `finalized_date` NULL, no saved version | Invoice **list** (unguarded `index`) still shows the doubled total and a 4,82,000 balance | Render endpoints guarded; list not |
| Orphan vendor payments | `6bd39e7c…` 6,200 · `dc3a4406…` 15,500 · `5fa53bfe…` 9,300 · `8d43836e…` 5,000 (total 36,000) | Paid money not linked to any booking liability | Voucher history guard prevents new orphans |
| Orphan vendor refund | `d47c077f-1d44-4d4f-81a5-efc318a958d1` (0.00), parent deleted | Refund history detached | Same guard |
| Duplicate-parent groups | 3 (all in voucher `2bf6a097`) | — | Guards above |
| Invoices without saved PDF version | 527 of 529 | Live PDF changes if voucher data changes | Duplicate guard; reconciliation before any regenerate |

Orphan origin (previous read-only audit): `8d43836e` was paid to vendor 35f506f4 at 17:36 on 2026-10-29 and orphaned when the 17:46 voucher save replaced that vendor. The other three predate audit logging; their receipt files exist only in production storage.

## Can the candidate lose existing records?

| Path | Assessment |
|---|---|
| Voucher save | Rebuild deletes and recreates vendor rows but moves payment and refund history to the new parents; refuses when a paid vendor would be removed or when duplicate parents exist. Concurrent saves are serialised by a Lead row lock (two-process test: one voucher, one parent, payment kept, status paid). |
| Lead / follow-up / payment deletion | Database triggers from `2026_11_21_120000_create_customer_payment_reversals` block deleting leads/follow-ups with financial history and deleting or editing reversed payment evidence. |
| Invoice regeneration | Adds a new version; earlier version rows and files untouched (Wave 4 test). Finalized invoices **can** still be regenerated (policy open). |
| Migrations | Four new migrations are additive. Their `down()` methods refuse when history exists (Codex rehearsal; reversal migration confirmed in source). |

## Migrations

| Item | Finding |
|---|---|
| Migration files | 192 |
| New (untracked) | `2026_11_19_125102_add_channel_to_whatsapp_conversations`, `2026_11_21_120000_create_customer_payment_reversals`, `2026_11_21_143358_create_invoice_versions_table`, `2026_11_23_020000_create_operations_whatsapp_reply_attempts` |
| Edited historical migrations | `2025_06_24_123012_change_status_to_integer_in_vendors_table` (adds PostgreSQL branch) and `2025_09_08_182000_make_lead_passengers_name_nullable` (PostgreSQL syntax). Already applied on existing schemas, so they do not rerun; they affect fresh installs only |
| Local dev DB status (`php artisan migrate:status`, read-only) | All applied except `2026_11_23_020000_create_operations_whatsapp_reply_attempts` |
| Production migration ledger | **NOT VERIFIED** |
| Channel migration | Replaces global contact uniqueness with per-channel uniqueness. An old image running against the new schema needs a compatibility rehearsal before app-only rollback (Codex finding, not re-tested) |

## Required before any production migration

1. Fresh, checksummed production database and storage backup, restored to an isolated target and verified (counts of payments, reversals, invoices, invoice versions, vendor payments).
2. Read-only production preflight: migration ledger, duplicate-parent vouchers, orphan vendor payments/refunds, customer total above booking.
3. Owner + Accounts approval for the reconciliation of FIN-01…FIN-04 (see [Wave 7 exceptions](../wave7/03-financial-data-exceptions.md)) using the existing correction and invoice-version workflows.

## Limitations

- Local development copy only; production may contain more affected records.
- The local copy has receipt files for only one orphan payment.
