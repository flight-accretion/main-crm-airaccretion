<?php

namespace Tests\Unit;

use App\Services\Payments\PaymentReferenceExtractor;
use PHPUnit\Framework\TestCase;

class PaymentReferenceExtractorTest extends TestCase
{
    public function test_extracts_razorpay_reference(): void
    {
        $ids = PaymentReferenceExtractor::fromNarration(
            'Captured pay_Tw0AN0StGSy 630767779816 UPI +91 9999999999'
        );

        $this->assertContains('pay_Tw0AN0StGSy', $ids);
        $this->assertContains('630767779816', $ids);
        $this->assertNotContains('9999999999', $ids);
    }

    public function test_extracts_upi_and_bank_references(): void
    {
        $ids = PaymentReferenceExtractor::fromNarration(
            '26/10/2026 UPI/668446048064 Payment from customer'
        );

        $this->assertSame(['668446048064'], $ids);

        $this->assertSame(
            ['ABC123456789'],
            PaymentReferenceExtractor::fromNarration(
                'Bank UTR: ABC123456789 received'
            )
        );
    }

    public function test_does_not_invent_reference_from_plain_notes(): void
    {
        $this->assertSame(
            [],
            PaymentReferenceExtractor::fromNarration(
                'Rs 20250 Paid cash on jetty to vendor'
            )
        );
    }

    public function test_structured_reference_is_preserved(): void
    {
        $this->assertSame(
            ['pay_123456789ABC'],
            PaymentReferenceExtractor::forPayment(
                'pay_123456789ABC',
                'Payment received successfully'
            )
        );
    }
}
