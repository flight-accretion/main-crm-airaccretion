# Appendix — WhatsApp Sales AI deployment file list (generated 2026-12-28)

Generated from `git status` against HEAD `9e71798c`. Status `M` means modified and `??` means new. `tests/` and `docs/` are not deployed. Files that also carry other CRM work are listed separately in the readiness document and need hunk-level patches.

```
?? app/Console/Commands/AiProductFamily.php
?? app/Console/Commands/EvaluateKnowledgeRetrieval.php
M app/Console/Commands/HandoffInactiveWhatsAppAiConversations.php
?? app/Console/Commands/LearnAiSalesTechniques.php
?? app/Console/Commands/MetaCatalogMappingReport.php
?? app/Console/Commands/RetireAiSalesTechniques.php
?? app/Console/Commands/RollbackAiKnowledge.php
?? app/Console/Commands/SyncAiWebsiteKnowledge.php
?? app/Console/Commands/SyncDriveKnowledge.php
?? app/Console/Commands/SyncMetaCatalog.php
?? app/Console/Commands/VerifyMetaWhatsAppSetup.php
?? app/Console/Commands/WhatsAppAiLegacyHandoffDiagnostic.php
?? app/Console/Commands/WhatsAppAiPromptBackup.php
?? app/Console/Commands/WhatsAppAiSandbox.php
?? app/Console/Commands/WhatsAppAiStatus.php
?? app/Console/Commands/WhatsAppProductMappingReport.php
?? app/Http/Controllers/AiKnowledgeReviewController.php
?? app/Http/Controllers/Api/MetaWhatsAppWebhookController.php
?? app/Http/Middleware/VerifyMetaWhatsAppWebhook.php
M app/Jobs/ProcessWhatsAppAiReply.php
?? app/Models/AiKnowledgeItem.php
?? app/Models/AiKnowledgeRevision.php
?? app/Models/AiKnowledgeSource.php
?? app/Models/MetaCatalogProduct.php
M app/Models/WhatsAppAiReplyBatch.php
M app/Services/Ai/AiProviderManager.php
M app/Services/Ai/OpenAiProviderClient.php
?? app/Services/AiKnowledgeValidationService.php
?? app/Services/AiWebsiteKnowledgeSyncService.php
?? app/Services/Knowledge/DriveKnowledgeSyncService.php
?? app/Services/Knowledge/GoogleDriveKnowledgeClient.php
?? app/Services/Knowledge/KnowledgeDriveClient.php
?? app/Services/Knowledge/KnowledgeDriveException.php
?? app/Services/Knowledge/KnowledgeProductResolver.php
?? app/Services/Knowledge/KnowledgeRetrievalService.php
?? app/Services/Knowledge/KnowledgeReviewService.php
?? app/Services/Knowledge/N8nKnowledgeDocumentParser.php
?? app/Services/Knowledge/WebsiteCatalogIndex.php
?? app/Services/Knowledge/WebsiteUrl.php
?? app/Services/MetaCatalog/CatalogEligibilityService.php
?? app/Services/MetaCatalog/CatalogPrice.php
?? app/Services/MetaCatalog/CatalogProductMapper.php
?? app/Services/MetaCatalog/MetaCatalogException.php
?? app/Services/MetaCatalog/MetaCatalogSyncService.php
?? app/Services/MetaCatalog/MetaGraphCatalogClient.php
M app/Services/WebsiteCatalogDataService.php
M app/Services/WebsiteCatalogProductSyncService.php
M app/Services/WhatCrmAssignmentCustomerMessageService.php
M app/Services/WhatCrmMessageIngestionService.php
M app/Services/WhatCrmMessageNormalizer.php
?? app/Services/WhatsApp/CustomerLinkResolver.php
?? app/Services/WhatsApp/MetaCloud/CatalogCandidateService.php
?? app/Services/WhatsApp/MetaCloud/CatalogChoiceResolver.php
?? app/Services/WhatsApp/MetaCloud/CatalogMessageBuilder.php
?? app/Services/WhatsApp/MetaCloud/CatalogOrderSummary.php
?? app/Services/WhatsApp/MetaCloud/CatalogSelectionService.php
?? app/Services/WhatsApp/MetaCloud/MetaCatalogMessageSender.php
?? app/Services/WhatsApp/MetaCloud/MetaWhatsAppCloudClient.php
?? app/Services/WhatsApp/MetaCloud/MetaWhatsAppWebhookService.php
?? app/Services/WhatsApp/ProductServiceFamilyService.php
?? app/Services/WhatsApp/WhatsAppAiInactivityService.php
?? app/Services/WhatsApp/WhatsAppAiPrivacyRedactor.php
?? app/Services/WhatsApp/WhatsAppAiReplyGuardService.php
?? app/Services/WhatsApp/WhatsAppAiSalesLearningService.php
?? app/Services/WhatsApp/WhatsAppAiSalesPrompt.php
?? app/Services/WhatsApp/WhatsAppAiUsageRecorder.php
?? app/Services/WhatsApp/WhatsAppGenericEndingFilter.php
?? app/Services/WhatsApp/WhatsAppHindiTerms.php
?? app/Services/WhatsApp/WhatsAppOptOutService.php
?? app/Services/WhatsApp/WhatsAppReplyFormatter.php
?? app/Services/WhatsApp/WhatsAppSafeReplies.php
M app/Services/WhatsAppAiBufferService.php
M app/Services/WhatsAppAiReplyService.php
M app/Services/WhatsAppAiRuntimeDataService.php
M app/Services/WhatsAppAiStateService.php
M app/Services/WhatsAppDeterministicRouterService.php
M app/Services/WhatsAppOpenAiClient.php
M app/Services/WhatsAppPreLeadHandoffService.php
?? config/ai_knowledge.php
?? config/meta_catalog.php
?? config/meta_whatsapp.php
M config/whatcrm.php
?? config/whatsapp_service_families.php
?? database/migrations/2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table.php
?? database/migrations/2026_12_16_134620_create_ai_knowledge_tables.php
?? database/migrations/2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables.php
?? database/migrations/2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables.php
?? database/migrations/2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog.php
?? database/migrations/2026_12_27_100000_add_meta_catalog_messaging.php
?? database/migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php
?? database/migrations/2026_12_28_110000_add_marketing_opt_out_to_whatsapp_contacts.php
?? docs/ai-knowledge-policy-review-list.md
?? docs/n8n-knowledge-verification-ledger-proposal.md
?? docs/whatsapp-ai-admin-agent-prompt-final-draft-2026-12-28.md
?? docs/whatsapp-ai-knowledge-architecture.md
?? docs/whatsapp-ai-local-acceptance-2026-12-26.md
?? docs/whatsapp-ai-media-requirements.md
?? docs/whatsapp-ai-phase1-audit-2026-12-26.md
?? docs/whatsapp-ai-phase2-local-db-changes-2026-12-27.md
?? docs/whatsapp-ai-product-family-approval-2026-12-27.md
?? docs/whatsapp-ai-remaining-requirements.md
?? docs/whatsapp-sales-opt-out-proposal.md
?? public/assets/admin/css/crm/ai-knowledge/ai-knowledge-review.css
?? resources/views/admin/pages/ai-knowledge/review-index.blade.php
?? resources/views/admin/pages/ai-knowledge/review-show.blade.php
M resources/views/admin/pages/whatsapp/ai-agent.blade.php
?? tests/Feature/Knowledge/AiKnowledgeDrivePostgresTest.php
?? tests/Feature/Knowledge/ProductServiceFamilyPostgresTest.php
?? tests/Feature/WhatsApp/MetaCatalogDeliveryPostgresTest.php
?? tests/Feature/WhatsApp/WhatsAppAiClaimRacePostgresTest.php
?? tests/Feature/WhatsApp/WhatsAppAiDeliveryRacePostgresTest.php
?? tests/Feature/WhatsApp/WhatsAppAiLearningLockPostgresTest.php
?? tests/Feature/WhatsApp/WhatsAppAiMigrationsPostgresTest.php
?? tests/Feature/WhatsApp/WhatsAppOptOutMigrationPostgresTest.php
?? tests/Fixtures/ai-sandbox/acceptance-scenarios.json
?? tests/Fixtures/ai-sandbox/catalog-discovery.json
?? tests/Fixtures/ai-sandbox/catalog-goa-yachts.json
?? tests/Fixtures/ai-sandbox/discovery-scenarios.json
?? tests/Fixtures/ai-sandbox/sales-scenarios.json
?? tests/Fixtures/n8n-knowledge/wa-knowledge-2ca0e81a64a3430d4d98a32d4cfba54abfcc25488fa02e77735f8f8ebbc87ce0.json
?? tests/Fixtures/n8n-knowledge/wa-knowledge-3718b99b8ee99fcae1eceeea801b7856ac730c721f44fc373b516dc4f8da9005.json
?? tests/Fixtures/n8n-knowledge/wa-review-2376a581c43d4f7a8344c12e5d7cd0bff8f2452db8fb5b951cfde3c67bb6be20.json
?? tests/Support/Knowledge/FakeKnowledgeDriveClient.php
?? tests/Support/Knowledge/KnowledgeSqliteTestCase.php
?? tests/Support/Knowledge/N8nKnowledgeFixtures.php
?? tests/Support/WhatsAppAiSqliteTestCase.php
?? tests/Support/whatsapp_ai_claim_worker.php
?? tests/Support/whatsapp_ai_delivery_worker.php
?? tests/Support/whatsapp_catalog_race_worker.php
?? tests/Unit/Knowledge/DriveKnowledgeSyncTest.php
?? tests/Unit/Knowledge/KnowledgeRetrievalAndReviewTest.php
?? tests/Unit/Knowledge/KnowledgeScheduleTest.php
?? tests/Unit/Knowledge/KnowledgeVerificationLedgerTest.php
?? tests/Unit/Knowledge/N8nKnowledgeContractTest.php
?? tests/Unit/MetaCatalog/MetaCatalogMessagingTest.php
?? tests/Unit/MetaCatalog/MetaCatalogSyncTest.php
?? tests/Unit/MetaCatalog/MetaWhatsAppAssistantSupportTest.php
?? tests/Unit/MetaCatalog/MetaWhatsAppWebhookTest.php
?? tests/Unit/MetaCatalog/ProductMappingReportTest.php
M tests/Unit/WhatCrmMessageIngestionServiceTest.php
?? tests/Unit/WhatsAppAiAcceptanceCorrectionsTest.php
?? tests/Unit/WhatsAppAiCommercialGuardTest.php
?? tests/Unit/WhatsAppAiCoreBehaviourTest.php
?? tests/Unit/WhatsAppAiEffectivePromptTest.php
?? tests/Unit/WhatsAppAiFinalCorrectionsTest.php
?? tests/Unit/WhatsAppAiFindingsBGTest.php
?? tests/Unit/WhatsAppAiFormattingAndHindiTest.php
?? tests/Unit/WhatsAppAiKnowledgeSyncTest.php
M tests/Unit/WhatsAppAiReplyServiceTest.php
?? tests/Unit/WhatsAppAiRouterAndGuardTest.php
?? tests/Unit/WhatsAppAiSalesLearningSafeguardsTest.php
?? tests/Unit/WhatsAppAiSalesLearningTest.php
M tests/Unit/WhatsAppOpenAiClientTest.php
?? tests/Unit/WhatsAppOptOutTest.php
?? tests/Unit/WhatsAppServiceFamilyRegistryTest.php
```

## Addendum: final owner-confirmation round (2026-12-28)

Added to the package, against HEAD `9e71798c`:

```
M app/Services/WhatCrmOutboundMessageService.php      (one additive hunk, +70 lines: sendSalesCatalogMessage, salesCatalogTransportConfigured; existing methods unchanged; take whole)
M .env.example                                       (WhatsApp AI block only; shared file, take whole after review)
```

Changed again in this round. These were already listed above:
- `app/Services/WhatsApp/MetaCloud/MetaCatalogMessageSender.php`
- `app/Services/MetaCatalog/CatalogEligibilityService.php`
- `app/Services/MetaCatalog/CatalogProductMapper.php`
- `app/Services/MetaCatalog/MetaCatalogSyncService.php`
- `config/meta_catalog.php`
- `app/Services/WhatsAppOpenAiClient.php`
- `app/Services/WhatsAppAiReplyService.php`
- `app/Services/WhatCrmMessageIngestionService.php`
- `app/Services/WhatsAppDeterministicRouterService.php`
- `app/Console/Commands/WhatsAppAiSandbox.php`

Not deployed:
- docs: `docs/whatsapp-ai-admin-agent-prompt-final-2026-12-28.txt` (paste into Admin), `docs/n8n-knowledge-workflow-corrections-2026-12-28.md`, `docs/lead-status-super-admin-owner-correction-proposal.md`
- tests: `tests/Unit/MetaCatalog/MetaCatalogMessagingTest.php`, `tests/Unit/MetaCatalog/MetaCatalogSyncTest.php`, `tests/Unit/WhatsAppAiRouterAndGuardTest.php`, `tests/Unit/WhatsAppAiAcceptanceCorrectionsTest.php`

## Addendum: final release corrections (2026-12-28)

These entries supersede the previous addendum.

- `app/Services/WhatCrmOutboundMessageService.php`: **no longer deployed.** The WhatCRM catalog hunk was removed, and the file is identical to HEAD again (`git diff` is empty). Do not copy it.
- Catalog transport: direct Meta Cloud API only. `META_CATALOG_SEND_TRANSPORT` no longer exists.

Changed in this round. Deploy the current working-tree versions:

```
M  app/Services/LeadStatusTransitionService.php            (owner's change + 3 targeted Super Admin lines; take whole)
?? app/Services/WhatsApp/MetaCloud/MetaCatalogMessageSender.php   (WhatCRM branch removed)
?? app/Services/MetaCatalog/CatalogEligibilityService.php         (requires META_WHATSAPP_* credentials)
?? config/meta_catalog.php                                        (send_transport removed)
?? app/Console/Commands/WhatsAppAiSandbox.php                     (local tool; recorder WhatCRM catalog methods removed)
M  .env.example                                                   (META_WHATSAPP_* catalog block)
```

Tests (not deployed): `tests/Feature/Wave2LeadStatusPostgresAcceptanceTest.php` (one test added) and `tests/Unit/MetaCatalog/MetaCatalogMessagingTest.php` (WhatCRM transport tests replaced by Meta-only transport tests).

## Final deployment file list (authoritative, generated 2026-12-28 from the working tree)

This replaces every list above. It covers all 127 changed (`M`) and new (`??`) files under `app/`, `config/`, `database/`, `resources/`, `routes/`, `public/` and `.env.example`. It includes the owner's and other manual CRM changes, which are deployed as they are in the working tree. `phpunit.xml`, `tests/` and `docs/` are not deployed. `app/Services/WhatCrmOutboundMessageService.php` is unchanged from HEAD and therefore not listed.

```
M  .env.example
?? app/Console/Commands/AiProductFamily.php
?? app/Console/Commands/EvaluateKnowledgeRetrieval.php
M  app/Console/Commands/HandoffInactiveWhatsAppAiConversations.php
?? app/Console/Commands/LearnAiSalesTechniques.php
?? app/Console/Commands/MetaCatalogMappingReport.php
?? app/Console/Commands/RetireAiSalesTechniques.php
?? app/Console/Commands/RollbackAiKnowledge.php
?? app/Console/Commands/SyncAiWebsiteKnowledge.php
?? app/Console/Commands/SyncDriveKnowledge.php
?? app/Console/Commands/SyncMetaCatalog.php
?? app/Console/Commands/VerifyMetaWhatsAppSetup.php
?? app/Console/Commands/WhatsAppAiLegacyHandoffDiagnostic.php
?? app/Console/Commands/WhatsAppAiPromptBackup.php
?? app/Console/Commands/WhatsAppAiSandbox.php
?? app/Console/Commands/WhatsAppAiStatus.php
?? app/Console/Commands/WhatsAppProductMappingReport.php
M  app/Console/Kernel.php
M  app/Exports/KPIReportExport.php
M  app/Exports/KPIReportIndividualExport.php
M  app/Exports/SalesReportExport.php
?? app/Http/Controllers/AiKnowledgeReviewController.php
?? app/Http/Controllers/Api/MetaWhatsAppWebhookController.php
M  app/Http/Controllers/Auth/GoogleLoginController.php
M  app/Http/Controllers/ClientController.php
M  app/Http/Controllers/ReportController.php
M  app/Http/Controllers/TargetController.php
M  app/Http/Controllers/UserController.php
?? app/Http/Middleware/VerifyMetaWhatsAppWebhook.php
M  app/Jobs/ProcessWhatsAppAiReply.php
?? app/Models/AiKnowledgeItem.php
?? app/Models/AiKnowledgeRevision.php
?? app/Models/AiKnowledgeSource.php
M  app/Models/Lead.php
M  app/Models/LeadRefund.php
?? app/Models/MetaCatalogProduct.php
M  app/Models/WhatsAppAiReplyBatch.php
M  app/Providers/AppServiceProvider.php
M  app/Services/Ai/AiProviderManager.php
M  app/Services/Ai/OpenAiProviderClient.php
?? app/Services/AiKnowledgeValidationService.php
?? app/Services/AiWebsiteKnowledgeSyncService.php
?? app/Services/Knowledge/DriveKnowledgeSyncService.php
?? app/Services/Knowledge/GoogleDriveKnowledgeClient.php
?? app/Services/Knowledge/KnowledgeDriveClient.php
?? app/Services/Knowledge/KnowledgeDriveException.php
?? app/Services/Knowledge/KnowledgeProductResolver.php
?? app/Services/Knowledge/KnowledgeRetrievalService.php
?? app/Services/Knowledge/KnowledgeReviewService.php
?? app/Services/Knowledge/N8nKnowledgeDocumentParser.php
?? app/Services/Knowledge/WebsiteCatalogIndex.php
?? app/Services/Knowledge/WebsiteUrl.php
M  app/Services/Kpi/HistoricPerformanceService.php
M  app/Services/LeadStatusTransitionService.php
?? app/Services/MetaCatalog/CatalogEligibilityService.php
?? app/Services/MetaCatalog/CatalogPrice.php
?? app/Services/MetaCatalog/CatalogProductMapper.php
?? app/Services/MetaCatalog/MetaCatalogException.php
?? app/Services/MetaCatalog/MetaCatalogSyncService.php
?? app/Services/MetaCatalog/MetaGraphCatalogClient.php
M  app/Services/Owner/OwnerDashboardService.php
M  app/Services/Sales/SalesAchievementService.php
M  app/Services/Sales/SalesBookingCohortService.php
M  app/Services/SalesAmountCalculator.php
M  app/Services/TargetIncentiveService.php
M  app/Services/WebsiteCatalogDataService.php
M  app/Services/WebsiteCatalogProductSyncService.php
M  app/Services/WhatCrmAssignmentCustomerMessageService.php
M  app/Services/WhatCrmMessageIngestionService.php
M  app/Services/WhatCrmMessageNormalizer.php
?? app/Services/WhatsApp/CustomerLinkResolver.php
?? app/Services/WhatsApp/MetaCloud/CatalogCandidateService.php
?? app/Services/WhatsApp/MetaCloud/CatalogChoiceResolver.php
?? app/Services/WhatsApp/MetaCloud/CatalogMessageBuilder.php
?? app/Services/WhatsApp/MetaCloud/CatalogOrderSummary.php
?? app/Services/WhatsApp/MetaCloud/CatalogSelectionService.php
?? app/Services/WhatsApp/MetaCloud/MetaCatalogMessageSender.php
?? app/Services/WhatsApp/MetaCloud/MetaWhatsAppCloudClient.php
?? app/Services/WhatsApp/MetaCloud/MetaWhatsAppWebhookService.php
?? app/Services/WhatsApp/ProductServiceFamilyService.php
?? app/Services/WhatsApp/WhatsAppAiInactivityService.php
?? app/Services/WhatsApp/WhatsAppAiPrivacyRedactor.php
?? app/Services/WhatsApp/WhatsAppAiReplyGuardService.php
?? app/Services/WhatsApp/WhatsAppAiSalesLearningService.php
?? app/Services/WhatsApp/WhatsAppAiSalesPrompt.php
?? app/Services/WhatsApp/WhatsAppAiUsageRecorder.php
?? app/Services/WhatsApp/WhatsAppGenericEndingFilter.php
?? app/Services/WhatsApp/WhatsAppHindiTerms.php
?? app/Services/WhatsApp/WhatsAppOptOutService.php
?? app/Services/WhatsApp/WhatsAppReplyFormatter.php
?? app/Services/WhatsApp/WhatsAppSafeReplies.php
M  app/Services/WhatsAppAiBufferService.php
M  app/Services/WhatsAppAiReplyService.php
M  app/Services/WhatsAppAiRuntimeDataService.php
M  app/Services/WhatsAppAiStateService.php
M  app/Services/WhatsAppDeterministicRouterService.php
M  app/Services/WhatsAppOpenAiClient.php
M  app/Services/WhatsAppPreLeadHandoffService.php
?? config/ai_knowledge.php
M  config/crm.php
?? config/meta_catalog.php
?? config/meta_whatsapp.php
M  config/whatcrm.php
?? config/whatsapp_service_families.php
?? database/migrations/2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table.php
?? database/migrations/2026_12_16_134620_create_ai_knowledge_tables.php
?? database/migrations/2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables.php
?? database/migrations/2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables.php
?? database/migrations/2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog.php
?? database/migrations/2026_12_27_100000_add_meta_catalog_messaging.php
?? database/migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php
?? database/migrations/2026_12_28_110000_add_marketing_opt_out_to_whatsapp_contacts.php
?? public/assets/admin/css/crm/ai-knowledge/ai-knowledge-review.css
M  public/assets/admin/css/crm/leads/lead-workspace.css
M  resources/views/admin/layouts/header.blade.php
?? resources/views/admin/pages/ai-knowledge/review-index.blade.php
?? resources/views/admin/pages/ai-knowledge/review-show.blade.php
M  resources/views/admin/pages/automation-health/index.blade.php
M  resources/views/admin/pages/dashboards/owner-product-sales.blade.php
M  resources/views/admin/pages/follow-ups/add-follow-up.blade.php
M  resources/views/admin/pages/follow-ups/partials/lead-chat.blade.php
M  resources/views/admin/pages/leads/partials/list-table.blade.php
M  resources/views/admin/pages/whatsapp/ai-agent.blade.php
M  resources/views/admin/report/sales_report.blade.php
M  routes/api.php
M  routes/web.php
```

Migrations: deploy only the new `database/migrations` files listed above, and run them through the existing pipeline in its existing order. No migration was added or changed in this round.
