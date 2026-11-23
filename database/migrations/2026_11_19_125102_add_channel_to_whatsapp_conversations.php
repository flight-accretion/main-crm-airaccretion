<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class AddChannelToWhatsappConversations extends Migration
{
    public function up()
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->string('channel', 20)
                ->default('sales');
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropUnique('whatsapp_conversations_contact_id_unique');

            $table->unique(
                ['contact_id', 'channel'],
                'wa_conversations_contact_channel_unique'
            );

            $table->index(
                'channel',
                'wa_conversations_channel_index'
            );
        });
    }

    public function down()
    {
        // Do not silently delete Operations conversations on rollback.
        if (DB::table('whatsapp_conversations')
            ->where('channel', 'operations')
            ->exists()) {
            throw new RuntimeException(
                'Cannot roll back while Operations conversations exist.'
            );
        }

        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropUnique('wa_conversations_contact_channel_unique');
            $table->dropIndex('wa_conversations_channel_index');
            $table->unique('contact_id');
            $table->dropColumn('channel');
        });
    }
}
