# 01 · Baseline versus local working tree

**Release verdict for the whole audit: BLOCKED — CONFIRMED RISKS REMAIN.** See [08-prioritized-defects.md](08-prioritized-defects.md).

Audit date: 2026-11-23. Independent auditor: Claude Code. No code, database, Sheet or Git state was changed. This report and its siblings are the only files written.

## 1. Repository identity

| Item | Value | How verified |
|---|---|---|
| Baseline commit | `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9` (2026-11-17 15:45 +0530, "code") | `git log -1` |
| Local `HEAD` | `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9` | `git rev-parse HEAD` |
| Local branches | `main` only | `git branch -a` |
| Local `origin/main` | `15eda77a` | `git for-each-ref refs/remotes` |
| Live GitHub `refs/heads/main` | `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9` | `git ls-remote origin refs/heads/main` (read-only) |
| Production release SHA | **NOT VERIFIED** — no production access in this audit | — |
| Working tree | 160 modified, 1 deleted, 31 untracked entries (193 paths incl. nested); tracked diff 161 files, +6,814 / −2,209 | `git status --short`, `git diff --stat` |

All Waves 1–7 work is uncommitted on top of the baseline. Nothing was staged, reset or overwritten.

## 2. How each file was classified

- **KEEP** — behaviour reviewed in code by this audit and/or covered by a passing isolated test with a demonstrated defect or approved requirement behind it.
- **KEEP (test evidence only)** — not line-reviewed in this audit. The full suite is green apart from the six known conflicts; no contrary evidence found. These are not "verified correct", only "no defect found".
- **INVESTIGATE** — behaviour change against baseline that needs an Owner decision or external confirmation before release.
- **REVISE** — confirmed defect or unmet requirement; minimal fix recommended in [08](08-prioritized-defects.md).
- **REVERT RECOMMENDED** — none. No change was found whose removal is safer than a targeted revision.

Totals: 3 REVISE, 8 INVESTIGATE, the rest KEEP (126 of them on test evidence only).

## 3. Changes that alter baseline behaviour (most important)

| Area | Baseline | Local | Verdict |
|---|---|---|---|
| Sales WhatsApp free-text send | No customer-window check (`git show 15eda77a:app/Services/WhatCrmOutboundMessageService.php` has no window code) | Every Sales free-text send is refused with `CUSTOMER_WINDOW_CLOSED` unless the customer wrote within 24 h ([WhatCrmOutboundMessageService.php:269-284](../../../app/Services/WhatCrmOutboundMessageService.php#L269-L284)). Legacy tests were changed to seed a recent customer message (`openCustomerWindow()` in `tests/Unit/WhatCrmOutboundMessageServiceTest.php`, `WhatsAppInboxSendTest.php`). | **INVESTIGATE** — contradicts "do not modify working Sales WhatsApp". Templates (booking confirmation, assignment, review request) are unaffected. |
| Automated lead intake status | Source follow-ups always wrote Active (`'status' => 1`) | `LeadStatusTransitionService::statusForIncomingActivity()` ([:87-124](../../../app/Services/LeadStatusTransitionService.php#L87-L124)): Initiated if unassigned and unpaid, Active if assigned, Sales Follow-up if paid | **INVESTIGATE** — protects payment status (good) but the Initiated default for automated sources is unsigned-off; 6 tests fail on it |
| Owner permissions | `OwnerReadOnly` middleware blocked Owner writes | Middleware deleted; `UserType::authorizationRole()` maps Owner to Super Admin ([UserType.php:66-69](../../../app/Models/UserType.php#L66-L69)) | **KEEP** — matches T-050 acceptance |
| Ride Status / visibility | Latest follow-up 1–8 only; 10/11 hid paid bookings | Business status (ignores 10/11) | **KEEP** — confirmed defect fixed |
| Voucher save | Rebuilt vendor rows, reset paid status, dropped vendor-only extras, no lock | Lead lock, duplicate-parent rejection, history and status preserved | **KEEP** — reproduced defects fixed |
| Sales target fee basis | `salesAmountForFollowup()` (fees deducted) | Same function via `SalesAchievementService`; fee formula untouched | **KEEP** — preserved |
| Deploy workflow | Compose up, then migrate | Same order plus asset extraction changes | **REVISE** — release blocker |

## 4. Legacy tests whose fixtures were edited

Edits to old tests can hide behaviour changes, so they are listed explicitly. Most are schema/fixture catch-ups for new tables. Two groups change what the test proves:

- **Sales WhatsApp outbound** (`WhatCrmOutboundMessageServiceTest`, `WhatsAppInboxSendTest`, `WhatsAppAiReplyServiceTest`, `WhatCrmMessageIngestionServiceTest`): positive sends now need a seeded recent customer message. Baseline behaviour (send without a recent message) is no longer tested as allowed.
- **Owner permissions** (`Wave2PostgresAcceptanceTest::test_existing_product_service_edit_permissions`): Owner expectation changed from 403 to allowed, consistent with T-050.

Other modified legacy tests: `PaymentReviewPaginationTest`, `WhatsAppInboxDesignTest`, `OwnerDashboardTest` (T-048 spelling), `Wave1QueuePostgresAcceptanceTest`, `Wave2LeadStatusPostgresAcceptanceTest`, `Wave2Msg91TemplatesPostgresAcceptanceTest`, `BookingConfirmationEmailServiceTest`, `InstagramLeadApiTest`, `InvoiceCancelledAndAdjustedExportsTest`, `LeadAllocationRequiresTodayPresenceTest`, `LeadWorkspaceExtraServiceFallbackTest`, `PhaseOneLeadSourceFlowTest`, `SalesReportLatestPaymentStateTest`, `WhatsAppConversationVisibilityServiceTest`, `WhatsAppLeadServiceTest`, plus QA bootstrap/server support.

## 5. Per-file inventory

Generated from `git diff --numstat HEAD` and `git status --short`. Untracked directories (`docs/qa/wave7/`, `tests/Feature/WhatsApp/`) appear as one entry each.

| # | File | Status | +/- | Area | Verdict | Evidence / note |
|---:|---|---|---|---|---|---|
| 1 | `.github/workflows/deploy.yml` | Modified | +13 / -4 | Other | REVISE | Deploy order is a release blocker: assets removed (line 74), Compose recreated (83), sleep 8 (84), migrate after traffic (85). No backup gate, health gate or rollback. |
| 2 | `app/Exports/KPIReportExport.php` | Modified | +5 / -55 | Reports / exports | KEEP | Achieved now count-once (baseline counted any installment month). |
| 3 | `app/Exports/KPIReportIndividualExport.php` | Modified | +5 / -32 | Reports / exports | KEEP | Same count-once fix. |
| 4 | `app/Exports/PaymentReportExport.php` | Modified | +51 / -2 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 5 | `app/Exports/ProfitLossReportExport.php` | Modified | +5 / -1 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 6 | `app/Exports/RideStatusExport.php` | Modified | +12 / -13 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 7 | `app/Exports/SalesReportExport.php` | Modified | +17 / -4 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 8 | `app/Http/Controllers/AiAgentController.php` | Modified | +1 / -3 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 9 | `app/Http/Controllers/AiModelProfileController.php` | Modified | +2 / -4 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 10 | `app/Http/Controllers/Api/N8nAttendanceController.php` | Modified | +13 / -15 | HR / attendance | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 11 | `app/Http/Controllers/Api/WhatCrmSendMessageController.php` | Modified | +10 / -4 | WhatsApp / MSG91 | INVESTIGATE | Sales send API now returns CUSTOMER_WINDOW_CLOSED (422) when the window is closed. |
| 12 | `app/Http/Controllers/AttendanceCalendarController.php` | Modified | +1 / -1 | HR / attendance | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 13 | `app/Http/Controllers/AttendanceSettingsController.php` | Modified | +1 / -1 | HR / attendance | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 14 | `app/Http/Controllers/BookingEmailTemplateController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 15 | `app/Http/Controllers/ClientController.php` | Modified | +294 / -64 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 16 | `app/Http/Controllers/CustomerRefundTwoStepController.php` | Modified | +2 / -2 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 17 | `app/Http/Controllers/DashboardController.php` | Modified | +14 / -95 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 18 | `app/Http/Controllers/ExceptionalController.php` | Modified | +13 / -3 | Other | KEEP | Reversed payments no longer fall back to raw received_amount sum. |
| 19 | `app/Http/Controllers/ExtraServiceController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 20 | `app/Http/Controllers/FollowupFileController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 21 | `app/Http/Controllers/HistoricPerformanceController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 22 | `app/Http/Controllers/Hr/OperationsManualKpiController.php` | Modified | +1 / -1 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 23 | `app/Http/Controllers/InvoiceController.php` | Modified | +687 / -173 | Invoices | KEEP | Invoice versions + SHA256, snapshot fallback, duplicate-parent render guard on generate/regenerate/GST/PDF/download/preview (line 67). Invoice list still shows the doubled legacy total. |
| 24 | `app/Http/Controllers/KpiOutreachController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 25 | `app/Http/Controllers/LeadAiScoreController.php` | Modified | +1 / -3 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 26 | `app/Http/Controllers/LeadAllocationSettingController.php` | Modified | +1 / -1 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 27 | `app/Http/Controllers/LeadTrackingController.php` | Modified | +2 / -2 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 28 | `app/Http/Controllers/LeadTransferController.php` | Modified | +4 / -4 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 29 | `app/Http/Controllers/OperationsLeadAssignmentController.php` | Modified | +1 / -1 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 30 | `app/Http/Controllers/OperationsVendorFollowupController.php` | Modified | +1 / -1 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 31 | `app/Http/Controllers/PaymentReviewController.php` | Modified | +360 / -142 | Payments / refunds | KEEP | Locked, single-decision approve/reject verified with concurrent workers in Wave 1 audit. |
| 32 | `app/Http/Controllers/ProductController.php` | Modified | +2 / -2 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 33 | `app/Http/Controllers/RefundController.php` | Modified | +11 / -8 | Payments / refunds | KEEP | Received/default refund amount uses effective approved cash. |
| 34 | `app/Http/Controllers/ReportController.php` | Modified | +47 / -6 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 35 | `app/Http/Controllers/RescheduleAssessmentController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 36 | `app/Http/Controllers/RideController.php` | Modified | +95 / -48 | Operations / rides | KEEP | Ride Status default uses business status (10/11 fix) and reversal-aware payments. |
| 37 | `app/Http/Controllers/SalesExecutiveManagementController.php` | Modified | +3 / -3 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 38 | `app/Http/Controllers/SalesExecutiveNotificationController.php` | Modified | +3 / -64 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 39 | `app/Http/Controllers/ServiceController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 40 | `app/Http/Controllers/UpcomingFollowUpController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 41 | `app/Http/Controllers/UserController.php` | Modified | +3 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 42 | `app/Http/Controllers/UserTypeController.php` | Modified | +8 / -0 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 43 | `app/Http/Controllers/VendorController.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 44 | `app/Http/Controllers/VendorPaymentController.php` | Modified | +3 / -6 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 45 | `app/Http/Controllers/VoucherController.php` | Modified | +445 / -59 | Vouchers | KEEP | Wave 4 fixes verified: Lead lock, duplicate-parent rejection, same item+vendor rule, multi-vendor edit rows, vendor history/status preservation, vendor-only extras, completed-ride lock. |
| 46 | `app/Http/Controllers/WhatsAppAiAgentSettingController.php` | Modified | +1 / -3 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 47 | `app/Http/Controllers/WhatsAppInboxController.php` | Modified | +127 / -56 | WhatsApp / MSG91 | INVESTIGATE | Sales and Operations channel split, window and attribution. Sales inbox behaviour changed with the guard above. |
| 48 | `app/Http/Kernel.php` | Modified | +0 / -1 | Other | KEEP | Removes the OwnerReadOnly middleware registration (T-050). |
| 49 | `app/Http/Middleware/OwnerReadOnly.php` | Modified | +0 / -54 | Owner / permissions | KEEP | Deleted for T-050 (Owner full Superadmin rights). Kernel reference removed. Owner maps to Super Admin through UserType::authorizationRole(). |
| 50 | `app/Http/Middleware/RoleMiddleware.php` | Modified | +2 / -1 | Owner / permissions | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 51 | `app/Http/Requests/BulkLeadCancelRequest.php` | Modified | +1 / -1 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 52 | `app/Models/Invoice.php` | Modified | +6 / -0 | Invoices | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 53 | `app/Models/Lead.php` | Modified | +10 / -0 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 54 | `app/Models/LeadFollowup.php` | Modified | +34 / -0 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 55 | `app/Models/LeadPaymentDetail.php` | Modified | +7 / -7 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 56 | `app/Models/LeadRide.php` | Modified | +6 / -1 | Operations / rides | KEEP | Not-cancelled scope ignores 10/11 (cancelled ride no longer leaks into reminders/Upcoming). |
| 57 | `app/Models/LeadVendorPayment.php` | Modified | +8 / -0 | Payments / refunds | KEEP | duplicateParentVendorIds() shared by voucher and invoice guards. |
| 58 | `app/Models/PaymentAuditTrail.php` | Modified | +19 / -0 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 59 | `app/Models/Target.php` | Modified | +8 / -75 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 60 | `app/Models/User.php` | Modified | +8 / -3 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 61 | `app/Models/UserType.php` | Modified | +5 / -0 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 62 | `app/Models/WhatsAppContact.php` | Modified | +9 / -1 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 63 | `app/Models/WhatsAppConversation.php` | Modified | +1 / -0 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 64 | `app/Services/Accounts/AccountsHomeService.php` | Modified | +4 / -5 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 65 | `app/Services/ActiveLeadService.php` | Modified | +14 / -31 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 66 | `app/Services/Attendance/AttendanceCorrectionService.php` | Modified | +4 / -4 | HR / attendance | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 67 | `app/Services/Auth/UserManagementAuthorizationService.php` | Modified | +23 / -5 | Owner / permissions | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 68 | `app/Services/EmailLeadFollowupService.php` | Modified | +2 / -1 | Leads / follow-ups | INVESTIGATE | Same Initiated vs Active decision as above. |
| 69 | `app/Services/IvrFollowupService.php` | Modified | +2 / -1 | Other | INVESTIGATE | Same Initiated vs Active decision as above. |
| 70 | `app/Services/Kpi/KpiDataScopeService.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 71 | `app/Services/LeadAssignmentFollowupService.php` | Modified | +65 / -40 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 72 | `app/Services/LeadChat/LeadChatAccessService.php` | Modified | +0 / -10 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 73 | `app/Services/LeadSourceFollowupService.php` | Modified | +15 / -9 | Leads / follow-ups | INVESTIGATE | Automated source activity now uses statusForIncomingActivity() (Initiated for unassigned unpaid). Baseline always wrote Active. Six failing tests depend on this decision. |
| 74 | `app/Services/LeadStatusTransitionService.php` | Modified | +154 / -24 | Leads / follow-ups | REVISE | Business-status rules KEEP. Gap: allowedSalesStatuses() still offers 10/11 on unpaid leads (lines 137-145), so T-088 is not met. statusForIncomingActivity() needs Owner sign-off (Initiated vs Active). |
| 75 | `app/Services/LeadTransferService.php` | Modified | +2 / -5 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 76 | `app/Services/Operations/OperationsCallDashboardService.php` | Modified | +1 / -1 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 77 | `app/Services/Operations/OperationsHomeService.php` | Modified | +7 / -7 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 78 | `app/Services/Operations/OperationsLeadEligibilityService.php` | Modified | +40 / -7 | Operations / rides | KEEP | Eligibility ignores 10/11. Status 8 (Approved) still ineligible: business decision open. |
| 79 | `app/Services/Operations/RescheduleWindowService.php` | Modified | +1 / -1 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 80 | `app/Services/Owner/OwnerDashboardService.php` | Modified | +511 / -117 | Owner / permissions | KEEP | Booking Profit from forPeriod; Sales by Product fee-adjusted; reconciled with P&L in trace. |
| 81 | `app/Services/Reports/ProfitLossSummaryService.php` | Modified | +38 / -2 | Reports / exports | KEEP | Formula unchanged from baseline (chargeable - adjusted vendor cost). Adds settlement charge and pending-review flag. Cross-module trace reconciled. |
| 82 | `app/Services/Sales/SalesAchievementService.php` | Modified | +112 / -175 | Sales / targets | KEEP | Existed at baseline. Now the single fee-deducted target source; cohort unchanged. Trace: 28,700 = incentive = sales report = KPI. |
| 83 | `app/Services/Sales/SalesBookingCohortService.php` | Modified | +1 / -0 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 84 | `app/Services/SalesAmountCalculator.php` | Modified | +31 / -1 | Sales / targets | KEEP | Fee formula unchanged. targetAchievementAmount() wraps salesAmountForFollowup(). pricing_revision !== null changes explicit zero totals (0 local rows). |
| 85 | `app/Services/SalespersonPresenceService.php` | Modified | +1 / -1 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 86 | `app/Services/SidebarPendingCounts.php` | Modified | +7 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 87 | `app/Services/Skyrack/ExistingCrmLeadCancellation.php` | Modified | +1 / -1 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 88 | `app/Services/Skyrack/SkyrackLeadCancellationService.php` | Modified | +1 / -1 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 89 | `app/Services/TargetAccessService.php` | Modified | +3 / -3 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 90 | `app/Services/TargetIncentiveService.php` | Modified | +20 / -9 | Sales / targets | KEEP | Fee basis unchanged; pricing snapshot added before Wave 4. |
| 91 | `app/Services/WhatCrmMessageIngestionService.php` | Modified | +5 / -3 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 92 | `app/Services/WhatCrmOutboundMessageService.php` | Modified | +193 / -41 | WhatsApp / MSG91 | INVESTIGATE | Adds a 24-hour customer-service-window guard to every Sales free-text send (line 269). Baseline had no window check. Templates unaffected. Owner said not to change working Sales WhatsApp; confirm the WhatCRM account type really enforces a 24h window. |
| 93 | `app/Services/WhatsApp/Msg91/Msg91CampaignAccess.php` | Modified | +5 / -6 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 94 | `app/Services/WhatsApp/Msg91/Msg91TemplateDeletionService.php` | Modified | +1 / -1 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 95 | `app/Services/WhatsAppAiReplyService.php` | Modified | +12 / -4 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 96 | `app/Services/WhatsAppConversationVisibilityService.php` | Modified | +46 / -19 | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 97 | `app/Services/WhatsAppLeadFollowupService.php` | Modified | +2 / -4 | WhatsApp / MSG91 | INVESTIGATE | Same Initiated vs Active decision as above. Baseline wrote Active or Sales Follow-up after Close Follow-up. |
| 98 | `app/Support/LeadDetailAccess.php` | Modified | +1 / -1 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 99 | `app/Support/RefundApproval.php` | Modified | +1 / -1 | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 100 | `database/migrations/2025_06_24_123012_change_status_to_integer_in_vendors_table.php` | Modified | +17 / -0 | Migrations | KEEP | Historical migration edited to add a PostgreSQL branch (and a guarded rollback). Already applied on existing schemas; fresh installs only. |
| 101 | `database/migrations/2025_09_08_182000_make_lead_passengers_name_nullable.php` | Modified | +6 / -2 | Migrations | KEEP | Historical migration edited for PostgreSQL syntax. Already applied on existing schemas, so it does not rerun; affects fresh installs only. |
| 102 | `public/assets/admin/css/crm/dashboards/owner-dashboard.css` | Modified | +8 / -2 | Owner / permissions | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 103 | `public/assets/admin/css/crm/dashboards/sales-dashboard.css` | Modified | +170 / -1 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 104 | `public/assets/admin/js/crm/navigation.js` | Modified | +5 / -2 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 105 | `resources/views/admin/account/invoices/invoices-preview.blade.php` | Modified | +182 / -65 | Invoices | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 106 | `resources/views/admin/account/invoices/invoices.blade.php` | Modified | +183 / -0 | Invoices | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 107 | `resources/views/admin/account/invoices/queue.blade.php` | Modified | +40 / -1 | Invoices | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 108 | `resources/views/admin/account/payment-review/payment-review.blade.php` | Modified | +35 / -7 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 109 | `resources/views/admin/account/rides/ride-status.blade.php` | Modified | +35 / -23 | Operations / rides | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 110 | `resources/views/admin/layouts/header.blade.php` | Modified | +55 / -102 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 111 | `resources/views/admin/pages/attendance/corrections.blade.php` | Modified | +2 / -2 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 112 | `resources/views/admin/pages/attendance/import.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 113 | `resources/views/admin/pages/clients/index-client.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 114 | `resources/views/admin/pages/dashboards/owner-dashboard.blade.php` | Modified | +479 / -63 | Owner / permissions | KEEP | Booking Profit card restored; "Commision earned" exact T-048 spelling and P&L link. Chrome: no overflow at 1440/1024/768/375. |
| 115 | `resources/views/admin/pages/dashboards/partials/sales-presence.blade.php` | Modified | +1 / -1 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 116 | `resources/views/admin/pages/dashboards/sales-dashboard.blade.php` | Modified | +51 / -51 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 117 | `resources/views/admin/pages/follow-ups/add-follow-up.blade.php` | Modified | +282 / -76 | Leads / follow-ups | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 118 | `resources/views/admin/pages/follow-ups/partials/status-select.blade.php` | Modified | +46 / -18 | Leads / follow-ups | REVISE | No approved-payment gate for 10/11 (T-088). The defense-in-depth filter changes $allowedStatusOptions after $visibleStatusOptions is computed. |
| 119 | `resources/views/admin/pages/kpi/partials/department-tabs.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 120 | `resources/views/admin/pages/lead-chat/overview.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 121 | `resources/views/admin/pages/leads/dnp-leads.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 122 | `resources/views/admin/pages/leads/edit-lead.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 123 | `resources/views/admin/pages/leads/index-lead.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 124 | `resources/views/admin/pages/leads/partials/detail-summary.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 125 | `resources/views/admin/pages/leads/partials/list-actions.blade.php` | Modified | +3 / -3 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 126 | `resources/views/admin/pages/leads/view-lead.blade.php` | Modified | +3 / -3 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 127 | `resources/views/admin/pages/operations/customer-call-queue.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 128 | `resources/views/admin/pages/operations/partials/case-table.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 129 | `resources/views/admin/pages/refund-notes/index.blade.php` | Modified | +1 / -1 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 130 | `resources/views/admin/pages/sales-executive-management/index.blade.php` | Modified | +3 / -3 | Sales / targets | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 131 | `resources/views/admin/pages/staff/index-staff.blade.php` | Modified | +2 / -0 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 132 | `resources/views/admin/pages/user-types/add-user-type.blade.php` | Modified | +2 / -0 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 133 | `resources/views/admin/pages/vouchers/generate-voucher.blade.php` | Modified | +222 / -15 | Vouchers | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 134 | `resources/views/admin/pages/vouchers/index-voucher-generation.blade.php` | Modified | +1 / -1 | Vouchers | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 135 | `resources/views/admin/pages/whatsapp/inbox.blade.php` | Modified | +333 / -44 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 136 | `resources/views/admin/report/admin_report.blade.php` | Modified | +1 / -1 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 137 | `resources/views/admin/report/partials/profit_loss_redesign.blade.php` | Modified | +9 / -0 | Reports / exports | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 138 | `routes/api.php` | Modified | +15 / -0 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 139 | `routes/web.php` | Modified | +50 / -2 | Other | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 140 | `tests/Feature/Kpi/PaymentReviewPaginationTest.php` | Modified | +1 / -1 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 141 | `tests/Feature/Kpi/WhatsAppInboxDesignTest.php` | Modified | +111 / -47 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 142 | `tests/Feature/OwnerDashboardTest.php` | Modified | +155 / -20 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 143 | `tests/Feature/Wave1QueuePostgresAcceptanceTest.php` | Modified | +2 / -2 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 144 | `tests/Feature/Wave2LeadStatusPostgresAcceptanceTest.php` | Modified | +3 / -3 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 145 | `tests/Feature/Wave2Msg91TemplatesPostgresAcceptanceTest.php` | Modified | +6 / -4 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 146 | `tests/Feature/Wave2PostgresAcceptanceTest.php` | Modified | +5 / -18 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 147 | `tests/Support/wave1_qa_bootstrap.php` | Modified | +11 / -3 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 148 | `tests/Support/wave1_qa_server.php` | Modified | +17 / -11 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 149 | `tests/Unit/BookingConfirmationEmailServiceTest.php` | Modified | +1 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 150 | `tests/Unit/InstagramLeadApiTest.php` | Modified | +2 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 151 | `tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php` | Modified | +23 / -17 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 152 | `tests/Unit/LeadAllocationRequiresTodayPresenceTest.php` | Modified | +27 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 153 | `tests/Unit/LeadWorkspaceExtraServiceFallbackTest.php` | Modified | +1 / -1 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 154 | `tests/Unit/PhaseOneLeadSourceFlowTest.php` | Modified | +3 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 155 | `tests/Unit/SalesReportLatestPaymentStateTest.php` | Modified | +191 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 156 | `tests/Unit/WhatCrmMessageIngestionServiceTest.php` | Modified | +6 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 157 | `tests/Unit/WhatCrmOutboundMessageServiceTest.php` | Modified | +23 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 158 | `tests/Unit/WhatsAppAiReplyServiceTest.php` | Modified | +1 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 159 | `tests/Unit/WhatsAppConversationVisibilityServiceTest.php` | Modified | +2 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 160 | `tests/Unit/WhatsAppInboxSendTest.php` | Modified | +234 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 161 | `tests/Unit/WhatsAppLeadServiceTest.php` | Modified | +12 / -0 | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 162 | `app/Http/Controllers/Api/OperationsWhatCrmMessageController.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 163 | `app/Http/Controllers/CustomerPaymentReversalController.php` | New | — | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 164 | `app/Http/Middleware/VerifyOperationsWhatCrmWebhook.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 165 | `app/Models/CustomerPaymentReversal.php` | New | — | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 166 | `app/Models/InvoiceVersion.php` | New | — | Invoices | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 167 | `app/Services/CustomerPaymentReversalService.php` | New | — | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 168 | `app/Services/EffectiveCustomerPayments.php` | New | — | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 169 | `app/Services/FinancialDeletionProtection.php` | New | — | Payments / refunds | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 170 | `app/Services/WhatsApp/CustomerServiceWindow.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 171 | `app/Services/WhatsApp/OperationsConversationAddress.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 172 | `app/Services/WhatsApp/OperationsMessageIngestionService.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 173 | `app/Services/WhatsApp/OperationsReplyAttempts.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 174 | `config/operations_whatcrm.php` | New | — | WhatsApp / MSG91 | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 175 | `database/migrations/2026_11_19_125102_add_channel_to_whatsapp_conversations.php` | New | — | Migrations | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 176 | `database/migrations/2026_11_21_120000_create_customer_payment_reversals.php` | New | — | Migrations | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 177 | `database/migrations/2026_11_21_143358_create_invoice_versions_table.php` | New | — | Migrations | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 178 | `database/migrations/2026_11_23_020000_create_operations_whatsapp_reply_attempts.php` | New | — | Migrations | KEEP (test evidence only) | Not line-reviewed in this audit; full suite green except the six Initiated/Active conflicts. |
| 179 | `docs/qa/wave7/` | New | — | Docs | KEEP | QA documentation. |
| 180 | `tests/Feature/FinancialProtectionPostgresTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 181 | `tests/Feature/OwnerPermissionsPostgresTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 182 | `tests/Feature/PaidBookingVisibilityPostgresTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 183 | `tests/Feature/VoucherVendorHistorySafetyPostgresTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 184 | `tests/Feature/Wave4AmountConsistencyPostgresTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 185 | `tests/Feature/WhatsApp/` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 186 | `tests/Support/OperationsWhatsAppTestCase.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 187 | `tests/Support/financial_reversal_worker.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 188 | `tests/Support/verify_owner_dashboard_viewports.cjs` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 189 | `tests/Support/verify_payment_reversal.js` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 190 | `tests/Support/verify_ride_effective_payments.js` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 191 | `tests/Unit/OperationsWhatsAppOutboundTest.php` | New | — | Tests | KEEP | Test or test support. Fixture edits to legacy tests listed separately in section 4. |
| 192 | `wave1-financial-audit.csv` | New | — | Other | INVESTIGATE | Repository-root audit artifact (grep output). Should not be committed. |
| 193 | `app/Http/Middleware/OwnerReadOnly.php` | Deleted | — | Owner / permissions | KEEP | Deleted for T-050 (Owner full Superadmin rights). Kernel reference removed. Owner maps to Super Admin through UserType::authorizationRole(). |
