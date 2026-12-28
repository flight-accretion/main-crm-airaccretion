<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp customer opt-out (additive, nullable, reversible).
 *
 * - whatsapp_contacts.marketing_opted_out_at / marketing_opt_out_source:
 *   current promotional opt-out state (NULL = not opted out). Existing rows
 *   are not changed.
 * - whatsapp_consent_events: append-only audit of every opt-out and every
 *   staff restoration (who, when, why, from which message).
 *
 * Application code tolerates both being absent (opt-out is then inactive).
 * Rollback drops the audit table and the two columns: export
 * whatsapp_consent_events first if production has recorded events.
 */
class AddMarketingOptOutToWhatsappContacts extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('whatsapp_contacts', 'marketing_opted_out_at')) {
            Schema::table('whatsapp_contacts', function (Blueprint $table) {
                $table->timestamp('marketing_opted_out_at')->nullable();
                $table->string('marketing_opt_out_source', 40)->nullable();
            });
        }

        if (!Schema::hasTable('whatsapp_consent_events')) {
            Schema::create('whatsapp_consent_events', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('contact_id')->index();
                $table->string('event', 30);
                $table->string('source', 40);
                $table->uuid('message_id')->nullable();
                $table->uuid('actor_user_id')->nullable();
                $table->text('note')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['contact_id', 'created_at']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('whatsapp_consent_events');

        if (Schema::hasColumn('whatsapp_contacts', 'marketing_opted_out_at')) {
            Schema::table('whatsapp_contacts', function (Blueprint $table) {
                $table->dropColumn(['marketing_opted_out_at', 'marketing_opt_out_source']);
            });
        }
    }
}
