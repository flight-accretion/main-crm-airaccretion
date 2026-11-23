# 04 · Cross-module consistency

Principle: different metrics may differ; **the same metric must agree on every screen and export that shows it.**

## Trace scenario (isolated PG, rolled back)

One synthetic booking driven through the real voucher save endpoint and read back from each module:

- Service "Wave One Invoice QA": original 30,000, discount 2,000 → final 28,000; extra service 5,000 → **booking 33,000**. Both rows carry a 10% fee.
- Voucher: service split between Vendor A (customer 28,000 / vendor 20,000) and Vendor B (customer 0 / vendor 6,000); extra on Vendor A (customer 5,000 / vendor 4,000).
- Approved payments: 16,500 on 2026-10-10 and 16,500 on 2026-11-05. Approved customer refund 1,000.

The script was a temporary audit test (not added to the repository). Output:

| Metric | Surface | Value | Agrees? |
|---|---|---:|---|
| Booking amount (before refund) | Pricing snapshot / Invoice total / Sales Report row | 33,000 / 33,000 / 33,000 | Yes |
| Chargeable after refund | P&L service / P&L report row | 32,000 / 32,000 | Yes |
| Approved cash | Effective payments / P&L service / Invoice received | 33,000 / 33,000 / 33,000 | Yes |
| Customer balance | Invoice | 0 | Yes (Payment Review lists only pending payments, so a fully paid booking is correctly absent) |
| Vendor cost | P&L service / voucher parents / P&L report row | 30,000 / 30,000 / 30,000 | Yes |
| Booking Profit | P&L service / P&L report row / Invoice view | 2,000 / 2,000 / 2,000 | Yes |
| Fee-adjusted sale (Oct cohort) | Target achievement / Incentive ledger / Sales Report row / KPI export | 28,700 each | Yes |
| Fee-adjusted sale (Nov) | Target achievement | not counted | Yes (count-once) |
| Period Booking Profit (Oct) | Owner Dashboard / `ProfitLossSummaryService::forPeriod` | equal | Yes |

28,700 = 33,000 × 0.9 − 1,000. Booking Profit has no fee deduction.

## Coverage of the requested scenarios

| Scenario | Evidence | Status |
|---|---|---|
| Full / partial payment, cross-month installments | Trace; `Wave4AmountConsistencyPostgresTest` | PASS |
| Discounts, extra services | Trace | PASS |
| Multi-vendor service, vendor-only extras | Trace; Wave 4 tests | PASS |
| Vendor payments and status after correction | `VoucherVendorHistorySafetyPostgresTest`; concurrent harness (previous round) | PASS |
| Customer refunds | Trace (approved refund reduces chargeable and fee-adjusted sale) | PASS |
| Vendor refunds / cancellation settlements | Wave 4 tests | PASS |
| Payment reversals | `FinancialProtectionPostgresTest`; `PaidBookingVisibilityPostgresTest` | PASS |
| Reschedules, completed rides | Wave 2 / visibility tests | PASS |
| Price corrections | Wave 4 revision tests (amount updates, cohort month kept) | PASS |
| Invoice V1/V2 | Wave 4 version test (V1 row and SHA unchanged after V2) | PASS |

## Propagation and intentional snapshots

- Live-computed and propagate automatically: P&L, Owner Dashboard, Target/Incentive, Sales Report, KPI exports, Payment Review, invoice **list and live PDF for the 527 invoices without a saved version**.
- Intentionally frozen: saved invoice PDF versions (only 2 invoices in the local copy have one), approved payment rows, reversal rows, original follow-up pricing rows.
- Consequence: any data change on a legacy voucher changes its live invoice PDF immediately. That is why the duplicate-parent invoice guard matters (see [05](05-data-integrity-and-migrations.md)).

## Known inconsistencies in real (local copy) data

These are data problems, not formula problems:

| Record | Problem |
|---|---|
| Voucher `2bf6a097…` / `INV-2026-06-0015` | Invoice and vendor cost doubled by duplicate parents; Booking Profit −3,97,000 instead of about +42,500 |
| 10 vouchers (e.g. `a79fa939`, `23d1bd07`, `be146eb6`) | Voucher customer total differs from booking snapshot; some finalized invoices show a balance on fully paid bookings |

## Limitations

- One synthetic booking; not a population-wide reconciliation of production data.
- Screen values were read through controllers/view data, not from rendered UI.
