# n8n website-knowledge workflow: confirmed issues and corrections (for manual implementation)

The live workflow has not been modified. The evidence below is the collector's own run reports in the Drive folder: `wa-run-latest-manual.json` (execution 452805, 2026-12-23) and `wa-run-latest-weekly.json` (execution 454845, 2026-12-25), plus the 106 knowledge documents, read on 2026-12-25. The workflow JSON and the failed executions' error output were not available. They are needed to name the exact nodes, so the changes below are given at the level of the data each node reads and writes.

## What is fine

- **No duplicate documents.** 106 knowledge files cover 106 distinct page URLs. Each file name hash equals its `source_key`, so a repeated run updates the same file rather than creating a new one.
- **Hashes verify.** `source_content_hash` equals sha256(source_text), and every item hash and evidence string verifies.
- **Sitemap discovery is stable.** 7 sitemaps, 371 eligible pages, the same inventory hash in both runs, and `counts_reconcile: true`.

## Confirmed issues

| # | Issue | Evidence | Effect |
|---|---|---|---|
| 1 | **Progress checkpoint regresses between run modes** | The manual run ended at `coverage.visited = 47` (`coverage_checkpoint.next = 47`). The later weekly run started at `batch_start = 35` and ended at `next = 40`. It re-processed 5 pages the manual run had already finished (vaishno-devi, adampur, bangalore, chardham, mumbai) | Repeated executions redo the same pages, and coverage does not advance. Each mode appears to read the checkpoint from its own `wa-run-latest-<mode>.json` |
| 2 | **The weekly batch is too small to finish the cycle** | Weekly `selected = 5`, `remaining = 331`, `cycle_status = in_progress` | At 5 pages a week, a full pass takes about 66 weeks, so the 15-day freshness target can never be met for most pages |
| 3 | **Partial pages are never retried automatically** | `unchanged_partial` with "Partial verified candidate cached; no AI call until source changes or manual retry"; 28 of 40 visited pages are partial | Most knowledge stays partial permanently |
| 4 | **A redirecting page fails on every run** | `fetch_failed`, "Redirect not followed; verify canonical URL", for `/medical-air-transport/air-ambulance-commercial-plane-in-bangalore.php` | One error on every execution that reaches it |
| 5 | **Healthy runs are reported as failed** | `run_status = partial_or_failed` in both runs, including a run whose only statuses are `unchanged` and `unchanged_partial` | If any node fails or alerts on `run_status`, every run looks like an error |

## Corrections

1. **One shared checkpoint.**
   - Read and write the coverage checkpoint from one file used by both modes (for example `wa-coverage-checkpoint.json`), not from the mode's latest run report.
   - Write it only after the batch's documents are saved, and use `max(stored.next, this_run.next)` so a run can never move it backwards.
   - Keep the inventory hash check: reset `next` only when the inventory hash changes.
2. **Single execution at a time.**
   - Turn on n8n's "single execution" option for the workflow, or keep a lock file with an expiry that is checked at the start and removed in an error branch, so manual and weekly runs never overlap.
3. **Batch size.**
   - Raise the weekly selection so a full pass fits inside the 15-day target: at least ceil(371 / 2) ≈ 186 pages per weekly run, or run more often.
   - Unchanged pages make no AI call (hash match), so the AI budget (30 calls) is spent only on changed or retried pages.
   - Keep the existing budget and breaker.
4. **Bounded retry for partial pages.**
   - Allow one AI retry for an `unchanged_partial` page when its document is older than 15 days, within the same AI budget.
   - Keep "no retry" for pages whose source is unchanged and whose document is recent.
5. **Redirects.**
   - Follow a redirect only when the target stays on `www.accretionaviation.com` (at most 3 hops). Store the final canonical URL as `source_url`.
   - A redirect to another host stays `fetch_failed`.
6. **Run status.**
   - `ok` when there are no `fetch_failed` or `failed` results.
   - `partial` when some pages are partial.
   - `failed` only on real failures.
   - Alert only on `failed`.

## Verification (isolated, after the changes; the live workflow is changed by you)

Duplicate the workflow, point it at a **test Drive folder**, and run it three times in a row (manual, then manual, then weekly). For each run, check:

- `coverage_checkpoint.next` strictly increases across the three runs.
- No new file appears for a page that already has one (same file count per URL).
- Each `drive_file_id` for an unchanged page stays the same.
- No overlapping executions in the n8n execution list.
- `run_status` is `ok` or `partial` when there is no real failure.

Then run the CRM read-only check:

```
php artisan ai:sync-drive-knowledge --dry-run
```

## Needed from you to name the exact nodes

- The workflow JSON (n8n: Workflow > Download). Remove credentials first; n8n exports only their names.
- The error output of one or two failed executions (Executions > the failed run > the red node's error message).
