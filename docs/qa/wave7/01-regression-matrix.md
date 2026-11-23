# Wave 7 regression matrix

**C. BLOCKED — CRITICAL ISSUES REMAIN.** Core isolated evidence and remaining release gates are recorded below. Production release acceptance requires the [production readiness gates](04-production-release-readiness.md).

## Candidate and isolation

The recorded baseline, local HEAD, local tracking ref and live GitHub main all resolved to `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9`. The initial short status contained 153 modified tracked paths, one deleted tracked path, and 29 untracked entries. The tracked baseline diff covered 154 paths. The scope included financial models and history protections, status/role authorization and queues, invoices, voucher and reports, dashboards and attendance, and WhatsApp services and deployment. No candidate changes were staged, committed, pushed, or deployed.

PostgreSQL acceptance used the marked local QA database and restricted QA role, synthetic data and mocked providers. The migrated-chain and Sales-adapter probes used disposable schemas. Default PHP tests used in-memory SQLite fixtures with an isolated QA bootstrap where the test class accepts it. Browser tests used headless Chrome, the same QA database or exported QA responses, and blocked browser writes and provider calls. Direct HTTP authorization and save behavior were exercised through separate feature tests.

## Module evidence

| Module / requirement | Classification | Evidence and remaining work |
|---|---|---|
| Financial deletion, customer reversals and payment approval | VERIFIED WORKING in PostgreSQL | `FinancialProtectionPostgresTest` exercises shared guards, approval history, reversal authorization and concurrency. Historical data approval remains separate. |
| Lead status 10/11, Ride Status, Upcoming Rides and calendar | VERIFIED WORKING in PostgreSQL | `PaidBookingVisibilityPostgresTest` and `Wave2LeadStatusPostgresAcceptanceTest` exercise later workflow-only activity, approved partial/full payments, rejected attempts, cancellation and completed rides. Activity-based filters retain their existing semantics. |
| Operations case, refund and follow-up queues | VERIFIED WORKING for tested cases | `Wave1QueuePostgresAcceptanceTest` and `Wave2PostgresAcceptanceTest` exercise role scope, dates, payment and refund status, and exact queue filters. Live counts and reported screen discrepancies require matched dates and records. |
| Pricing, vouchers, invoice history and SHA256 | VERIFIED WORKING in PostgreSQL | `Wave4AmountConsistencyPostgresTest` and `VoucherVendorHistorySafetyPostgresTest` exercise original/revised amounts, duplicate-parent denial, legitimate multi-vendor service, vendor-only extras, vendor history, and immutable invoice PDF versions. See the historical exceptions register for the recorded data defects. |
| Sales Target and Incentive | VERIFIED WORKING in PostgreSQL | `Wave4AmountConsistencyPostgresTest` and `Wave2PostgresAcceptanceTest` check the fee-adjusted basis, approved positive first installment, original reporting month, eligibility and count-once. Real payout totals were outside the synthetic audit. |
| Booking Profit and P&L | VERIFIED WORKING for synthetic matrix | Fee-adjusted achievement and actual collections are distinct from chargeable revenue less adjusted vendor cost. The report tests include later payments, refunds, discounts, cancellations and multiple vendors. Owner and Accounts production figures await reconciliation. |
| Owner identity, management and staff | VERIFIED WORKING for tested roles/routes | `OwnerPermissionsPostgresTest` tests staff forms and writes, ordinary role management and privileged-account restrictions, and the Owner dashboard. Other role scopes are exercised in direct route tests. |
| Sales WhatsApp | PARTIAL · EXTERNAL VERIFICATION REQUIRED | Exact three-field receive, assignment visibility, approved-window sends and channel permissions pass in isolated PostgreSQL. The local Sales window guard was absent at baseline and remains enabled. Live WhatCRM acceptance, actual account mapping, and legacy template fallback remain open. |
| Operations WhatsApp | VERIFIED WORKING in isolated QA · EXTERNAL VERIFICATION REQUIRED | Shared Manager/Executive, Owner and Super Admin access, correct international numbers, attribution, separate unread counts and windows, request-ID retries, stable-ID handling, and distinct ID-less receipts are covered. The two routes are `POST /api/whatcrm/messages` and `POST /api/operations/whatcrm/messages`. Neither an additional stable automation ID nor live Operations delivery callbacks were verified. |
| MSG91 | VERIFIED WORKING with mocks · EXTERNAL VERIFICATION REQUIRED | Sender/role authorization, approved-template binding and synchronization, bulk shape, campaign history, and authenticated delivery update were exercised. Provider/account production configuration remains a release gate. |
| HR, attendance and dashboards | PARTIAL · PENDING MANUAL QA | PostgreSQL covers corrections, period and team scoping; role-specific dashboard counts and visual details need Owner review with representative data. |
| Release workflow | CONFIRMED DEFECT · PRODUCTION CONFIGURATION REQUIRED | Existing automation starts the Compose stack before applying migrations. The real Compose file, verified backup/restore and safe release switching remain open. |

## Priority regression diagnosis

| Previous failure | Classification and action |
|---|---|
| `Wave2PostgresAcceptanceTest::test_first_extra_service_selection_saves_without_creating_a_quote_or_payment` | TEST FIXTURE DEFECT. Draft selection passed. The later actual payment post returned 422 because its fixture omitted per-row Final Amount and the request's Original Total. The corrected fixture supplies both while preserving amount and audit assertions. |
| `LeadWorkspaceExtraServiceFallbackTest` | TEST FIXTURE DEFECT. The assertion expected direct dataset access. The active code uses optional chaining when there may be no selected option. |
| Two Owner cases in `test_existing_product_service_edit_permissions` | TEST FIXTURE DEFECT. The inherited fixture still asserted 403 for Owner where Wave 5 granted equivalent management powers. Retained verification of existing payment/follow-up snapshots, role constraints and unchanged unrelated fields. |
| Three `InvoiceCancelledAndAdjustedExportsTest` cases | TEST FIXTURE DEFECT / PostgreSQL compatibility. The original fixture omitted the version migration and the Operations-case schema. SQLite exercises GST editing and the payment guard. Successful blank-GST generation, idempotent duplicate generation and transaction balance now run through the real PostgreSQL invoice test, which passed with 18 assertions. |
| Four legacy Sales outbound text/media cases | TEST FIXTURE DEFECT. The positive fixtures lacked a recent customer reply. The corrected tests seed an open Sales window and retain original provider-payload and storage assertions. |
| Legacy visibility read test | TEST FIXTURE DEFECT. The adapted PostgreSQL table omitted the message direction read by the unread-update query. The fixture now includes it. |
| Legacy Operations expired-window test | TEST FIXTURE DEFECT. The request lacked the required UUID and the fixture lacked the attempt table. The revised fixture exercises the expired window with a valid request. |
| Ten Sales inbound compatibility runs | TEST FIXTURE DEFECT / PostgreSQL compatibility. Nine aborted transactions and one wrapped-payload 500 traced to missing schema in the SQLite-derived PostgreSQL fixture. Adding the actual Review, Lead AI Scoring settings, and KPI Outreach migrations resolved all ten without changing Sales production code. |
| Additional Sales handoff, AI inbox and booking-confirmation checks | TEST FIXTURE DEFECT. The broad QA runner initially discarded earlier URL-specific response fakes when it registered a later wildcard. After correcting mock registration, the legacy tests still needed the payment-audit and channel schemas and a recent inbound message for the plain-text check. Targeted follow-up recovered booking confirmation and the affected template, queue and AI inbox checks. |
| Two queued, unassigned WhatCRM leads in `WhatsAppLeadServiceTest` | REQUIREMENT CONFLICT. The baseline source follow-up always recorded Active. The local centralized rule records Initiated for unassigned unpaid leads, and the two legacy tests still expect Active. Current documentation confirms Initiated for a new manual follow-up. The intended automatic-source behavior needs Owner confirmation before changing production behavior or the test expectation. |
| Existing follow-up due date on lead assignment | CONFIRMED DEFECT. The Wave 2 implementation skipped the baseline scheduling rule when the latest row was Active. Queue assignment retained a previous day's date, and a new manual assignment retained the generic source activity's five-minute delay. The fix reuses the original time check inside the existing eligible Active branch, preserving the protected business-status guard and the existing activity row. |

The initial Sales adapter's 16 non-passes were accounted for case by case.

- Active lead reuse, no-representative active lead, repeated customer message/follow-up, and incoming follow-up note all failed after a SQL error aborted the fixture transaction. Installing the Review table moved the failure to downstream follow-up callbacks with missing AI scoring and KPI outreach tables. These four passed after both migrations were included.
- No-active-lead AI prelead, minimal ID-less payload, pre-handoff salesperson assignment, duplicate unprocessed message, and four-second AI buffer each stopped after the missing Review table query aborted the PostgreSQL transaction. The wrapped-body API check returned 500 from the same fixture gap. All six passed after the migration-backed fixtures were applied.
- The positive text send, assignment metadata, image send, and video/audio/contact/location cases needed a recent inbound message on the intended Sales conversation. They passed while retaining the same expected payload fields, Sales sender and storage behavior.
- The visibility case omitted the message direction column used by mark-read. The expired Operations reply case omitted a request ID and the attempt table. Both passed after those fixture corrections.

## Scope of changes

Wave 7 corrected the Owner Dashboard manager attainment grid after Chrome reproduced document overflow at 1024, 768 and 375 px. The previous styling allocated 44 px to the amount cell while Wave 4's amount markup imposed a 145 px minimum. The grid now sizes the existing amount column within the card. This change is limited to [Owner dashboard CSS](../../../public/assets/admin/css/crm/dashboards/owner-dashboard.css) and [Owner dashboard markup](../../../resources/views/admin/pages/dashboards/owner-dashboard.blade.php).

Wave 7 also restored the due-date check in [LeadAssignmentFollowupService::syncForAssignment](../../../app/Services/LeadAssignmentFollowupService.php). The queue reproduction now has a companion regression for keeping a future, already assigned follow-up date and keeping the same activity row.

Fixture corrections are in `Wave2PostgresAcceptanceTest`, `InvoiceCancelledAndAdjustedExportsTest`, `LeadWorkspaceExtraServiceFallbackTest`, `WhatCrmMessageIngestionServiceTest`, `WhatCrmOutboundMessageServiceTest`, `WhatsAppConversationVisibilityServiceTest`, `WhatsAppInboxSendTest`, `WhatsAppLeadServiceTest`, `WhatsAppAiReplyServiceTest`, `BookingConfirmationEmailServiceTest`, `InstagramLeadApiTest`, `PhaseOneLeadSourceFlowTest`, and `LeadAllocationRequiresTodayPresenceTest`. The PostgreSQL assertion additions are in `Wave4AmountConsistencyPostgresTest`. The repeatable Chrome regression is [verify_owner_dashboard_viewports.cjs](../../../tests/Support/verify_owner_dashboard_viewports.cjs). It requires the marked QA server on loopback and Playwright. No Wave 7 changes to payment logic, Sales fees, Sales/Operations sender settings, migrations or the GitHub workflow.

## Automated runs

Counts are per run. The focused runs overlap with the broad runs.

| Environment and suite | Executed | Pass | Fail | Errors | Skipped | Assertions |
|---|---:|---:|---:|---:|---:|---:|
| PostgreSQL broad reproduction | 202 | 199 | 3 | 0 | 0 | 3,926 |
| PostgreSQL broad after Owner and quote fixture corrections | 202 | 202 | 0 | 0 | 0 | 3,952 |
| SQLite broad reproduction | 844 | 780 | 31 | 33 | 0 | 4,676 |
| SQLite broad after first round of fixture corrections | 844 | 786 | 25 | 33 | 0 | 4,693 |
| SQLite broad with Windows read access and revised fixtures, interim | 844 | 810 | 24 | 10 | 0 | 4,873 |
| SQLite broad with corrected provider mock and queue configuration, interim | 844 | 833 | 8 | 3 | 0 | 4,952 |
| SQLite broad after payment-audit fixtures, before scheduling fix | 844 | 836 | 8 | 0 | 0 | 4,967 |
| SQLite broad on final candidate | 845 | 839 | 6 | 0 | 0 | 4,972 |
| Earlier legacy Sales PostgreSQL adapter, Wave 6 | 37 | 21 | 6 | 10 | 0 | 192 |
| Wave 7 adapted Sales PostgreSQL interim run | 37 | 32 | 1 | 4 | 0 | 238 |
| Wave 7 adapted Sales PostgreSQL after fixture corrections | 37 | 37 | 0 | 0 | 0 | 285 |
| Final focused SQLite Sales, inbox, invoice, extra services and MSG91 | 84 | 84 | 0 | 0 | 0 | 468 |
| Final supplemental SQLite Sales handoff, AI inbox and booking confirmation | 39 | 37 | 2 | 0 | 0 | 232 |
| PostgreSQL invoice targeted follow-up | 1 | 1 | 0 | 0 | 0 | 18 |
| PostgreSQL scheduling impact, paid visibility and financial protections | 47 | 47 | 0 | 0 | 0 | 817 |
| SQLite scheduling reproduction and targeted regressions | 4 | 4 | 0 | 0 | 0 | 18 |
| Mocked MSG91 delivery callback | 1 | 1 | 0 | 0 | 0 | 10 |

Earlier broad SQLite runs exposed missing financial-audit and WhatsApp channel schema, fixture storage and phone metadata access under the Windows sandbox, and incomplete fake provider and queue setup. Subsequent runs used the guard with corrected mock registration, retained the in-memory database, and resolved those fixture and runner errors. The remaining assertion failures after the scheduling fix concern whether a newly queued, unpaid and unassigned Instagram, email, IVR, repaired NA, or WhatCRM lead should start with Initiated or Active. The tests expected Active and observed Initiated. That policy for automated sources has not been signed off.

| Remaining failure | Classification |
|---|---|
| `InstagramLeadApiTest::test_instagram_lead_api_accepts_array_payload_and_creates_queued_lead` | REQUIREMENT CONFLICT · initial queued status |
| `PhaseOneLeadSourceFlowTest::test_email_source_lead_after_720_pm_stays_queued_until_office_start` | REQUIREMENT CONFLICT · initial after-hours queued status |
| `PhaseOneLeadSourceFlowTest::test_ivr_source_lead_after_hours_defaults_active_status_and_ride_data` | REQUIREMENT CONFLICT · initial after-hours queued status |
| `RepairUnassignedNaLeadServiceTest::test_single_na_lead_is_activated_and_queued_when_empty_handler_is_not_present` | REQUIREMENT CONFLICT · repaired lead status without an assignee |
| `WhatsAppLeadServiceTest::test_unmapped_whatcrm_product_without_empty_mapping_stays_queued` | REQUIREMENT CONFLICT · initial unmapped queued status |
| `WhatsAppLeadServiceTest::test_queued_unmapped_whatcrm_product_later_assigns_to_empty_product_salesperson` | REQUIREMENT CONFLICT · assertion fails on initial queued status before the later assignment |

Two PostgreSQL worker probes passed. Concurrent requests with the same ID reached the fake provider once, and a second employee could send an independent reply to the same chat before the first provider response completed. In the unread race, inbound waited for the mark-read update and the new receipt remained unread.

## Browser coverage

Chrome issued authenticated GET requests for synthetic records at 1440, 1024, 768 and 375 px and checked document overflow. Owner Dashboard passed at all four widths after the correction. Manage Staff passed at all four widths on repeat and its edit drawer was opened and checked for overflow. Leads, Sales Dashboard, Operations Dashboard, Accounts Dashboard, Payment Review, Ride Status, Voucher Form, Invoice History, Invoice Preview and both WhatsApp inbox screens passed the page-layout checks at all four widths. Add Follow-up passed with the authorized Super Admin fixture. A Sales Executive received 403 for the selected fixture lead that was outside that role's access. The independent mocked Operations inbox browser run exercised both roles, attribution, composer behavior and request-ID reuse.

Full interactive walkthroughs, per-theme coverage, live provider browser tests and production data reconciliation remain PENDING MANUAL QA or EXTERNAL VERIFICATION REQUIRED. A layout pass covers render and page overflow, with the explicit interaction checks above.

## Static and build

- **PASS** · PHP syntax on 152 changed/new PHP files, Node syntax on three changed/new JS files and the targeted Chrome script. Blade view compilation, isolated route caching, workflow YAML parsing, deployment-shell syntax, and a mock migration-failure test passed.
- **PASS with warning** · `composer validate --no-check-publish --no-interaction` accepted the manifest and flagged an exact DomPDF version.
- **FAIL (existing)** · `git diff --check` reports 27 trailing-whitespace findings already present at the start of Wave 7.
- **NOT RUN** · Docker image build, actual Compose startup, nginx runtime validation, production scheduler and worker smoke tests, production backup/restore and live provider acceptance.
