<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDeliveryTrackingToWhatsappAiReplyBatchesTable extends Migration
{
    public function up()
    {
        Schema::table(
            'whatsapp_ai_reply_batches',
            function (Blueprint $table) {
                $table->string('delivery_status', 30)
                    ->nullable();

                $table->text('outbound_body')
                    ->nullable();

                $table->timestamp('send_started_at')
                    ->nullable();

                $table->timestamp('send_accepted_at')
                    ->nullable();

                $table->string('provider_message_id', 255)
                    ->nullable();

                $table->index('delivery_status');
            }
        );
    }

    public function down()
    {
        Schema::table(
            'whatsapp_ai_reply_batches',
            function (Blueprint $table) {
                $table->dropIndex(['delivery_status']);

                $table->dropColumn([
                    'delivery_status',
                    'outbound_body',
                    'send_started_at',
                    'send_accepted_at',
                    'provider_message_id',
                ]);
            }
        );
    }
}
