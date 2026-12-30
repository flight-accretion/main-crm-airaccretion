<?php

namespace Tests\Unit;

use App\Services\WhatsApp\WhatsAppAiReplyGuardService;
use Tests\TestCase;

/**
 * FIX-06: product-bound commercial validation against the Website Catalog
 * data the model was given. Synthetic catalog only; no network, no database.
 */
class WhatsAppAiCommercialGuardTest extends TestCase
{
    private WhatsAppAiReplyGuardService $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = new WhatsAppAiReplyGuardService();
    }

    public function test_correct_product_price_is_accepted(): void
    {
        $this->assertValid('The Mumbai 30 minutes joyride is ₹34,550 per person.', [21], ['city' => 'Mumbai']);
        // An add-on price that belongs to the referenced product is accepted too.
        $this->assertValid('A celebration cake can be added for ₹950.', [21]);
    }

    public function test_price_of_another_product_is_rejected(): void
    {
        $this->assertReason('price_product_mismatch', 'The Mumbai joyride is ₹62,000.', [21]);
    }

    public function test_wrong_duration_is_rejected(): void
    {
        $this->assertReason('price_duration_mismatch', 'The 60 minutes Mumbai joyride is ₹34,550 per person.', [21]);
    }

    public function test_wrong_price_basis_is_rejected(): void
    {
        $this->assertReason('price_basis_mismatch', 'The Goa charter is ₹62,000 per person.', [33]);
        $this->assertReason('price_basis_mismatch', 'The Mumbai joyride is ₹34,550 per helicopter.', [21]);
    }

    public function test_wrong_location_is_rejected(): void
    {
        $this->assertReason('price_location_mismatch', 'The joyride is ₹34,550 per person.', [21], ['city' => 'Goa']);
    }

    public function test_missing_price_is_rejected_not_guessed(): void
    {
        $this->assertReason('price_missing', 'The Mumbai plane ride is ₹20,000.', [44]);

        $rendered = $this->guard->renderCatalogTokens('Price: {{price:44}}', $this->index());
        $this->assertSame('price_missing', $rendered['error']);
    }

    public function test_stale_or_failed_catalog_blocks_all_prices(): void
    {
        $stale = $this->index('error');

        $this->assertSame('price_unavailable', $this->guard->validateCommercial('It is ₹34,550 per person.', $stale, [21])['reason']);
        $this->assertSame('price_unavailable', $this->guard->renderCatalogTokens('It is {{price:21}}.', $stale)['error']);
    }

    public function test_conflicting_catalog_prices_are_rejected(): void
    {
        $catalog = $this->catalog();
        $catalog['similar_services'][] = ['website_service_product_id' => 21, 'name' => 'Mumbai Helicopter Joyride 30 Minutes', 'price' => '36000'];
        $index = $this->guard->catalogIndex($catalog);

        $this->assertSame('price_conflict', $this->guard->validateCommercial('It is ₹34,550 per person.', $index, [21])['reason']);
        $this->assertSame('price_conflict', $this->guard->renderCatalogTokens('It is {{price:21}}.', $index)['error']);
    }

    public function test_discount_claims_are_rejected(): void
    {
        $this->assertReason('unsupported_discount', 'Book today and get 10% off the ₹34,550 fare per person.', [21]);
        $this->assertReason('unsupported_discount', 'Use promo code FLY to save.', [21]);
    }

    public function test_tax_claims_need_catalog_support(): void
    {
        $this->assertReason('unverified_tax', 'The fare is ₹34,550 per person including GST.', [21]);
        // The Goa charter catalog note states the GST basis, so it may be repeated.
        $this->assertValid('The Goa charter is ₹62,000 per yacht, GST extra.', [33]);
    }

    public function test_availability_claims_are_rejected(): void
    {
        $this->assertReason('unverified_availability', 'Only 2 seats left for tomorrow!', [21]);
        $this->assertReason('unverified_availability', 'Slots are available on 30 Aug.', [21]);
    }

    /** Date- or time-bound availability needs booking inventory; informational recommendations pass. */
    public function test_date_bound_availability_is_rejected_but_recommendations_pass(): void
    {
        foreach ([
            'We have a few yacht options available for your group of 6 in Goa this Saturday.',
            'We have yachts available in Goa for this Saturday.',
            'We can definitely arrange a helicopter ride for you tomorrow.',
            'Saturday ko yacht available hai.',
            'कल शनिवार को यॉट उपलब्ध है।',
            'The sunset cruise is available at 6 pm.',
        ] as $claim) {
            $this->assertReason('unverified_availability', $claim, []);
        }

        foreach ([
            'We have some great yacht options in Goa for 6 people!',
            'Here are the yacht options available in Goa for your group of 6.',
            'Availability for this Saturday is confirmed by our team at the time of booking.',
            'Our team will check availability for Saturday and confirm.',
            'Is this Saturday your preferred date?',
            'This yacht is great for an evening outing on Saturday.',
        ] as $safe) {
            $this->assertValid($safe, []);
        }
    }

    public function test_policy_terms_must_be_in_the_approved_data(): void
    {
        foreach ([
            'Our cancellation policy allows for a full refund if you cancel at least 48 hours before your charter.',
            'You can cancel for free.',
            'Cancellations made late may incur a fee.',
            'Tickets are non-refundable.',
            'Refund 7 days mein mil jayega.',
            'Cancellation par 50% deduct hoga.',
            '24 घंटे पहले कैंसिल करने पर पूरा रिफंड मिलेगा।',
        ] as $claim) {
            $this->assertSame('unverified_policy', $this->guard->validate($claim, '')['reason'], $claim);
        }

        foreach ([
            'Our team will share the cancellation and refund terms with you here.',
            'Do you want to cancel or reschedule your ride?',
            'The ride takes 25 minutes and you report 2 hours before departure. Our team explains refunds.',
            'Free welcome drinks are included for all 6 guests.',
        ] as $safe) {
            $this->assertTrue($this->guard->validate($safe, '')['valid'], $safe);
        }

        $approved = '- [faq_policy, Goa] Cancellation: Full refund if cancelled 48 hours before departure.';
        $this->assertTrue($this->guard->validate('You get a full refund if you cancel 48 hours before departure.', $approved, $approved)['valid']);
        $this->assertSame('unverified_policy', $this->guard->validate('You get a full refund if you cancel 24 hours before departure.', $approved, $approved)['reason']);
        // The customer's own words prove nothing.
        $customer = 'INCOMING: do I get a full refund if I cancel 48 hours before?';
        $this->assertSame('unverified_policy', $this->guard->validate('Yes, a full refund if you cancel 48 hours before.', $customer, '')['reason']);
    }

    public function test_link_of_another_product_is_rejected_and_tokens_render_only_verified_links(): void
    {
        $this->assertReason('url_product_mismatch', 'Book here: https://www.accretionaviation.test/goa-yacht.php', [21]);

        $rendered = $this->guard->renderCatalogTokens('Book here: {{link:21}} at {{price:21}} per person.', $this->index());
        $this->assertNull($rendered['error']);
        $this->assertSame([21], $rendered['references']);
        $this->assertSame('Book here: https://www.accretionaviation.test/mumbai-joyride.php at ₹34,550 per person.', $rendered['reply']);

        $this->assertSame('unknown_price_reference', $this->guard->renderCatalogTokens('{{price:999}}', $this->index())['error']);
        $this->assertSame('unverified_url', $this->guard->renderCatalogTokens('{{link:55}}', $this->index())['error']);
    }

    public function test_price_without_product_reference_is_rejected(): void
    {
        $this->assertReason('price_without_reference', 'It is ₹34,550 per person.', []);
        $this->assertReason('unknown_price_reference', 'It is ₹34,550 per person.', [999]);
    }

    public function test_spreadsheet_price_absent_from_catalog_is_rejected(): void
    {
        // FIX-14: a Google Sheet price (e.g. ₹35,000) is no longer an AI pricing source.
        $this->assertReason('unverified_price', 'The Mumbai joyride is ₹35,000 per person.', [21]);
    }

    /** Found in the 2026-12-26 acceptance run: the customer's own budget was rejected as a price. */
    public function test_customer_budget_may_be_repeated_but_never_attached_to_a_product(): void
    {
        $budget = ['budget' => '5000'];
        $this->assertValid('Both options are above your budget of ₹5000.', [], $budget);
        $this->assertValid('With a ₹5,000 budget, the closest options are below.', [], $budget);
        $this->assertValid('Your budget is 5k, so here are the closest options.', [], $budget);

        $result = $this->guard->validateCommercial('The Mini Yacht is ₹5000.', $this->index(), [], $budget);
        $this->assertFalse($result['valid'], 'The same figure as a product price is still a price claim.');

        $result = $this->guard->validateCommercial('Above your budget of ₹6000.', $this->index(), [], $budget);
        $this->assertFalse($result['valid'], 'Only the figure the customer stated.');

        $result = $this->guard->validateCommercial('Above your budget of ₹5000.', $this->index(), []);
        $this->assertFalse($result['valid'], 'No stated budget, no exception.');
    }

    private function assertValid(string $reply, array $references, array $state = []): void
    {
        $result = $this->guard->validateCommercial($reply, $this->index(), $references, $state);
        $this->assertTrue($result['valid'], 'Expected valid, got ' . ($result['reason'] ?? 'null'));
    }

    private function assertReason(string $reason, string $reply, array $references, array $state = []): void
    {
        $result = $this->guard->validateCommercial($reply, $this->index(), $references, $state);
        $this->assertFalse($result['valid']);
        $this->assertSame($reason, $result['reason']);
    }

    private function index(string $status = 'ok'): array
    {
        return $this->guard->catalogIndex(['status' => $status] + $this->catalog());
    }

    private function catalog(): array
    {
        return [
            'status' => 'ok',
            'catalog' => [
                [
                    'location' => ['name' => 'Mumbai', 'city' => 'Mumbai', 'url' => null],
                    'services' => [
                        [
                            'website_service_product_id' => 21, 'name' => 'Mumbai Helicopter Joyride 30 Minutes',
                            'url' => 'https://www.accretionaviation.test/mumbai-joyride.php', 'price' => '34550',
                            'price_type' => 'Per person', 'duration' => '30 Minutes', 'city' => 'Mumbai',
                            'add_ons' => [['name' => 'Cake', 'price' => '950']],
                        ],
                        [
                            'website_service_product_id' => 44, 'name' => 'Mumbai Plane Joyride',
                            'url' => 'https://www.accretionaviation.test/mumbai-plane.php', 'price' => null, 'city' => 'Mumbai',
                        ],
                        ['website_service_product_id' => 55, 'name' => 'Mumbai Seaplane', 'price' => '9000', 'city' => 'Mumbai'],
                    ],
                ],
                [
                    'location' => ['name' => 'Goa', 'city' => 'Goa', 'url' => null],
                    'services' => [
                        [
                            'website_service_product_id' => 33, 'name' => 'Goa Yacht Charter 2 Hours',
                            'url' => 'https://www.accretionaviation.test/goa-yacht.php', 'price' => '62000',
                            'price_type' => 'Per yacht', 'duration' => '2 hours', 'city' => 'Goa',
                            'ai_note' => 'GST extra as applicable.',
                        ],
                    ],
                ],
            ],
            'similar_services' => [],
        ];
    }
}
