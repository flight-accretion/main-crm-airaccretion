# Phase 2C changed-file register

| File and anchor | Change |
|---|---|
| [VendorPaymentController.php](../../../app/Http/Controllers/VendorPaymentController.php#L1221) | Take the lead and parent locks before new payments, reject duplicate liabilities and excess installments, and recalculate status from processed payments. |
| [VendorPaymentController.php](../../../app/Http/Controllers/VendorPaymentController.php#L2083) | Serialize edits of the agreed amount with payment recording using the same locks. |
| [RideController.php](../../../app/Http/Controllers/RideController.php#L4492) | Lock lead before ride and voucher parents, and return Financial Review Required for the ambiguous vendor. |
| [LeadVendorPayment.php](../../../app/Models/LeadVendorPayment.php#L35) | Share deterministic parent locking and the selected-vendor duplicate check. |
| [VendorPayment.php](../../../app/Models/VendorPayment.php#L14) | Name the status set already used by the amount freeze for reuse in the payable check. |
| [LeadStatusTransitionService.php](../../../app/Services/LeadStatusTransitionService.php#L123) | Remove the completed-ride exception to the Sales approved-payment requirement. |
| [Phase1ReleaseBlockersPostgresTest.php](../../../tests/Feature/Phase1ReleaseBlockersPostgresTest.php#L258) | Verify HTTP refusal, authorized note-only activity and Super Admin override. |
| [Wave2LeadStatusPostgresAcceptanceTest.php](../../../tests/Feature/Wave2LeadStatusPostgresAcceptanceTest.php#L203) | Use an approved customer payment in the completed-ride fixture. |
| [VendorPaymentDuplicateParentGuardPostgresTest.php](../../../tests/Feature/VendorPaymentDuplicateParentGuardPostgresTest.php#L16) | Adopt the proposed regressions and cover payable, authorization, settlement state, refund queue and concurrency. |
| [vendor_finance_worker.php](../../../tests/Support/vendor_finance_worker.php#L21) | Issue authenticated HTTP requests from separate PHP processes with database and schema identity checks. |
| [Phase 2C reports](README.md) | Implementation evidence, original status, full regression results, historical exceptions and release blockers. |
