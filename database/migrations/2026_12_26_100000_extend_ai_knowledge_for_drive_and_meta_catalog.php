<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema for the n8n Google Drive knowledge import, the
 * knowledge review workflow and the read-only Meta Catalog reference index.
 * Every new column is nullable or defaulted so existing website_api and
 * crm_learning rows keep working unchanged. Requires
 * 2026_12_16_134620_create_ai_knowledge_tables.
 */
class ExtendAiKnowledgeForDriveAndMetaCatalog extends Migration
{
    public function up()
    {
        Schema::table('ai_knowledge_sources', function (Blueprint $table) {
            $table->string('provider', 30)->default('website_api');
            $table->string('document_kind', 30)->nullable();
            $table->string('external_file_id', 191)->nullable();
            $table->string('external_file_name')->nullable();
            $table->string('external_md5', 64)->nullable();
            $table->timestamp('external_modified_at')->nullable();
            $table->unsignedInteger('schema_version')->nullable();
            $table->string('source_content_hash', 64)->nullable();
            $table->string('extractor_revision', 128)->nullable();
            $table->string('extraction_status', 30)->nullable();
            $table->timestamp('collector_fetched_at')->nullable();
            $table->timestamp('collector_verified_at')->nullable();
            $table->json('diagnostics')->nullable();

            $table->index(['provider', 'external_file_id'], 'ai_knowledge_sources_provider_file_idx');
            $table->index(['provider', 'document_kind', 'sync_status'], 'ai_knowledge_sources_provider_kind_idx');
        });

        Schema::table('ai_knowledge_items', function (Blueprint $table) {
            $table->string('scope_level', 30)->nullable();
            $table->string('mapping_status', 30)->nullable();
            $table->string('website_product_slug', 191)->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();

            $table->index(['mapping_status', 'approval_status'], 'ai_knowledge_items_mapping_idx');
            $table->index('website_product_slug');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                "CREATE INDEX ai_knowledge_items_fts_idx ON ai_knowledge_items
                 USING GIN (to_tsvector('simple', coalesce(title, '') || ' ' || coalesce(content, '')))"
            );
        }

        Schema::create('ai_knowledge_sync_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 30);
            $table->string('status', 30);
            $table->json('counts')->nullable();
            $table->json('diagnostics')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['provider', 'started_at']);
        });

        Schema::create('meta_catalog_sync_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('catalog_id', 64);
            $table->string('status', 30);
            $table->unsignedInteger('expected_count')->nullable();
            $table->unsignedInteger('fetched_count')->default(0);
            $table->unsignedInteger('unique_count')->default(0);
            $table->unsignedInteger('pages')->default(0);
            $table->string('error_code', 60)->nullable();
            $table->json('diagnostics')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['catalog_id', 'started_at']);
        });

        // Synchronized, read-only reference of the Meta Catalog. Never edited in the
        // CRM and never pushed back to Meta; the website feed stays the editor.
        Schema::create('meta_catalog_products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('catalog_id', 64);
            $table->string('retailer_id', 191);
            $table->string('meta_product_id', 64)->nullable();

            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->bigInteger('price_minor')->nullable();
            $table->bigInteger('sale_price_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('price_raw', 64)->nullable();
            $table->string('sale_price_raw', 64)->nullable();
            $table->string('availability', 40)->nullable();
            $table->string('visibility', 40)->nullable();
            $table->string('review_status', 40)->nullable();
            $table->text('url')->nullable();
            $table->text('image_url')->nullable();
            $table->string('brand')->nullable();
            $table->string('category')->nullable();
            $table->string('product_type')->nullable();
            $table->json('custom_labels')->nullable();
            $table->string('content_hash', 64);

            $table->boolean('is_present')->default(true);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->uuid('last_seen_run_id')->nullable();

            $table->uuid('product_id')->nullable();
            $table->unsignedBigInteger('website_service_type_id')->nullable();
            $table->unsignedBigInteger('website_service_product_id')->nullable();
            $table->unsignedBigInteger('website_location_id')->nullable();
            $table->string('website_slug', 191)->nullable();
            $table->string('mapping_status', 30)->default('unmapped');
            $table->json('mapping_notes')->nullable();
            $table->boolean('price_conflict')->default(false);
            $table->timestamp('mapped_at')->nullable();

            $table->timestamps();

            $table->unique(['catalog_id', 'retailer_id'], 'meta_catalog_products_identity_unique');
            $table->index(['mapping_status', 'is_present']);
            $table->index('website_service_type_id');
            $table->index('website_service_product_id');
            $table->index('product_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('meta_catalog_products');
        Schema::dropIfExists('meta_catalog_sync_runs');
        Schema::dropIfExists('ai_knowledge_sync_runs');

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS ai_knowledge_items_fts_idx');
        }

        Schema::table('ai_knowledge_items', function (Blueprint $table) {
            $table->dropIndex('ai_knowledge_items_mapping_idx');
            $table->dropIndex(['website_product_slug']);
            $table->dropColumn(['scope_level', 'mapping_status', 'website_product_slug', 'reviewed_by', 'reviewed_at', 'review_note']);
        });

        Schema::table('ai_knowledge_sources', function (Blueprint $table) {
            $table->dropIndex('ai_knowledge_sources_provider_file_idx');
            $table->dropIndex('ai_knowledge_sources_provider_kind_idx');
            $table->dropColumn([
                'provider', 'document_kind', 'external_file_id', 'external_file_name', 'external_md5',
                'external_modified_at', 'schema_version', 'source_content_hash', 'extractor_revision',
                'extraction_status', 'collector_fetched_at', 'collector_verified_at', 'diagnostics',
            ]);
        });
    }
}
