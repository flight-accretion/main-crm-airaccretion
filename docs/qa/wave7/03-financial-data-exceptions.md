# Wave 7 financial data exceptions

The amounts and identifiers below are from the previous local financial audit and the Wave 7 handover. The Wave 7 PostgreSQL regression used synthetic data and exercised the relevant guards. Current production values and the historical affected population have not been revalidated. No financial records were changed.

| Exception | Previously reported finding | Evidence and guard | Approval and reconciliation |
|---|---|---|---|
| FIN-01 · Voucher `2bf6a097-02f8-4ec9-a2a8-b68890acec0a`, lead `95fc7768-5c04-4211-9ce5-1e33341d8033` and invoice `INV-2026-06-0015` | Booking and approved customer payments ₹4,82,000, generated invoice ₹9,64,000 and incorrect displayed balance ₹4,82,000. The local audit calculated duplicate vendor cost of ₹8,79,000 and Booking Profit of −₹3,97,000. | Voucher and invoice guards block unsafe duplicate-parent writes, preview, download or regeneration. Synthetic tests allow legitimate multiple vendors and preserve original invoice versions. Concurrent historical saves were suspected. Their role was unproven. | Owner and Accounts approval required. Compare accepted booking snapshot, voucher parent/child rows, vendor invoices and payments, and invoice versions. The previous handover proposed ₹4,39,500 vendor cost and ₹42,500 Booking Profit. Both figures require reconciliation and approval. |
| FIN-02 · Four orphan vendor payments | Prior local audit total ₹36,000. One receipt was available locally and three were unavailable. Individual IDs and ownership are pending. | Payment and vendor financial-history protections passed on synthetic records. The orphan list was unavailable for current record-level reconciliation. | Owner and Accounts approval required. Obtain the read-only exception export with payment IDs and source proofs. Match against approved vendor and voucher statements and preserve original audit history. |
| FIN-03 · Other historical voucher differences | Prior audit reported additional booking-versus-voucher differences. Record count, identifiers, amounts and causes were unavailable in the Wave 7 handover. | Duplicate protection and separate customer/vendor totals exercised in isolation. Discounts, refunds, completed rides, and vendor-only extras can affect comparisons. | Owner and Accounts approval required. Build an exception list with the booking snapshot, invoice version, vendor liabilities, discounts and refunds. Classify each difference before any correction. |
| FIN-04 · Orphan vendor refund | The Wave 4 handover recorded an orphan vendor refund of ₹0. The record ID was unavailable. | Vendor refund and payment history protections passed in synthetic workflow tests. | Owner and Accounts approval required before any reconciliation write. Verify the parent liability and original refund history with an authorized read-only export. |

## Reconciliation workflow

1. Work from a separately authorized, read-only export with a recorded cutoff. Capture totals and row keys for booking, voucher, invoice versions, vendor liabilities, customer payments and refunds.
2. Compare chargeable customer amount and adjusted vendor cost separately from cash collections and the fee-adjusted Sales Target and Incentive basis.
3. Record the reason, affected records and proposed correction for each exception. Include statutory invoice treatment where Finance requires it.
4. Obtain Owner and Accounts approval before any mutation. Use the established correction and invoice-version workflows, preserve original artifacts and source payment/refund history, and record the approved amounts and approvers.
5. Rerun the ledger and report reconciliation on the reviewed set and retain the prior and resulting totals, artifact versions, hashes and audit references.

## Local verification

- [Voucher and vendor history tests](../../../tests/Feature/VoucherVendorHistorySafetyPostgresTest.php) cover the duplicate-parent guards, vendor rows and invoice route authorization.
- [Amount consistency tests](../../../tests/Feature/Wave4AmountConsistencyPostgresTest.php) exercise multiple vendors, vendor-only extras, pricing snapshots, invoice SHA256 integrity, and preserved history.
- [Financial protection tests](../../../tests/Feature/FinancialProtectionPostgresTest.php) exercise payment history, effective payments and reversal boundaries.
