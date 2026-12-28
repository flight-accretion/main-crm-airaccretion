# Proposal: durable per-page verification in the n8n knowledge collector

Status: **proposal only. The live n8n workflow was not modified.** It needs the workflow owner's approval and a test run on a copy of the workflow.

## Problem

The CRM may only refresh a page's freshness from evidence that this exact page version (same Drive file, same `source_content_hash`) was fetched again. The collector writes that evidence into `wa-run-latest-manual.json` or `wa-run-latest-weekly.json`, but **overwrites the file after every five-page batch**.

* Evidence for pages verified in earlier batches is lost before the CRM can read it. The CRM polls every 15 minutes, and a batch can finish sooner.
* Unchanged pages therefore keep their old `fetched_at` and age out after the CRM's 21-day maximum, even though n8n verified them.
* The cycle in the observed reports covered 40–47 of 371 pages. A weekly run processed only 5 pages, so many pages are not revisited within 15 days at all.

The CRM never treats a missing report as proof, so nothing is ever falsely refreshed. The cost is unnecessary expiry and review load.

## Minimal change (pick one)

**A. Append-only verification ledger (preferred).** After each page is verified, write one small file per page version:

```
wa-verify-<source_content_hash>.json
{
  "schema_version": 1,
  "source_key": "n8n_website:<hash>",
  "drive_file_id": "<knowledge file id>",
  "source_content_hash": "<sha256 of source_text>",
  "status": "unchanged" | "unchanged_partial" | "created" | "updated" | "partial_saved",
  "verified_at": "<ISO-8601 UTC>",
  "execution_id": "<n8n execution id>"
}
```

Overwrite only that page version's own file (same hash means same page version). Earlier evidence is then never lost, and each file stays tiny.

**B. One report per execution.** Write `wa-run-<execution_id>.json` instead of overwriting `wa-run-latest-*`, and delete reports older than 30 days.

## CRM side

* The CRM already accepts only per-page entries with a verified status, a 64-hex page hash, a Drive file ID and a `verified_at` no later than the report time. It applies an entry only when both the file ID and the page hash match the imported version.
* Option B works with the current parser, because `wa-run-<name>.json` names are accepted.
* **Option A is implemented on the CRM side** (2026-12-25), exactly in the format above. A file is accepted only if:
  * the filename hash equals `source_content_hash`;
  * `source_key` matches `n8n_website:<64 hex>`;
  * the Drive file ID is valid;
  * the status is a verified one;
  * `verified_at` is no more than 5 minutes in the future.

  It refreshes freshness only when `source_key`, Drive file ID and page hash all match the imported version, and never moves freshness backwards. These rules are covered by `KnowledgeVerificationLedgerTest`.
* **The live n8n workflow has not been changed.** The collector still needs one node after each verified page that writes (creates or overwrites) `wa-verify-<source_content_hash>.json` with the fields above into the same Drive folder. Until that node exists, freshness comes only from knowledge files and the `wa-run-latest-*` reports.
## Also recommended (throughput)

So that every page is revisited within the 15-day target, raise the pages per run, or schedule more frequent runs, until `coverage.remaining` reaches 0 within each cycle.

## Exact workflow change (for the workflow owner; not applied)

Target: "Accretion - Website Knowledge Collector FINAL v2.7 (single workflow, outcome count fix)", ID `pWyeW3tyCPk0ueCc`. It was active on 2026-12-25 and is not exposed to the CRM's n8n connector, so the node names below describe positions in the workflow; they are not copied from it. Make the change on a **duplicate** of the workflow, test it there, then swap.

*Rechecked 2026-12-26:* n8n still answers "Workflow is not available in MCP". To get the exact anchor node names, either turn on "MCP access" in that workflow's settings (which allows read-only inspection), or turn it on for the duplicate only. Nodes 1–5 below are complete as written; only their attachment point needs the node name.

**Where:** directly after the point where each page's per-page result is known, i.e. where today's workflow appends an entry to `results[]` of `wa-run-latest-*.json`. At that point the item has `url`, `status`, `source_hash`, `drive_file_id` and `verified_at`.

**1. Filter node "Verified page only".** Continue only when:
* `status` is one of `created`, `updated`, `unchanged`, `unchanged_partial`, `partial_saved`, `complete_saved`;
* `source_hash` matches `^[0-9a-f]{64}$`;
* `drive_file_id` is not empty.

Failed fetches never produce a ledger file.

**2. Code node "Build wa-verify file"** (mode: run once for each item):

```javascript
const r = $json;
const doc = {
  schema_version: 1,
  source_key: r.source_key,            // "n8n_website:<64 hex>", exactly as written in the wa-knowledge file
  drive_file_id: r.drive_file_id,      // ID of that wa-knowledge file
  source_content_hash: r.source_hash,  // sha256 of the page source_text just verified
  status: r.status,
  verified_at: new Date(r.verified_at || Date.now()).toISOString(),
  execution_id: $execution.id,
};
return [{
  json: { fileName: `wa-verify-${r.source_hash}.json` },
  binary: { data: await this.helpers.prepareBinaryData(Buffer.from(JSON.stringify(doc)), `wa-verify-${r.source_hash}.json`, 'application/json') },
}];
```

If the item does not carry `source_key`, take it from the same item that wrote the `wa-knowledge-<hash>.json` file. The filename hash of that file equals the `source_key` suffix.

**3. Google Drive node "Find existing ledger file"**, Search operation:
* query `name = '{{$json.fileName}}' and '<crm_knowledge_base folder id>' in parents and trashed = false`;
* return 1;
* "Always output data" on.

**4. IF node "Exists?"**: `{{$json.id}}` is not empty.
* true → **Google Drive "Update"**: file ID `{{$json.id}}`, change file content, binary property `data`.
* false → **Google Drive "Upload"**: folder = `crm_knowledge_base`, name `{{$('Build wa-verify file').item.json.fileName}}`, binary property `data`.

Use the same Drive credential that writes `wa-knowledge` files today. The CRM only ever reads.

**5. Error handling:** set "Continue on fail" on nodes 3–4, so a ledger write failure never stops collection. The CRM simply does not refresh that page.

**Acceptance on the duplicate workflow:**
* Run one manual batch.
* Confirm one `wa-verify-<hash>.json` exists per verified page, and that its hash equals the `source_content_hash` inside the matching `wa-knowledge` file.
* Re-run, and confirm the same files are updated, not duplicated.
* Run `php artisan ai:sync-drive-knowledge --dry-run`: the run report shows `run_report_entries_applied` > 0 and `invalid` = 0.

**Throughput (separate decision):** raise pages per run, or run more often, until `coverage.remaining` reaches 0 within 15 days. 371 pages at 5 per run cannot meet the 15-day target.
