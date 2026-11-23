# 03 · Business rules verification

Each rule lists the governing code, the evidence, and whether it matches the owner-confirmed policy. "Isolated PG" means the marked QA database `accretion_wave1_qa` with role `accretion_wave1_qa_role`, every test rolled back.

## Financial rules (owner-confirmed)

| Rule | Governing code | Evidence | Result |
|---|---|---|---|
| Sales Target uses the existing fee-deducted amount | `SalesAmountCalculator::targetAchievementAmount()` → `salesAmountForFollowup()` ([SalesAmountCalculator.php:72-84](../../../app/Services/SalesAmountCalculator.php#L72-L84)); used by `SalesAchievementService` (Target, Sales/Manager dashboards, notifications, KPI exports, Owner Sales by Product) | Fee formula (`detailTotalsAfterFees`, `currentMasterTotalsAfterFees`) has no diff against baseline. Trace: 33,000 booking with 10% fees and 1,000 refund → 28,700 | **PRESERVED** |
| Incentive basis uses the same fee-deducted amount; payout rules unchanged | `TargetIncentiveService::ledgerForPeriod()` ([:143](../../../app/Services/TargetIncentiveService.php#L143)); `calculate()` multipliers unchanged | Trace: ledger 28,700 = target 28,700 | **PRESERVED** |
| First approved positive payment sets the cohort month; later installments do not recount | `SalesBookingCohortService::leadIdsForPeriod()` — `MIN(paid_date)`, `paid_amount > 0`, raw table so reversals keep the month (unchanged from baseline) | Trace: October row present, November absent. `KPIReport*Export` used to count any installment month at baseline (59 local leads paid across months); now count-once | **PRESERVED + one baseline defect fixed** |
| Booking Profit = final chargeable customer amount − final adjusted vendor cost; no sales fees; independent of installments | `ProfitLossSummaryService::forFollowup()` — `bookingProfit = chargeableRevenue - vendorCost` (formula identical at baseline) | Trace: chargeable 32,000 − vendor 30,000 = 2,000 regardless of 16,500 + 16,500 timing; vendor cost from two vendors summed once | **PRESERVED** |
| Cancellation settlement: final charge is not reduced by the refund again | `forFollowup()` uses `customer_refund_settlements.cancellation_amount` | `Wave4AmountConsistencyPostgresTest` (3,000 charge; refund 7,000 kept as separate cash metric) | **PASS** (owner decision 2) |
| Cancelled without settlement → pending review, no fabricated charge | `cancellation_review_pending` flag | Wave 4 tests; Owner card shows the count | **PASS** |
| Original pricing snapshots and payment history preserved | `LeadFollowup::latestPricingSnapshot()`; reversal triggers; voucher history guard | `FinancialProtectionPostgresTest` 26/26; `VoucherVendorHistorySafetyPostgresTest` 10/10 | **PASS** |
| Explicit ₹0 booking | `grossTotalForFollowup()` trusts `pricing_revision !== null` | Baseline used `service_amount − discount` when total was 0. Local DB has 0 such rows | **Semantic change, no current data impact** (Owner to confirm) |

## Sales workflow rules

| Rule | Evidence | Result |
|---|---|---|
| Initiated → Active on assignment; payment status preserved on later activity | `statusForIncomingActivity()` | Works as coded; **Initiated for unassigned automated leads is unsigned-off** (6 failing legacy tests: Instagram, email after hours, IVR after hours, NA repair, two WhatCRM queued) |
| 10/11 only after approved payment (T-088) | `allowedSalesStatuses()` lines 137-145 | **NOT MET** — offered to unpaid leads |
| After approved payment Sales cannot pick Active/Cancelled | `allowedSalesStatuses()` lines 128-135; `assertManualTransition()` | PASS (code) |
| Completed ride is terminal | `assertManualTransition()`; voucher ride-detail lock | PASS (`Wave2LeadStatusPostgresAcceptanceTest`, voucher tests) |
| Today's Follow-up hides closed statuses | `LeadFollowup::hiddenFromTodayFollowups()` saving hook | Not re-tested in this audit |

## Operations rules

| Rule | Evidence | Result |
|---|---|---|
| Paid bookings stay visible after 10/11 activity | `RideController::rideStatus()` business-status default; `LeadRide::scopeWhereLeadNotCancelled()` | PASS (`PaidBookingVisibilityPostgresTest` 11/11) |
| Operations eligibility | `OperationsLeadEligibilityService` (ignores 10/11) | Status 8 (Approved) is not eligible — **business decision open** |
| Paid booking with a later rejected payment (latest 9) | Ride Status default | Still hidden — **business decision open** |
| Voucher: same item + same vendor blocked; split across vendors allowed | `VoucherController` validator after-hook | PASS |
| Voucher with duplicate historical parents cannot be saved or invoiced | `LeadVendorPayment::duplicateParentVendorIds()`; voucher guard; invoice guard on generate/regenerate/GST/PDF/download/preview | PASS (code + tests) |

## Owner / administration rules

| Rule | Evidence | Result |
|---|---|---|
| Owner has full Super Admin rights (T-050) | `UserType::authorizationRole()` maps Owner → Super Admin; `RoleMiddleware` accepts the mapped role; `OwnerReadOnly` deleted | Code PASS; interactive walkthrough NOT RUN |
| Shared financial-integrity protections apply to Owner too | Reversal service allows Super Admin and Owner; deletion guards are database triggers (role-independent) | PASS (code) |
| Owner Dashboard Booking Profit and "Commision earned" | Two different metrics: chargeable − vendor vs min(cash, chargeable) − vendor | PASS |

## WhatsApp rules

| Rule | Evidence | Result |
|---|---|---|
| Sales and Operations accounts, credentials, conversations separate | `config/operations_whatcrm.php`, channel column, `OperationsConversationAddress` | Code PASS; live provider NOT VERIFIED |
| Sales integration not modified for standardisation | Sales free-text now window-guarded | **FAIL against instruction** — see 08 WA-01 |
| Request-ID retries / exactly-once for Operations | `OperationsReplyAttempts`; Codex worker probe | Not re-run in this audit |

## HR

Attendance API (`N8nAttendanceController`) and HR dashboard changes were not re-verified in this audit beyond the full suite (green). Codex marks HR "PARTIAL · PENDING MANUAL QA".

## Limitations

- Real production payouts, live provider behaviour and production data were not examined.
- Rules marked "code" were checked by reading the source, not by an end-to-end UI run.
