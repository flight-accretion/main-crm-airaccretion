# 06 · Browser QA

**Independent authenticated browser QA: NOT RUN.** No authorized QA login credentials or Playwright installation were available to this audit, and the instructions forbid inventing evidence.

## What this audit did run

| Check | Method | Result |
|---|---|---|
| Owner Dashboard layout | Page rendered server-side against the isolated QA database as a temporary Owner (transaction rolled back), saved as static HTML with local assets, opened in headless Chrome 1440/1024/768 and in a 375 px iframe; JavaScript probe measured document overflow and read the KPI labels | **PASS** at all four widths: `scrollWidth == viewport`, no element beyond the right edge. Labels: Booking Profit, Commision earned, Collected, Paid Out, Bookings |
| Owner Dashboard (previous round, before Codex's Wave 7 CSS change) | Same method | Overflow came from `.ow-team-pct`; now fixed |

Limits of this method: static render (no live AJAX, no clicks, icon font not loaded from `file://`), one role, one page.

## What Codex reports (not re-verified)

Codex's [regression matrix](../wave7/01-regression-matrix.md#browser-coverage) reports authenticated GET layout checks at four widths for Leads, Sales/Operations/Accounts dashboards, Payment Review, Ride Status, Voucher Form, Invoice History/Preview, both WhatsApp inboxes, Manage Staff (including edit drawer) and Add Follow-up, plus a mocked Operations inbox interaction run. The repeatable script is `tests/Support/verify_owner_dashboard_viewports.cjs` (needs the QA loopback server and Playwright).

## Still required (Owner manual QA)

For Super Admin, Owner, Sales Executive/Manager, Operations Manager/Executive, Accounts and HR, at 1440/1024/768/375:

1. Navigation and permission visibility per role (T-050 Owner write access; T-065 Accounts without Ride Status button).
2. Add Follow-up status dropdown on unpaid vs paid leads (T-088 currently fails in code).
3. Voucher save with disposable QA records: split vendor, duplicate row error message, completed-ride lock, paid vendor history.
4. Invoice generate, V2 regenerate, version download and the "Financial Review Required" block on a duplicate-parent QA voucher.
5. Sales WhatsApp send to a customer with no message in the last 24 h (WA-01 behaviour change) — with the provider mocked.
6. JavaScript console free of errors on each page.

No real financial record may be used for write tests.
