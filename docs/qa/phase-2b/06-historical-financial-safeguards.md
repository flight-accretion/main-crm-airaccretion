# 06 · Historical financial safeguards assessment

No historical record was modified. The reproduction ran on isolated QA PostgreSQL inside a rolled-back transaction.

## Guard coverage

| Risk | Guard present? | Evidence |
|---|---|---|
| Duplicate voucher parent rows created by voucher save | **Yes** | `VoucherController` refuses a save when `LeadVendorPayment::duplicateParentVendorIds()` is non-empty; `VoucherVendorHistorySafetyPostgresTest` |
| Invoice generate / regenerate / GST / PDF / download / preview on a duplicate-parent voucher | **Yes** | `InvoiceController::ensureVoucherCanRenderInvoice` |
| Invoice **list** showing the doubled total | No (display only) | `InvoiceController::index` |
| **Double vendor payable paid through Accounts** | **NO: confirmed bypass** | see below |
| Changing the agreed vendor amount after payment | Yes | `VendorPaymentController::updatePaymentAmount` returns 423 once a vendor payment exists |
| New orphan vendor payments or refunds | Yes | voucher history guard moves payments to new parents and refuses removing a paid vendor |
| Existing orphans (FIN-02, FIN-04) | Isolated; excluded from per-booking cost, included in Paid Out | [phase-2a/05](../phase-2a/05-historical-financial-exception-register.md) |
| Voucher vs booking mismatches (FIN-03) | No specific guard; regeneration of finalized invoices allowed | policy decision (BR-03) |

## Confirmed bypass: duplicate vendor payable can be paid twice

**Route:** `POST /admin/vendor-payments` (`VendorPaymentController::storePayment`, roles Admin, Operations, Accounts).

**Gap:** it validates only that `lead_vendor_payment_id` exists. It has no duplicate-parent check and no cap against the agreed vendor amount.

**Reproduction** (scratch test, not added to the repository: `scratchpad/phase2b/DuplicatePayableBypassReproTest.php`):
- One voucher with two parents for the same vendor (vendor cost ₹4,34,000 each, mirroring FIN-01 vendor `ea6545d4…`).
- Two payments of ₹4,34,000 were posted, one to each parent.
- Output: `REPRO: vendor paid across duplicate parents = 868000 (real liability 434000)`, so **the bypass is reproduced.**

For FIN-01 this means Accounts can still pay vendor `ea6545d4…` twice (₹8,68,000 instead of ₹4,34,000) and pay the unpaid duplicates of the other two vendors.

### Proposed smallest guard (NOT implemented; awaiting approval)

In `storePayment()`, inside the existing transaction and **before** the receipt upload and `VendorPayment::create`:

```php
$parent = LeadVendorPayment::query()->lockForUpdate()->findOrFail($request->lead_vendor_payment_id);
if ($parent->voucher_id
    && LeadVendorPayment::duplicateParentVendorIds($parent->voucher_id)->contains($parent->vendor_id)) {
    DB::rollBack();
    return response()->json([
        'success' => false,
        'message' => 'Financial review required: this voucher has duplicate rows for this vendor. Payment is blocked until Accounts reconciles it.',
    ], 423);   // match the endpoint's existing response style on implementation
}
```

- It blocks payments **only** for a vendor that has duplicate parents on the same voucher. It is the same rule the voucher and invoice guards already use, and it is not a global payout freeze.
- Legitimate multi-vendor vouchers are unaffected (one parent per vendor).
- **Test to add with it:** a duplicate-parent payment returns 423 and writes no payment row; a normal single-parent payment still succeeds; a multi-vendor voucher is unaffected.

## FIN-01 Accounts payment-hold checklist (requires written approval)

| # | Step | Owner / Accounts sign-off |
|---|---|---|
| 1 | Accounts confirms no payment to vendor `ea6545d4…` for voucher `2bf6a097…` is in progress or scheduled outside the CRM (bank and UPI queue) | |
| 2 | Accounts records the real vendor invoices: ₹5,000 (`8be1483e…`, already paid on parent `7d6ba226…`), ₹500 (`d85d10dd…`, already paid on parent `54926ec7…`), ₹4,34,000 (`ea6545d4…`, unpaid) | |
| 3 | Instruction to all Accounts and Operations users: do not use parents `76894781…`, `bcfd6b91…` or either `ea6545d4…` parent for payments until reconciliation; pay `ea6545d4…` at most once (₹4,34,000) | |
| 4 | Until the guard above is approved and deployed, a second person checks every payment entered for lead `95fc7768…` | |
| 5 | Reconciliation follows [phase-2a/05](../phase-2a/05-historical-financial-exception-register.md) FIN-01 (backup, approved correction, saved invoice V1 at ₹4,82,000) | |
| 6 | After correction: duplicate-parent count = 0, Booking Profit ≈ ₹42,500, outstanding payable = ₹4,34,000 minus amounts paid | |

## Owner decision: completed-ride-without-approved-payment exception (patch prepared, NOT applied)

Data: 535 of 535 completed rides in the local copy have an approved payment, so the exception matches no real record.

Patch for a separate approved change:

1. `app/Services/LeadStatusTransitionService.php::allowedSalesStatuses()`: delete the block

   ```php
   if ($lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->exists()) {
       return [LeadFollowup::STATUS_SALES_FOLLOW_UP, LeadFollowup::STATUS_CLOSE_FOLLOW_UP];
   }
   ```

2. `tests/Feature/Phase1ReleaseBlockersPostgresTest.php::test_super_admin_override_and_completed_ride_protection_are_unchanged`: the legacy-completed assertion changes from `[10, 11]` to `[]` for Sales. Super Admin keeps `[10, 11]`.
3. `tests/Feature/Wave2LeadStatusPostgresAcceptanceTest.php::test_legitimate_installments_remain_pending_attempts_and_completed_business_status_stays_terminal`: the synthetic completed booking must get an approved payment (realistic), or the expectation for Sales posting status 10 changes from 200 to 422.
4. Effect: Sales can still add plain notes ("Select action") on such a lead. Completed-ride immutability is unchanged.
