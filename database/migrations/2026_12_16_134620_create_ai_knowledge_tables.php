<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAiKnowledgeTables extends Migration
{
    public function up()
    {
        Schema::create('ai_knowledge_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('source_key', 191)->unique();
            $table->string('source_type', 40);
            $table->string('name');
            $table->text('source_url')->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('next_sync_at')->nullable();

            $table->string('sync_status', 30)->default('pending');
            $table->text('last_error')->nullable();

            $table->timestamps();

            $table->index(['is_active', 'next_sync_at']);
        });

        Schema::create('ai_knowledge_items', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('source_id');
            $table->uuid('product_id')->nullable();

            $table->unsignedBigInteger('website_service_type_id')->nullable();
            $table->unsignedBigInteger('website_service_product_id')->nullable();
            $table->unsignedBigInteger('website_location_id')->nullable();

            $table->string('item_key', 191)->unique();
            $table->string('knowledge_type', 40);
            $table->string('title');
            $table->string('city')->nullable();
            $table->string('language', 35)->default('und');

            $table->longText('content');
            $table->json('metadata')->nullable();
            $table->text('source_url')->nullable();

            $table->string('content_hash', 64);

            $table->string('approval_status', 30)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('version')->default(1);

            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->timestamps();

            $table->foreign('source_id')
                ->references('id')
                ->on('ai_knowledge_sources')
                ->restrictOnDelete();

            $table->index('product_id');
            $table->index('website_service_type_id');
            $table->index('website_service_product_id');
            $table->index('website_location_id');

            $table->index(
                ['approval_status', 'is_active', 'knowledge_type'],
                'ai_knowledge_publish_idx'
            );

            $table->index(['city', 'knowledge_type']);
        });

        Schema::create('ai_knowledge_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('knowledge_item_id');
            $table->unsignedInteger('version');

            $table->json('snapshot');
            $table->string('change_reason')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->foreign('knowledge_item_id')
                ->references('id')
                ->on('ai_knowledge_items')
                ->restrictOnDelete();

            $table->unique(
                ['knowledge_item_id', 'version'],
                'ai_knowledge_revision_unique'
            );
        });
    }

    public function down()
    {
        Schema::dropIfExists('ai_knowledge_revisions');
        Schema::dropIfExists('ai_knowledge_items');
        Schema::dropIfExists('ai_knowledge_sources');
    }
}