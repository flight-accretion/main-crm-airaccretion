<?php

namespace Tests\Unit;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeSource;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * Weekly sales learning with mocked AI only (no live provider, no real
 * customer data): verified business outcomes, redaction, validation,
 * de-duplication, late conversions, budgets and failure handling.
 */
class WhatsAppAiSalesLearningTest extends WhatsAppAiSqliteTestCase
{
    private const OPENAI = 'https://api.openai.com/v1/responses';

    private array $aiResponses = [];

    protected function setUp(): void
    {
        parent::setUp();

        require_once database_path('migrations/2026_12_16_134620_create_ai_knowledge_tables.php');
        (new \CreateAiKnowledgeTables())->up();
        $this->createReadyAiSetting('Reply for Accretion Aviation.');
        // The learning flag is enforced by the service itself (see WhatsAppAiSalesLearningSafeguardsTest).
        config(['whatcrm.ai_sales_learning_enabled' => true]);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiResponses);

                return $next === null
                    ? Http::response(['error' => 'down'], 500)
                    : Http::response(['output_text' => json_encode($next)], 200);
            }

            return Http::response([], 599);
        });
    }

    public function test_learns_generic_techniques_from_successful_conversations_with_redaction_and_validation(): void
    {
        $this->conversation([LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 48000);
        $this->aiResponses[] = ['techniques' => [
            ['category' => 'objection_handling', 'situation' => 'Customer feels the ride is expensive', 'technique' => 'Acknowledge the concern, then explain the unique experience and why couples value it for special occasions.', 'agent_lines' => [4], 'factual_claim' => false],
            ['category' => 'closing', 'situation' => 'Customer hesitates', 'technique' => 'Offer a 10% discount to close quickly before the slot fills.'],
            ['category' => 'made_up', 'situation' => 'Anything', 'technique' => 'This category is not allowed and must be rejected.'],
        ]];

        $summary = app(WhatsAppAiSalesLearningService::class)->run();

        $this->assertSame('success', $summary['status']);
        $this->assertSame(1, $summary['published']);
        $this->assertSame(2, $summary['rejected']);
        $this->assertSame(1, AiKnowledgeItem::query()->published()->where('knowledge_type', 'sales_technique')->count());

        $input = Http::recorded(fn ($r) => str_starts_with($r->url(), self::OPENAI))->first()[0]->data()['input'];
        foreach (['Rahul', 'Verma', 'Priya', '9876543210', '48,000', 'rahul@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $input, 'Personal data must be redacted: ' . $private);
        }
        // Transcript is passed as role-tagged JSON data (customer text never as prompt text).
        $this->assertStringContainsString('"role":"AGENT"', $input);

        $techniques = WhatsAppAiSalesLearningService::promptTechniques();
        $this->assertCount(1, $techniques);
        $this->assertStringContainsString('objection_handling', $techniques[0]);

        // Provider usage was not reported by the mock: recorded as unknown, not zero.
        $usage = DB::table('whatsapp_ai_usage_events')->where('purpose', 'learning')->sole();
        $this->assertFalse((bool) $usage->usage_reported);
        $this->assertNull($usage->total_tokens);
    }

    public function test_outcomes_follow_effective_business_status_and_approved_payments(): void
    {
        $service = app(WhatsAppAiSalesLearningService::class);
        $outcome = fn (string $conversationId) => $service->learningOutcome(
            Lead::query()->findOrFail(DB::table('whatsapp_conversations')->where('id', $conversationId)->value('lead_id'))
        );

        $this->assertSame('converted_full_payment', $outcome($this->conversation([LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000)));
        $this->assertSame('converted_partial_payment', $outcome($this->conversation([LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED], 2000)));
        $this->assertSame('converted_ride_completed', $outcome($this->conversation([LeadFollowup::STATUS_RIDE_COMPLETED], 5000)));

        // Sales / Close Follow-up activity after an approved payment is still a conversion.
        $this->assertSame('converted_partial_payment', $outcome($this->conversation(
            [LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, LeadFollowup::STATUS_SALES_FOLLOW_UP], 2000
        )));
        $this->assertSame('converted_full_payment', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_CLOSE_FOLLOW_UP], 5000
        )));

        // Payment submitted but never approved is not a conversion.
        $this->assertSame('excluded_unapproved_payment', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000, PaymentAuditTrail::STATUS_FULL_PAYMENT_RECEIVED_SUBMITTED
        )));
        // An isolated payment record does not survive a cancellation.
        $this->assertSame('excluded_cancelled', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_CANCELLED], 5000
        )));
        // Refunded (pending or approved refund) is separated from conversions.
        $this->assertSame('excluded_refunded', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000, PaymentAuditTrail::STATUS_APPROVED, 'pending'
        )));
        // A rejected refund request does not disqualify.
        $this->assertSame('converted_full_payment', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000, PaymentAuditTrail::STATUS_APPROVED, 'rejected'
        )));
        // The only approved installment was reversed: effective status is "Payment Voided".
        $this->assertSame('excluded_payment_voided', $outcome($this->conversation(
            [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000, PaymentAuditTrail::STATUS_APPROVED, null, true
        )));
        $this->assertSame('excluded_unsuccessful', $outcome($this->conversation([LeadFollowup::STATUS_ACTIVE], 0)));
    }

    public function test_examples_are_deduplicated_and_late_conversions_are_learned(): void
    {
        $service = app(WhatsAppAiSalesLearningService::class);

        $cancelled = $this->conversation([LeadFollowup::STATUS_CANCELLED], 0);
        $summary = $service->run();
        $this->assertSame(0, $summary['conversations']);
        $this->assertSame(1, $summary['excluded']['excluded_cancelled']);

        // Payment submitted but not yet approved: not learned, not marked processed.
        $late = $this->conversation([LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED], 3000, PaymentAuditTrail::STATUS_PARTIAL_PAYMENT_RECEIVED_SUBMITTED);
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(0, $service->run()['conversations']);

        // Accounts approve the payment after the chat ended: the next run learns it.
        DB::table('payment_audit_trail')->update(['payment_status' => PaymentAuditTrail::STATUS_APPROVED]);
        $this->aiResponses[] = ['techniques' => [
            ['category' => 'qualification', 'situation' => 'First message without details', 'technique' => 'Ask for the date and group size together in one friendly question.', 'agent_lines' => [2], 'factual_claim' => false],
        ]];
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(1, $service->run()['conversations']);
        $this->assertSame(1, DB::table('ai_sales_learning_examples')->where('conversation_id', $late)->count());

        // Same example again: no AI call, no reprocessing.
        Carbon::setTestNow(now()->addMinute());
        $calls = Http::recorded()->count();
        $this->assertSame(0, $service->run()['conversations']);
        $this->assertSame($calls, Http::recorded()->count());

        // New human sales work in the same conversation is a new example.
        $this->agentMessage($late, 'Happy to help again, shall I share the options?');
        $this->aiResponses[] = ['techniques' => []];
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(1, $service->run()['conversations']);
        $this->assertSame(0, DB::table('ai_sales_learning_examples')->where('conversation_id', $cancelled)->count());
    }

    public function test_budget_limits_conversations_per_run(): void
    {
        foreach (range(1, 3) as $_) {
            $this->conversation([LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED], 5000);
            $this->aiResponses[] = ['techniques' => []];
        }

        $this->assertSame(2, app(WhatsAppAiSalesLearningService::class)->run(2)['conversations']);
        $this->assertSame(1, app(WhatsAppAiSalesLearningService::class)->run(2)['conversations']);
    }

    public function test_provider_failure_keeps_existing_knowledge_and_retries_the_example(): void
    {
        $this->conversation([LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED], 2000);

        $summary = app(WhatsAppAiSalesLearningService::class)->run();

        $this->assertSame('failed', $summary['status']);
        $this->assertSame(0, AiKnowledgeItem::count());
        $source = AiKnowledgeSource::query()->where('source_key', WhatsAppAiSalesLearningService::SOURCE_KEY)->sole();
        $this->assertNull($source->last_success_at);
        $this->assertSame('failed', $source->sync_status);
        $this->assertSame(0, DB::table('ai_sales_learning_examples')->count(), 'A failed example is retried next run.');
    }

    /**
     * @param int[] $statuses follow-up statuses, oldest first
     */
    private function conversation(
        array $statuses,
        int $paidAmount,
        int $paymentStatus = PaymentAuditTrail::STATUS_APPROVED,
        ?string $refundApproval = null,
        bool $reversed = false
    ): string {
        $agent = $this->createSalesUser('Priya Sharma');
        $clientId = (string) Str::uuid();
        $leadId = (string) Str::uuid();
        $contactId = (string) Str::uuid();
        $conversationId = (string) Str::uuid();

        DB::table('clients')->insert(['id' => $clientId, 'name' => 'Rahul Verma', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('leads')->insert(['id' => $leadId, 'client_id' => $clientId, 'created_at' => now(), 'updated_at' => now()]);

        $paymentFollowup = null;
        foreach ($statuses as $i => $status) {
            $followupId = (string) Str::uuid();
            DB::table('lead_followups')->insert([
                'id' => $followupId, 'lead_id' => $leadId, 'status' => $status,
                'total_amount' => $paidAmount > 0 ? 5000 : null,
                'created_at' => now()->addSeconds($i), 'updated_at' => now()->addSeconds($i),
            ]);
            $paymentFollowup = $paymentFollowup ?: $followupId;
        }

        if ($paidAmount > 0) {
            $paymentId = (string) Str::uuid();
            DB::table('payment_audit_trail')->insert([
                'id' => $paymentId, 'lead_followup_id' => $paymentFollowup, 'paid_amount' => $paidAmount,
                'payment_status' => $paymentStatus, 'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($reversed) {
                DB::table('customer_payment_reversals')->insert([
                    'id' => (string) Str::uuid(), 'payment_audit_id' => $paymentId, 'lead_id' => $leadId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        if ($refundApproval !== null) {
            DB::table('lead_refunds')->insert([
                'id' => (string) Str::uuid(), 'lead_followup_id' => $paymentFollowup, 'refund_amount' => 1000,
                'approval_status' => $refundApproval, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('whatsapp_contacts')->insert([
            'id' => $contactId, 'name' => 'Rahul Verma', 'normalized_phone' => $phone = (string) random_int(7000000000, 7999999999),
            'raw_phone' => '+91 ' . $phone, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('whatsapp_conversations')->insert([
            'id' => $conversationId, 'contact_id' => $contactId, 'channel' => 'sales', 'lead_id' => $leadId,
            'conversation_owner' => 'HUMAN', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $messages = [
            ['incoming', null, "Hi I'm Rahul, number 9876543210, email rahul@example.com. Price for 4?"],
            ['outgoing', $agent->id, 'Hi Rahul! For 4 guests it is ₹48,000. The sunset slot is lovely for anniversaries.'],
            ['incoming', null, 'Hmm, that feels expensive'],
            ['outgoing', $agent->id, 'Totally understand Rahul - this is Priya. The ride covers the whole coastline, couples love it.'],
        ];

        foreach ($messages as $i => [$direction, $sender, $body]) {
            DB::table('whatsapp_messages')->insert([
                'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'direction' => $direction,
                'sender_type' => $direction === 'incoming' ? 'customer' : 'agent', 'sender_user_id' => $sender,
                'message_type' => 'text', 'body' => $body, 'message_at' => now()->addSeconds($i),
                'raw_payload' => json_encode([]), 'created_at' => now()->addSeconds($i), 'updated_at' => now()->addSeconds($i),
            ]);
        }

        return $conversationId;
    }

    private function agentMessage(string $conversationId, string $body): void
    {
        $sender = DB::table('whatsapp_messages')->where('conversation_id', $conversationId)->whereNotNull('sender_user_id')->value('sender_user_id');
        DB::table('whatsapp_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'direction' => 'outgoing',
            'sender_type' => 'agent', 'sender_user_id' => $sender, 'message_type' => 'text', 'body' => $body,
            'message_at' => now()->addMinutes(5), 'raw_payload' => json_encode([]),
            'created_at' => now()->addMinutes(5), 'updated_at' => now()->addMinutes(5),
        ]);
    }
}
