<?php

namespace Tests\Unit;

use App\Services\Owner\OwnerReportingPeriod;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OwnerReportingPeriodTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_default_is_the_current_month_in_the_business_timezone(): void
    {
        // 31 Oct 20:00 UTC is already 1 Nov in Asia/Kolkata.
        Carbon::setTestNow(Carbon::parse('2026-10-31 20:00:00', 'UTC'));

        $period = OwnerReportingPeriod::fromInput([]);

        $this->assertSame('monthly', $period['period']);
        $this->assertSame('2026-11', $period['month']);
        $this->assertSame(config('app.timezone'), $period['start']->getTimezone()->getName());
        $this->assertSame('November 2026', $period['label']);
    }

    public function test_monthly_period_is_half_open(): void
    {
        $period = OwnerReportingPeriod::fromInput(['period' => 'monthly', 'month' => '2026-02']);

        $this->assertSame('2026-02-01 00:00:00', $period['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-01 00:00:00', $period['end']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28', $period['last_day']->toDateString());
        $this->assertSame(1, $period['months']);
        $this->assertSame(['period' => 'monthly', 'month' => '2026-02'], $period['query']);
    }

    public function test_custom_period_includes_both_months_completely(): void
    {
        $period = OwnerReportingPeriod::fromInput(['period' => 'custom', 'from_month' => '2025-12', 'to_month' => '2026-02']);

        $this->assertSame('2025-12-01 00:00:00', $period['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-01 00:00:00', $period['end']->format('Y-m-d H:i:s'));
        $this->assertSame(3, $period['months']);
        $this->assertSame('Dec 2025 – Feb 2026', $period['label']);
        $this->assertSame(
            ['period' => 'custom', 'from_month' => '2025-12', 'to_month' => '2026-02'],
            $period['query']
        );

        $previous = OwnerReportingPeriod::previous($period);
        $this->assertSame('2025-09-01', $previous['start']->toDateString());
        $this->assertSame('2025-12-01', $previous['end']->toDateString());
    }

    public function test_single_month_custom_period_matches_monthly_bounds(): void
    {
        $custom = OwnerReportingPeriod::fromInput(['period' => 'custom', 'from_month' => '2026-08', 'to_month' => '2026-08']);
        $monthly = OwnerReportingPeriod::fromInput(['period' => 'monthly', 'month' => '2026-08']);

        $this->assertEquals($monthly['start'], $custom['start']);
        $this->assertEquals($monthly['end'], $custom['end']);
        $this->assertSame('August 2026', $custom['label']);
    }

    /**
     * @dataProvider invalidInput
     */
    public function test_invalid_or_reversed_input_is_rejected(array $input, string $field): void
    {
        try {
            OwnerReportingPeriod::fromInput($input);
            $this->fail('Expected a validation error for ' . $field);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    public function invalidInput(): array
    {
        return [
            'quarterly removed' => [['period' => 'quarterly'], 'period'],
            'yearly removed' => [['period' => 'yearly'], 'period'],
            'reversed range' => [['period' => 'custom', 'from_month' => '2026-05', 'to_month' => '2026-04'], 'to_month'],
            'missing to' => [['period' => 'custom', 'from_month' => '2026-05'], 'to_month'],
            'missing from' => [['period' => 'custom', 'to_month' => '2026-05'], 'from_month'],
            'bad month' => [['period' => 'monthly', 'month' => '2026-13'], 'month'],
            'day value' => [['period' => 'monthly', 'month' => '2026-05-01'], 'month'],
            'array injection' => [['period' => ['custom']], 'period'],
        ];
    }
}
