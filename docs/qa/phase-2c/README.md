# Phase 2C local financial safety verification

**Release verdict: BLOCKED — DEPLOYMENT NOT APPROVED.**

## Starting state

On 23 November 2026, local `HEAD`, `refs/heads/main`, `refs/remotes/origin/main`, and the live GitHub `refs/heads/main` all resolved to `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9`. Live verification used read-only `git ls-remote`. The checkout started with 169 modified tracked files, one deleted tracked file, 75 untracked files, and zero staged files. The [starting status](starting-git-status.txt) records all paths. Existing changes were kept in the same checkout.

The Phase 2B [completed regression report](../phase-2b/07-regression-results.md#2a-post-fix-result) records post-redaction results of 1,083 test cases each: SQLite 863 passed and 220 skipped with 25,331 assertions in 2:48, and isolated PostgreSQL 1,083 passed with 29,455 assertions in 4:48. Both reported zero failures and errors. These are prior-run figures.

## FIN-PAY and remaining payable

**IMPLEMENTED AND TESTED.** The payment endpoint locks the voucher's lead first, then its parent liabilities in ID order. The selected parent is read again after locking. The existing voucher duplicate detector scopes the hold to the selected vendor on that voucher. The request receives HTTP 423 and `DUPLICATE_VENDOR_LIABILITY` before a payment, receipt, audit write, or notification. Other vendors can be paid and distinct parents can receive installments.

Remaining payable uses the existing adjusted vendor payable (latest cancellation assessment, otherwise agreed vendor cost) less net cash retained (processed vendor payments less amounts recorded as received from the vendor, floored at zero). The processed payment statuses are the existing amount-freeze statuses 1 and 2. Other payment attempts consume no payable. Refund approval is tracked separately from recorded refund receipts under the existing workflow. Request and balance are rounded to two decimals. Excess payment receives HTTP 422 and `VENDOR_PAYMENT_EXCEEDS_BALANCE`, with a `paid_amount` field error. The amount-edit route takes the same locks before applying its existing payment/refund freeze checks.

The original proposed test run on unpatched isolated PostgreSQL returned 3 failures and 2 passes with 18 assertions in 1.964 s. Each failed duplicate case returned HTTP 200 instead of 423. In the expanded pre-fix run the one-paisa excess returned HTTP 200. The fixed tests exercise both duplicate parent IDs, existing payment history, partial payments, distinct vendors, authorization, cancellation-adjusted payable, a non-processed attempted payment, an exact-balance installment, and simultaneous requests.

## FIN-SET

**IMPLEMENTED AND TESTED.** Ride status and vendor settlement have separate endpoints. The vendor settlement endpoint requires an already-cancelled ride. It locks the lead, ride and voucher parents before checking the selected vendor. An ambiguous vendor receives HTTP 423, `DUPLICATE_VENDOR_LIABILITY`, and Financial Review Required in the response before any assessment, receipt, audit event, or notification. The 423 is the review signal for this workflow. The existing cancellation state and the independent customer refund flow are preserved. The same guard applies to both staged and legacy submissions through this endpoint.

The expanded pre-fix run showed HTTP 200 when submitting an assessment against an ambiguous vendor. The fixed tests compare the complete lead-scoped payment, parent, settlement, refund, follow-up and audit snapshots around blocked requests. They cover an unrelated vendor on the same voucher, multiple distinct vendors, Sales rejection, Operations access, repeated requests, and the existing pending vendor refund queue. Two simultaneous valid assessments of one parent retain one assessment row. Two simultaneous attempts against duplicate parents produce no settlement rows.

## BR-01

**IMPLEMENTED AND TESTED.** Ordinary Sales users need approved payment to submit Sales Follow-up or Close Follow-up on completed rides. Super Admin retains the same override. Paid completed rides retain statuses 10 and 11 for authorized users. Sales can still record a note with the existing Keep status action. The ride remains terminal.

The pre-fix Phase 1 regression exposed both statuses for a completed ride without approved payment. The tests now verify status availability, HTTP refusal for both actions, preservation of prior activity, and the note-only path. A separate Wave 2 test seeds a payment approval for its completed-booking fixture to exercise the paid case.

## Local regression

Expanded pre-fix PostgreSQL run: 10 cases, 4 passed, 6 failed, 0 errors, 0 skipped, 51 assertions, 5.104 s. Expected failures covered the three FIN-PAY duplicate cases, overpayment, ambiguous settlement, and BR-01.

Post-fix targeted PostgreSQL run: 28 passed, 0 failed, 0 errors, 0 skipped, 294 assertions, 25.553 s. Four concurrency cases ran authenticated HTTP requests in separate PHP processes against disposable PostgreSQL schemas. Each pair demonstrably waited at the database lock. The observed HTTP statuses were 200/422 for two installments competing for balance, 423/423 for duplicate-parent payment, 200/200 for a repeat assessment on one vendor, and 423/423 for duplicate-parent settlement.

Full-suite results are recorded in [regression results](regression-results.md). See the [changed-file register](changed-files.md) and [release blockers and historical exceptions](release-blockers.md).

## Existing safeguards

**VERIFIED EXISTING.** The current Phase 1 service and test code retains incoming enquiry activation, Initiated for manual creation without qualifying activity, legitimate reopening, terminal Ride Completed, approved-payment workflow, and visibility after a rejected later installment. The repository retains WhatCRM credential redaction, distinct Sales and Operations integration paths, the Docker allowlist, encrypted backup protection and manifest verification, financial-history safeguards, and voucher and invoice duplicate-parent guards. The fee-deducted Sales Target/Incentive and booking cohort code and the Booking Profit formula are outside the Phase 2C writes. The local testing harness uses synthetic fixtures and disables outbound HTTP.
