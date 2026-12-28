<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Native catalog messages sent directly through the Meta WhatsApp Cloud API.
 *
 * Additive and reversible: catalog delivery columns on the existing AI reply
 * batch (one logical reply per batch, same claim), and an idempotency ledger
 * for Meta webhook events. Nothing existing is altered.
 */
class AddMetaCatalogMessaging extends Migration
{
    public function up()
    {
        Schema::table('whatsapp_ai_reply_batches', function (Blueprint $table) {
            // whatcrm_text | meta_catalog
            $table->string('delivery_channel', 30)->nullable();
            // product | product_list
            $table->string('catalog_message_type', 30)->nullable();
            $table->json('catalog_retailer_ids')->nullable();
            // accepted | sent | delivered | read | failed | uncertain | rejected
            $table->string('catalog_delivery_status', 30)->nullable();
            $table->string('catalog_error_code', 50)->nullable();
            $table->index('catalog_delivery_status');
        });

        Schema::create('meta_whatsapp_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // sha256 of the event identity: duplicate deliveries are ignored.
            $table->string('event_key', 64)->unique();
            // status | message | order | unsupported
            $table->string('kind', 30);
            $table->string('provider_message_id', 255)->nullable();
            $table->string('status', 30)->nullable();
            // applied | ignored | unknown_message | duplicate_inbound | ingested
            $table->string('outcome', 40)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index('provider_message_id');
            $table->index(['kind', 'received_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('meta_whatsapp_webhook_events');

        Schema::table('whatsapp_ai_reply_batches', function (Blueprint $table) {
            $table->dropIndex(['catalog_delivery_status']);
            $table->dropColumn([
                'delivery_channel',
                'catalog_message_type',
                'catalog_retailer_ids',
                'catalog_delivery_status',
                'catalog_error_code',
            ]);
        });
    }
}
