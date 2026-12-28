<?php

namespace Tests\Unit;

use App\Console\Commands\WhatsAppAiLegacyHandoffDiagnostic;
use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Services\Ai\OpenAiProviderClient;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\WhatsAppAiInactivityService;
use App\Services\WhatsApp\WhatsAppAiPrivacyRedactor;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * WA-AI-CORE-FINAL corrections on SQLite with every external call faked:
 * privacy (FIX-07), delivery fencing (FIX-01/02/03), legacy handoff markers
 * (FIX-08), WhatsApp-only output caps and usage recording (FIX-10/11/12) and
 * media handling (FIX-15). Row-lock races are proven on PostgreSQL separately.
 */
class WhatsAppAiFinalCorrectionsTest extends WhatsAppAiSqliteTestCase
{
    private const OPENAI = 'https://api.openai.com/v1/responses';

    /** @var array<int, array|callable|string> */
    private array $aiQueue = [];

    private int $sendStatus = 200;

    /** @var callable|null runs inside the provider send, before it is accepted */
    private $duringSend = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiQueue) ?? ['reply' => 'Happy to help with your ride.'];

                if (is_callable($next)) {
                    $next = $next($request);
                }

                if (is_array($next) && isset($next['__raw'])) {
                    return Http::response($next['__raw'], 200);
                }

                return Http::response(['output_text' => is_string($next) ? $next : json_encode($next)], 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                if ($this->duringSend) {
                    ($this->duringSend)();
                }

                return Http::response([
                    'success' => $this->sendStatus === 200,
                    'metaResponse' => ['messages' => [['id' => 'wamid.OUT-' . Str::random(8), 'message_status' => 'accepted']]],
                ], $this->sendStatus);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });
    }

    // ------------------------------------------------------------------
    // FIX-07 privacy and data minimization
    // ------------------------------------------------------------------

    public function test_customer_identifiers_never_reach_the_ai_provider(): void
    {
        $result = $this->inbound(
            'Need a ride. Alt number 98111 22233, mail rahul.v@example.com, paid via rahul@okicici UTR 412345678901',
            'wamid.P-1'
        );

        $clientId = (string) Str::uuid();
        $leadId = (string) Str::uuid();
        DB::table('clients')->insert([
            'id' => $clientId, 'name' => 'Synthetic Customer', 'email' => 'client.mail@example.com',
            'contact_number' => '9876543219', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('leads')->insert([
            'id' => $leadId, 'client_id' => $clientId,
            'description' => 'Call back on +91 90000 11122 or office 022-2345-6789; card 4111 1111 1111 1111',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // A closed (ride completed) lead: a repeat customer the AI may serve,
        // whose CRM notes reach the prompt.
        DB::table('lead_followups')->insert([
            'id' => (string) Str::uuid(), 'lead_id' => $leadId, 'status' => \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED,
            'followup_note' => 'Paid by UPI rahul@okaxis, ref TXN99887766554, call 9812345678',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('whatsapp_conversations')->where('id', $result['conversation_id'])->update(['lead_id' => $leadId]);

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $payload = $this->lastOpenAiPayload();
        $sent = $payload['instructions'] . "\n" . $payload['input'];

        foreach ([
            '9876543219', '98765 43219', '98111 22233', '9811122233', 'rahul.v@example.com', 'client.mail@example.com',
            'rahul@okicici', '412345678901', '90000 11122', '2345-6789', '4111 1111 1111 1111',
            'rahul@okaxis', 'TXN99887766554', '9812345678',
        ] as $private) {
            $this->assertStringNotContainsString($private, $sent, 'Must not be sent to the AI provider: ' . $private);
        }
        $this->assertStringContainsString('CRM notes: Call back on [number removed]', $sent, 'Notes are kept, identifiers masked.');
        $this->assertStringContainsString('[payment handle removed]', $sent);
        $this->assertStringContainsString('Need a ride.', $sent, 'Non-identifying content is kept.');
    }

    public function test_redactor_keeps_business_numbers(): void
    {
        $text = 'Ride on 30-08-2026 at 10:30 for 4 guests, 15 minutes, ₹34,550 per person, flight 6E 2134.';

        $this->assertSame($text, WhatsAppAiPrivacyRedactor::redact($text));
        $this->assertSame('Ride on 30-08-2026 10:30 please', WhatsAppAiPrivacyRedactor::redact('Ride on 30-08-2026 10:30 please'));
        $this->assertSame('Total ₹1,25,000, 4 guests', WhatsAppAiPrivacyRedactor::redact('Total ₹1,25,000, 4 guests'));

        // Phones followed or preceded by punctuation are still removed.
        foreach (['call 98111 22233, thanks', 'call,9811122233.', '(+91) 98111-22233;', '+919811122233!'] as $phone) {
            $this->assertStringNotContainsString('22233', WhatsAppAiPrivacyRedactor::redact($phone), $phone);
        }
    }

    // ------------------------------------------------------------------
    // FIX-01/02/03 delivery fencing
    // ------------------------------------------------------------------

    public function test_uncertain_delivery_hands_off_to_a_human_and_is_never_resent(): void
    {
        $this->sendStatus = 500;
        $result = $this->inbound('Hello', 'wamid.D-1');

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();
        Carbon::setTestNow(now()->addMinutes(10));
        app(WhatsAppAiReplyService::class)->processDue();

        $conversation = WhatsAppConversation::findOrFail($result['conversation_id']);
        $this->assertSame('HUMAN', $conversation->conversation_owner);
        $this->assertSame('ai_delivery_uncertain', $conversation->handoff_reason);
        $this->assertSame('uncertain', WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id'])->delivery_status);
        $this->assertSame(1, $this->sendCount());
    }

    public function test_takeover_committed_while_send_is_in_flight_is_flagged_not_recalled(): void
    {
        $result = $this->inbound('Hello', 'wamid.D-2');
        $this->duringSend = function () use ($result) {
            DB::table('whatsapp_conversations')->where('id', $result['conversation_id'])->update(['conversation_owner' => 'HUMAN']);
        };

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(1, $this->sendCount());
        $this->assertSame('accepted', $batch->delivery_status);
        $this->assertStringContainsString('after human takeover (cannot be recalled)', (string) $batch->error);
        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($result['conversation_id'])->conversation_owner);
    }

    public function test_kill_switch_committed_while_send_is_in_flight_is_flagged(): void
    {
        $result = $this->inbound('Hello', 'wamid.D-3');
        $this->duringSend = function () {
            WhatsAppAiAgentSetting::query()->update(['enabled' => false]);
        };

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(1, $this->sendCount());
        $this->assertStringContainsString('after kill switch (cannot be recalled)', (string) $batch->error);
    }

    public function test_stale_sending_batch_on_a_human_owned_conversation_is_never_resent(): void
    {
        $result = $this->inbound('Hello', 'wamid.D-4');
        DB::table('whatsapp_conversations')->where('id', $result['conversation_id'])->update(['conversation_owner' => 'HUMAN']);
        WhatsAppAiReplyBatch::query()->whereKey($result['ai_reply_batch_id'])->update([
            'status' => 'processing', 'delivery_status' => 'sending',
            'locked_at' => now()->subMinutes(30), 'process_after' => now()->subMinutes(30),
        ]);

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $this->assertSame('uncertain', WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id'])->delivery_status);
        $this->assertSame(0, $this->sendCount() + $this->openAiCount());
        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($result['conversation_id'])->conversation_owner);
    }

    public function test_inactivity_handoff_during_generation_blocks_the_reply(): void
    {
        $start = now()->copy();
        $result = $this->inbound('Hello', 'wamid.D-5');
        $this->aiQueue[] = function () use ($start) {
            // The 10-minute deadline passes while the model is still generating.
            Carbon::setTestNow($start->copy()->addMinutes(10)->addSecond());
            app(WhatsAppAiInactivityService::class)->handoffDue();

            return ['reply' => 'Late reply that must not be sent'];
        };

        Carbon::setTestNow($start->copy()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $this->assertSame(0, $this->sendCount());
        $conversation = WhatsAppConversation::findOrFail($result['conversation_id']);
        $this->assertSame('HUMAN', $conversation->conversation_owner);
        $this->assertSame('10_minute_inactivity', $conversation->handoff_reason);
    }

    public function test_followup_is_not_sent_while_a_reply_batch_is_pending(): void
    {
        $start = now()->copy();
        $result = $this->inbound('Hello', 'wamid.D-6');
        Carbon::setTestNow($start->copy()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();
        $this->assertSame(1, $this->sendCount());

        // Customer writes at 6 minutes: a new reply batch is pending and the
        // activity version moved, so the old follow-up opportunity is gone.
        Carbon::setTestNow($start->copy()->addMinutes(6));
        $this->inbound('Still there?', 'wamid.D-7');

        $this->assertSame('skipped', app(WhatsAppAiInactivityService::class)->sendFollowup($result['conversation_id']));
        $this->assertSame(1, $this->sendCount());
    }

    // ------------------------------------------------------------------
    // FIX-08 legacy human_handoff_at markers
    // ------------------------------------------------------------------

    public function test_legacy_marker_with_recent_customer_activity_is_handed_off_but_dormant_rows_are_untouched(): void
    {
        $recent = $this->conversationRow('AI', now()->subDays(3), now()->subMinutes(15));
        $dormant = $this->conversationRow('AI', now()->subDays(30), now()->subDays(5));
        $noActivityAfter = $this->conversationRow('AI', now()->subMinutes(20), now()->subMinutes(40));
        $human = $this->conversationRow('HUMAN', now()->subDays(3), now()->subMinutes(15));

        Artisan::call(WhatsAppAiLegacyHandoffDiagnostic::class);
        $diagnostic = Artisan::output();
        $this->assertStringContainsString('writes_performed', $diagnostic);
        $this->assertSame('AI', WhatsAppConversation::findOrFail($recent)->conversation_owner, 'Diagnostic is read-only.');

        app(WhatsAppAiInactivityService::class)->handoffDue();

        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($recent)->conversation_owner);
        $this->assertSame('10_minute_inactivity', WhatsAppConversation::findOrFail($recent)->handoff_reason);
        $this->assertSame('AI', WhatsAppConversation::findOrFail($dormant)->conversation_owner, 'Outside the legacy window.');
        $this->assertSame('AI', WhatsAppConversation::findOrFail($noActivityAfter)->conversation_owner, 'No activity after old handoff.');
        $this->assertNull(WhatsAppConversation::findOrFail($human)->handoff_reason, 'Human-owned rows are never touched.');
    }

    // ------------------------------------------------------------------
    // FIX-10/11/12 output caps, context limits and usage
    // ------------------------------------------------------------------

    public function test_whatsapp_reply_sends_output_cap_and_records_usage(): void
    {
        config(['whatcrm.ai_max_output_tokens.reply' => 1500]);
        $result = $this->inbound('Hello', 'wamid.C-1');
        $this->aiQueue[] = ['__raw' => [
            'status' => 'completed',
            'output_text' => json_encode(['reply' => 'Happy to help!']),
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 40, 'total_tokens' => 1240],
        ]];

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $this->assertSame(1500, $this->lastOpenAiPayload()['max_output_tokens']);
        $usage = DB::table('whatsapp_ai_usage_events')->where('purpose', 'reply')->sole();
        $this->assertTrue((bool) $usage->usage_reported);
        $this->assertSame(1240, (int) $usage->total_tokens);
        $this->assertSame($result['ai_reply_batch_id'], $usage->batch_id);
    }

    public function test_truncated_output_is_never_sent_and_hands_off(): void
    {
        $result = $this->inbound('Hello', 'wamid.C-2');
        $this->aiQueue[] = ['__raw' => [
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output_text' => '{"reply":"Happy to help with your',
        ]];

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $this->assertSame(0, $this->sendCount());
        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($result['conversation_id'])->conversation_owner);
        $usage = DB::table('whatsapp_ai_usage_events')->where('purpose', 'reply')->sole();
        $this->assertFalse((bool) $usage->usage_reported, 'Unknown usage is recorded as unknown, not zero.');
        $this->assertNull($usage->input_tokens);
    }

    public function test_other_ai_consumers_keep_the_uncapped_payload(): void
    {
        config(['whatcrm.ai_max_output_tokens.reply' => 1500]);
        $this->aiQueue[] = 'plain text';

        app(OpenAiProviderClient::class)->generate('gpt-4o-mini', 'test-key', 'Instructions', 'Input');

        $payload = $this->lastOpenAiPayload();
        $this->assertArrayNotHasKey('max_output_tokens', $payload);
        $this->assertSame(['model', 'instructions', 'input'], array_keys($payload));
    }

    public function test_context_is_limited_by_message_count(): void
    {
        config(['whatcrm.ai_context_max_messages' => 3]);
        $result = $this->inbound('First message', 'wamid.L-0');
        $conversationId = $result['conversation_id'];
        $batchId = $result['ai_reply_batch_id'];

        foreach (range(1, 8) as $i) {
            DB::table('whatsapp_messages')->insert([
                'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'direction' => 'incoming',
                'sender_type' => 'customer', 'message_type' => 'text', 'body' => 'History line ' . $i,
                'message_at' => now()->subMinutes(20 - $i), 'ai_processed_at' => now()->subMinutes(20 - $i), 'raw_payload' => json_encode([]),
                'created_at' => now()->subMinutes(20 - $i), 'updated_at' => now()->subMinutes(20 - $i),
            ]);
        }

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $input = $this->lastOpenAiPayload()['input'];
        $this->assertStringNotContainsString('History line 1', $input);
        $this->assertStringNotContainsString('History line 4', $input);
        $this->assertStringContainsString('First message', $input);
        // Window of 3 = the new message + the 2 newest prior messages.
        $this->assertStringContainsString('History line 8', $input);
        $this->assertStringContainsString('History line 7', $input);
        $this->assertStringNotContainsString('History line 6', $input);
        $this->assertNotNull($batchId);
    }

    // ------------------------------------------------------------------
    // FIX-15 media
    // ------------------------------------------------------------------

    public function test_prompt_forbids_describing_media_or_opening_customer_links(): void
    {
        $this->inbound('https://example.org/some-page', 'wamid.M-1');

        Carbon::setTestNow(now()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();

        $instructions = $this->lastOpenAiPayload()['instructions'];
        $this->assertStringContainsString('[audio]', $instructions);
        $this->assertStringContainsString('[image]', $instructions);
        $this->assertMatchesRegularExpression('/never open/i', $instructions);
        $this->assertSame(0, Http::recorded(fn ($request) => str_contains($request->url(), 'example.org'))->count(), 'Customer links are never fetched.');
    }

    // ------------------------------------------------------------------

    private function conversationRow(string $owner, Carbon $handoffAt, Carbon $activityAt): string
    {
        $contactId = (string) Str::uuid();
        $id = (string) Str::uuid();
        DB::table('whatsapp_contacts')->insert([
            'id' => $contactId, 'name' => 'Legacy Customer', 'normalized_phone' => (string) random_int(7000000000, 7999999999),
            'raw_phone' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('whatsapp_conversations')->insert([
            'id' => $id, 'contact_id' => $contactId, 'channel' => 'sales', 'conversation_owner' => $owner,
            'human_handoff_at' => $handoffAt, 'last_conversation_activity_at' => $activityAt,
            'last_customer_message_at' => $activityAt, 'created_at' => now()->subDays(40), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function inbound(string $body, string $providerId, string $phone = '+91 98765 43219'): array
    {
        return app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => $providerId,
            'chat_id' => 'chat-' . md5($phone),
            'number' => $phone,
            'customer_name' => 'Synthetic Customer',
            'message' => $body,
            'message_type' => 'text',
            'direction' => 'incoming',
            'message_at' => now()->toIso8601String(),
            'status' => 'delivered',
        ]);
    }

    private function sendCount(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message'))->count();
    }

    private function openAiCount(): int
    {
        return Http::recorded(fn ($request) => str_starts_with($request->url(), self::OPENAI))->count();
    }

    private function lastOpenAiPayload(): array
    {
        $request = Http::recorded(fn ($request) => str_starts_with($request->url(), self::OPENAI))->last();
        $this->assertNotNull($request, 'Expected an AI request.');

        return $request[0]->data();
    }
}
