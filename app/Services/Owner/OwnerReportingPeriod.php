<?php

namespace App\Services\Owner;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Owner reporting period: Monthly (one month) or Custom (From month to To
 * month, both included completely). One resolver shared by the Owner
 * Dashboard, the product drill-down (page and JSON) and the Profit/Loss
 * report and exports, so every surface reads the same scope.
 *
 * Boundaries are half-open in the CRM business timezone: `start` is the first
 * moment of the From month and `end` is the first moment of the month after
 * the To month (exclusive). `last_day` is the inclusive last calendar day, for
 * services whose API takes an inclusive day and converts it to an exclusive
 * bound themselves (SalesBookingCohortService).
 */
class OwnerReportingPeriod
{
    public const MONTHLY = 'monthly';
    public const CUSTOM = 'custom';

    private const MONTH_PATTERN = 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/';

    public static function resolve(Request $request): array
    {
        return self::fromInput($request->only(['period', 'month', 'from_month', 'to_month']));
    }

    /**
     * @throws ValidationException for an unknown period, a malformed month or a reversed range.
     */
    public static function fromInput(array $input): array
    {
        $mode = $input['period'] ?? null;
        $mode = ($mode === null || $mode === '') ? self::MONTHLY : $mode;
        $monthRule = ['nullable', 'string', 'date_format:Y-m', self::MONTH_PATTERN];

        Validator::make(array_merge($input, ['period' => $mode]), [
            'period' => ['required', 'string', Rule::in([self::MONTHLY, self::CUSTOM])],
            'month' => $monthRule,
            'from_month' => array_merge([Rule::requiredIf($mode === self::CUSTOM)], $monthRule),
            'to_month' => array_merge([Rule::requiredIf($mode === self::CUSTOM)], $monthRule),
        ], [
            'period.in' => 'Choose Monthly or Custom.',
            'from_month.required' => 'Choose a From month.',
            'to_month.required' => 'Choose a To month.',
        ])->validate();

        if ($mode === self::CUSTOM) {
            $start = self::monthStart($input['from_month']);
            $lastMonth = self::monthStart($input['to_month']);

            if ($lastMonth->lt($start)) {
                throw ValidationException::withMessages([
                    'to_month' => 'To month must be the same as or after From month.',
                ]);
            }

            return self::build(self::CUSTOM, $start, $lastMonth);
        }

        $month = !empty($input['month'])
            ? self::monthStart($input['month'])
            : Carbon::now(self::timezone())->startOfMonth();

        return self::build(self::MONTHLY, $month, $month->copy());
    }

    /**
     * A Monthly period for one month (used where callers already hold a month).
     */
    public static function forMonth(Carbon $month): array
    {
        $start = Carbon::create($month->year, $month->month, 1, 0, 0, 0, self::timezone());

        return self::build(self::MONTHLY, $start, $start->copy());
    }

    /**
     * The period of equal length immediately before the given one, for deltas.
     */
    public static function previous(array $period): array
    {
        $months = (int) $period['months'];
        $start = $period['start']->copy()->subMonthsNoOverflow($months);
        $lastMonth = $period['start']->copy()->subMonthNoOverflow();

        return self::build($months === 1 ? self::MONTHLY : self::CUSTOM, $start, $lastMonth);
    }

    private static function build(string $mode, Carbon $start, Carbon $lastMonth): array
    {
        $start = $start->copy()->startOfMonth();
        $lastMonth = $lastMonth->copy()->startOfMonth();
        $end = $lastMonth->copy()->addMonthNoOverflow();
        $months = (($lastMonth->year - $start->year) * 12) + ($lastMonth->month - $start->month) + 1;
        $singleMonth = $months === 1;

        $query = $mode === self::CUSTOM
            ? ['period' => self::CUSTOM, 'from_month' => $start->format('Y-m'), 'to_month' => $lastMonth->format('Y-m')]
            : ['period' => self::MONTHLY, 'month' => $start->format('Y-m')];

        return [
            'period' => $mode,
            'start' => $start,
            'end' => $end,
            'from' => $start->copy(),
            'to' => $end->copy()->subDay(),
            'last_day' => $end->copy()->subDay(),
            'months' => $months,
            'month' => $start->format('Y-m'),
            'from_month' => $start->format('Y-m'),
            'to_month' => $lastMonth->format('Y-m'),
            'label' => $singleMonth
                ? $start->format('F Y')
                : $start->format('M Y') . ' – ' . $lastMonth->format('M Y'),
            'short_label' => $singleMonth
                ? $start->format('M Y')
                : $start->format('M Y') . ' – ' . $lastMonth->format('M Y'),
            'previous_label' => $singleMonth ? 'previous month' : 'previous ' . $months . ' months',
            'query' => $query,
        ];
    }

    private static function monthStart(string $value): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $value, self::timezone())->startOfMonth();
    }

    private static function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Kolkata');
    }
}
