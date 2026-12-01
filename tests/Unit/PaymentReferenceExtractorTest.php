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

    public function test_known_parser_defects_are_fixed_without_false_positives(): void
    {
        // Defect 1: ordinary words after a label are not references.
        $this->assertSame([], PaymentReferenceExtractor::fromNarration('Reference confirmed by accounts'));
        $this->assertSame([], PaymentReferenceExtractor::fromNarration('Transaction successful, reference pending'));
        // Defect 2: internal slash after an explicit label is kept.
        $this->assertSame(['ABCD/12345'], PaymentReferenceExtractor::fromNarration('NEFT: ABCD/12345'));
        // Defect 3: internal hyphen is kept, not truncated.
        $this->assertSame(['12345678-AB'], PaymentReferenceExtractor::fromNarration('UTR: 12345678-AB'));
        $this->assertSame(['12345678-AB'], PaymentReferenceExtractor::fromNarration('UTR: 12345678-AB - received'));
        $this->assertSame(['N123456789/000123'], PaymentReferenceExtractor::fromNarration('Transaction ID: N123456789/000123.'));
        // Leading zeros and case are preserved.
        $this->assertSame(['000123AbC9'], PaymentReferenceExtractor::fromNarration('RRN #000123AbC9'));
        // Slash-delimited bank narrations do not absorb names or banks.
        $this->assertSame(['668446048064'], PaymentReferenceExtractor::fromNarration('UPI/668446048064/RAHUL SHARMA/HDFC'));
        // Phone numbers, dates and amounts are never extracted on their own.
        $this->assertSame([], PaymentReferenceExtractor::fromNarration('Call 9876543210 on 30/11/2026 about Rs 25,000.00'));
        // An over-long labelled ID is skipped, never silently truncated.
        $this->assertSame([], PaymentReferenceExtractor::fromNarration('UTR: ' . str_repeat('1', 151)));
        $this->assertSame([str_repeat('1', 150)], PaymentReferenceExtractor::fromNarration('UTR: ' . str_repeat('1', 150)));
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
