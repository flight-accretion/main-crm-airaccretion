# Drive knowledge: production report, reprocessing and page mapping (2026-12-29)

For the person deploying the CRM and the Owner or Admin who reviews pages. The container is `main-crm-app`, as in the deploy workflow. No new migration is needed. Nothing here writes to Google Drive, n8n, Meta or the website, or sends a WhatsApp message.

> **Update 2026-12-30: pages now map automatically.** Approved address rules map every service page, so section 5 is only for genuine exceptions. The report in section 1 does not know these rules: use the dry run in section 3 for the real numbers.

## 1. Before deployment: read-only report

Runs against the CRM version already in production. It uses a READ ONLY transaction and prints to your terminal; nothing is copied into the container. The script is in this repository, not in the image: run the command from a folder on the server that holds a copy of it.

```bash
docker exec -i main-crm-app php < scripts/knowledge-mapping-predeploy-report.php > knowledge-pages.md
docker exec -i -e REPORT_FORMAT=csv main-crm-app php < scripts/knowledge-mapping-predeploy-report.php > knowledge-pages.csv
```

| Result | Meaning |
|---|---|
| `exact_catalog_match` | Will map by its catalog URL (service is checked again when applied) |
| `needs_owner_decision` | No verified link; suggestions only |
| `city_conflict` | The page's city is not a verified place of the catalog product |
| `conflict_or_ambiguous` | The catalog itself is conflicting or names two products |
| `needs_drive_document` | n8n supplied an identifier the CRM could not verify |

Expected total: about 1,411 items, of which up to 343 are exact matches.

## 2. Deployment preparation

1. The deploy workflow runs `php artisan migrate --force`. Run `docker exec main-crm-app php artisan migrate:status` first. This release adds no migration, so stop if anything unexpected is pending.
2. Back up the knowledge tables and check that the file is not empty:
   `pg_dump -Fc -t ai_knowledge_sources -t ai_knowledge_items -t ai_knowledge_revisions -t ai_knowledge_sync_runs <database> > knowledge-before.dump`
3. In the production `.env`, set `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=false` so customers see nothing new until step 4 is checked. Keep `META_CATALOG_SEND_ENABLED` as it is.
4. Decide `WHATSAPP_AI_HANDOFF_ACK_ENABLED`. When it is `false`, a reply blocked by the guard goes to a person without any message to the customer. `true` sends a short "our team will continue here".
5. After deployment: `php artisan config:cache`, `route:cache`, `view:cache`, `queue:restart`.

## 3. Reprocess the stored items

```bash
docker exec main-crm-app php artisan meta:sync-catalog
docker exec main-crm-app php artisan ai:sync-drive-knowledge --remap --dry-run
docker exec main-crm-app php artisan ai:sync-drive-knowledge --remap
```

* Check that the catalog still has 137 mapped items before the remap.
* The dry run rolls everything back. Read `published_by_product` (facts per CRM product) and `pending_by_reason` (why the others wait). Continue only if every service you expect is listed and `published_product_items_after` is not below `published_product_items_before`.
* A service missing from `published_by_product` usually means its CRM product has another name in production. Compare `products.product` with `ai_knowledge.page_rules` and `meta_catalog.url_folder_map`.
* Running the remap again changes nothing. Later Drive imports use the same rules by themselves.
* The remap reads the stored text, not Google Drive. Normal validation, city, service and review rules apply. Rejected, retired, company-wide and policy items are not published by it.
* If it prints "already running", the scheduled sync holds the lock; repeat it later.
* If `needs_drive_document` is above 0, process those pages with `ai:sync-drive-knowledge --file=<external_file_name> --force`.

Check afterwards:

```sql
-- Product knowledge now published
SELECT p.product, count(*), min(i.verified_at) FROM ai_knowledge_items i JOIN products p ON p.id = i.product_id
WHERE i.is_active AND i.approval_status = 'approved' AND i.mapping_status = 'mapped' GROUP BY 1 ORDER BY 2 DESC;

-- Must be 0: published policy nobody reviewed
SELECT count(*) FROM ai_knowledge_items
WHERE is_active AND reviewed_by IS NULL AND (metadata->>'requires_policy_review')::boolean;

-- Must still be 106 or more
SELECT count(*) FROM ai_knowledge_items WHERE is_active AND mapping_status = 'global';

-- Published but older than 21 days: the AI does not use these until n8n verifies the pages again
SELECT count(*) FROM ai_knowledge_items WHERE is_active AND verified_at < now() - interval '21 days';
```

## 4. Activate and confirm

1. Set `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=true` (`AI_KNOWLEDGE_RETRIEVAL_ENABLED` must also be `true`), run `config:cache` and `queue:restart`.
2. From an internal number, ask about one published product, for example where to report for a Goa yacht.
3. The log must show `crm.ai_knowledge.retrieval` with `selected` above 0, and the reply must state a fact from that page. Only then is product knowledge live.

## 5. Exceptions only: map a page by hand (Owner or Admin, no deployment)

City pages of air ambulance, charters and the other services do not belong here. Use this for a page the rules leave open: its address and its text disagree, it fits two products, or it describes a service without a CRM product. The Owner and Super Admin have a direct sidebar link, **AI Knowledge Mapping**.

1. Open **WhatsApp AI knowledge review**, then **Map website pages to CRM products** (`/admin/ai-knowledge/pages`). Pages with the most items come first.
2. Open the page. If it describes one CRM product, choose that product and enter every place it serves, for example `bagdogra, gangtok`. A suggestion is only a hint.
3. Press **Confirm page**. All its service and product facts are checked and published at once, and later syncs keep the decision.
4. Leave a page unmapped if it covers several products or cities.
5. Policy, FAQ and guidance items still need their own approval in the review list.
6. A wrong decision: **Confirmed pages**, enter a reason, **Withdraw mapping**. Its items are unpublished at once.

## Rollback

* Immediate: `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=false`, `config:cache`, `queue:restart`. The AI continues with catalog prices, without Drive knowledge.
* One page: withdraw its mapping.
* Everything: redeploy the previous image, stop the Drive sync, and restore the four tables from the backup.
