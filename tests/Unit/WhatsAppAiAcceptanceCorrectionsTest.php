<?php

namespace Tests\Unit;

use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\WhatsAppAiSalesPrompt;
use App\Services\WhatsApp\WhatsAppSafeReplies;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * Local AI acceptance corrections (2026-12-26, both flags off by default): closing acknowledgement on
 * every handoff (urgent first, never after an uncertain send, never after a
 * human reply, once), canonical booking/payment reasons, the bounded
 * availability rewrite with a safe fallback, and versioned prompt rollback.
 */
class WhatsAppAiAcceptanceCorrectionsTest extends WhatsAppAiSqliteTestCase
{
    private const OPENAI = 'https://api.openai.com/v1/responses';

    /** @var array<int, array|callable|string> */
    private array $aiQueue = [];

    private int $sendStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);

        // Both corrections are off by default; these tests switch them on as the
        // local acceptance setup does (approved 2026-12-26).
        config()->set('whatcrm.ai_guard_correction_enabled', true);
        config()->set('whatcrm.ai_handoff_ack_enabled', true);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiQueue) ?? ['reply' => 'Happy to help with your ride.'];
                $next = is_callable($next) ? $next($request) : $next;

                return Http::response(['output_text' => is_string($next) ? $next : json_encode($next)], 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                return Http::response([
                    'success' => $this->sendStatus === 200,
                    'metaResponse' => ['messages' => [['id' => 'wamid.OUT-'.Str::random(8), 'message_status' => 'accepted']]],
                ], $this->sendStatus);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });
    }

    // ------------------------------------------------------------------
    // Handoff acknowledgement
    // ------------------------------------------------------------------

    public function test_urgent_air_ambulance_is_handed_over_first_then_one_fixed_acknowledgement(): void
    {
        $in = $this->inbound('Urgent air ambulance needed, ICU patient in Delhi', 'wamid.H-1');

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('HUMAN', $conversation->conversation_owner, 'Handed over at ingestion, no AI wait.');
        $this->assertSame('urgent_air_ambulance', $conversation->handoff_reason);
        $this->assertSame(0, $this->openAiCount());
        $this->assertSame([WhatsAppSafeReplies::handoffAcknowledgement('urgent_air_ambulance', 'en')], $this->sentBodies());
        $this->assertSame('sent', WhatsAppAiReplyBatch::query()->where('batch_type', 'handoff_ack')->value('status'));
    }

    public function test_acknowledgement_is_sent_once_and_never_after_a_human_or_template_message(): void
    {
        $in = $this->inbound('I want to talk to a human', 'wamid.H-2');
        $this->assertCount(1, $this->sentBodies());

        // A second attempt for the same handoff (e.g. a retried job) sends nothing.
        $this->assertSame('skipped', app(WhatsAppAiReplyService::class)->sendHandoffAcknowledgement($in['conversation_id'], 'customer_requested_human'));

        // Fresh handoff where a person (or the assignment template) already wrote.
        $other = $this->inbound('Hello', 'wamid.H-3', '+91 90000 22222');
        DB::table('whatsapp_conversations')->where('id', $other['conversation_id'])->update(['conversation_owner' => 'HUMAN', 'human_handoff_at' => now(), 'handoff_reason' => 'customer_requested_human']);
        DB::table('whatsapp_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $other['conversation_id'], 'direction' => 'outgoing',
            'body' => 'Hi, this is Riya from Accretion.', 'message_type' => 'text', 'sender_type' => 'agent',
            'message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame('skipped', app(WhatsAppAiReplyService::class)->sendHandoffAcknowledgement($other['conversation_id'], 'customer_requested_human'));
        $this->assertCount(1, $this->sentBodies());
    }

    public function test_router_discount_handoff_after_an_ai_reply_still_gets_one_acknowledgement(): void
    {
        $this->inbound('Yacht in Goa for 6 people', 'wamid.H-20');
        $this->aiQueue[] = ['reply' => 'We have yacht options in Goa for 6 guests.'];
        $this->process();
        $this->assertCount(1, $this->sentBodies());

        Carbon::setTestNow(now()->addMinutes(1));
        $in = $this->inbound('Can you give me a 20% discount?', 'wamid.H-21');

        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner);
        $this->assertSame('discount_approval_request', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
        $this->assertSame(1, $this->openAiCount(), 'The discount request is never sent to the AI.');
        $this->assertSame(
            ['We have yacht options in Goa for 6 guests.', WhatsAppSafeReplies::handoffAcknowledgement('discount_approval_request', 'en')],
            $this->sentBodies()
        );
    }

    public function test_router_handoff_in_the_same_second_as_the_previous_ai_reply_still_gets_one_acknowledgement(): void
    {
        // Timestamps have whole-second precision: an AI reply sent in the same
        // second as the handoff is earlier, not a person writing after it.
        $this->inbound('Yacht in Goa for 6 people', 'wamid.H-30');
        $this->aiQueue[] = ['reply' => 'We have yacht options in Goa for 6 guests.'];
        $this->process();

        $in = $this->inbound('Can you give me a 20% discount?', 'wamid.H-31');

        $this->assertSame('discount_approval_request', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
        $this->assertSame(
            ['We have yacht options in Goa for 6 guests.', WhatsAppSafeReplies::handoffAcknowledgement('discount_approval_request', 'en')],
            $this->sentBodies()
        );
        $this->assertSame('skipped', app(WhatsAppAiReplyService::class)->sendHandoffAcknowledgement($in['conversation_id'], 'discount_approval_request'), 'Still only once.');
    }

    public function test_a_person_writing_in_the_same_second_after_the_handoff_still_blocks_the_acknowledgement(): void
    {
        $in = $this->inbound('Hello', 'wamid.H-32');
        $this->aiQueue[] = ['reply' => 'Hello! How can I help?'];
        $this->process();

        DB::table('whatsapp_conversations')->where('id', $in['conversation_id'])->update(['conversation_owner' => 'HUMAN', 'human_handoff_at' => now(), 'handoff_reason' => 'customer_requested_human']);
        $known = app(WhatsAppAiReplyService::class)->outgoingMessageIdsThisSecond($in['conversation_id']);
        DB::table('whatsapp_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $in['conversation_id'], 'direction' => 'outgoing',
            'body' => 'Hi, this is Riya from Accretion.', 'message_type' => 'text', 'sender_type' => 'agent',
            'message_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('skipped', app(WhatsAppAiReplyService::class)->sendHandoffAcknowledgement($in['conversation_id'], 'customer_requested_human', '', $known));
        $this->assertCount(1, $this->sentBodies());
    }

    public function test_acknowledgement_can_be_disabled(): void
    {
        config()->set('whatcrm.ai_handoff_ack_enabled', false);
        $this->inbound('Urgent air ambulance needed, ICU patient in Delhi', 'wamid.H-4');

        $this->assertSame([], $this->sentBodies());
    }

    public function test_both_corrections_are_off_by_default(): void
    {
        // The fallback when the variable is not set (production .env has neither).
        $config = (string) file_get_contents(base_path('config/whatcrm.php'));

        $this->assertStringContainsString("env('WHATSAPP_AI_GUARD_CORRECTION_ENABLED', false)", $config);
        $this->assertStringContainsString("env('WHATSAPP_AI_HANDOFF_ACK_ENABLED', false)", $config);
        $this->assertStringContainsString("WHATSAPP_AI_GUARD_CORRECTION_ENABLED=false", (string) file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString("WHATSAPP_AI_HANDOFF_ACK_ENABLED=false", (string) file_get_contents(base_path('.env.example')));
    }

    public function test_ai_payment_request_gets_one_closing_reply_and_a_canonical_reason(): void
    {
        $in = $this->inbound('Ok send me the link', 'wamid.H-5');
        $this->aiQueue[] = [
            'reply' => 'Thank you! Our team will share the payment details here shortly.',
            'needs_human' => true,
            'needs_human_reason' => 'Customer requests payment link for booking.',
        ];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('HUMAN', $conversation->conversation_owner);
        $this->assertSame('payment_intent', $conversation->handoff_reason, 'One canonical reason, not free text.');
        $this->assertSame(['Thank you! Our team will share the payment details here shortly.'], $this->sentBodies());
    }

    public function test_with_acknowledgement_off_handoffs_send_nothing_as_before(): void
    {
        config()->set('whatcrm.ai_handoff_ack_enabled', false);
        $in = $this->inbound('Ok send me the link', 'wamid.H-5b');
        $this->aiQueue[] = ['reply' => 'Thank you! Our team will share the payment details.', 'needs_human' => true, 'needs_human_reason' => 'Customer requests payment link for booking.'];
        $this->process();

        $this->assertSame('payment_intent', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason, 'The reason fix is not behind the flag.');
        $this->assertSame([], $this->sentBodies());
    }

    public function test_ai_failure_handoff_gets_the_general_acknowledgement(): void
    {
        $in = $this->inbound('Hello', 'wamid.H-5c');
        $this->aiQueue[] = 'not json at all';
        $this->process();

        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner);
        $this->assertSame([WhatsAppSafeReplies::handoffAcknowledgement('general', 'en')], $this->sentBodies());
    }

    public function test_ai_handoff_without_a_reply_uses_the_fixed_text_in_the_customer_language(): void
    {
        $in = $this->inbound('Discount milega kya? hum 10 log hain', 'wamid.H-6');
        $this->aiQueue[] = ['reply' => '', 'needs_human' => true, 'needs_human_reason' => 'discount request'];
        $this->process();

        $this->assertSame('discount_approval_request', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
        $this->assertSame([WhatsAppSafeReplies::handoffAcknowledgement('discount_approval_request', 'hinglish')], $this->sentBodies());
    }

    public function test_ai_detected_urgency_hands_over_before_the_fixed_acknowledgement(): void
    {
        $in = $this->inbound('My father is very critical, need help', 'wamid.H-7');
        $this->aiQueue[] = ['reply' => 'I will look into options and get back.', 'needs_human' => true, 'needs_human_reason' => 'urgent medical emergency'];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('urgent_assistance', $conversation->handoff_reason);
        $this->assertSame([WhatsAppSafeReplies::handoffAcknowledgement('urgent_assistance', 'en')], $this->sentBodies(), 'The AI draft is not sent for urgent cases.');
    }

    public function test_uncertain_delivery_never_gets_an_acknowledgement(): void
    {
        $in = $this->inbound('Hello', 'wamid.H-8');
        $this->sendStatus = 500;
        $this->aiQueue[] = ['reply' => 'Hello! How can I help?'];
        $this->process();

        $this->assertSame('ai_delivery_uncertain', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
        $this->assertCount(1, $this->sentBodies(), 'Only the original attempt; nothing after an uncertain send.');
        $this->assertSame(0, WhatsAppAiReplyBatch::query()->where('batch_type', 'handoff_ack')->count());
    }

    // ------------------------------------------------------------------
    // Availability: bounded rewrite, then a safe reply (never silent)
    // ------------------------------------------------------------------

    public function test_availability_claim_gets_one_bounded_rewrite(): void
    {
        $in = $this->inbound('Is a yacht free this Saturday?', 'wamid.A-1');
        $this->aiQueue[] = ['reply' => 'Yes, we have yachts available for this Saturday!'];
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('CRM correction', (string) data_get($request->data(), 'input'));

            return ['reply' => 'We have lovely yacht options in Goa. Our team confirms availability for your date before booking.'];
        };
        $this->process();

        $this->assertSame(2, $this->openAiCount());
        $this->assertSame(['We have lovely yacht options in Goa. Our team confirms availability for your date before booking.'], $this->sentBodies());
        $this->assertSame('AI', WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner);
        $usage = DB::table('whatsapp_ai_usage_events')->where('purpose', 'reply')->sole();
        $this->assertSame(2, (int) $usage->request_count);
        $this->assertSame('corrected', $usage->outcome);
    }

    public function test_failed_rewrite_sends_the_fixed_safe_reply_instead_of_going_silent(): void
    {
        $in = $this->inbound('Kal ke liye available hai kya?', 'wamid.A-2');
        $this->aiQueue[] = ['reply' => 'Haan, kal ke liye yacht available hai!'];
        $this->aiQueue[] = ['reply' => 'Tomorrow is available, we can arrange it tomorrow.'];
        $this->process();

        $this->assertSame(2, $this->openAiCount(), 'Bounded: never a third call.');
        $this->assertSame([WhatsAppSafeReplies::availabilityFallback('hinglish', false)], $this->sentBodies());
        $this->assertSame('AI', WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner);
        $this->assertSame('fallback', DB::table('whatsapp_ai_usage_events')->where('purpose', 'reply')->value('outcome'));
    }

    public function test_other_guard_rejections_are_not_rewritten(): void
    {
        $this->inbound('What is the price?', 'wamid.A-3');
        $this->aiQueue[] = ['reply' => 'The ride costs just ₹4,999 per person today!'];
        $this->process();

        $this->assertSame(1, $this->openAiCount());
        $this->assertSame([WhatsAppSafeReplies::handoffAcknowledgement('ai_reply_rejected_unverified_price', 'en')], $this->sentBodies());
    }

    public function test_availability_correction_can_be_disabled(): void
    {
        config()->set('whatcrm.ai_guard_correction_enabled', false);
        $in = $this->inbound('Is a yacht free this Saturday?', 'wamid.A-4');
        $this->aiQueue[] = ['reply' => 'Yes, we have yachts available for this Saturday!'];
        $this->process();

        $this->assertSame(1, $this->openAiCount());
        $this->assertSame('ai_reply_rejected_unverified_availability', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
    }

    // ------------------------------------------------------------------
    // Versioned prompt and rollback
    // ------------------------------------------------------------------

    public function test_prompt_versions_select_and_roll_back(): void
    {
        config()->set('whatcrm.ai_sales_prompt_version', WhatsAppAiSalesPrompt::VERSION_V2);
        $this->inbound('Hi', 'wamid.V-1');
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('AVAILABILITY', (string) data_get($request->data(), 'instructions'));
            $this->assertStringContainsString('Never ask permission to share options', (string) data_get($request->data(), 'instructions'));

            return ['reply' => 'Hello!'];
        };
        $this->process();
        $this->assertSame(WhatsAppAiSalesPrompt::VERSION_V2, WhatsAppAiSalesPrompt::selectedVersion());

        config()->set('whatcrm.ai_sales_prompt_version', WhatsAppAiSalesPrompt::VERSION);
        $this->assertStringNotContainsString('Never ask permission to share options', WhatsAppAiSalesPrompt::text(WhatsAppAiSalesPrompt::selectedVersion()));

        config()->set('whatcrm.ai_sales_prompt_version', 'sales-assistant-unknown');
        $this->assertNull(WhatsAppAiSalesPrompt::selectedVersion(), 'Unknown version falls back to the stored agent prompt.');
        config()->set('whatcrm.ai_sales_prompt_version', '');
        $this->assertFalse(WhatsAppAiSalesPrompt::selected());
    }

    // ------------------------------------------------------------------

    private function process(): void
    {
        Carbon::setTestNow(now()->addSeconds(11));
        app(WhatsAppAiReplyService::class)->processDue();
    }

    private function inbound(string $body, string $providerId, string $phone = '+91 98765 43219'): array
    {
        return app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => $providerId,
            'chat_id' => 'chat-'.md5($phone),
            'number' => $phone,
            'customer_name' => 'Synthetic Customer',
            'message' => $body,
            'message_type' => 'text',
            'direction' => 'incoming',
            'message_at' => now()->toIso8601String(),
            'status' => 'delivered',
        ]);
    }

    /** @return string[] */
    private function sentBodies(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message'))
            ->map(fn ($pair) => (string) data_get($pair[0]->data(), 'messageObject.text.body'))
            ->values()
            ->all();
    }

    private function openAiCount(): int
    {
        return Http::recorded(fn ($request) => str_starts_with($request->url(), self::OPENAI))->count();
    }
}
