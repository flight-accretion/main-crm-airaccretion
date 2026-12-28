<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only. Supports the single contextual inactivity follow-up:
 * - whatsapp_ai_reply_batches.batch_type separates ordinary replies from the
 *   one inactivity follow-up so both share the same claim/send/delivery path.
 * - whatsapp_conversations.ai_followup_activity_version records the customer
 *   activity cycle that already received its follow-up, so a follow-up is never
 *   repeated for the same cycle and AI output never resets the inactivity clock.
 */
class AddAiFollowupTrackingToWhatsappAiTables extends Migration
{
    public function up()
    {
        if (
            Schema::hasTable('whatsapp_ai_reply_batches')
            && !Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type')
        ) {
            Schema::table('whatsapp_ai_reply_batches', function (Blueprint $table) {
                $table->string('batch_type', 30)->default('reply')->index();
            });
        }

        if (Schema::hasTable('whatsapp_conversations')) {
            Schema::table('whatsapp_conversations', function (Blueprint $table) {
                if (!Schema::hasColumn('whatsapp_conversations', 'ai_followup_sent_at')) {
                    $table->timestamp('ai_followup_sent_at')->nullable();
                }

                if (!Schema::hasColumn('whatsapp_conversations', 'ai_followup_activity_version')) {
                    $table->unsignedInteger('ai_followup_activity_version')->nullable();
                }
            });
        }
    }

    public function down()
    {
        if (
            Schema::hasTable('whatsapp_ai_reply_batches')
            && Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type')
        ) {
            Schema::table('whatsapp_ai_reply_batches', function (Blueprint $table) {
                $table->dropIndex(['batch_type']);
                $table->dropColumn('batch_type');
            });
        }

        if (Schema::hasTable('whatsapp_conversations')) {
            $columns = array_values(array_filter(
                ['ai_followup_sent_at', 'ai_followup_activity_version'],
                fn ($column) => Schema::hasColumn('whatsapp_conversations', $column)
            ));

            if ($columns !== []) {
                Schema::table('whatsapp_conversations', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }
    }
}
