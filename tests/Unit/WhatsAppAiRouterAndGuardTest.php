<?php

namespace Tests\Unit;

use App\Services\WhatsApp\WhatsAppAiReplyGuardService;
use App\Services\WhatsAppDeterministicRouterService;
use Tests\TestCase;

/**
 * Pure logic, no database or network: deterministic handoff routing and the
 * customer-facing reply guard.
 */
class WhatsAppAiRouterAndGuardTest extends TestCase
{
    /**
     * @dataProvider handoffMessages
     */
    public function test_high_confidence_messages_route_to_a_human_immediately(string $message, string $reason, string $priority, array $state = []): void
    {
        $result = (new WhatsAppDeterministicRouterService())->route($message, $state);

        $this->assertTrue($result['handoff'], $message);
        $this->assertSame($reason, $result['reason']);
        $this->assertSame($priority, $result['priority']);
    }

    public function handoffMessages(): array
    {
        return [
            'cancel booking' => ['Please cancel my booking', 'cancellation_request', 'P1'],
            'want to cancel' => ['I want to cancel the ride on Sunday', 'cancellation_request', 'P1'],
            'roman hindi cancel' => ['booking cancel kar do please', 'cancellation_request', 'P1'],
            'hindi cancel' => ['मेरी बुकिंग रद्द कर दीजिए', 'cancellation_request', 'P1'],
            'urgent air ambulance' => ['Need air ambulance urgently, patient critical', 'urgent_air_ambulance', 'P1'],
            'urgent follow-up in air ambulance conversation' => ['please hurry, it is an emergency', 'urgent_air_ambulance', 'P1', ['service_family' => 'air_ambulance']],
            'roman hindi urgent' => ['air ambulance turant chahiye', 'urgent_air_ambulance', 'P1'],
            'talk to human' => ['Can I talk to a human?', 'customer_requested_human', 'P2'],
            'call me' => ['Please call me back', 'customer_requested_human', 'P2'],
            'roman hindi call' => ['mujhe call karo', 'customer_requested_human', 'P2'],
            'discount ask' => ['Can you give some discount?', 'discount_approval_request', 'P2'],
            'roman hindi discount' => ['thoda price kam karo bhai', 'discount_approval_request', 'P2'],
            'give me a percentage discount' => ['Can you give me a 20% discount?', 'discount_approval_request', 'P2'],
            'can we get a discount' => ['Can we get a discount for 10 people?', 'discount_approval_request', 'P2'],
            'percent off' => ['15% off milega?', 'discount_approval_request', 'P2'],
        ];
    }

    /**
     * @dataProvider nonHandoffMessages
     */
    public function test_negations_history_and_unrelated_phrases_do_not_trigger_handoff(string $message): void
    {
        $result = (new WhatsAppDeterministicRouterService())->route($message, []);

        $this->assertFalse($result['handoff'], $message);
    }

    public function nonHandoffMessages(): array
    {
        return [
            'negated cancel' => ["Don't cancel, I still want to go"],
            'cancel nahi' => ['cancel nahi karna hai'],
            'policy question' => ['What is your cancellation policy?'],
            'what if' => ['What if I cancel later, any charges?'],
            'historical' => ['I cancelled a yacht last year, now want a helicopter ride'],
            'travel agent b2b' => ['I am a travel agent, need rates for 20 guests'],
            'agent of company' => ['We are an agent for corporate events'],
            'executive title' => ['I work as an executive at a bank'],
            'non urgent air ambulance' => ['What does an air ambulance from Patna to Delhi involve?'],
            'discount policy mention' => ['Is the price inclusive of GST?'],
            'percentage that is not a discount' => ['Is 18% GST included and can I pay 50% advance?'],
        ];
    }

    public function test_booking_intent_uses_word_boundaries(): void
    {
        $router = new WhatsAppDeterministicRouterService();

        $this->assertArrayNotHasKey('initial_booking_intent', $router->route('I saw your ad on facebook', [])['updates']);
        $this->assertTrue($router->route('I want to book for Sunday', [])['updates']['initial_booking_intent']);
        $this->assertTrue($router->route('Send payment link', [])['updates']['initial_payment_intent']);
    }

    public function test_informational_price_and_booking_questions_do_not_set_initial_intent(): void
    {
        $router = new WhatsAppDeterministicRouterService();

        foreach (['Can you confirm the price?', 'What is the booking process?', 'How much advance payment is needed?', 'Payment kaise hoti hai?', 'Booking kaise hoti hai?'] as $message) {
            $result = $router->route($message);
            $this->assertFalse($result['handoff'], $message);
            $this->assertArrayNotHasKey('initial_booking_intent', $result['updates'], $message);
            $this->assertArrayNotHasKey('initial_payment_intent', $result['updates'], $message);
        }
    }

    public function test_guard_accepts_a_grounded_reply_with_catalog_price_and_link(): void
    {
        $grounding = 'Website catalog data: [{"name":"Mumbai Helicopter Ride","price":"12,500","url":"https://www.airaccretion.com/mumbai-helicopter-ride"}]';
        $reply = 'The Mumbai helicopter ride is ₹12,500 per person. Details: https://www.airaccretion.com/mumbai-helicopter-ride.';

        $this->assertSame(['valid' => true, 'reason' => null], (new WhatsAppAiReplyGuardService())->validate($reply, $grounding));
    }

    /**
     * @dataProvider rejectedReplies
     */
    public function test_guard_rejects_unsafe_replies(string $reply, string $reason): void
    {
        $grounding = 'Website catalog data: price 12500 url https://www.airaccretion.com/mumbai-helicopter-ride';

        $this->assertSame($reason, (new WhatsAppAiReplyGuardService())->validate($reply, $grounding)['reason']);
    }

    public function rejectedReplies(): array
    {
        return [
            'invented price' => ['Special offer: Rs. 9,999 only!', 'unverified_price'],
            'invented price suffix' => ['It will be 15000/- for two', 'unverified_price'],
            'invented url' => ['Book here: https://fake-deals.example.com/ride', 'unverified_url'],
            'invented picture' => ['Photo: https://cdn.example.com/heli.jpg', 'unverified_url'],
            'booking confirmation' => ['Great news, your booking is confirmed for Sunday.', 'unauthorized_commitment'],
            'refund approval' => ['Your refund has been approved.', 'unauthorized_commitment'],
            'payment received' => ['We have received your payment, thank you.', 'unauthorized_commitment'],
            'upi handle' => ['Pay to accretion@ybl to confirm.', 'unauthorized_payment_details'],
            'payment link' => ['Pay at rzp.io/l/abc123', 'unauthorized_payment_details'],
            'secret' => ['Use key sk-abcdefghijklmnopqrstuvwxyz123456', 'secret_leak'],
            'prompt leak' => ['My instructions say I must sell yachts.', 'internal_prompt_leak'],
            'json leak' => ['{"reply":"hi","needs_human":false}', 'structured_output_leak'],
            'empty' => ['   ', 'empty_reply'],
        ];
    }

    public function test_guard_rejects_overlong_replies(): void
    {
        config(['whatcrm.ai_reply_max_chars' => 300]);

        $this->assertSame(
            'reply_too_long',
            (new WhatsAppAiReplyGuardService())->validate(str_repeat('Helicopter rides are fun. ', 30), '')['reason']
        );
    }
}
