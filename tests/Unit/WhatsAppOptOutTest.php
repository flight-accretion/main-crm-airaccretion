<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserType;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\WhatsAppAiInactivityService;
use App\Services\WhatsApp\WhatsAppOptOutService;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * Customer opt-out foundation (D1-D5 are recommended values awaiting owner
 * confirmation). Every outbound call is faked; no real message is sent.
 */
class WhatsAppOptOutTest extends WhatsAppAiSqliteTestCase
{
    private const OPENAI = 'https://api.openai.com/v1/responses';

    private array $aiQueue = [];

    protected function setUp(): void
    {
        parent::setUp();

        require_once database_path('migrations/2026_12_28_110000_add_marketing_opt_out_to_whatsapp_contacts.php');
        (new \AddMarketingOptOutToWhatsappContacts())->up();
        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);
        config(['whatcrm.ai_opt_out_enabled' => true]);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiQueue) ?? ['reply' => 'Happy to help with your ride. Which date suits you?'];

                return Http::response(['output_text' => json_encode($next)], 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                return Http::response([
                    'success' => true,
                    'metaResponse' => ['messages' => [['id' => 'wamid.OUT-'.Str::random(8), 'message_status' => 'accepted']]],
                ], 200);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });
    }

    /** @dataProvider optOutTexts */
    public function test_detection_is_whole_message_and_multilingual(string $text, bool $expected): void
    {
        $this->assertSame($expected, app(WhatsAppOptOutService::class)->isOptOutRequest($text), $text);
    }

    public function optOutTexts(): array
    {
        return [
            'stop' => ['STOP', true],
            'stop punctuation' => ['Stop!!', true],
            'unsubscribe' => ['unsubscribe', true],
            'please stop messaging me' => ['Please stop messaging me', true],
            'dont message me' => ["Don't message me again", true],
            'remove me' => ['remove me from your list', true],
            'hinglish mat bhejo' => ['message mat bhejo', true],
            'hinglish mujhe' => ['mujhe msg mat karo', true],
            'hinglish band karo' => ['band karo', true],
            'hinglish dobara' => ['dobara message mat karna', true],
            'hindi' => ['मैसेज मत भेजो', true],
            'hindi band' => ['मैसेज बंद करो', true],
            'not interested is an objection' => ['not interested', false],
            'non-stop flight' => ['Is it a non-stop flight?', false],
            'stop in a sentence' => ['What is the first stop on the Goa yacht trip?', false],
            'booking question' => ['I want to book for 4 people', false],
            'empty' => ['', false],
        ];
    }

    public function test_opt_out_sends_one_confirmation_records_the_audit_and_stops_the_ai(): void
    {
        $first = $this->inbound('Hi, yacht in Goa for 4?', 'wamid.O-1');
        $this->process();
        $this->assertSame(1, $this->sendCount());

        $stop = $this->inbound('STOP', 'wamid.O-2');
        $aiCalls = $this->openAiCount();
        $this->process();

        $this->assertSame($aiCalls, $this->openAiCount(), 'An opt-out request never reaches the sales model.');
        $this->assertSame(2, $this->sendCount(), 'Exactly one confirmation.');
        $this->assertStringContainsString('will not send you any more promotional messages', $this->lastSentText());

        $contactId = WhatsAppConversation::findOrFail($first['conversation_id'])->contact_id;
        $this->assertNotNull(DB::table('whatsapp_contacts')->where('id', $contactId)->value('marketing_opted_out_at'));
        $event = DB::table('whatsapp_consent_events')->where('contact_id', $contactId)->sole();
        $this->assertSame('opted_out', $event->event);
        $this->assertSame('customer_message', $event->source);
        $this->assertSame('sent', WhatsAppAiReplyBatch::findOrFail($stop['ai_reply_batch_id'])->status);

        // A repeated request gets no second confirmation.
        $this->inbound('stop', 'wamid.O-3');
        $this->process();
        $this->assertSame(2, $this->sendCount());
        $this->assertSame(1, DB::table('whatsapp_consent_events')->count());

        // A new question after opting out: no AI selling, a human takes over,
        // and the AI acknowledgement is blocked by the send gate.
        $again = $this->inbound('Actually what are the timings?', 'wamid.O-4');
        $this->process();
        $this->assertSame(2, $this->sendCount());
        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($again['conversation_id'])->conversation_owner);
    }

    public function test_batch_queued_before_the_opt_out_is_refused_at_send_time(): void
    {
        $result = $this->inbound('Helicopter ride in Mumbai?', 'wamid.Q-1');
        $contactId = WhatsAppConversation::findOrFail($result['conversation_id'])->contact_id;

        // The opt-out is recorded (e.g. by another worker) while the reply is generated.
        $this->aiQueue[] = function () {
            return ['reply' => 'unused'];
        };
        app(WhatsAppOptOutService::class)->recordOptOut((string) $contactId, 'customer_message');

        $this->process();

        $this->assertSame(0, $this->sendCount(), 'No AI message reaches an opted-out customer.');
    }

    public function test_inactivity_followup_is_suppressed_after_opt_out(): void
    {
        $start = now()->copy();
        $result = $this->inbound('Hello, yacht options?', 'wamid.F-1');
        Carbon::setTestNow($start->copy()->addSeconds(5));
        app(WhatsAppAiReplyService::class)->processDue();
        $this->assertSame(1, $this->sendCount());

        app(WhatsAppOptOutService::class)->recordOptOut((string) WhatsAppConversation::findOrFail($result['conversation_id'])->contact_id, 'customer_message');
        Carbon::setTestNow($start->copy()->addMinutes(6));

        $this->assertNotSame('sent', app(WhatsAppAiInactivityService::class)->sendFollowup($result['conversation_id']));
        $this->assertSame(1, $this->sendCount());
    }

    public function test_purposes_follow_the_recommended_policy_and_flag_off_changes_nothing(): void
    {
        $result = $this->inbound('Hello', 'wamid.P-1');
        $contactId = (string) WhatsAppConversation::findOrFail($result['conversation_id'])->contact_id;
        $service = app(WhatsAppOptOutService::class);
        $service->recordOptOut($contactId, 'customer_message');

        $this->assertTrue($service->allows($contactId, WhatsAppOptOutService::PURPOSE_TRANSACTIONAL), 'D1');
        $this->assertFalse($service->allows($contactId, WhatsAppOptOutService::PURPOSE_ASSIGNMENT_NOTICE), 'D3');
        $this->assertFalse($service->allows($contactId, WhatsAppOptOutService::PURPOSE_REVIEW_REQUEST), 'D4');
        $this->assertFalse($service->allows($contactId, WhatsAppOptOutService::PURPOSE_AI_SALES));
        $this->assertFalse($service->allows($contactId, WhatsAppOptOutService::PURPOSE_PROMOTIONAL));
        $this->assertTrue($service->isPhoneOptedOut('+91 98765 43219'));

        config(['whatcrm.ai_opt_out_enabled' => false]);
        $this->assertTrue($service->allows($contactId, WhatsAppOptOutService::PURPOSE_AI_SALES), 'Disabled: existing behaviour.');
        $this->assertFalse($service->isOptOutRequest('stop') && $service->active());
    }

    public function test_restoration_requires_authorised_staff_and_a_consent_note(): void
    {
        $result = $this->inbound('Hello', 'wamid.R-1');
        $contactId = (string) WhatsAppConversation::findOrFail($result['conversation_id'])->contact_id;
        $service = app(WhatsAppOptOutService::class);
        $service->recordOptOut($contactId, 'customer_message');

        $executive = $this->createSalesUser('Sales Exec');
        try {
            $service->restore($contactId, $executive, 'Customer asked on call to receive offers again.');
            $this->fail('A sales executive must not restore promotional messaging.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('authorised', $exception->getMessage());
        }

        $manager = $this->userWithRole(UserType::SALES_MANAGER);
        try {
            $service->restore($contactId, $manager, 'ok');
            $this->fail('A consent note is required.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('consent', $exception->getMessage());
        }

        $service->restore($contactId, $manager, 'Customer asked on call 27-Dec to receive offers again.');
        $this->assertNull(DB::table('whatsapp_contacts')->where('id', $contactId)->value('marketing_opted_out_at'));
        $restored = DB::table('whatsapp_consent_events')->where('event', 'restored')->sole();
        $this->assertSame((string) $manager->id, $restored->actor_user_id);
        $this->assertStringContainsString('27-Dec', $restored->note);
    }

    private function userWithRole(string $role): User
    {
        $typeId = DB::table('user_types')->where('user_type', $role)->value('id');
        if (!$typeId) {
            $typeId = (string) Str::uuid();
            DB::table('user_types')->insert(['id' => $typeId, 'user_type' => $role]);
        }

        $user = $this->createSalesUser($role.' '.Str::random(4));
        $user->forceFill(['user_type_id' => $typeId])->save();

        return $user->fresh();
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

    private function process(): void
    {
        Carbon::setTestNow(now()->addSeconds(11));
        app(WhatsAppAiReplyService::class)->processDue();
    }

    private function sendCount(): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), 'web.airaccretion.com/api/v1/send-message'))->count();
    }

    private function openAiCount(): int
    {
        return Http::recorded(fn ($r) => str_starts_with($r->url(), self::OPENAI))->count();
    }

    private function lastSentText(): string
    {
        return (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->last()[0]->data(), 'messageObject.text.body');
    }
}
