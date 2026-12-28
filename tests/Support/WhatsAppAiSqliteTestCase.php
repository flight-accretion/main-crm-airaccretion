<?php

namespace Tests\Support;

use App\Models\EmailLeadProductUserAssignment;
use App\Models\AiAgent;
use App\Models\AiModelProfile;
use App\Models\Lead;
use App\Models\Product;
use App\Models\SalespersonAvailability;
use App\Models\Service;
use App\Models\User;
use App\Models\UserType;
use App\Models\WhatsAppAiAgentSetting;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SQLite in-memory fixture for WhatsApp AI tests, derived verbatim from
 * tests/Unit/WhatsAppAiReplyServiceTest.php (schema + helpers only).
 * SQLite results do not prove PostgreSQL locking behaviour.
 */
abstract class WhatsAppAiSqliteTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Production defaults, independent of a developer .env: tests that
        // cover these corrections switch them on themselves.
        config()->set('whatcrm.ai_guard_correction_enabled', false);
        config()->set('whatcrm.ai_handoff_ack_enabled', false);

        Carbon::setTestNow(
            Carbon::create(2026, 8, 23, 18, 45, 0)
        );

        config()->set('database.default', 'sqlite');
        config()->set(
            'database.connections.sqlite',
            [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ]
        );
        config()->set(
            'whatcrm.send_message_url',
            'https://web.airaccretion.com/api/v1/send-message'
        );
        config()->set('whatcrm.send_message_token', 'test-token');
        config()->set('whatcrm.default_country_code', '91');
        config()->set('whatcrm.ai_auto_dispatch', false);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createSalesUser(string $name): User
    {
        $type = UserType::query()
            ->firstOrCreate(
                [
                    'user_type' => UserType::SALES_EXECUTIVE,
                ],
                [
                    'id' => (string) Str::uuid(),
                    'status' => 1,
                ]
            );

        return User::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'email' => Str::uuid() . '@example.test',
            'password' => 'secret',
            'user_type_id' => $type->id,
            'status' => 1,
        ]);
    }

    protected function makeAvailable(User $user): void
    {
        SalespersonAvailability::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'state' => 'available',
            'is_available' => true,
            'is_opted_in' => true,
            'last_response_at' => now(),
        ]);
    }

    protected function createReadyAiSetting(
        string $prompt,
        int $bufferSeconds = 4,
        int $contextMessageLimit = 10000
    ): WhatsAppAiAgentSetting {
        WhatsAppAiAgentSetting::query()->delete();

        $profile = AiModelProfile::create([
            'id' => (string) Str::uuid(),
            'name' => 'WhatsApp Test Profile',
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'enabled' => true,
        ]);
        $profile->setApiKey('openai-key');
        $profile->save();

        $agent = AiAgent::create([
            'id' => (string) Str::uuid(),
            'name' => 'WhatsApp Test Agent',
            'agent_type' => 'whatsapp',
            'ai_model_profile_id' => $profile->id,
            'prompt' => $prompt,
            'enabled' => true,
        ]);

        return WhatsAppAiAgentSetting::create([
            'id' => (string) Str::uuid(),
            'enabled' => true,
            'auto_reply_enabled' => true,
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'prompt' => $prompt,
            'buffer_seconds' => $bufferSeconds,
            'context_message_limit' => $contextMessageLimit,
            'ai_agent_id' => $agent->id,
        ]);
    }

    protected function createSchema(): void
    {
        Schema::create('user_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('user_type');
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->uuid('user_type_id')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('ai_model_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('provider');
            $table->string('model');
            $table->text('api_key_encrypted')->nullable();
            $table->boolean('enabled')->default(true);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('agent_type');
            $table->uuid('ai_model_profile_id');
            $table->text('prompt')->nullable();
            $table->boolean('enabled')->default(true);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('contact_number')->nullable();
            $table->string('alternate_number')->nullable();
            $table->integer('status')->default(1);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('client_id');
            $table->uuid('representative_user_id')->nullable();
            $table->json('service_ids')->nullable();
            $table->json('product_ids')->nullable();
            $table->integer('number_of_passengers')->nullable();
            $table->text('description')->nullable();
            $table->string('occasion')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_rides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->timestamp('from_date')->nullable();
            $table->timestamp('to_date')->nullable();
            $table->string('from_place')->nullable();
            $table->string('to_place')->nullable();
            $table->uuid('service_address_id')->nullable();
            $table->boolean('is_tba')->default(false);
            $table->integer('total_time')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->timestamp('next_followup_date')->nullable();
            $table->text('followup_note')->nullable();
            $table->integer('status')->default(0);
            $table->uuid('followed_by')->nullable();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->unsignedInteger('pricing_revision')->nullable();
            $table->timestamps();
        });

        // CRM payment/refund tables (subset of the real columns) used by the
        // effective business outcome rules for weekly learning.
        Schema::create('payment_audit_trail', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_followup_id');
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->timestamp('paid_date')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_reference')->nullable();
            $table->text('narration')->nullable();
            $table->integer('payment_status')->default(0);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_payment_reversals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('payment_audit_id');
            $table->uuid('lead_id');
            $table->timestamps();
        });

        Schema::create('lead_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_followup_id');
            $table->decimal('refund_amount', 12, 2)->default(0);
            $table->integer('status')->nullable();
            $table->string('approval_status', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('product');
            $table->integer('status')->default(1);
            $table->json('user_ids')->nullable();
            $table->timestamps();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('service');
            $table->text('description')->nullable();
            $table->integer('service_amount')->default(0);
            $table->decimal('fees_percent', 5, 2)->default(0);
            $table->text('terms_and_conditions')->nullable();
            $table->json('product_ids')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('lead_allocation_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('office_start_time')->default('10:30');
            $table->string('office_end_time')->default('19:30');
            $table->integer('popup_interval_minutes')->default(120);
            $table->integer('minimum_leads_before_popup')->default(1);
            $table->boolean('auto_allocation_enabled')->default(true);
            $table->string('allocation_method')->default('balanced');
            $table->timestamps();
        });

        Schema::create('salesperson_availability', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('state')->default('offline');
            $table->boolean('is_available')->default(false);
            $table->boolean('is_opted_in')->default(false);
            $table->timestamp('last_popup_at')->nullable();
            $table->timestamp('last_response_at')->nullable();
            $table->timestamps();
        });

        Schema::create('email_lead_product_user_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('product_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('lead_allocation_queue', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->uuid('assigned_to')->nullable();
            $table->string('status')->default('queued');
            $table->string('reason')->nullable();
            $table->integer('attempt_count')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_allocation_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id')->nullable();
            $table->uuid('salesperson_id')->nullable();
            $table->string('action');
            $table->string('result')->nullable();
            $table->text('details')->nullable();
            $table->timestamps();
        });

        Schema::create('ivr_call_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id')->nullable();
            $table->timestamp('call_start_at')->nullable();
            $table->timestamp('initial_followup_created_at')->nullable();
            $table->string('processing_status')->nullable();
            $table->timestamps();
        });

        Schema::create('email_lead_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('followup_created_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatcrm_agent_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('whatcrm_agent_id')->nullable();
            $table->string('whatcrm_agent_name')->nullable();
            $table->uuid('crm_user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('normalized_phone', 30)->unique();
            $table->string('raw_phone', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('contact_id');
            $table->string('channel', 20)->default('sales');
            $table->uuid('lead_id')->nullable();
            $table->uuid('assigned_user_id')->nullable();
            $table->string('whatcrm_chat_id')->nullable();
            $table->string('status', 30)->default('open');
            $table->text('last_message')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->string('conversation_owner', 20)->default('AI');
            $table->json('ai_state')->nullable();
            $table->timestamp('last_conversation_activity_at')->nullable();
            $table->timestamp('last_customer_message_at')->nullable();
            $table->timestamp('last_ai_message_at')->nullable();
            $table->timestamp('human_handoff_at')->nullable();
            $table->string('handoff_reason', 100)->nullable();
            $table->string('handoff_priority', 10)->nullable();
            $table->text('human_summary')->nullable();
            $table->unsignedInteger('activity_version')->default(0);
            // Mirrors 2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables.
            $table->timestamp('ai_followup_sent_at')->nullable();
            $table->unsignedInteger('ai_followup_activity_version')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->uuid('lead_followup_id')->nullable();
            $table->uuid('ai_reply_batch_id')->nullable();
            $table->timestamp('ai_processed_at')->nullable();
            $table->string('provider_message_id')->nullable()->unique();
            $table->string('direction', 20);
            $table->string('sender_type', 30);
            $table->uuid('sender_user_id')->nullable();
            $table->string('message_type', 30)->default('text');
            $table->text('body')->nullable();
            $table->string('provider_status', 50)->nullable();
            $table->timestamp('message_at')->nullable();
            $table->timestamp('crm_read_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_ai_agent_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->boolean('auto_reply_enabled')->default(false);
            $table->string('provider', 50)->default('openai');
            $table->string('model')->default('gpt-4o-mini');
            $table->text('prompt')->nullable();
            $table->text('api_key_encrypted')->nullable();
            $table->unsignedInteger('buffer_seconds')->default(10);
            $table->unsignedInteger('context_message_limit')->default(10000);
            $table->uuid('ai_model_profile_id')->nullable();
            $table->uuid('ai_agent_id')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_ai_reply_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->string('status', 30)->default('pending');
            $table->timestamp('process_after')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->uuid('response_message_id')->nullable();
            $table->uuid('assigned_user_id')->nullable();
            $table->string('detected_product')->nullable();
            $table->text('error')->nullable();
            $table->json('message_ids')->nullable();
            // Mirrors 2026_12_15_182225 (delivery tracking) and 2026_12_16_200000 (batch_type).
            $table->string('delivery_status', 30)->nullable();
            $table->text('outbound_body')->nullable();
            $table->timestamp('send_started_at')->nullable();
            $table->timestamp('send_accepted_at')->nullable();
            $table->string('provider_message_id', 255)->nullable();
            $table->string('batch_type', 30)->default('reply');
            $table->timestamps();
        });

        // Real migration for the usage and learning-example tables.
        require_once database_path('migrations/2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables.php');
        (new \CreateWhatsappAiUsageAndLearningTables())->up();
    }
}
