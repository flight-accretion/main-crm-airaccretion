# WhatsApp Sales AI, Drive knowledge: final deployment report (2026-12-30)

For the Owner and the person deploying the CRM. Nothing in this release has been committed, pushed or deployed. No customer message was sent, and production, Google Drive, n8n, Meta and Operations WhatsApp were not touched.

## Verdict

* **Code: GO.** The full regression passes on the final code.
* **Knowledge base: HOLD.** It is not complete until section 4 of the procedure shows Sales AI using an approved product fact in production.

## Root cause

1. Mapping needed a website service ID, and none of the 37 active products has one. No product knowledge could be published.
2. Retrieval picked products through the same website ID, so mapped knowledge would still not have reached the AI.

## What changed

* **Mapping:** a page maps to a product when its exact address belongs to one mapped Meta Catalog product and the service and city agree. Nothing is guessed and no website ID is invented.
* **Retrieval:** the product comes from the customer's message and conversation, including routes such as Mumbai-Alibaug, Bagdogra-Gangtok, Indore-Ujjain-Omkareshwar and Mumbai-Shirdi. Facts from other cities or services are left out.
* **Remaining pages:** an Owner or Admin maps them by page on a new review screen. No deployment is needed per decision, and each decision can be withdrawn.
* **Invented policy blocked:** the AI made up a "48 hours, full refund" rule in testing. Cancellation, refund and reschedule terms that are not in approved data now go to a person.
* **False locations corrected:** the AI said balloon rides are offered in Mumbai; only Jaipur is on record. It is now told where a service is on record. This works only while Drive consumption is enabled.
* **Reports:** a read-only report that runs on the version already in production, and a dry-run mode for reprocessing.

No migration, no new table, no change to financial code.

## Changed files

| Area | Files |
|---|---|
| New, application | `app/Services/Knowledge/KnowledgePageMappingService.php`, `app/Services/Knowledge/KnowledgeProductSelector.php`, `resources/views/admin/pages/ai-knowledge/page-mapping.blade.php` |
| New, report script | `scripts/knowledge-mapping-predeploy-report.php` |
| Changed, services | `app/Services/Knowledge/DriveKnowledgeSyncService.php`, `KnowledgeProductResolver.php`, `KnowledgeRetrievalService.php` (same folder), `app/Services/WhatsApp/WhatsAppAiReplyGuardService.php`, `app/Services/WhatsAppAiRuntimeDataService.php`, `app/Services/WhatsAppOpenAiClient.php` |
| Changed, screens and routes | `app/Http/Controllers/AiKnowledgeReviewController.php`, `resources/views/admin/pages/ai-knowledge/review-index.blade.php`, `routes/web.php` |
| Changed, commands | `app/Console/Commands/SyncDriveKnowledge.php`, `WhatsAppAiSandbox.php`, `WhatsAppProductMappingReport.php` (same folder) |
| Tests | new `tests/Unit/Knowledge/CatalogUrlKnowledgeMappingTest.php`; changed `tests/Feature/Knowledge/AiKnowledgeDrivePostgresTest.php`, `tests/Unit/MetaCatalog/MetaCatalogMessagingTest.php`, `tests/Unit/WhatsAppAiCommercialGuardTest.php` |
| Documents | this report, `docs/whatsapp-ai-drive-knowledge-reprocessing-2026-12-29.md`, `docs/whatsapp-ai-knowledge-architecture.md` |

## Test results

Full regression on the final code; file checksums were identical before and after.

| Suite | Tests | Assertions | Failed | Skipped |
|---|---|---|---|---|
| SQLite | 1,592 | 30,874 | 0 | 0 |
| PostgreSQL, including Google Chat concurrency | 500 | 10,901 | 0 | 0 |
| **Total** | **2,092** | **41,775** | **0** | **0** |

An earlier run, overlapping an overnight computer sleep and other work, had one failure in an MSG91 test that needs two processes to wait at the same moment. This release does not change that code, and the test passed in the final run.

### Real AI sandbox

Real AI calls, with sending blocked and everything rolled back. The knowledge pages were synthetic, because the production Drive data is not available locally.

| Set | Code | Checks passed | Remaining misses |
|---|---|---|---|
| Knowledge, routes, balloon, booking | final | 125 of 126 | One Alibaug answer said "Gateway of India" instead of the exact counter. Three repeats were exact. |
| Sales scenarios | before the location correction | 94 of 95 | One AI connection timeout. The same conversation passed when repeated. |
| Final-round scenarios | before the location correction | 106 of 112 | Four checks expect no price, but every amount shown was the correct catalog price. One is a wording check on a correct refusal. One was a connection failure that passed when repeated. |

Seen in the replies and not changed:

* Some correct price answers go to a person because the AI did not select the catalog option, or gave a price basis that could not be verified (Jaipur balloon, "show me the yacht options").
* For private jets the AI can give a vague reporting answer ("the private jet terminal"). Approved charter guidance would fix this.
* A flower shower reply said "we can definitely arrange" before the team had checked.

## Admin prompt

No change needed. The local prompt already covers approved knowledge, catalog prices and handover. The production prompt was not visible: compare it before activation.

## Open items before the knowledge base can be called complete

| Item | Who |
|---|---|
| Run the read-only report in production. It lists the real unmatched pages by group; that list cannot be produced locally. | Deployer |
| Decide the pages behind the 1,068 unmatched items | Owner or Admin |
| Review the 256 pending items; policy text stays unused until approved | Owner or Admin |
| Decide `WHATSAPP_AI_HANDOFF_ACK_ENABLED`. When `false`, a customer whose AI reply is blocked gets no message until a person answers. Recommended: `true`. | Owner |
| Check `migrate:status`: the deploy workflow runs `migrate --force`, and this release adds no migration | Deployer |
| Keep page checks fresh: facts older than 21 days are not used until n8n verifies them again | n8n owner |
| Compare the production Admin prompt | Owner |

The 343 exact matches are an upper limit: service, city, policy and review checks still apply.

## Production commands

Full steps, checks and rollback: `docs/whatsapp-ai-drive-knowledge-reprocessing-2026-12-29.md`.

```bash
# Before deployment, read-only
docker exec -i main-crm-app php < scripts/knowledge-mapping-predeploy-report.php > knowledge-pages.md
docker exec main-crm-app php artisan migrate:status

# Back up the four knowledge tables (procedure, section 2), set
# AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=false, then deploy

# After deployment
docker exec main-crm-app php artisan meta:sync-catalog
docker exec main-crm-app php artisan ai:sync-drive-knowledge --remap --dry-run
docker exec main-crm-app php artisan ai:sync-drive-knowledge --remap
```

Continue past the dry run only if the published product count is plausible (at most 343).

## Mapping review and activation

1. Open `/admin/ai-knowledge/pages`. Pages with the most items come first.
2. Choose the CRM product, enter every place it serves, and confirm. Leave pages that cover several products unmapped.
3. Approve policy, FAQ and guidance items separately in the review list.
4. Run the SQL checks in the procedure, then set `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=true` and run `config:cache` and `queue:restart`. `AI_KNOWLEDGE_RETRIEVAL_ENABLED` must also be `true`.
5. From an internal number, ask about a published product. HOLD ends when the log shows `crm.ai_knowledge.retrieval` with `selected` above 0 and the reply states a fact from that page.

Rollback: set `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED=false`, then run `config:cache` and `queue:restart`.
