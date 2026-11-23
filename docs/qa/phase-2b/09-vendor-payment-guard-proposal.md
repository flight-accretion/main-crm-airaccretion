# 09 · Vendor payment duplicate-parent guard (PROPOSAL, NOT APPLIED)

**Status: PROPOSED. Awaiting explicit Owner approval of the business restriction.** Production code is unchanged. The baseline SHA-256 of `app/Http/Controllers/VendorPaymentController.php` is `055776be0809a948ee1bc34d42894e05f16ccc0a8f9676872f41215085d6cacd`, and that file is not modified.

## 1. The defect (reproduced)

A voucher can hold two parent `lead_vendor_payments` rows for the same vendor. This is the shape of historical FIN-01. The voucher-save duplicate guard stops new duplicates being created, but it does not stop payments against duplicates that already exist. `POST /admin/vendor-payments` (`storePayment`) accepts a payment against each duplicate row, because:
- it has no duplicate-vendor check;
- it has no cap at the outstanding amount.

Reproduction on isolated QA PostgreSQL: the vendor cost is ₹4,34,000, two payments were accepted, and the total paid was **₹8,68,000**.

## 2. Every route that could pay or settle the same liability

| Route | Controller | Roles | Writes money? | Duplicate protection today |
|---|---|---|---|---|
| `POST /admin/vendor-payments` | `VendorPaymentController@storePayment` | ADMIN, OPERATIONS, ACCOUNTS | **Yes**: creates `vendor_payments` | **None. This is the confirmed bypass.** |
| `PUT /vendor-payments/{id}/amount` | `VendorPaymentController@updatePaymentAmount` | as above | Changes the liability amount | Returns 423 once any payment exists |
| Voucher save / update | `RideController` voucher save | Operations | Creates parent rows | Guarded (duplicate vendor rejected, lead locked first) |
| Ride cancellation, vendor settlement/refund | `RideController` (around line 5188) | Operations | Creates one settlement per parent row | **Secondary risk:** a duplicated vendor gets two settlement rows |
| Vendor refund approval | `RefundApprovalController@vendor` | Accounts/Admin | Approves existing rows only | Inherits any duplicate created above |
| Invoice index and regeneration | `InvoiceController` | Accounts | Display / document only | Shows the doubled total (P2) |

The only route that creates a new vendor payment is `storePayment`, so the proposed guard is placed there. The cancellation settlement route is listed for Owner awareness and is not patched in this proposal.

## 3. Business restriction requiring approval

> A vendor that has **more than one parent row on the same voucher** cannot receive any further payment through the CRM until Accounts reconciles the voucher.

What this does **not** affect:
- normal single-row payments;
- partial or instalment payments;
- vouchers with several different vendors;
- other vendors on the same voucher.

It also never deletes, merges or edits historical rows or existing payments.

## 4. Patch

The patch is in [vendor-payment-guard/storePayment-duplicate-parent-guard.patch](vendor-payment-guard/storePayment-duplicate-parent-guard.patch). It sits inside the existing transaction and does three things:
1. It locks the lead and then the voucher's parent rows, in the same lock order as the voucher save.
2. It calls the existing `LeadVendorPayment::duplicateParentVendorIds()`.
3. If the target vendor is duplicated, it rolls back and returns HTTP **423** with `code: DUPLICATE_VENDOR_LIABILITY`.

## 5. Regression evidence

The test is in [vendor-payment-guard/VendorPaymentDuplicateParentGuardPostgresTest.php.txt](vendor-payment-guard/VendorPaymentDuplicateParentGuardPostgresTest.php.txt). It is kept as `.txt` so it does not enter the normal suite while the guard is unapproved. It uses isolated QA PostgreSQL inside a rolled-back transaction.

| Test | Current code | With the patch |
|---|---|---|
| Payment against a duplicated vendor is refused and writes nothing | **FAIL** (accepted) | see §5a |
| Existing payment history on a duplicate is preserved and a new payment is refused | **FAIL** | see §5a |
| Duplicate on vendor A does not block vendor B | **FAIL** (A accepted) | see §5a |
| Normal and partial payments on a single parent still work | pass | see §5a |
| Legitimate multi-vendor voucher is not blocked | pass | see §5a |

### 5a. With-patch verification

**NOT RUN.** To respect the "no production-code change without approval" rule, the patch was not applied, not even temporarily. The only evidence so far is failing-first: 3 FAIL and 2 pass against current code. The expected with-patch result is 5/5 pass, and it must be confirmed when the patch is applied after approval.

## 6. On approval

1. Apply the patch.
2. Move the test to `tests/Feature/VendorPaymentDuplicateParentGuardPostgresTest.php`.
3. Run the SQLite suite, then the QA PostgreSQL suite (sequentially).
4. Release through the staging checklist in [10](10-phase-2c-handover.md).

## 7. Until approval: FIN-01 Accounts payment hold (NOT APPLIED)

This is an instruction for Owner/Accounts to issue **in writing**. No code or data change is involved.

1. Do not record any vendor payment on the FIN-01 voucher (vendor `ea6545d4…` and the two other duplicated vendors) through `POST /admin/vendor-payments`.
2. Accounts checks any vendor payment request for that lead against the saved invoice V1 (₹4,82,000) and the vendor's real single liability (₹4,34,000 for `ea6545d4…`).
3. Do not cancel the FIN-01 ride. Cancelling would create one settlement row per duplicate parent.
4. Before paying, run a read-only weekly check for any other voucher where `duplicateParentVendorIds` is not empty. The query is in [06](06-historical-financial-safeguards.md).
5. Reconciliation follows phase-2a/05 FIN-01: backup first, approved correction only.
