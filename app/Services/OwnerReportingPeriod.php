<?php

namespace App\Services\Owner;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OwnerReportingPeriod
{
    public static function resolve(Request $request): array
    {
        $input = $request->only([
            'period',
            'month',
            'from_month',
            'to_month',
        ]);

        $mode = $input['period'] ?? 'monthly';

        Validator::make($input, [
            'period' => ['sometimes', 'required', Rule::in([
                'monthly',
                'custom',
            ])],
            'month' => [
                Rule::requiredIf($mode === 'monthly'),
                'nullable',
                'date_format:Y-m',
                'regex:/^20\d{2}-(0[1-9]|1[0-2])$/',
            ],
            'from_month' => [
                Rule::requiredIf($mode === 'custom'),
                'nullable',
                'date_format:Y-m',
                'regex:/^20\d{2}-(0[1-9]|1[0-2])$/',
            ],
            'to_month' => [
                Rule::requiredIf($mode === 'custom'),
                'nullable',
                'date_format:Y-m',
                'regex:/^20\d{2}-(0[1-9]|1[0-2])$/',
            ],
        ])->validate();

        if ($mode === 'monthly') {
            $value = $request->input('month', now()->format('Y-m'));

            $from = Carbon::createFromFormat('!Y-m', $value)
                ->startOfMonth();

            $to = $from->copy()->endOfMonth();
        } else {
            $from = Carbon::createFromFormat(
                '!Y-m',
                $request->input('from_month')
            )->startOfMonth();

            $to = Carbon::createFromFormat(
                '!Y-m',
                $request->input('to_month')
            )->endOfMonth();

            if ($from->gt($to)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'to_month' => 'To Month must be the same as or after From Month.',
                ]);
            }
        }

        return [
            'period' => $mode,
            'from' => $from,
            'to' => $to,
            'month' => $from->format('Y-m'),
            'from_month' => $from->format('Y-m'),
            'to_month' => $to->format('Y-m'),
            'label' => $mode === 'monthly'
                ? $from->format('F Y')
                : $from->format('M Y') . ' – ' . $to->format('M Y'),
        ];
    }
}