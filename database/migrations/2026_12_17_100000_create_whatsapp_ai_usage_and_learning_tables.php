<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only (two new tables, no change to existing tables).
 *
 * - whatsapp_ai_usage_events: one row per WhatsApp AI provider request with the
 *   provider-REPORTED token usage. Token columns stay NULL when the provider did
 *   not report usage ("unknown", never zero). No prompt or customer text is kept.
 * - ai_sales_learning_examples: conversations already analysed by weekly sales
 *   learning, so the same example is never processed twice (fingerprint =
 *   conversation + latest human agent message).
 *
 * Application code tolerates both tables being absent (usage is then not
 * recorded; learning skips with a reason), so code can roll back independently.
 */
class CreateWhatsappAiUsageAndLearningTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('whatsapp_ai_usage_events')) {
            Schema::create('whatsapp_ai_usage_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('purpose', 30);
                $table->uuid('batch_id')->nullable();
                $table->uuid('conversation_id')->nullable();
                $table->string('provider', 30)->nullable();
                $table->string('model', 120)->nullable();
                $table->unsignedInteger('input_tokens')->nullable();
                $table->unsignedInteger('output_tokens')->nullable();
                $table->unsignedInteger('total_tokens')->nullable();
                $table->boolean('usage_reported')->default(false);
                $table->unsignedInteger('request_count')->default(1);
                $table->unsignedInteger('latency_ms')->nullable();
                $table->string('outcome', 30);
                $table->timestamp('created_at')->useCurrent();
                $table->index(['purpose', 'created_at']);
                $table->index('batch_id');
            });
        }

        if (!Schema::hasTable('ai_sales_learning_examples')) {
            Schema::create('ai_sales_learning_examples', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('conversation_id');
                $table->uuid('lead_id')->nullable();
                $table->string('fingerprint', 64)->unique();
                $table->string('outcome', 40);
                $table->unsignedInteger('techniques_published')->default(0);
                $table->timestamp('processed_at');
                $table->timestamps();
                $table->index('conversation_id');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('ai_sales_learning_examples');
        Schema::dropIfExists('whatsapp_ai_usage_events');
    }
}
