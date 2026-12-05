<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\LeadRide;
use App\Models\Lead;
use App\Models\Client;
use App\Models\User;
use App\Models\Product;
use App\Models\Service;
use App\Models\ExtraService;
use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Models\PaymentAuditTrail;
use App\Models\UserType;
use App\Models\SalesExecutiveAssignment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\AirpointsIntegrationService;
use App\Mail\RefundMail;
use App\Mail\VoucherMail;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\RideStatusExport;
use Illuminate\Support\Facades\Schema;
use App\Support\SafeUploadName;
use App\Support\WhatsAppPhoneNumber;
use App\Services\ActivityAuditService;

use App\Models\VendorRefund;
use App\Models\LeadVendorPayment;
use App\Models\VendorPayment;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use App\Services\BookingSalesContactResolver;
use App\Support\NotificationRecipientGuard;
use App\Services\Rides\RideRefundStatusService;
use App\Services\SalesAmountCalculator;


class RideController extends Controller
{
    private function abortLargeUnfilteredExport(Request $request)
    {
        $filters = collect($request->except(['format', '_token', 'page']))
            ->filter(function ($value) {
                if (is_array($value)) {
                    return count(array_filter($value, fn($item) => filled($item))) > 0;
                }

                return filled($value);
            });

        if ($filters->isEmpty()) {
            return back()->with('error', 'Please apply at least one filter before exporting large reports.');
        }

        return null;
    }

public function sendRideReminders($minutes = null, $leadId = null, $today = false)
{
    if ($minutes !== null) {
        $this->sendReminder(now(), (int) $minutes, (int) $minutes, $leadId);
        return;
    }

    if ($today) {
        $this->sendReminder(Carbon::today(), 0, null, $leadId);
        return;
    }

    foreach ([5,3,1] as $days) {

        $this->sendReminder(
            Carbon::today()->addDays($days),
            $days,
            null,
            $leadId
        );

    }

    // DON'T write $this->info() here
}

public  function sendReminder($date, $days, $minutes = null, $leadId = null)
{
    $allowedFollowupStatuses = [8]; // 8 = approved

    $query = LeadRide::with([
        'enquiry.client',
        'enquiry.vouchers',
        'serviceAddress'
    ])
    ->active()
    ->whereHas('enquiry.vouchers', function ($q) {
        $q->where('status', 1);
    })
    ->whereLeadNotCancelled();

    if ($minutes !== null) {
        $start = now()->addMinute();
        $end = now()->addMinutes($minutes);
        Log::info('Booking reminder test window', [
            'lead_id' => $leadId,
            'minutes' => $minutes,
            'from' => $start->toDateTimeString(),
            'to' => $end->toDateTimeString(),
        ]);
        $query->whereBetween('from_date', [$start, $end]);
    } else {
        $query->whereDate('from_date', $date->toDateString());
    }

    if ($leadId) {
        $query->where('lead_id', $leadId);
    }

    $rides = $query->get()->groupBy('lead_id');
    $latestFollowups = $rides->isEmpty()
        ? collect()
        : LeadFollowup::whereIn('lead_id', $rides->keys()->all())
            ->orderByDesc('created_at')
            ->get()
            ->unique('lead_id')
            ->keyBy('lead_id');
    $shouldTrackReminderLogs = $minutes === null && Schema::hasTable('ride_reminder_logs');

    Log::info('Booking reminder ride match count', [
        'lead_id' => $leadId,
        'matched_leads' => $rides->count(),
        'mode' => $minutes !== null ? 'minutes_test' : 'day_based',
        'target_date' => $minutes !== null ? null : $date->toDateString(),
        'allowed_followup_statuses' => $allowedFollowupStatuses,
    ]);

    foreach ($rides as $leadId => $leadRides) {

        $ride = $leadRides->first();

        if (!$ride->enquiry  || !$ride->enquiry ->client) {
            continue;
        }

        // Get Approved Voucher
        $voucher = $ride->enquiry->vouchers()
            ->where('status', 1)
            ->latest()
            ->first();

        if (!$voucher) {
            continue;
        }

        $latestFollowup = $latestFollowups->get($leadId);

        if (!$latestFollowup || !in_array((int) $latestFollowup->status, $allowedFollowupStatuses, true)) {
            Log::info('Booking reminder skipped - latest followup status is not approved', [
                'lead_id' => $leadId,
                'ride_id' => $ride->id,
                'followup_id' => $latestFollowup?->id,
                'followup_status' => $latestFollowup?->status,
                'allowed_followup_statuses' => $allowedFollowupStatuses,
            ]);
            continue;
        }

        $client = $ride->enquiry->client;

        /*
        |--------------------------------------------------------------------------
        | Skip if already sent today
        |--------------------------------------------------------------------------
        */
        // $alreadySent = NotificationMaster::where('lead_id', $leadId)
        //     ->where('notification_type', 'Ride Reminder')
        //     ->where('notification_sub_type', $days . '_day')
        //     ->whereDate('created_at', today())
        //     ->exists();

        // if ($alreadySent) {
        //     continue;
        // }

        /*
        |--------------------------------------------------------------------------
        | WhatsApp
        |--------------------------------------------------------------------------
        */
        $templateName = config('services.whatscrm.booking_whatsapp_template', 'extra_service_template');

        if ($shouldTrackReminderLogs) {
            $alreadySent = DB::table('ride_reminder_logs')
                ->where('ride_id', $ride->id)
                ->where('hours_before', (int) $days)
                ->where('channel', 'booking')
                ->where('status', 'sent')
                ->exists();

            if ($alreadySent) {
                Log::info('Booking reminder skipped - reminder already sent', [
                    'lead_id' => $leadId,
                    'ride_id' => $ride->id,
                    'days' => $days,
                ]);
                continue;
            }
        }

        $serviceLines = $this->buildReminderServiceLines($ride->enquiry, $ride);
        $salesData = $this->buildReminderSalesData($ride->enquiry);

        $message = array_merge(
            [$client->name],
            $serviceLines,
            [
                $salesData['sales_name'],
                $salesData['sales_phone'],
                $salesData['manager_name'],
                $salesData['manager_phone'],
            ]
        );

        Log::info('Ride Reminder - WhatsApp payload', [
            'lead_id' => $leadId,
            'ride_id' => $ride->id,
            'days' => $days,
            'template' => $templateName,
            'to' => $client->contact_number,
            'body_values' => $message,
        ]);

        $smc = app(SendMessageController::class);
        $whatsappSent = false;
        $emailSent = false;
        try {
            $customerCountryCode = $client->whatsapp_country_code
                ?: $client->contact_country_code
                ?: null;

            $interaktResp = $smc->sendWhatsAppMessage(
                3,
                $templateName,
                $message,
                $client->contact_number,
                null,
                $customerCountryCode
            );
            $interaktFailed = $this->interaktReminderFailed($interaktResp);

            if ($interaktFailed) {
                $payloadNumber = WhatsAppPhoneNumber::e164(
                    $client->contact_number,
                    $customerCountryCode
                );
                try {
                    $whatsCrmResp = $smc->sendWhatsCrmRideReminderMessage($payloadNumber, $message);
                    $whatsappSent = $this->reminderWhatsAppSucceeded($whatsCrmResp);
                    if ($whatsappSent) {
                        Log::warning('Interakt failed - sent via WhatsCRM', ['ride' => $ride->id, 'lead' => $leadId, 'to' => $payloadNumber, 'interakt' => $interaktResp]);
                    } else {
                        Log::error('Interakt failed - WhatsCRM fallback failed', ['ride' => $ride->id, 'lead' => $leadId, 'to' => $payloadNumber, 'interakt' => $interaktResp, 'whatscrm' => $whatsCrmResp]);
                    }
                } catch (\Exception $e) {
                    Log::error('Fallback to WhatsCRM failed', ['ride' => $ride->id, 'error' => $e->getMessage()]);
                }
            } else {
                $whatsappSent = true;
                Log::info('Interakt WhatsApp send result', ['ride' => $ride->id, 'lead' => $leadId, 'response' => $interaktResp]);
            }
        } catch (\Exception $e) {
            $customerCountryCode = $client->whatsapp_country_code
                ?: $client->contact_country_code
                ?: null;

            $payloadNumber = WhatsAppPhoneNumber::e164(
                $client->contact_number,
                $customerCountryCode
            );
            try {
                $whatsCrmResp = $smc->sendWhatsCrmRideReminderMessage($payloadNumber, $message);
                $whatsappSent = $this->reminderWhatsAppSucceeded($whatsCrmResp);
                if ($whatsappSent) {
                    Log::error('Interakt exception - sent via WhatsCRM', ['ride' => $ride->id, 'lead' => $leadId, 'error' => $e->getMessage()]);
                } else {
                    Log::error('Interakt exception - WhatsCRM fallback failed', ['ride' => $ride->id, 'lead' => $leadId, 'error' => $e->getMessage(), 'whatscrm' => $whatsCrmResp]);
                }
            } catch (\Exception $ee) {
                Log::error('Fallback to WhatsCRM also failed', ['ride' => $ride->id, 'error' => $ee->getMessage()]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Email
        |--------------------------------------------------------------------------
        */

        if (!empty($client->email)) {
            $emailTemplate = config('services.msg91.booking_email_template', 'extra_service_template');
            $emailVariables = $this->buildMsg91EmailVariables(
                $client->name,
                $serviceLines,
                $salesData
            );

            Log::info('Booking Reminder - Email payload', [
                'lead_id' => $leadId,
                'ride_id' => $ride->id,
                'days' => $days,
                'template' => $emailTemplate,
                'to' => $client->email,
                'variables' => $emailVariables,
            ]);

            try {
                $emailResp = app(SendMessageController::class)
                    ->sendMsg91Email(
                        $emailTemplate,
                        $client->email,
                        $client->name,
                        $emailVariables
                    );
                $emailSent = $this->reminderEmailSucceeded($emailResp);

                if (!$emailSent) {
                    Log::warning('Booking Reminder - MSG91 email failed; using SMTP fallback', [
                        'lead_id' => $leadId,
                        'ride_id' => $ride->id,
                        'days' => $days,
                        'template' => $emailTemplate,
                        'to' => $client->email,
                        'response' => $emailResp,
                    ]);

                    try {
                        $fallbackSubject = 'Booking reminder - Your ride is scheduled';
                        $fallbackTemplate = 'emails.booking_reminder_fallback';
                        $fallbackData = $this->buildBookingReminderFallbackEmailData(
                            $client->name,
                            $serviceLines,
                            $salesData,
                            $ride,
                            $days
                        );

                        Mail::to($client->email)->send(new VoucherMail($fallbackTemplate, $fallbackSubject, $fallbackData));
                        $emailSent = true;

                        Log::info('Booking Reminder - SMTP fallback email sent', [
                            'lead_id' => $leadId,
                            'ride_id' => $ride->id,
                            'days' => $days,
                            'to' => $client->email,
                        ]);
                    } catch (\Exception $e) {
                        Log::error('Booking Reminder - SMTP fallback email failed', [
                            'lead_id' => $leadId,
                            'ride_id' => $ride->id,
                            'days' => $days,
                            'to' => $client->email,
                            'error' => $e->getMessage(),
                        ]);
                    }
                } else {
                    Log::info('Booking Reminder - MSG91 email sent successfully', [
                        'lead_id' => $leadId,
                        'ride_id' => $ride->id,
                        'days' => $days,
                        'to' => $client->email,
                    ]);
                }
            } catch (\Exception $e) {
                Log::error('Booking Reminder - MSG91 email send exception', [
                    'lead_id' => $leadId,
                    'ride_id' => $ride->id,
                    'days' => $days,
                    'to' => $client->email,
                    'error' => $e->getMessage(),
                ]);

                try {
                    $fallbackSubject = 'Booking reminder - Your ride is scheduled';
                    $fallbackTemplate = 'emails.booking_reminder_fallback';
                    $fallbackData = $this->buildBookingReminderFallbackEmailData(
                        $client->name,
                        $serviceLines,
                        $salesData,
                        $ride,
                        $days
                    );

                    Mail::to($client->email)->send(new VoucherMail($fallbackTemplate, $fallbackSubject, $fallbackData));
                    $emailSent = true;
                } catch (\Exception $fallbackException) {
                    Log::error('Booking Reminder - SMTP fallback after exception failed', [
                        'lead_id' => $leadId,
                        'ride_id' => $ride->id,
                        'days' => $days,
                        'to' => $client->email,
                        'error' => $fallbackException->getMessage(),
                    ]);
                }
            }
        }

        $reminderDelivered = $whatsappSent || $emailSent;

        if ($shouldTrackReminderLogs && $reminderDelivered) {
            try {
                $now = now();

                $existingReminderLog = DB::table('ride_reminder_logs')
                    ->where('ride_id', $ride->id)
                    ->where('hours_before', (int) $days)
                    ->where('channel', 'booking')
                    ->first();

                DB::table('ride_reminder_logs')->updateOrInsert(
                    [
                        'ride_id' => $ride->id,
                        'hours_before' => (int) $days,
                        'channel' => 'booking',
                    ],
                    [
                        'id' => $existingReminderLog->id ?? (string) Str::uuid(),
                        'lead_id' => $leadId,
                        'recipient' => $client->alternate_number ?: $client->contact_number ?: $client->email,
                        'status' => 'sent',
                        'error_message' => null,
                        'sent_at' => $now,
                        'created_at' => $existingReminderLog->created_at ?? $now,
                        'updated_at' => $now,
                    ]
                );
            } catch (\Exception $e) {
                Log::warning('Booking reminder log insert failed', [
                    'lead_id' => $leadId,
                    'ride_id' => $ride->id,
                    'days' => $days,
                    'error' => $e->getMessage(),
                ]);
            }
        } elseif ($shouldTrackReminderLogs) {
            Log::warning('Booking reminder not marked as sent because all channels failed', [
                'lead_id' => $leadId,
                'ride_id' => $ride->id,
                'days' => $days,
                'whatsapp_sent' => $whatsappSent,
                'email_sent' => $emailSent,
            ]);

            try {
                $now = now();
                $existingReminderLog = DB::table('ride_reminder_logs')
                    ->where('ride_id', $ride->id)
                    ->where('hours_before', (int) $days)
                    ->where('channel', 'booking')
                    ->first();

                DB::table('ride_reminder_logs')->updateOrInsert(
                    [
                        'ride_id' => $ride->id,
                        'hours_before' => (int) $days,
                        'channel' => 'booking',
                    ],
                    [
                        'id' => $existingReminderLog->id ?? (string) Str::uuid(),
                        'lead_id' => $leadId,
                        'recipient' => $client->alternate_number ?: $client->contact_number ?: $client->email,
                        'status' => 'failed',
                        'error_message' => 'All booking reminder channels failed.',
                        'sent_at' => null,
                        'created_at' => $existingReminderLog->created_at ?? $now,
                        'updated_at' => $now,
                    ]
                );
            } catch (\Exception $e) {
                Log::warning('Booking reminder failed log update failed', [
                    'lead_id' => $leadId,
                    'ride_id' => $ride->id,
                    'days' => $days,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Log
        |--------------------------------------------------------------------------
        */
        $reminderLogContext = [
            'lead_id'    => $leadId,
            'voucher_id' => $voucher->id,
            'ride_id'    => $ride->id,
            'days'       => $days,
            'followup_status' => $latestFollowup->status,
            'mobile'     => $client->contact_number,
            'email'      => $client->email,
            'whatsapp_sent' => $whatsappSent,
            'email_sent' => $emailSent,
        ];

        if ($reminderDelivered) {
            Log::info('Ride Reminder Sent', $reminderLogContext);
        } else {
            Log::warning('Ride Reminder Failed', $reminderLogContext);
        }
    }
}

    private function buildReminderServiceLines($lead, $ride)
    {
        $latestFollowup = $lead->latestFollowup()->first();

        $selectedServiceIds = $latestFollowup ? $this->cleanReminderIds($latestFollowup->service_ids) : [];
        if (empty($selectedServiceIds)) {
            $selectedServiceIds = $this->cleanReminderIds($lead->service_ids ?? []);
        }

        $selectedExtraIds = $latestFollowup ? $this->cleanReminderIds($latestFollowup->extra_service_ids) : [];

        $extraServiceNames = empty($selectedServiceIds) ? [] : ExtraService::whereHas('services', function ($query) use ($selectedServiceIds) {
                $query->whereIn('services.id', $selectedServiceIds);
            })
            ->where('status', 1)
            ->when(!empty($selectedExtraIds), function ($query) use ($selectedExtraIds) {
                $query->whereNotIn('id', $selectedExtraIds);
            })
            ->pluck('extra_service')
            ->map(fn($name) => trim($name))
            ->filter()
            ->toArray();

        $lines = array_values(array_filter($extraServiceNames));

        return array_pad(array_slice($lines, 0, 13), 13, '');
    }

    private function buildBookingReminderServiceLines($lead, $ride)
    {
        $serviceLines = $this->buildReminderServiceLines($lead, $ride);
        $filtered = array_values(array_filter($serviceLines, fn($line) => !empty($line)));
        return array_pad($filtered, 13, '');
    }

    private function cleanReminderIds($ids): array
    {
        if (empty($ids)) {
            return [];
        }

        if (is_string($ids)) {
            $decoded = json_decode($ids, true);
            if (!is_array($decoded)) {
                $decoded = json_decode(stripslashes($ids), true);
            }
            $ids = $decoded;
        }

        if (!is_array($ids)) {
            return [];
        }

        $ids = array_map(function ($id) {
            return is_string($id) ? trim($id, " \t\n\r\0\x0B\"'") : $id;
        }, $ids);

        return array_values(array_unique(array_filter($ids, fn($id) => !empty($id))));
    }

    private function reminderWhatsAppSucceeded($response): bool
    {
        if (!is_array($response)) {
            return false;
        }

        if (($response['success'] ?? false) === true || ($response['result'] ?? false) === true) {
            return true;
        }

        $status = strtolower((string) ($response['metaResponse']['messages'][0]['message_status'] ?? $response['status'] ?? ''));

        return in_array($status, ['accepted', 'queued', 'sent', 'success'], true);
    }

    private function interaktReminderFailed($response): bool
    {
        if (!is_array($response)) {
            return true;
        }

        if (array_key_exists('error', $response)) {
            return true;
        }

        if (($response['result'] ?? null) === false || ($response['success'] ?? null) === false) {
            return true;
        }

        if (strtolower((string) ($response['status'] ?? '')) === 'fail') {
            return true;
        }

        $message = strtolower((string) ($response['message'] ?? $response['details'] ?? ''));

        return str_contains($message, 'not supported')
            || str_contains($message, 'unable to send')
            || str_contains($message, 'failed to connect')
            || str_contains($message, "couldn't connect");
    }

    private function reminderEmailSucceeded($response): bool
    {
        if (!is_array($response)) {
            return false;
        }

        if (($response['hasError'] ?? false) || array_key_exists('error', $response)) {
            return false;
        }

        return strtolower((string) ($response['status'] ?? 'success')) !== 'fail';
    }

   private function buildReminderSalesData($lead)
{
    $contacts = app(\App\Services\BookingSalesContactResolver::class)
        ->resolve($lead, auth()->user());

    return [
        'sales_name' => $contacts['sales_name'],
        'sales_phone' => $contacts['sales_phone'],
        'manager_name' => $contacts['manager_name'],
        'manager_phone' => $contacts['manager_phone'],
    ];
}

    private function buildMsg91EmailVariables($customerName, $serviceLines, $salesData)
    {
        $vars = ['VAR1' => $customerName];

        foreach ($serviceLines as $index => $line) {
            $vars['VAR' . ($index + 2)] = $line;
        }

        $vars['VAR15'] = $salesData['sales_name'];
        $vars['VAR16'] = $salesData['sales_phone'];
        $vars['VAR17'] = $salesData['manager_name'];
        $vars['VAR18'] = $salesData['manager_phone'];

        return $vars;
    }

    private function buildReminderFallbackEmailData($client, $ride, array $serviceLines): array
    {
        $mappedExtraServices = array_values(array_filter($serviceLines));
        $locationParts = array_values(array_unique(array_filter([
            $ride->from_place ?? null,
            $ride->to_place ?? null,
        ])));

        return [
            'name' => $client->name ?? 'Customer',
            'service' => 'ride',
            'time' => $this->formatRideTime($ride->from_date ?? null, $ride->to_date ?? null),
            'location' => !empty($locationParts) ? implode(' to ', $locationParts) : 'ride location',
            'extra' => !empty($mappedExtraServices)
                ? 'Available extra services: ' . implode(', ', $mappedExtraServices) . '.'
                : '',
            'ride' => $ride,
        ];
    }

    /**
     * Build booking reminder email data matching WhatsApp format for fallback
     * This ensures consistent messaging across WhatsApp and Email channels
     */
    private function buildBookingReminderFallbackEmailData($customerName, $serviceLines, $salesData, $ride, $days): array
    {
        $mappedServices = array_values(array_filter($serviceLines));
        
        return [
            'name' => $customerName,
            'service' => 'booking reminder',
            'days_before' => $days,
            'ride_time' => $this->formatRideTime($ride->from_date ?? null, $ride->to_date ?? null),
            'from_place' => $ride->from_place ?? 'TBA',
            'to_place' => $ride->to_place ?? 'TBA',
            'extra_services' => $mappedServices,
            'sales_name' => $salesData['sales_name'],
            'sales_phone' => $salesData['sales_phone'],
            'manager_name' => $salesData['manager_name'],
            'manager_phone' => $salesData['manager_phone'],
        ];
    }


    private function formatRideTime($from, $to)
    {
        if (!$from || !$to) {
            return 'TBA';
        }

        try {
            $fromStr = $from->format('H:i');
            $toStr = $to->format('H:i');
        } catch (\Exception $e) {
            return 'TBA';
        }

        // Treat both 00:00 as TBA
        if ($fromStr === '00:00' && $toStr === '00:00') {
            return 'TBA';
        }

        if ($fromStr === $toStr) {
            return $fromStr;
        }

        return $fromStr . ' - ' . $toStr;
    }


    private function isTba($from, $to)
    {
        if (!$from || !$to) {
            return true;
        }
        try {
            return ($from->format('H:i') === '00:00' && $to->format('H:i') === '00:00');
        } catch (\Exception $e) {
            return true;
        }
    }

    /**
     * Display upcoming rides that have vouchers generated
     * Now includes pending amount calculation
     */
    public function upcomingRides(Request $request)
    {
        
        $request->validate([
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d',
            'view' => 'nullable|in:list,calendar',
            'download' => 'nullable|in:csv',
            'payment_status' =>
                'nullable|in:paid,partial,pending,not_recorded',
        ]);

        $isCalendarView = $request->input('view') === 'calendar';
        $fromDate = $request->filled('from_date')
            ? Carbon::parse($request->input('from_date'))
            : ($isCalendarView ? Carbon::today()->startOfMonth() : Carbon::today());

        $toDate = $request->filled('to_date')
            ? Carbon::parse($request->input('to_date'))
            : ($isCalendarView ? $fromDate->copy()->endOfMonth() : $fromDate->copy()->addDays(13));

        if ($toDate->lt($fromDate)) {
            throw ValidationException::withMessages([
                'to_date' => 'To date must be on or after the from date.',
            ]);
        }

        $paymentStatus = $request->input('payment_status');
        $requestedStatuses = $request->input('status');

        // Partial payment is a financial condition,
        // not a LeadFollowup status.
        if ($paymentStatus === 'partial') {
            $statuses = [];
        } elseif (
            $requestedStatuses !== null &&
            $requestedStatuses !== '' &&
            $requestedStatuses !== []
        ) {
            $statuses = is_array($requestedStatuses)
                ? array_map('intval', $requestedStatuses)
                : [(int) $requestedStatuses];
        } else {
            $statuses = [1, 3, 4, 5, 7, 8];
        }

        $productId = $request->input('product_id');
        $tbaFilter = $request->input('is_tba');

        $currentFilters = [
            'payment_status' => $paymentStatus,
            'from_date'              => $fromDate->toDateString(),
            'to_date'                => $toDate->toDateString(),
            // 'representative_user_id' => $request->input('representative_user_id'), ,
            'representative_user_id' => $request->input('representative_user_id'),
            'product_id'             => $productId,
            'is_tba'                 => $tbaFilter,
            'status' => $requestedStatuses,
        ];

        // Eager load vouchers, payments and paymentDetails and service/extra service relations
        $upcomingRidesQuery = LeadRide::with([
            'enquiry.client',
            'enquiry.representative',
            'enquiry.vouchers.payment.paymentDetails',
            'enquiry.vouchers.servicePaymentDetails.service',
            'enquiry.vouchers.extraServicePaymentDetails.extraService',
            'enquiry.vouchers.vendorPayments.paymentDetails.service',
            'enquiry.vouchers.vendorPayments.paymentDetails.extraService',
            'enquiry.leadFollowups' => function ($query) {
                $query->orderByDesc('created_at')->orderByDesc('id');
            },
        ])
            ->whereBetween(DB::raw('DATE(from_date)'), [$fromDate->toDateString(), $toDate->toDateString()])
            ->whereHas('enquiry.vouchers')
            // Cancelled rides never show, whatever status filter is used.
            ->active()
            ->whereLeadNotCancelled();

        $currentUser = $request->user();
        $currentRole = $currentUser?->authorizationRole();
        if (in_array($currentRole, UserType::SALES_ROLES, true)) {
            $representativeIds = [$currentUser->id];
            if (in_array($currentRole, [UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER], true)) {
                $representativeIds = SalesExecutiveAssignment::getSalesExecutivesForManager($currentUser->id)
                    ->pluck('id')
                    ->push($currentUser->id)
                    ->unique()
                    ->values()
                    ->all();
            }
            $upcomingRidesQuery->whereHas('enquiry', function ($query) use ($representativeIds) {
                $query->whereIn('representative_user_id', $representativeIds);
            });
        }

        // Apply status filter
        if (!empty($statuses)) {
            $upcomingRidesQuery->where(function ($query) use ($statuses, $requestedStatuses) {
                $query->whereLeadBusinessStatusIn($statuses);
                if ($requestedStatuses === null || $requestedStatuses === '' || $requestedStatuses === []) {
                    $query->orWhere(function ($rejected) {
                        $rejected->whereLeadBusinessStatusIn([LeadFollowup::STATUS_REJECTED])
                            ->whereRaw(\App\Services\Operations\OperationsLeadEligibilityService::approvedPaymentExistsSql('lead_rides'));
                    });
                }
            });
        }

        // Apply sales representative filter
        // $representativeId = $request->input('representative_user_id');
        // if ($representativeId) {
        //     $upcomingRidesQuery->whereHas('enquiry', function ($q) use ($representativeId) {
        //         $q->where('representative_user_id', $representativeId);
        //     });
        // }

        // $representativeId = $request->input('representative_user_id');
        // if ($representativeId === 'unassigned') {
        //     $upcomingRidesQuery->whereHas('enquiry', function ($q) {
        //         $q->whereNull('representative_user_id');
        //     });
        // } elseif ($representativeId) {
        //     $upcomingRidesQuery->whereHas('enquiry', function ($q) use ($representativeId) {
        //         $q->where('representative_user_id', $representativeId);
        //     });
        // }

        // Apply sales representative filter
      $representativeId = $request->input('representative_user_id');

        if ($representativeId && $representativeId !== 'unassigned') {
            $upcomingRidesQuery->whereHas('enquiry', function ($q) use ($representativeId) {
                $q->where('representative_user_id', $representativeId);
            });
        }

        // sales representative filter removed from UI

        //$upcomingRides = $upcomingRidesQuery->orderBy('from_date', 'asc')->get();
        // sales representative filter removed from UI

        // Product filter
        // Product filter — safe for text/json column
        if ($productId) {
            $upcomingRidesQuery->whereHas('enquiry', function ($q) use ($productId) {
                $q->where('product_ids', 'like', '%' . $productId . '%');
            });
        }

        // TBA filter (PostgreSQL compatible)
        if ($tbaFilter !== null && $tbaFilter !== '') {
            if ($tbaFilter == '1') {
                $upcomingRidesQuery->where(function ($q) {
                    $q->whereRaw("EXTRACT(HOUR FROM from_date) = 0")
                        ->whereRaw("EXTRACT(MINUTE FROM from_date) = 0")
                        ->whereRaw("EXTRACT(HOUR FROM to_date) = 0")
                        ->whereRaw("EXTRACT(MINUTE FROM to_date) = 0");
                });
            } elseif ($tbaFilter == '0') {
                $upcomingRidesQuery->where(function ($q) {
                    $q->where(function ($inner) {
                        $inner->whereRaw("EXTRACT(HOUR FROM from_date) != 0")
                            ->orWhereRaw("EXTRACT(MINUTE FROM from_date) != 0")
                            ->orWhereRaw("EXTRACT(HOUR FROM to_date) != 0")
                            ->orWhereRaw("EXTRACT(MINUTE FROM to_date) != 0");
                    });
                });
            }
        }

        $upcomingRides = $upcomingRidesQuery->orderBy('from_date', 'asc')->get();

        // Transform the data to include required fields
        $ridesData = $upcomingRides->map(function ($ride) {
            $lead = $ride->enquiry;
            $client = $lead->client ?? null;
            $representative = $lead->representative ?? null;
            $latestFollowup = $lead->leadFollowups->first();

            // Get product names (use Lead accessor which handles formats)
            $productNames = [];
            try {
                $pn = $lead->product_names ?? [];
                if (is_string($pn)) {
                    $pn = json_decode($pn, true) ?: [];
                }
                $productNames = is_array($pn) ? $pn : [];
            } catch (\Exception $e) {
                Log::warning('Error fetching product names for lead ' . ($lead->id ?? 'unknown') . ': ' . $e->getMessage());
                $productNames = [];
            }

            // Get service / extra-service names from vouchers (preferred over followups)
            // Use finalized vendor payments like in PaymentReviewController
            $serviceNames = [];
            $extraServiceNames = [];

            $vouchers = $lead->vouchers ?? collect();
            foreach ($vouchers as $voucher) {
                // First try vendor payments (finalized services)
                if (!empty($voucher->vendorPayments) && $voucher->vendorPayments->isNotEmpty()) {
                    foreach ($voucher->vendorPayments as $vp) {
                        if (!empty($vp->paymentDetails) && $vp->paymentDetails->isNotEmpty()) {
                            foreach ($vp->paymentDetails as $pd) {
                                if (!empty($pd->service_id) && !$pd->is_extra_service) {
                                    if (isset($pd->service) && $pd->service) {
                                        $serviceNames[] = $pd->service->service;
                                    }
                                }

                                if (!empty($pd->service_id) && $pd->is_extra_service) {
                                    if (isset($pd->extraService) && $pd->extraService) {
                                        $extraServiceNames[] = $pd->extraService->extra_service;
                                    }
                                }
                            }
                        }
                    }
                }

                // Fallback to servicePaymentDetails if vendorPayments not available
                if (empty($serviceNames) && $voucher->servicePaymentDetails && $voucher->servicePaymentDetails->isNotEmpty()) {
                    foreach ($voucher->servicePaymentDetails as $pd) {
                        if (isset($pd->service) && $pd->service) {
                            $serviceNames[] = $pd->service->service;
                        }
                    }
                }

                if (empty($extraServiceNames) && $voucher->extraServicePaymentDetails && $voucher->extraServicePaymentDetails->isNotEmpty()) {
                    foreach ($voucher->extraServicePaymentDetails as $pd) {
                        if (isset($pd->extraService) && $pd->extraService) {
                            $extraServiceNames[] = $pd->extraService->extra_service;
                        }
                    }
                }
            }

            // Final fallback to latest followup if voucher does not provide services
            if (empty($serviceNames) && $latestFollowup && $latestFollowup->service_ids) {
                $serviceIds = is_array($latestFollowup->service_ids) ? $latestFollowup->service_ids : json_decode($latestFollowup->service_ids, true);
                if ($serviceIds) {
                    $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                }
            }

            if (empty($extraServiceNames) && $latestFollowup && $latestFollowup->extra_service_ids) {
                $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
                if ($extraServiceIds) {
                    $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                }
            }

            // Calculate pending amount using a more efficient method
            $pendingAmount = $this->calculatePendingAmount($lead);

            // Get status information
            $businessFollowup = $lead->leadFollowups->first(
                fn ($item) => !in_array((int) $item->status, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true)
            );
            $statusId = $businessFollowup->status ?? 0;
           $billable = LeadFollowup::latestPricingSnapshot(
                (string) $lead->id
            );
            $hasVendor = $vouchers->flatMap(fn ($voucher) => $voucher->vendorPayments)->whereNotNull('vendor_id')->isNotEmpty();

            return [
                'id' => $ride->id,
                'lead_id' => $lead->id,
                'ride_day' => $ride->from_date->toDateString(),
                'ride_start' => $ride->from_date->format('Y-m-d\TH:i:s'),
                'pending_amount_value' => $pendingAmount,
                'total_amount_value' => (float) ($billable?->total_amount ?? 0),
                'has_vendor' => $hasVendor,
                'client_name' => $client ? $client->name : 'N/A',
                'contact_number' => $client ? $client->contact_number : 'N/A',
                'ride_date' => $ride->from_date ? $ride->from_date->format('d-m-Y') : 'N/A',
                'ride_time' => $this->formatRideTime($ride->from_date, $ride->to_date),
                'is_tba' => $this->isTba($ride->from_date, $ride->to_date),
                'from_place' => $ride->from_place ?? 'N/A',
                'to_place' => $ride->to_place ?? 'N/A',
                'service_names' => implode(', ', $serviceNames),
                'extra_service_names' => implode(', ', $extraServiceNames),
                'product_names' => implode(', ', $productNames),
                'sales_person_name' => $representative ? $representative->name : 'N/A',
                'pending_amount' => number_format($pendingAmount, 2),
                'description' => $lead ? $lead->description : '',
                'number_of_passengers' => $lead ? $lead->number_of_passengers : 0,
                'occasion' => $lead ? $lead->occasion : '',
                'status_id' => $statusId,
                'status_name' => $statusId == 5 ? 'Ride Completed' : (LeadFollowup::statusLabels()[(int) $statusId] ?? 'Pending'),
            ];
        });

        // Get sales representatives (users with sales roles from UserType)
        $salesReps = User::with('userType')
            ->whereHas('userType', function ($query) {
                $query->whereIn('user_type', [
                    UserType::SENIOR_SALES_MANAGER,
                    UserType::SALES_MANAGER,
                    UserType::SALES_EXECUTIVE
                ]);
            })
            ->where('status', 1)
            ->select('id', 'name', 'user_type_id')
            ->orderBy('name')
            ->get();

        // Get available statuses based on LeadFollowup status values
        $availableStatuses = [
            // 0 => 'New Lead',
            1 => 'Active',
            // 2 => 'Cancelled',
            // 3 => 'Full Payment',
            // 4 => 'Partial Payment',
            5 => 'Ride Completed',
            // 6 => 'Pending',
            7 => 'Reschedule',
            // 8 => 'Payment Approved',
            // 9 => 'Payment Rejected'
        ];
        $products = app(\App\Services\MasterDataCacheService::class)->activeProducts();
        $viewData = app(\App\Services\Operations\UpcomingRideViewData::class);

        // Build first to reuse the existing payment calculations.
        $schedule = $viewData->build($ridesData);

        if ($paymentStatus !== null && $paymentStatus !== '') {
            $filteredRows = collect($schedule['rows'])->filter(
                function (array $ride) use ($paymentStatus) {
                    $total = (float) $ride['total_amount_value'];
                    $due = (float) $ride['pending_amount_value'];
                    $epsilon = 0.005;

                    switch ($paymentStatus) {
                        case 'paid':
                            return $total > 0 && $due <= $epsilon;

                        case 'partial':
                            return $total > 0
                                && $due > $epsilon
                                && $due < $total;

                        case 'pending':
                            return $total > 0 && $due >= $total;

                        case 'not_recorded':
                            return $total <= 0;

                        default:
                            return true;
                    }
                }
            )->values();

            // Rebuild list, calendar, and summary from identical rows.
            $schedule = $viewData->build($filteredRows);
        }
        if ($request->input('download') === 'csv') {
            return response()->streamDownload(function () use ($schedule) {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Client', 'Phone', 'Product', 'Service', 'Service date', 'Time', 'Status', 'Payment', 'Due', 'Owner', 'From', 'To']);
                foreach ($schedule['rows'] as $ride) {
                    $values = [$ride['client_name'], $ride['contact_number'], $ride['product_names'], $ride['service_names'], $ride['ride_day'], $ride['ride_time'], $ride['status_name'], $ride['payment_label'], $ride['pending_amount_value'], $ride['sales_person_name'], $ride['from_place'], $ride['to_place']];
                    fputcsv($output, array_map(fn ($value) => preg_match('/^[\s]*[=+@-]/', (string) $value) ? "'".$value : $value, $values));
                }
                fclose($output);
            }, 'upcoming-rides.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        
        return view(
            'admin.pages.rides.upcoming-rides',
            compact(
                'ridesData',
                'salesReps',
                'availableStatuses',
                'currentFilters',
                'products',
                'schedule'
            )
        );
    }

    /**
     * Get calendar events for all rides (past and future)
     */
    public function getCalendarEvents(Request $request)
    {
        // Get filter parameters
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $salesRepFilter = $request->input('representative_user_id');
        $statusFilter = $request->input('status');
        $productId = $request->input('product_id');
        $tbaFilter = $request->input('is_tba');

        // Only include rides whose lead has at least one voucher generated
        $ridesQuery = LeadRide::with([
            'enquiry.client',
            'enquiry.representative',
            // load lead's vouchers and their vendor payments + payment details which finalise services
            'enquiry.vouchers.vendorPayments.paymentDetails.service',
            'enquiry.vouchers.vendorPayments.paymentDetails.extraService',
            'enquiry.leadFollowups' => function ($query) {
                $query->orderByDesc('created_at')->orderByDesc('id');
            }
        ])
            ->whereNotNull('from_date')
            ->whereHas('enquiry.vouchers')
            // Cancelled rides never show on the calendar.
            ->active()
            ->whereLeadNotCancelled()
            ->orderBy('from_date', 'asc');

        // Apply date filters if provided
        if ($fromDate && $toDate) {
            $ridesQuery->whereBetween(DB::raw('DATE(from_date)'), [
                Carbon::parse($fromDate)->toDateString(),
                Carbon::parse($toDate)->toDateString()
            ]);
        }

        // Apply sales representative filter
        // if ($salesRepFilter) {
        //     $ridesQuery->whereHas('enquiry', function ($q) use ($salesRepFilter) {
        //         $q->where('representative_user_id', $salesRepFilter);
        //     });
        // }

        if ($salesRepFilter === 'unassigned') {
            $ridesQuery->whereHas('enquiry', function ($q) {
                $q->whereNull('representative_user_id');
            });
        } elseif ($salesRepFilter) {
            $ridesQuery->whereHas('enquiry', function ($q) use ($salesRepFilter) {
                $q->where('representative_user_id', $salesRepFilter);
            });
        }

        // Apply status filter
        if ($statusFilter) {
            $statusFilter = is_array($statusFilter) ? $statusFilter : [$statusFilter];
            $ridesQuery->whereLeadBusinessStatusIn($statusFilter);
        }
        // Product filter — safe for text/json column
        if ($productId) {
            $ridesQuery->whereHas('enquiry', function ($q) use ($productId) {
                $q->where('product_ids', 'like', '%' . $productId . '%');
            });
        }

        // TBA filter (PostgreSQL compatible)
        if ($tbaFilter !== null && $tbaFilter !== '') {
            if ($tbaFilter == '1') {
                $ridesQuery->where(function ($q) {
                    $q->whereRaw("EXTRACT(HOUR FROM from_date) = 0")
                        ->whereRaw("EXTRACT(MINUTE FROM from_date) = 0")
                        ->whereRaw("EXTRACT(HOUR FROM to_date) = 0")
                        ->whereRaw("EXTRACT(MINUTE FROM to_date) = 0");
                });
            } elseif ($tbaFilter == '0') {
                $ridesQuery->where(function ($q) {
                    $q->where(function ($inner) {
                        $inner->whereRaw("EXTRACT(HOUR FROM from_date) != 0")
                            ->orWhereRaw("EXTRACT(MINUTE FROM from_date) != 0")
                            ->orWhereRaw("EXTRACT(HOUR FROM to_date) != 0")
                            ->orWhereRaw("EXTRACT(MINUTE FROM to_date) != 0");
                    });
                });
            }
        }

        $rides = $ridesQuery->get();

        //$rides = $ridesQuery->get();

        $events = $rides->map(function ($ride) {
            $lead = $ride->enquiry;
            $client = $lead->client ?? null;
            $representative = $lead->representative ?? null;
            $latestFollowup = $lead->leadFollowups->first();

            // Prefer finalized services from LeadVendorPayment -> paymentDetails
            $serviceNames = [];
            $extraServiceNames = [];

            $vouchers = $lead->vouchers ?? collect();
            foreach ($vouchers as $voucher) {
                if (!empty($voucher->vendorPayments) && $voucher->vendorPayments->isNotEmpty()) {
                    foreach ($voucher->vendorPayments as $vp) {
                        if (!empty($vp->paymentDetails) && $vp->paymentDetails->isNotEmpty()) {
                            foreach ($vp->paymentDetails as $pd) {
                                if (!empty($pd->service_id) && !$pd->is_extra_service) {
                                    // try to read related Service model if loaded
                                    if (isset($pd->service) && $pd->service) {
                                        $serviceNames[] = $pd->service->service;
                                    } else {
                                        $serviceNames[] = $pd->service_id;
                                    }
                                }

                                if (!empty($pd->service_id) && $pd->is_extra_service) {
                                    if (isset($pd->extraService) && $pd->extraService) {
                                        $extraServiceNames[] = $pd->extraService->extra_service;
                                    } else {
                                        $extraServiceNames[] = $pd->service_id;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Fallback to followup services if vendorPayments not present
            if (empty($serviceNames) && $latestFollowup && $latestFollowup->service_ids) {
                $serviceIds = is_array($latestFollowup->service_ids) ? $latestFollowup->service_ids : json_decode($latestFollowup->service_ids, true);
                if ($serviceIds) {
                    $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                }
            }

            // Fallback to followup extra services if vendorPayments not present
            if (empty($extraServiceNames) && $latestFollowup && $latestFollowup->extra_service_ids) {
                $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
                if ($extraServiceIds) {
                    $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                }
            }

            // Determine event color based on date
            $currentDate = Carbon::now();
            $rideDate = $ride->from_date;
            $backgroundColor = '#3788d8'; // Default blue

            // If this ride is TBA (time not announced) prefer a distinct color
            $isTba = $this->isTba($ride->from_date, $ride->to_date);
            if ($isTba) {
                $backgroundColor = '#8e44ad'; // Purple for TBA rides
            } else {
                if ($rideDate->lt($currentDate)) {
                    $backgroundColor = '#6c757d'; // Gray for past rides
                } elseif ($rideDate->isToday()) {
                    $backgroundColor = '#3ce7e7ff'; // Red for today's rides
                } elseif ($rideDate->diffInDays($currentDate) <= 7) {
                    $backgroundColor = '#f39c12'; // Orange for rides within a week
                }
            }

            // Calculate pending amount for this ride's lead
            $pendingAmount = $this->calculatePendingAmount($lead);

            // Get status information using the same mapping as the main method
            $availableStatuses = [
                // 0 => 'New Lead',
                1 => 'Active',
                //2 => 'Cancelled',
                // 3 => 'Full Payment',
                // 4 => 'Partial Payment',
                5 => 'Ride Completed',
                //6 => 'Pending',
                7 => 'Reschedule',
                // 8 => 'Payment Approved',
                //9 => 'Payment Rejected'
            ];

            $businessFollowup = $lead->leadFollowups->first(
                fn ($item) => !in_array((int) $item->status, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true)
            );
            $statusId = $businessFollowup->status ?? 0;
            $statusName = $availableStatuses[$statusId] ?? 'Pending';

            return [
                'id' => $ride->id,
                'title' => $client ? $client->name : 'Ride',
                // If TBA (no specific time) return date-only strings; frontend should set allDay=true when isTba is true
                'start' => $ride->from_date ? ($isTba ? $ride->from_date->toDateString() : $ride->from_date->toISOString()) : null,
                'end' => $ride->to_date ? ($isTba ? $ride->to_date->toDateString() : $ride->to_date->toISOString()) : null,
                'allDay' => $isTba,
                'backgroundColor' => $backgroundColor,
                'borderColor' => $backgroundColor,
                'textColor' => '#fff',
                'extendedProps' => [
                    'clientName' => $client ? $client->name : 'N/A',
                    'contactNumber' => $client ? $client->contact_number : 'N/A',
                    'rideDate' => $ride->from_date ? $ride->from_date->format('d-m-Y') : 'N/A',
                    'rideTime' => $this->formatRideTime($ride->from_date, $ride->to_date),
                    'isTba' => $this->isTba($ride->from_date, $ride->to_date),
                    'fromPlace' => $ride->from_place ?? 'N/A',
                    'toPlace' => $ride->to_place ?? 'N/A',
                    'serviceNames' => implode(', ', $serviceNames),
                    'extraServiceNames' => implode(', ', $extraServiceNames),
                    'salesPersonName' => $representative ? $representative->name : 'N/A',
                    'pendingAmount' => number_format($pendingAmount, 2),
                    'description' => $lead ? $lead->description : '',
                    'numberOfPassengers' => $lead ? $lead->number_of_passengers : 0,
                    'occasion' => $lead ? $lead->occasion : '',
                    'statusName' => $statusName ?? 'Pending',
                    'statusId' => $statusId,
                ]
            ];
        })->filter(function ($event) {
            return $event['start'] !== null;
        });

        return response()->json($events->values());
    }

    /**
     * Get ride details by ID for calendar event clicks
     */
    private function canAccessRideDetails(LeadRide $ride): bool
    {
        $user = auth()->user();
        $role = $user?->authorizationRole();

        if (!$user || !$role) {
            return false;
        }

        if (
            $role === UserType::SUPER_ADMIN
            || in_array($role, UserType::ADMIN_ROLES, true)
            || in_array($role, UserType::OPERATIONS_ROLES, true)
        ) {
            return true;
        }

        if (
            !in_array($role, [
                UserType::SENIOR_SALES_MANAGER,
                UserType::SALES_MANAGER,
            ], true)
        ) {
            return false;
        }

        $representativeId = optional($ride->enquiry)->representative_id;

        if (!$representativeId) {
            return false;
        }

        if ((string) $representativeId === (string) $user->id) {
            return true;
        }

        return SalesExecutiveAssignment::query()
            ->where('manager_id', $user->id)
            ->where('sales_executive_id', $representativeId)
            ->where('status', 1)
            ->exists();
    }

    public function getRideDetails($rideId)
    {
        try {
            // Validate that rideId is provided
            if (empty($rideId)) {
                return response()->json(['error' => 'Ride ID is required'], 400);
            }

            $ride = LeadRide::with([
                'enquiry.client',
                'enquiry.representative',
                'enquiry.vouchers.vendorPayments.paymentDetails.service',
                'enquiry.vouchers.vendorPayments.paymentDetails.extraService',
                'enquiry.leadFollowups' => function ($query) {
                    $query->orderByDesc('created_at');
                }
            ])->find($rideId);

            if (!$ride) {
                // Log the error for debugging
                Log::error("Ride not found with ID: " . $rideId);

                // Also check if any rides exist at all
                $totalRides = LeadRide::count();
                return response()->json([
                    'error' => 'Ride not found',
                    'ride_id' => $rideId,
                    'total_rides_in_db' => $totalRides,
                    'message' => 'The requested ride could not be found in the database.'
                ], 404);
            }

            if (!$this->canAccessRideDetails($ride)) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            $lead = $ride->enquiry;
            $client = $lead->client ?? null;
            $representative = $lead->representative ?? null;
            $latestFollowup = $lead->leadFollowups->first();

            // Get ALL trips/rides for this lead (same lead_id)
            $allTrips = LeadRide::where('lead_id', $ride->lead_id)
                ->orderBy('from_date', 'asc')
                ->get()
                ->map(function ($trip) {
                    return [
                        'id' => $trip->id,
                        'from_place' => $trip->from_place ?? 'N/A',
                        'to_place' => $trip->to_place ?? 'N/A',
                        'from_date' => $trip->from_date ? $trip->from_date->format('d-m-Y H:i') : 'N/A',
                        'to_date' => $trip->to_date ? $trip->to_date->format('d-m-Y H:i') : 'N/A',
                    ];
                });

            // Get product names (use Lead accessor which handles multiple formats)
            $productNames = [];
            try {
                $pn = $lead->product_names ?? [];
                if (is_string($pn)) {
                    $pn = json_decode($pn, true) ?: [];
                }
                $productNames = is_array($pn) ? $pn : [];
            } catch (\Exception $e) {
                Log::warning("Error fetching product names for ride {$rideId}: " . $e->getMessage());
                $productNames = [];
            }

            // Get service and extra service names from vendor payments (finalized services)
            $serviceNames = [];
            $extraServiceNames = [];

            $vouchers = $lead->vouchers ?? collect();
            foreach ($vouchers as $voucher) {
                // Use vendor payments (finalized services)
                if (!empty($voucher->vendorPayments) && $voucher->vendorPayments->isNotEmpty()) {
                    foreach ($voucher->vendorPayments as $vp) {
                        if (!empty($vp->paymentDetails) && $vp->paymentDetails->isNotEmpty()) {
                            foreach ($vp->paymentDetails as $pd) {
                                if (!empty($pd->service_id) && !$pd->is_extra_service) {
                                    if (isset($pd->service) && $pd->service) {
                                        $serviceNames[] = $pd->service->service;
                                    }
                                }

                                if (!empty($pd->service_id) && $pd->is_extra_service) {
                                    if (isset($pd->extraService) && $pd->extraService) {
                                        $extraServiceNames[] = $pd->extraService->extra_service;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Fallback to latest followup if vendor payments not available
            // if (empty($serviceNames) && $latestFollowup) {
            //     if ($latestFollowup->service_ids) {
            //         $serviceIds = is_array($latestFollowup->service_ids) ? $latestFollowup->service_ids : json_decode($latestFollowup->service_ids, true);
            //         if ($serviceIds && is_array($serviceIds)) {
            //             $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
            //         }
            //     }
            //     if ($latestFollowup->extra_service_ids) {
            //         $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
            //         if ($extraServiceIds && is_array($extraServiceIds)) {
            //             $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
            //         }
            //     }
            // }

            // Fallback to latest followup (handle services and extra services separately)
            if ($latestFollowup) {

                // Fallback for services
                if (empty($serviceNames) && $latestFollowup->service_ids) {
                    $serviceIds = is_array($latestFollowup->service_ids)
                        ? $latestFollowup->service_ids
                        : json_decode($latestFollowup->service_ids, true);

                    if ($serviceIds && is_array($serviceIds)) {
                        $serviceNames = Service::whereIn('id', $serviceIds)
                            ->pluck('service')
                            ->toArray();
                    }
                }

                // 🔥 Fallback for extra services (THIS WAS MISSING PROPERLY)
                if (empty($extraServiceNames) && $latestFollowup->extra_service_ids) {
                    $extraServiceIds = is_array($latestFollowup->extra_service_ids)
                        ? $latestFollowup->extra_service_ids
                        : json_decode($latestFollowup->extra_service_ids, true);

                    if ($extraServiceIds && is_array($extraServiceIds)) {
                        $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)
                            ->pluck('extra_service')
                            ->toArray();
                    }
                }
            }


            // Calculate pending amount using Payment Review logic
            $pendingAmount = $this->calculatePendingAmount($lead);

            // Compute status name from latest followup
            $statusMap = [1 => 'Active', 5 => 'Ride Completed', 7 => 'Reschedule'];
            $statusName = null;
            if ($latestFollowup && isset($latestFollowup->status) && isset($statusMap[$latestFollowup->status])) {
                $statusName = $statusMap[$latestFollowup->status];
            }

            $rideData = [
                'id' => $ride->id,
                'lead_id' => $ride->lead_id,
                'client_name' => $client ? $client->name : 'N/A',
                'contact_number' => $client ? $client->contact_number : 'N/A',
                'status' => $latestFollowup && isset($latestFollowup->status) ? $latestFollowup->status : null,
                'status_name' => $statusName,
                'ride_date' => $ride->from_date ? $ride->from_date->format('d-m-Y') : 'N/A',
                'ride_time' => $this->formatRideTime($ride->from_date, $ride->to_date),
                'from_place' => $ride->from_place ?? 'N/A',
                'to_place' => $ride->to_place ?? 'N/A',
                'service_names' => implode(', ', $serviceNames),
                'extra_service_names' => implode(', ', $extraServiceNames),
                'product_names' => implode(', ', $productNames),
                'sales_person_name' => $representative ? $representative->name : 'N/A',
                'pending_amount' => number_format($pendingAmount, 2),
                'description' => $lead ? $lead->description : '',
                'number_of_passengers' => $lead ? $lead->number_of_passengers : 0,
                'occasion' => $lead ? $lead->occasion : '',
                'trips' => $allTrips, // All trips for this lead/enquiry
                'total_trips' => $allTrips->count(),
            ];

            return response()->json($rideData);
        } catch (\Exception $e) {
            Log::error("Error in getRideDetails for ride {$rideId}: " . $e->getMessage());
            Log::error("Stack trace: " . $e->getTraceAsString());

            return response()->json([
                'error' => 'Internal server error',
                'message' => 'An error occurred while fetching ride details.',
                'debug_message' => $e->getMessage() // Remove this in production
            ], 500);
        }
    }

    /**
     * Debug method to test data availability
     */
    public function debugTestData()
    {
        try {
            // Test basic data access
            $ridesCount = LeadRide::count();
            $leadsCount = Lead::count();
            $clientsCount = Client::count();

            // Get a sample ride with all relationships
            $sampleRide = LeadRide::with([
                'enquiry.client',
                'enquiry.representative',
                'enquiry.leadFollowups'
            ])
                ->whereNotNull('from_date')
                ->first();

            $debug = [
                'total_rides' => $ridesCount,
                'total_leads' => $leadsCount,
                'total_clients' => $clientsCount,
                'sample_ride' => $sampleRide ? [
                    'id' => $sampleRide->id,
                    'from_date' => $sampleRide->from_date,
                    'to_date' => $sampleRide->to_date,
                    'from_place' => $sampleRide->from_place,
                    'to_place' => $sampleRide->to_place,
                    'lead_id' => $sampleRide->lead_id,
                    'enquiry' => $sampleRide->enquiry ? [
                        'id' => $sampleRide->enquiry->id,
                        'client_id' => $sampleRide->enquiry->client_id,
                        'representative_user_id' => $sampleRide->enquiry->representative_user_id,
                        'client' => $sampleRide->enquiry->client ? [
                            'id' => $sampleRide->enquiry->client->id,
                            'name' => $sampleRide->enquiry->client->name,
                            'contact_number' => $sampleRide->enquiry->client->contact_number,
                        ] : null,
                        'representative' => $sampleRide->enquiry->representative ? [
                            'id' => $sampleRide->enquiry->representative->id,
                            'name' => $sampleRide->enquiry->representative->name,
                        ] : null,
                        'followups_count' => $sampleRide->enquiry->leadFollowups->count(),
                    ] : null,
                ] : 'No rides found',
            ];

            return response()->json($debug, 200);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Debug failed',
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    public function rideStatus(Request $request)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        try {
            // Read filter inputs (from_date, to_date, representative_user_id, status)
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $salesRepFilter = $request->input('representative_user_id');
            $statusFilter = $request->input('status');

            $searchFilter  = $request->input('search');
            $nameFilter    = $request->input('name');
            $phoneFilter   = $request->input('phone');
            $productFilter = $request->input('product_id');
            $serviceFilter = $request->input('service_id');
            $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

            // Build base query (only leads that have vouchers)
            $ridesQuery = LeadRide::with([
                'enquiry.client',
                'enquiry.representative',
                'enquiry.vouchers.invoice',
                'enquiry.leadVendorPayments.vendor',
                'enquiry.leadFollowups' => function ($query) {
                    $query->with('paymentAuditTrail')->orderByDesc('created_at')->orderByDesc('id');
                }
            ])->whereHas('enquiry.vouchers');

            // Apply date range filter when provided (filter by ride from_date)
            if ($fromDate && $toDate) {
                $ridesQuery->whereBetween(DB::raw('DATE(from_date)'), [
                    Carbon::parse($fromDate)->toDateString(),
                    Carbon::parse($toDate)->toDateString(),
                ]);
            }

            // Apply status filter if provided, otherwise include common statuses
      
            $statusArray = $statusFilter !== null && $statusFilter !== ''
                ? array_values(array_unique(array_map(
                    'intval',
                    is_array($statusFilter)
                        ? $statusFilter
                        : [$statusFilter]
                )))
                : [];

            // Determine the current status, rather than matching
            // an older historical follow-up.
            $latestFollowup = function ($query) {
                $query->whereNotExists(function ($newer) {
                    $newer->selectRaw('1')
                        ->from('lead_followups as newer_followup')
                        ->whereColumn(
                            'newer_followup.lead_id',
                            'lead_followups.lead_id'
                        )
                        ->where(function ($newerDate) {
                            $newerDate
                                ->whereColumn(
                                    'newer_followup.created_at',
                                    '>',
                                    'lead_followups.created_at'
                                )
                                ->orWhere(function ($tie) {
                                    $tie->whereColumn(
                                        'newer_followup.created_at',
                                        '=',
                                        'lead_followups.created_at'
                                    )->whereColumn(
                                        'newer_followup.id',
                                        '>',
                                        'lead_followups.id'
                                    );
                                });
                        });
                });
            };

            // Financial state is determined from all approved
            // payments belonging to the lead.
            $effectivePaymentSql = app(\App\Services\EffectiveCustomerPayments::class)->predicate('pat');
            $approvedPaymentsSql = "(
                SELECT COALESCE(SUM(pat.paid_amount), 0)
                FROM payment_audit_trail AS pat
                INNER JOIN lead_followups AS paid_lf
                    ON paid_lf.id = pat.lead_followup_id
                WHERE paid_lf.lead_id = leads.id
                AND pat.payment_status = ? AND {$effectivePaymentSql}
            )";

            // Same latest-positive-total rule used by the
            // existing calculatePendingAmount() method.
           $rejectedStatus = (int) LeadFollowup::STATUS_REJECTED;

            $billableAmountSql = "(
                SELECT billable.total_amount
                FROM lead_followups AS billable
                WHERE billable.lead_id = leads.id
                AND billable.total_amount IS NOT NULL
                AND billable.total_amount >= 0
                AND billable.status != {$rejectedStatus}
                AND (
                    billable.pricing_revision IS NOT NULL
                    OR billable.total_amount > 0
                )
                ORDER BY billable.created_at DESC, billable.id DESC
                LIMIT 1
            )";

            $applyPartialPayment = function ($query) use (
                $approvedPaymentsSql,
                $billableAmountSql
            ) {
                $query->whereRaw(
                    "{$approvedPaymentsSql} > 0
                    AND {$approvedPaymentsSql} <
                        COALESCE({$billableAmountSql}, 0)",
                    [
                        PaymentAuditTrail::STATUS_APPROVED,
                        PaymentAuditTrail::STATUS_APPROVED,
                    ]
                );
            };

            if (!empty($statusArray)) {
                $otherStatuses = array_values(
                    array_diff($statusArray, [
                        LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                    ])
                );

                $ridesQuery->where(function ($query) use (
                    $statusArray,
                    $otherStatuses,
                    $latestFollowup,
                    $applyPartialPayment
                ) {
                    if (in_array(
                        LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                        $statusArray,
                        true
                    )) {
                        $query->whereHas(
                            'enquiry',
                            $applyPartialPayment
                        );
                    }

                    if (!empty($otherStatuses)) {
                        $method = in_array(
                            LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                            $statusArray,
                            true
                        ) ? 'orWhereHas' : 'whereHas';

                        $query->{$method}(
                            'enquiry.leadFollowups',
                            function ($followup) use (
                                $otherStatuses,
                                $latestFollowup
                            ) {
                                $latestFollowup($followup);

                                $followup->whereIn(
                                    'status',
                                    $otherStatuses
                                );
                            }
                        );
                    }
                });
            } else {
                // Default listing includes the existing statuses
                // and Approved (8), without using payment criteria.
                // It uses the booking's BUSINESS status (same rule as
                // LeadStatusTransitionService::displayedBusinessStatus):
                // Sales/Close Follow-up (10/11) are activity entries and
                // must not hide a paid, cancelled or completed booking.
                $followupOnly = LeadFollowup::FOLLOWUP_ONLY_STATUSES;

                $ridesQuery->whereHas(
                    'enquiry.leadFollowups',
                    function ($followup) use ($followupOnly) {
                        $followup
                            ->whereNotIn('lead_followups.status', $followupOnly)
                            ->whereNotExists(function ($newer) use ($followupOnly) {
                                $newer->selectRaw('1')
                                    ->from('lead_followups as newer_business')
                                    ->whereColumn('newer_business.lead_id', 'lead_followups.lead_id')
                                    ->whereNotIn('newer_business.status', $followupOnly)
                                    ->where(function ($newerDate) {
                                        $newerDate
                                            ->whereColumn('newer_business.created_at', '>', 'lead_followups.created_at')
                                            ->orWhere(function ($tie) {
                                                $tie->whereColumn('newer_business.created_at', '=', 'lead_followups.created_at')
                                                    ->whereColumn('newer_business.id', '>', 'lead_followups.id');
                                            });
                                    });
                            })
                            ->where(function ($status) {
                                $status->whereIn('lead_followups.status', [1, 2, 3, 4, 5, 6, 7, 8])
                                    // A rejected later installment (9) does not hide
                                    // a booking that already has an approved payment.
                                    ->orWhere(function ($rejected) {
                                        $rejected->where('lead_followups.status', LeadFollowup::STATUS_REJECTED)
                                            ->whereRaw(\App\Services\Operations\OperationsLeadEligibilityService::approvedPaymentExistsSql('lead_followups'));
                                    });
                            });
                    }
                );
            }

            if ($searchFilter) {
                $ridesQuery->where(function ($q) use ($searchFilter) {
                    $q->whereHas('enquiry.client', function ($q2) use ($searchFilter) {
                        $q2->where('name', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('company_name', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('gst_number', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('contact_number', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('alternate_number', 'ilike', '%' . $searchFilter . '%');
                    })
                    ->orWhereHas('enquiry.representative', function ($q2) use ($searchFilter) {
                        $q2->where('name', 'ilike', '%' . $searchFilter . '%');
                    })
                    ->orWhereHas('enquiry.vouchers.invoice', function ($q2) use ($searchFilter) {
                        $q2->where('invoice_id', 'ilike', '%' . $searchFilter . '%');
                    })
                    ->orWhereHas('enquiry.leadVendorPayments.vendor', function ($q2) use ($searchFilter) {
                        $q2->where('name', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('email', 'ilike', '%' . $searchFilter . '%')
                           ->orWhere('contact_number', 'ilike', '%' . $searchFilter . '%');
                    })
                    ->orWhereHas('enquiry.leadFollowups', function ($q2) use ($searchFilter) {
                        $q2->where('service_ids', 'like', '%' . $searchFilter . '%')
                           ->orWhere('extra_service_ids', 'like', '%' . $searchFilter . '%')
                           ->orWhere('followup_note', 'ilike', '%' . $searchFilter . '%');
                    });
                });
            }

            if ($nameFilter) {
                $ridesQuery->whereHas('enquiry.client', function ($q) use ($nameFilter) {
                    $q->where('name', 'ilike', '%' . $nameFilter . '%');
                });
            }

            if ($phoneFilter) {
                $ridesQuery->whereHas('enquiry.client', function ($q) use ($phoneFilter) {
                    $q->where('contact_number', 'ilike', '%' . $phoneFilter . '%')
                        ->orWhere('alternate_number', 'ilike', '%' . $phoneFilter . '%');
                });
            }

            if ($productFilter) {
                $ridesQuery->whereHas('enquiry', function ($q) use ($productFilter) {
                    $q->where('product_ids', 'like', '%' . $productFilter . '%');
                });
            }

            if ($serviceFilter) {
                $ridesQuery->whereHas('enquiry.leadFollowups', function ($q) use ($serviceFilter) {
                    $q->where('service_ids', 'like', '%' . $serviceFilter . '%');
                });
            }


            $rideSummaryBase = (clone $ridesQuery)->setEagerLoads([]);
            $latestStatusOnly = function ($query) {
                return $query->whereNotExists(function ($newer) {
                    $newer->selectRaw('1')->from('lead_followups as newer_followup')
                        ->whereColumn('newer_followup.lead_id', 'lead_followups.lead_id')
                        ->where(function ($latest) {
                            $latest->whereColumn('newer_followup.created_at', '>', 'lead_followups.created_at')
                                ->orWhere(function ($tie) {
                                    $tie->whereColumn('newer_followup.created_at', '=', 'lead_followups.created_at')
                                        ->whereColumn('newer_followup.id', '>', 'lead_followups.id');
                                });
                        });
                });
            };
            $rideSummary = [
                'active' => (clone $rideSummaryBase)->whereBetween('from_date', [now(), now()->addDays(30)])
                    ->whereHas('enquiry.leadFollowups', fn ($q) => $latestStatusOnly($q)->whereNotIn('status', [2, 5]))->distinct()->count('lead_id'),
                // Derived from the booked schedule and existing statuses; no separate transit status is stored.
                'in_transit' => (clone $rideSummaryBase)->where('from_date', '<=', now())
                    ->where(fn ($q) => $q->where('to_date', '>=', now())
                        ->orWhere(fn ($open) => $open->whereNull('to_date')->where('from_date', '>=', now()->startOfDay())))
                    ->where(fn ($q) => $q->whereNull('is_tba')->orWhere('is_tba', false))
                    ->whereHas('enquiry.leadFollowups', fn ($q) => $latestStatusOnly($q)->whereNotIn('status', [2, 5, 7]))->distinct()->count('lead_id'),
                'completed' => (clone $rideSummaryBase)->whereHas('enquiry.leadFollowups', fn ($q) => $latestStatusOnly($q)->where('status', 5)
                    ->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]))->distinct()->count('lead_id'),
                'no_vendor' => (clone $rideSummaryBase)->whereBetween('from_date', [now(), now()->addHours(72)])
                    ->whereHas('enquiry.leadFollowups', fn ($q) => $latestStatusOnly($q)->whereNotIn('status', [2, 5]))
                    ->whereDoesntHave('enquiry.leadVendorPayments', fn ($q) => $q->whereNotNull('vendor_id'))->distinct()->count('lead_id'),
            ];
            $rideStatusPaginator = (clone $ridesQuery)
                ->setEagerLoads([])
                ->select('lead_id')
                ->selectRaw('MAX(created_at) as latest_created_at')
                ->groupBy('lead_id')
                ->orderByDesc('latest_created_at')
                ->paginate($perPage)
                ->appends($request->query());

            $pageLeadIds = collect($rideStatusPaginator->items())
                ->pluck('lead_id')
                ->filter()
                ->values();

                $refundDisplayByLead = app(
                    RideRefundStatusService::class
                )->forLeadIds($pageLeadIds);

            $rides = collect();
            if ($pageLeadIds->isNotEmpty()) {
                $rides = (clone $ridesQuery)
                    ->whereIn('lead_id', $pageLeadIds->all())
                    ->orderBy('created_at', 'desc')
                    ->get()
                    ->groupBy('lead_id');
            }

            // Latest audited event per lead on this page (payments, vouchers, invoices, vendor work, refunds, ride changes).
            $latestAudits = collect();
            if ($pageLeadIds->isNotEmpty() && Schema::hasTable('activity_audits')) {
                $latestAudits = DB::table('activity_audits as audit')
                    ->whereIn('audit.lead_id', $pageLeadIds->all())
                    ->whereNotExists(function ($newer) {
                        $newer->selectRaw('1')->from('activity_audits as newer_audit')
                            ->whereColumn('newer_audit.lead_id', 'audit.lead_id')
                            ->where(fn ($q) => $q->whereColumn('newer_audit.created_at', '>', 'audit.created_at')
                                ->orWhere(fn ($tie) => $tie->whereColumn('newer_audit.created_at', '=', 'audit.created_at')
                                    ->whereColumn('newer_audit.id', '>', 'audit.id')));
                    })
                    ->get(['audit.lead_id', 'audit.module', 'audit.action', 'audit.actor_name', 'audit.created_at'])
                    ->keyBy('lead_id');
            }
            // Display-only labels for this page; stored status values are unchanged.
            $rideStatusLabels = [0 => 'Initiated', 1 => 'Active', 2 => 'Cancelled', 3 => 'Full payment received', 4 => 'Partial payment received',
                5 => 'Ride completed', 6 => 'Pending', 7 => 'Rescheduled', 8 => 'Approved', 9 => 'Rejected'];

            // Transform the grouped data for display
            $ridesData = [];
            foreach ($pageLeadIds as $leadId) {
                $rideGroup = $rides->get($leadId);
                if (!$rideGroup || $rideGroup->isEmpty()) {
                    continue;
                }

                // Take the first ride as the main entry
                $mainRide = $rideGroup->first();
                $lead = $mainRide->enquiry;
                $client = $lead->client ?? null;
                $representative = $lead->representative ?? null;
                $latestFollowup = $lead->leadFollowups->first();

                // Get service names from latest followup
                $serviceNames = [];
                $extraServiceNames = [];
                if ($latestFollowup && $latestFollowup->service_ids) {
                    $serviceIds = is_array($latestFollowup->service_ids) ? $latestFollowup->service_ids : json_decode($latestFollowup->service_ids, true);
                    if ($serviceIds) {
                        $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                    }
                }

                // Get extra service names from latest followup
                if ($latestFollowup && $latestFollowup->extra_service_ids) {
                    $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
                    if ($extraServiceIds) {
                        $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                    }
                }

                // Calculate total amount
             // Use current authorized booking pricing, including explicit zero.
                $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
                    (string) $lead->id
                );

                $totalAmount = $pricingSnapshot !== null
                    ? (float) $pricingSnapshot->total_amount
                    : 0.0;

                // Get total received amount from approved payment audit trail (match PaymentReview)
                $totalReceivedAmount = 0;
                $followupIds = $lead->leadFollowups->pluck('id')->toArray();
                if (!empty($followupIds)) {
                    $totalReceivedAmount = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                        ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                        ->sum('paid_amount');
                }

                $balanceAmount = max(0, $totalAmount - $totalReceivedAmount);

                // Get payment method from audit trail
                $paymentMethod = 'Cash';
                if ($latestFollowup && $latestFollowup->paymentAuditTrail->isNotEmpty()) {
                    $latestPayment = $latestFollowup->paymentAuditTrail->first();
                    $paymentMethod = $latestPayment->payment_method ?? 'Cash';
                }

                // Store all rides for this lead
                $allRides = $rideGroup->sortBy('from_date')->values();

                // Get invoice ID from first voucher
                $invoiceId = 'N/A';
                if ($lead->vouchers && $lead->vouchers->first()) {
                    $firstVoucher = $lead->vouchers->first();
                    if ($firstVoucher->invoice) {
                        $invoiceId = $firstVoucher->invoice->invoice_id ?? 'N/A';
                    }
                }

                // Get vendor name from first vendor payment
                $vendorName = 'N/A';
                if ($lead->leadVendorPayments && $lead->leadVendorPayments->first()) {
                    $firstVendorPayment = $lead->leadVendorPayments->first();
                    if ($firstVendorPayment->vendor) {
                        $vendorName = $firstVendorPayment->vendor->name ?? 'N/A';
                    }
                }

                // Get assigned rep name
                $assignedRep = 'N/A';
                if ($representative) {
                    $assignedRep = $representative->name ?? 'N/A';
                }

                // Get created date
                $createdDate = $lead->created_at ? $lead->created_at->format('d-m-Y') : 'N/A';

                $ridesData[] = [
                    'id' => $mainRide->id,
                    'lead_id' => $leadId,
                    'refund_display' => $refundDisplayByLead[(string) $leadId] ?? [],
                    'invoice_id' => $invoiceId,
                    'vendor_name' => $vendorName,
                    'assigned_rep' => $assignedRep,
                    'created_date' => $createdDate,
                    'created_date_sortable' => $lead->created_at ? $lead->created_at->format('Y-m-d H:i:s') : '0000-00-00 00:00:00',
                    'client_name' => $client ? $client->name : 'N/A',
                    'company_name' => $client ? ($client->company_name ?: 'N/A') : 'N/A',
                    'gst_number' => $client ? ($client->gst_number ?: 'N/A') : 'N/A',
                    'contact_number' => $client ? $client->contact_number : 'N/A',
                    'client_email' => $client?->email ?: null,
                    'whatsapp_number' => $client?->alternate_number ?: null,
                    'service_date' => $allRides->first()->from_date ? $allRides->first()->from_date->format('d-m-Y') : 'N/A',
                    'service_date_sortable' => $allRides->first()->from_date ? $allRides->first()->from_date->format('Y-m-d H:i:s') : '0000-00-00 00:00:00',
                    'service_names' => implode(', ', $serviceNames),
                    'extra_service_names' => implode(', ', $extraServiceNames),
                    'total_amount' => $totalAmount,
                    'received_amount' => $totalReceivedAmount,
                    'excess_amount' => max(0, $totalReceivedAmount - $totalAmount),
                    'balance_amount' => $balanceAmount,
                    'payment_method' => $paymentMethod,
                    'status' => $latestFollowup ? $latestFollowup->status : 6,
                    'status_text' => $this->getStatusText($latestFollowup ? $latestFollowup->status : 6),
                    'all_rides' => $allRides // Store all rides for this lead
                ];
                // Timeline is display-only and derived from existing records; no status is written.
                $firstApprovedPayment = $lead->leadFollowups->flatMap->paymentAuditTrail
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->map(fn ($payment) => $payment->updated_at ?? $payment->created_at)->filter()->sort()->first();
                $voucher = $lead->vouchers->sortBy('created_at')->first();
                $vendorRecord = $lead->leadVendorPayments->whereNotNull('vendor_id')->sortBy('created_at')->first();

                // Recent activity: newest of the latest follow-up and the latest audited event.
                $recent = null;
                if ($latestFollowup?->created_at) {
                    $recent = ['date' => $latestFollowup->created_at,
                        'note' => 'Follow-up: '.($rideStatusLabels[(int) $latestFollowup->status] ?? 'Updated')];
                }
                $audit = $latestAudits->get($leadId);
                if ($audit && (!$recent || Carbon::parse($audit->created_at)->gt($recent['date']))) {
                    $recent = ['date' => Carbon::parse($audit->created_at),
                        'note' => Str::ucfirst(str_replace('_', ' ', $audit->module)).' '.str_replace('_', ' ', $audit->action)
                            .($audit->actor_name ? ' by '.$audit->actor_name : '')];
                }

                $ridesData[array_key_last($ridesData)]['timeline'] = [
                    ['label' => 'Booked', 'date' => $firstApprovedPayment, 'note' => $firstApprovedPayment ? 'First payment approved' : 'No approved payment'],
                    ['label' => 'Vouchered', 'date' => $voucher?->created_at, 'note' => $voucher ? 'Voucher created' : 'No voucher'],
                    ['label' => 'Vendor assigned', 'date' => $vendorRecord?->created_at, 'note' => $vendorRecord?->vendor?->name ?: 'No vendor record'],
                    ['label' => 'Current status', 'date' => $latestFollowup?->created_at,
                        'note' => $latestFollowup ? ($rideStatusLabels[(int) $latestFollowup->status] ?? 'Pending') : 'No follow-up recorded'],
                    ['label' => 'Recent activity', 'date' => $recent['date'] ?? null, 'note' => $recent['note'] ?? 'No activity recorded'],
                ];
                $ridesData[array_key_last($ridesData)]['status_label'] = $rideStatusLabels[(int) ($latestFollowup->status ?? 6)] ?? 'Pending';
            }

            // Ensure we only include rides whose latest followup status matches the requested status
            // This prevents returning leads where an earlier followup matched the filter but the latest did not.
            // if ($statusFilter !== null && $statusFilter !== '') {
            //     $statusArray = is_array($statusFilter) ? array_map('intval', $statusFilter) : [intval($statusFilter)];
            //     $ridesData = array_values(array_filter($ridesData, function ($r) use ($statusArray) {
            //         $s = isset($r['status']) ? intval($r['status']) : null;
            //         return $s !== null && in_array($s, $statusArray, true);
            //     }));
            // }

            // Options shown in UI for ride-status filtering (Completed, Cancel, Reschedule)
            // $statusOptions = [
            //     5 => 'Completed',
            //     2 => 'Cancelled',
            //     7 => 'Reschedule',
            // ];

            $statusOptions = [
                1 => 'Active',
                2 => 'Cancelled',
                3 => 'Full Payment Received',
                4 => 'Partial Payment Received',
                5 => 'Ride Completed',
                7 => 'Reschedule',
                8 => 'Approved',
            ];

            // Current filters to preserve UI selections
            $currentFilters = [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'status' => $statusFilter,
                'search' => $searchFilter,
                'name'       => $nameFilter,
                'phone'      => $phoneFilter,
                'product_id' => $productFilter,
                'service_id' => $serviceFilter,
            ];
            $products = app(\App\Services\MasterDataCacheService::class)->activeProducts();
            $services = app(\App\Services\MasterDataCacheService::class)->activeServices();

            return view('admin.account.rides.ride-status', compact('ridesData', 'rideStatusPaginator', 'statusOptions', 'currentFilters', 'products', 'services', 'rideSummary')); // PASS products and services to view
        } catch (\Exception $e) {
            Log::error("Error in rideStatus: " . $e->getMessage());
            return view('admin.account.rides.ride-status', ['ridesData' => collect()]);
        }
    }

    /**
     * Export ride status data to Excel or CSV
     */
    public function exportRideStatus(Request $request)
    {
        try {
            $format = $request->get('format', 'xlsx');
            $filters = $request->except('format');
            if ($response = $this->abortLargeUnfilteredExport($request)) {
                return $response;
            }

            $fileName = 'ride_status_' . date('Y-m-d_His') . '.' . $format;

            return Excel::download(new RideStatusExport($filters), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting ride status: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error exporting ride status: ' . $e->getMessage());
        }
    }

    /**
     * Get detailed ride status information for modal
     */
    public function getRideStatusDetails($rideId)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        try {
           $ride = LeadRide::with([
            'enquiry.client.country',
            'enquiry.client.city',
            'enquiry.representative',

            'enquiry.leadFollowups' => function ($query) {
                $query->orderByDesc('created_at');
            },

            // NEW
            'enquiry.leadVendorPayments.vendor',
            'enquiry.leadVendorPayments.vendorPayments',
            'enquiry.leadVendorPayments.vendorRefunds',

        ])->find($rideId);

            if (!$ride) {
                return response()->json(['error' => 'Ride not found'], 404);
            }

            $lead = $ride->enquiry;
            $client = $lead->client ?? null;
            $representative = $lead->representative ?? null;
            $latestFollowup = $lead->leadFollowups->first();

            // Always get all rides for this lead
            $allRides = LeadRide::where('lead_id', $ride->lead_id)
                ->orderBy('from_date', 'asc')
                ->get();
            Log::info("Fetching all rides for status details", [
                'ride_id' => $rideId,
                'lead_id' => $ride->lead_id,
                'total_rides' => $allRides->count(),
                'latest_followup_date' => $latestFollowup ? $latestFollowup->created_at : 'no followup'
            ]);

            // Get service and extra service names
            $serviceNames = [];
            $extraServiceNames = [];
            $serviceExtraServices = [];

            Log::info("Getting service names", [
                'has_latest_followup' => $latestFollowup ? true : false,
                'followup_id' => $latestFollowup ? $latestFollowup->id : null,
                'service_ids' => $latestFollowup ? $latestFollowup->service_ids : null,
                'extra_service_ids' => $latestFollowup ? $latestFollowup->extra_service_ids : null,
                'lead_service_ids' => $lead ? $lead->service_ids : null
            ]);

            if ($latestFollowup) {
                if ($latestFollowup->service_ids) {
                    $serviceIds = is_array($latestFollowup->service_ids) ? $latestFollowup->service_ids : json_decode($latestFollowup->service_ids, true);
                    Log::info("Parsed service IDs from followup", ['service_ids' => $serviceIds]);
                    if ($serviceIds && is_array($serviceIds)) {
                        $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                        Log::info("Found service names from followup", ['service_names' => $serviceNames]);
                        // For each service, get related extra services
                        foreach ($serviceIds as $sid) {
                            $service = Service::with(['extraServices' => function ($query) {
                                $query->where('extra_services.status', 1)
                                    ->select('extra_services.id', 'extra_services.extra_service', 'extra_services.extra_service_amount', 'extra_services.status');
                            }])->find($sid);
                            $relatedExtraServices = [];
                            $mappedExtraServices = $service
                                ? $service->extraServices->map(function ($extraService) {
                                    return [
                                        'id' => $extraService->id,
                                        'name' => $extraService->extra_service,
                                        'amount' => $extraService->extra_service_amount,
                                    ];
                                })->values()->all()
                                : [];

                            // Fallback: get extra services from latestFollowup->extra_service_ids
                            if ($latestFollowup->extra_service_ids) {
                                $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
                                if ($extraServiceIds && is_array($extraServiceIds)) {
                                    $relatedExtraServices = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                                }
                            }

                            $serviceExtraServices[$sid] = [
                                'service_name' => $service ? $service->service : '',
                                'extra_services' => $relatedExtraServices,
                                'mapped_extra_services' => $mappedExtraServices
                            ];
                        }
                    }
                }

                if ($latestFollowup->extra_service_ids) {
                    $extraServiceIds = is_array($latestFollowup->extra_service_ids) ? $latestFollowup->extra_service_ids : json_decode($latestFollowup->extra_service_ids, true);
                    Log::info("Parsed extra service IDs from followup", ['extra_service_ids' => $extraServiceIds]);
                    if ($extraServiceIds && is_array($extraServiceIds)) {
                        $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                        Log::info("Found extra service names from followup", ['extra_service_names' => $extraServiceNames]);
                    }
                }
            }

            // If no services found from followup, try to get from the lead itself
            if (empty($serviceNames) && $lead && $lead->service_ids) {
                $leadServiceIds = is_array($lead->service_ids) ? $lead->service_ids : json_decode($lead->service_ids, true);
                Log::info("Parsed service IDs from lead", ['lead_service_ids' => $leadServiceIds]);
                if ($leadServiceIds && is_array($leadServiceIds)) {
                    $serviceNames = Service::whereIn('id', $leadServiceIds)->pluck('service')->toArray();
                    Log::info("Found service names from lead", ['service_names' => $serviceNames]);
                }
            }

            // Get payment history from followups that actually have audit trail entries
            // so we show only payment-related history. Load paymentAuditTrail ordered
            // by created_at (desc) so the first record is the latest audit.
            $paymentHistory = $lead->leadFollowups()
                ->whereNotNull('received_amount')
                ->where('received_amount', '>', 0)
                ->whereHas('paymentAuditTrail')
                ->with(['followedBy', 'paymentAuditTrail' => function ($q) {
                    $q->orderByDesc('created_at');
                }])
                ->orderByDesc('created_at')
                ->get()
                ->map(function ($followup) {
                    // latest audit record (paymentAuditTrail is ordered desc)
                    $latestAudit = null;
                    if ($followup->paymentAuditTrail && $followup->paymentAuditTrail->isNotEmpty()) {
                        $latestAudit = $followup->paymentAuditTrail->first();
                    }

                    // Determine payment method from latest audit if present
                    $paymentMethod = $latestAudit ? ($latestAudit->payment_method ?? '') : '';

                    // Determine status strictly from the latest payment audit record.
                    // Do not fall back to the followup status as audit is the source
                    // of truth for payment state.
                    $auditStatus = $latestAudit && isset($latestAudit->payment_status) ? $latestAudit->payment_status : null;

                    // Map audit/payment status to human readable text
                    $statusText = '';
                    switch ($auditStatus) {
                        case 1:
                            $statusText = 'Payment Approved';
                            break;
                        case 2:
                            $statusText = 'Payment Rejected';
                            break;
                        case 3:
                            $statusText = 'Full Payment Received';
                            break;
                        case 4:
                            $statusText = 'Partial Payment Received';
                            break;
                        default:
                            $statusText = 'Payment Pending';
                    }

                    return [
                        'id' => $followup->id,
                        'amount' => $followup->received_amount,
                        'total_amount' => $followup->total_amount,
                        'status' => $auditStatus,
                        'status_text' => $statusText,
                        'followup_note' => $followup->followup_note,
                        'file' => $followup->file,
                        'created_at' => $followup->created_at,
                        'created_by_name' => $followup->followedBy ? $followup->followedBy->name : null,
                        'created_by_email' => $followup->followedBy ? $followup->followedBy->email : null,
                        'payment_method' => $paymentMethod,
                        'audit_trail' => $latestAudit ? [
                            'payment_method' => $latestAudit->payment_method,
                            'paid_date' => $latestAudit->paid_date,
                            'narration' => $latestAudit->narration,
                            'payment_status' => $latestAudit->payment_status,
                            'paid_amount' => $latestAudit->paid_amount
                        ] : null,
                    ];
                });

            // Calculate payment amounts using same logic as PaymentReviewController
            $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
                (string) $lead->id
            );

            $totalAmount = $pricingSnapshot !== null
                ? (float) $pricingSnapshot->total_amount
                : 0.0;

            $totalReceived = 0;

            // Calculate received amount only from approved payments (audit trail status = 1)
            $followupIds = $lead->leadFollowups->pluck('id')->toArray();
            if (!empty($followupIds)) {
                $approvedPayments = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->get();

                $totalReceived = $approvedPayments->sum('paid_amount');
            }

            Log::info("Payment calculations using audit trail", [
                'latest_followup_total' => $latestFollowup ? $latestFollowup->total_amount : 'no followup',
                'calculated_total' => $totalAmount,
                'approved_received' => $totalReceived,
                'followup_ids' => $followupIds,
                'payment_history_count' => $paymentHistory->count()
            ]);

            $balanceAmount = max(0, $totalAmount - $totalReceived);
            Log::info('Service extra services', [
                'service_extra_services' => $serviceExtraServices,
            ]);
            // Attempt to fetch an existing refund for the lead's followups (if any)
            $refundData = null;
            try {
                // Collect all followup IDs for the lead to search broadly (refund might be tied to an older followup)
                $followupIds = $lead->leadFollowups->pluck('id')->toArray();

                $existingRefund = null;

                // Prefer refund attached to the latest followup if available
                if ($latestFollowup) {
                    $existingRefund = LeadRefund::where('lead_followup_id', $latestFollowup->id)->first();
                }

                // Fallback: find any refund for any followup of this lead (most recent)
                if (!$existingRefund && !empty($followupIds)) {
                    $existingRefund = LeadRefund::whereIn('lead_followup_id', $followupIds)
                        ->orderByDesc('created_at')
                        ->first();
                }

                if ($existingRefund) {
                    $refundData = [
                        'id' => $existingRefund->id,
                        'lead_followup_id' => $existingRefund->lead_followup_id,
                        'original_amount' => $existingRefund->original_amount,
                        'refund_amount' => $existingRefund->refund_amount,
                        'refund_type' => $existingRefund->refund_type,
                        'refund_date' => $existingRefund->refund_date,
                        'refund_proof' => $existingRefund->refund_proof,
                        'refund_reason' => $existingRefund->refund_reason,
                        'status' => $existingRefund->status,
                    ];
                }
            } catch (\Exception $e) {
                Log::warning('Error fetching existing refund for ride status', ['error' => $e->getMessage()]);
            }

            /*
|--------------------------------------------------------------------------
| Vendor refund / settlement data for this lead
|--------------------------------------------------------------------------
*/

$vendorRefundData = collect();

if ($lead) {

    $vendorRefundData =
        $lead->leadVendorPayments
            ->map(function ($payment) {

               $totalPaid =
    (float)
    $payment
        ->vendorPayments
        ->sum('paid_amount');


$totalRefunded =
    (float)
    $payment
        ->vendorRefunds
        ->sum('refund_amount');

        $savedAssessment = $payment->vendorRefunds
    ->filter(fn ($refund) => round((float) $refund->refund_amount, 2) == 0)
    ->sortByDesc('created_at')
    ->first();

$hasActualRefund = $payment->vendorRefunds
    ->contains(
        fn ($refund) => round((float) $refund->refund_amount, 2) > 0
    );

$assessmentFinalized = $savedAssessment
    && (
        (int) $savedAssessment->status === VendorRefund::STATUS_COMPLETED
        || $savedAssessment->completed_at !== null
    );

return [

    'id' =>
        $payment->id,

    'vendor_id' =>
        $payment->vendor_id,

    'vendor_name' =>
        optional(
            $payment->vendor
        )->name
        ?? 'Vendor',

        'assessment_exists' => $savedAssessment !== null
    && $payment->cancellation_amount !== null,

'assessment_reason' => $savedAssessment?->refund_reason ?? '',

        'assessment_finalized' => $assessmentFinalized,

        'can_edit_cancellation' => $savedAssessment !== null
            && !$hasActualRefund
            && !$assessmentFinalized,

'has_actual_refund' => $hasActualRefund,

    /*
    |--------------------------------------------------------------------------
    | Original vendor amount from voucher
    |--------------------------------------------------------------------------
    */

    'vendor_amount' =>
        (float)
        ($payment->total_vendor_service_amount ?? 0),

    /*
    |--------------------------------------------------------------------------
    | Actual money already paid to vendor
    |--------------------------------------------------------------------------
    */

    'total_paid' =>
        $totalPaid,

    /*
    |--------------------------------------------------------------------------
    | Existing actual refunds
    |--------------------------------------------------------------------------
    */

    'total_refunded' =>
        $totalRefunded,

    /*
    |--------------------------------------------------------------------------
    | Current cancellation liability
    |--------------------------------------------------------------------------
    */

    'cancellation_amount' =>
        $payment->cancellation_amount,

    /*
    |--------------------------------------------------------------------------
    | Final calculated payable
    |--------------------------------------------------------------------------
    */

    'adjusted_vendor_payable' =>
        $payment->adjusted_vendor_payable,

    /*
    |--------------------------------------------------------------------------
    | Money still expected back from vendor
    |--------------------------------------------------------------------------
    */

    'refund_due' =>
        $payment->available_refund,

    'refund_status' =>
        $payment->vendor_refund_status,
];
            })
            ->values();
}

            $response = [
                'ride' => [
                    'id' => $ride->id,
                    'lead_id' => $ride->lead_id,
                    'from_date' => $ride->from_date ? $ride->from_date->format('d-m-Y H:i') : null,
                    'to_date' => $ride->to_date ? $ride->to_date->format('d-m-Y H:i') : null,
                    'from_place' => $ride->from_place,
                    'to_place' => $ride->to_place,
                ],
                'client' => [
                    'name' => $client ? $client->name : 'N/A',
                    'company_name' => $client ? ($client->company_name ?: 'N/A') : 'N/A',
                    'gst_number' => $client ? ($client->gst_number ?: 'N/A') : 'N/A',
                    'email' => $client ? $client->email : 'N/A',
                    'contact_number' => $client ? $client->contact_number : 'N/A',
                    'alternate_number' => $client ? $client->alternate_number : 'N/A',
                    'country' => $client && $client->country ? $client->country->name : 'N/A',
                    'city' => $client && $client->city ? $client->city->name : 'N/A',
                    'address' => $client ? $client->address : 'N/A',
                ],
                'followup' => [
                    'status' => $latestFollowup ? $latestFollowup->status : 6,
                ],
                'service_names' => implode(', ', $serviceNames),
                'extra_service_names' => implode(', ', $extraServiceNames),
                'service_extra_services' => $serviceExtraServices,
                'total_amount' => $totalAmount,
                'received_amount' => $totalReceived, // Use total from approved audit trail payments
                'excess_amount' => max(0, $totalReceived - $totalAmount),
                'balance_amount' => $balanceAmount,
                'payment_history' => $paymentHistory,
                'all_rides' => $allRides->map(function ($r) {
                    // Handle both Eloquent models and already transformed arrays
                    if (is_array($r)) {
                        return $r; // Already transformed
                    } else {
                        return [
                            'id' => $r->id,
                            'from_date' => $r->from_date ? $r->from_date->format('d-m-Y H:i') : null,
                            'to_date' => $r->to_date ? $r->to_date->format('d-m-Y H:i') : null,
                            'from_place' => $r->from_place,
                            'to_place' => $r->to_place,
                        ];
                    }
                }),
                'status' => $latestFollowup ? $latestFollowup->status : 6,
                // Include latest followup id so front-end can reference the correct LeadFollowup record
                'followup_id' => $latestFollowup ? $latestFollowup->id : null,
                'refund' => $refundData,
                'vendor_refunds' => $vendorRefundData,
            ];

            return response()->json($response);
        } catch (\Exception $e) {
            Log::error("Error in getRideStatusDetails for ride {$rideId}: " . $e->getMessage());
            return response()->json(['error' => 'Internal server error'], 500);
        }
    }

    /**
     * Update ride status
     */
    public function updateRideStatus(Request $request, $rideId)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $role = auth()->user()?->userType?->user_type;

$allowedRoles = array_merge(
    UserType::ADMIN_ROLES,
    UserType::OPERATIONS_ROLES,
    UserType::OWNER_ROLES
);

if (!in_array($role, $allowedRoles, true)) {
    return response()->json([
        'success' => false,
        'message' => 'You are not authorized to update ride status.',
    ], 403);
}

        try {
            $request->validate([
                'status' => 'required|integer|in:2,5,7',
                'total_amount' => 'required|numeric|min:0'
            ]);

            $ride = LeadRide::with(['enquiry.leadFollowups' => function ($query) {
                $query->orderBy('created_at', 'desc');
            }, 'enquiry.client'])->find($rideId);

            if (!$ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }

            $latestFollowup = $ride->enquiry->leadFollowups->first();

            if (!$latestFollowup) {
                return response()->json(['success' => false, 'message' => 'No followup found'], 404);
            }

            // Completed rides are immutable.
            // Historical completion also blocks a later status change.
            $hasCompletedRide = LeadFollowup::query()
                ->where('lead_id', $ride->lead_id)
                ->where('status', LeadFollowup::STATUS_CONFIRMED)
                ->exists();

            if ($hasCompletedRide) {
                return response()->json([
                    'success' => false,
                    'message' => 'This ride is already completed. Its status cannot be changed.',
                ], 409);
            }

            $totalAmount = max(0, (float) $request->input('total_amount', 0));
            if ($totalAmount <= 0) {
                $totalAmount = SalesAmountCalculator::grossTotalForFollowup($latestFollowup);
            }

            // Helper function to parse IDs from various formats
            $parseIds = function ($ids) {
                if (empty($ids)) {
                    return [];
                }

                if (is_array($ids)) {
                    return $ids;
                }

                if (is_string($ids)) {
                    // Handle JSON strings
                    if (str_starts_with($ids, '[')) {
                        try {
                            $decoded = json_decode($ids, true);
                            if (json_last_error() === JSON_ERROR_NONE) {
                                return $decoded;
                            }
                        } catch (\Exception $e) {
                            Log::warning("Error decoding JSON for IDs: {$ids}", ['error' => $e->getMessage()]);
                        }
                    }

                    // Handle string representations like "[\"uuid1\",\"uuid2\"]"
                    $cleaned = trim($ids, '"[]');
                    if (!empty($cleaned)) {
                        return array_map('trim', explode(',', str_replace('"', '', $cleaned)));
                    }
                }

                return [];
            };

            // Get service IDs - prioritize from latest followup, then from enquiry
            $serviceIds = $parseIds($latestFollowup->service_ids ?? $ride->enquiry->service_ids ?? []);

            // Get extra service IDs - prioritize from latest followup, then from enquiry
            $extraServiceIds = $parseIds($latestFollowup->extra_service_ids ?? $ride->enquiry->extra_service_ids ?? []);

            // Ensure we have proper UUID arrays
            $serviceIds = array_values(array_unique(array_filter($serviceIds, function ($id) {
                return is_string($id) && Str::isUuid($id);
            })));

            $extraServiceIds = array_values(array_unique(array_filter($extraServiceIds, function ($id) {
                return is_string($id) && Str::isUuid($id);
            })));

            // Create new followup with the same services and extra services
            $newFollowup = LeadFollowup::create([
                'id' => Str::uuid(),
                'lead_id' => $ride->lead_id,
                'status' => $request->status,
                'followup_note' => [
                    2 => 'Ride has been cancelled.',
                    5 => 'Ride has been completed successfully.',
                    7 => 'Ride has been rescheduled.'
                ][$request->status],
                'next_followup_date' => now(),
                'followed_by' => auth()->id(),
                'total_amount' => $totalAmount,
                'received_amount' => $latestFollowup->received_amount,
                'service_ids' => !empty($serviceIds) ? json_encode($serviceIds) : null,
                'extra_service_ids' => !empty($extraServiceIds) ? json_encode($extraServiceIds) : null,
                // Preserve service breakdown and discounts so status changes don't wipe them
                'service_amount' => $latestFollowup->service_amount ?? null,
                'discount_amount' => $latestFollowup->discount_amount ?? null,
                'service_details' => $latestFollowup->service_details ?? null,
            ]);

            Log::info('Ride status updated with services', [
                'ride_id' => $rideId,
                'new_status' => $request->status,
                'service_ids' => $serviceIds,
                'extra_service_ids' => $extraServiceIds,
                'followup_id' => $newFollowup->id
            ]);

            // If ride is completed (status = 5), sync to Airpoints
            $airpointsResponse = null;
            if ($request->status == 5) {
                try {
                    Log::info('Ride completed - initiating Airpoints sync', [
                        'ride_id' => $rideId,
                        'total_amount' => $totalAmount
                    ]);

                    $airpointsService = app(AirpointsIntegrationService::class);
                    $airpointsResponse = $airpointsService->processCompletedRide($ride, $totalAmount);

                    if ($airpointsResponse['success']) {
                        Log::info('Ride successfully synced to Airpoints', [
                            'ride_id' => $rideId,
                            'points_awarded' => $airpointsResponse['points_awarded'] ?? 0,
                            'customer_id' => $airpointsResponse['customer_sync']['customer_id'] ?? null,
                            'product_id' => $airpointsResponse['product_sync']['product_id'] ?? null
                        ]);
                    } else {
                        Log::warning('Airpoints sync failed for completed ride', [
                            'ride_id' => $rideId,
                            'error' => $airpointsResponse['message'] ?? 'Unknown error'
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Airpoints sync exception', [
                        'ride_id' => $rideId,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);
                    // Don't fail the ride status update if Airpoints sync fails
                    $airpointsResponse = [
                        'success' => false,
                        'message' => 'Exception: ' . $e->getMessage()
                    ];
                }
            }

            // If status is completed (5), auto-generate invoice
            $invoiceData = null;
            if ($request->status == 5) {
                try {
                    $lead = $ride->enquiry;
                    $voucher = $lead ? $lead->vouchers()->first() : null;

                    if ($lead && $voucher) {
                        // Check if invoice already exists
                        $existingInvoice = \App\Models\Invoice::where('voucher_id', $voucher->id)->first();

                        if ($existingInvoice) {
                            // Completing a ride must never reopen, renumber or
                            // otherwise mutate an invoice that already exists.
                            Log::info('Existing invoice retained on ride completion', [
                                'ride_id' => $rideId,
                                'invoice_id' => $existingInvoice->invoice_id,
                                'invoice_status' => $existingInvoice->status,
                            ]);

                            $invoiceData = [
                                'invoice_id' => $existingInvoice->invoice_id,
                                'redirect_url' => route('admin.account.invoices') . '?status=1'
                            ];
                        } else {
                            // Generate new invoice (same logic as generateInvoice method)
                            $year = Carbon::now()->year;
                            $month = Carbon::now()->format('m');
                            $prefix = "INV-{$year}-{$month}-";

                            $lastInvoice = DB::table('invoices')
                                ->where('invoice_id', 'like', "{$prefix}%")
                                ->orderByRaw("CAST(RIGHT(invoice_id,4) AS INTEGER) DESC")
                                ->lockForUpdate()
                                ->first();

                            $newNumber = $lastInvoice ? intval(substr($lastInvoice->invoice_id, -4)) + 1 : 1;
                            $invoiceId = $prefix . str_pad($newNumber, 4, '0', STR_PAD_LEFT);

                            $companyName = optional($lead->client)->company_name ?: null;
                            $gstNumber = optional($lead->client)->gst_number ?: null;

                            // Create invoice directly with status = 1 (active, not finalized)
                            $invoice = \App\Models\Invoice::create([
                                'id' => Str::uuid(),
                                'invoice_id' => $invoiceId,
                                'voucher_id' => $voucher->id,
                                'company_name' => $companyName,
                                'gst_number' => $gstNumber,
                                'billing_address' => optional($lead->client)->address ?? null,
                                'status' => 1
                            ]);

                            app(ActivityAuditService::class)->record(
                                'invoice',
                                'generated',
                                $invoice,
                                [],
                                [
                                    'invoice_number' => $invoice->invoice_id,
                                    'amount' => null,
                                    'status' => $invoice->status,
                                ],
                                [
                                    'lead_id' => $lead->id,
                                    'client_id' => $lead->client_id,
                                    'voucher_id' => $voucher->id,
                                ]
                            );

                            $invoiceData = [
                                'invoice_id' => $invoice->invoice_id,
                                'redirect_url' => route('admin.account.invoices') . '?status=1'
                            ];

                            Log::info('Auto-generated invoice on ride completion (active state)', [
                                'ride_id' => $rideId,
                                'invoice_id' => $invoice->invoice_id,
                                'voucher_id' => $voucher->id
                            ]);
                        }
                    } else {
                        Log::warning('Could not auto-generate invoice: no lead or voucher found', [
                            'ride_id' => $rideId
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Auto-invoice generation failed (ride status still updated)', [
                        'ride_id' => $rideId,
                        'error' => $e->getMessage()
                    ]);
                    // Don't fail the status update if invoice generation fails
                }
            }

            $this->mirrorRideStatusToOperations(
                $ride,
                (int) $request->status,
                (string) $rideId
            );

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'data' => [
                    'old_status' => $latestFollowup->status,
                    'new_status' => $request->status,
                    'followup_id' => $newFollowup->id,
                    'airpoints_sync' => $airpointsResponse,
                    'invoice' => $invoiceData
                ]
            ]);
        } catch (\Exception $e) {
            Log::error("Error updating ride status for ride {$rideId}", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['success' => false, 'message' => 'Error updating status'], 500);
        }
    }

  
    private function mirrorRideStatusToOperations(
        LeadRide $ride,
        int $status,
        string $rideId
    ): void {
        // Ride Completed
        if ($status === \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED) {
            $lead = $ride->enquiry;

            if (!$lead) {
                Log::warning('Completed ride has no associated lead', [
                    'ride_id' => $rideId,
                ]);

                return;
            }

            // 1. Preserve the existing post-ride review workflow.
            try {
                app(\App\Services\Review\ReviewWorkflowService::class)
                    ->startForCompletedRide($lead);
            } catch (\Throwable $e) {
                Log::error('Post-ride review start failed', [
                    'ride_id' => $rideId,
                    'lead_id' => $lead->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // 2. Automatically create Vendor Bill Collection follow-ups.
            // A review failure must not prevent vendor bill creation.
            try {
                $actor = auth()->user();

                if (!$actor) {
                    Log::warning(
                        'Vendor bill automation skipped: no authenticated actor',
                        ['ride_id' => $rideId]
                    );
                } else {
                    $created = app(
                        \App\Services\Operations\VendorBillFollowupService::class
                    )->createForCompletedRide($ride, $actor);

                    Log::info('Vendor bill follow-up automation finished', [
                        'ride_id' => $rideId,
                        'lead_id' => $lead->id,
                        'cases_created' => $created,
                    ]);
                }
            } catch (\Throwable $e) {
                // Do not reverse Ride Completed because a secondary task failed.
                Log::error('Vendor bill follow-up creation failed', [
                    'ride_id' => $rideId,
                    'lead_id' => $lead->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        // Ride Rescheduled
        if ($status === \App\Models\LeadFollowup::STATUS_RESCHEDULED) {
            $this->openRideOperationCase(
                $ride,
                'reschedule',
                $rideId
            );

            return;
        }

        // Ride Cancelled
        if ($status === \App\Models\LeadFollowup::STATUS_CANCELLED) {
            $this->openRideOperationCase(
                $ride,
                'cancelled',
                $rideId
            );
        }
    }

    private function openRideOperationCase(
        LeadRide $ride,
        string $type,
        string $rideId
    ): void {
        try {
            $lead = $ride->enquiry;

            if (!$lead) {
                return;
            }

            app(\App\Services\Operations\OperationCaseService::class)
                ->open($lead, $type, [
                    'source' => 'existing_ride_status',
                    'ride_id' => $rideId,
                ], auth()->id());
        } catch (\Throwable $e) {
            Log::error('Ride Operations mirror failed', [
                'ride_id' => $rideId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Update ride dates
     */
    public function updateRideDates(Request $request, $rideId)
    {
        try {
            Log::info("updateRideDates called", [
                'ride_id' => $rideId,
                'request_data' => $request->all(),
                'headers' => $request->headers->all()
            ]);

            $ride = LeadRide::find($rideId);

            if (!$ride) {
                Log::error("Ride not found for update dates: {$rideId}");
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }

            $noDate = $request->boolean('no_date');
            $multipleTrips = $request->boolean('multiple_trips');

            Log::info("Processing update request", [
                'no_date' => $noDate,
                'multiple_trips' => $multipleTrips,
                'has_trip_dates' => $request->has('trip_dates')
            ]);

            if ($multipleTrips && $request->has('trip_dates')) {
                // Handle multiple trips update
                $tripDates = $request->input('trip_dates');
                Log::info("Updating multiple trips", ['trip_dates' => $tripDates]);

                foreach ($tripDates as $tripData) {
                    $tripRide = LeadRide::find($tripData['trip_id']);
                    if ($tripRide) {
                        if ((string) $tripRide->lead_id !== (string) $ride->lead_id) {
                            return response()->json([
                                'success' => false,
                                'message' => "Trip {$tripData['trip_id']} does not belong to this lead",
                            ], 422);
                        }

                        $updateData = [];

                        if ($noDate) {
                            $updateData['from_date'] = null;
                            $updateData['to_date'] = null;
                        } else {
                            if (!empty($tripData['from_date'])) {
                                try {
                                    $updateData['from_date'] = Carbon::parse($tripData['from_date']);
                                } catch (\Exception $e) {
                                    Log::error("Error parsing from_date: {$tripData['from_date']}", ['error' => $e->getMessage()]);
                                    return response()->json(['success' => false, 'message' => 'Invalid from_date format'], 400);
                                }
                            }
                            if (!empty($tripData['to_date'])) {
                                try {
                                    $updateData['to_date'] = Carbon::parse($tripData['to_date']);
                                } catch (\Exception $e) {
                                    Log::error("Error parsing to_date: {$tripData['to_date']}", ['error' => $e->getMessage()]);
                                    return response()->json(['success' => false, 'message' => 'Invalid to_date format'], 400);
                                }
                            }

                            $fromDateForValidation = $updateData['from_date']
                                ?? ($tripRide->from_date ? Carbon::parse($tripRide->from_date) : null);
                            $toDateForValidation = $updateData['to_date']
                                ?? ($tripRide->to_date ? Carbon::parse($tripRide->to_date) : null);

                            if (
                                $fromDateForValidation
                                && $toDateForValidation
                                && $toDateForValidation->lt($fromDateForValidation)
                            ) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'Trip to_date cannot be before from_date',
                                ], 422);
                            }
                        }

                        $result = $tripRide->update($updateData);
                    } else {
                        Log::error("Trip not found: {$tripData['trip_id']}");
                        return response()->json(['success' => false, 'message' => "Trip {$tripData['trip_id']} not found"], 404);
                    }
                }

                return response()->json(['success' => true, 'message' => 'All trip dates updated successfully']);
            } else {
                // Handle single trip update
                $updateData = [];

                if ($noDate) {
                    $updateData['from_date'] = null;
                    $updateData['to_date'] = null;
                } else {
                    if ($request->has('from_date') && !empty($request->from_date)) {
                        try {
                            $updateData['from_date'] = Carbon::parse($request->from_date);
                        } catch (\Exception $e) {
                            return response()->json(['success' => false, 'message' => 'Invalid from_date format'], 400);
                        }
                    }
                    if ($request->has('to_date') && !empty($request->to_date)) {
                        try {
                            $updateData['to_date'] = Carbon::parse($request->to_date);
                        } catch (\Exception $e) {
                            Log::error("Error parsing single to_date: {$request->to_date}", ['error' => $e->getMessage()]);
                            return response()->json(['success' => false, 'message' => 'Invalid to_date format'], 400);
                        }
                    }

                    $fromDateForValidation = $updateData['from_date']
                        ?? ($ride->from_date ? Carbon::parse($ride->from_date) : null);
                    $toDateForValidation = $updateData['to_date']
                        ?? ($ride->to_date ? Carbon::parse($ride->to_date) : null);

                    if (
                        $fromDateForValidation
                        && $toDateForValidation
                        && $toDateForValidation->lt($fromDateForValidation)
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'to_date cannot be before from_date',
                        ], 422);
                    }

                    Log::info("Setting new dates for ride {$rideId}", $updateData);
                }

                if (empty($updateData)) {
                    Log::warning("No update data provided for ride {$rideId}");
                    return response()->json(['success' => false, 'message' => 'No valid date data provided'], 400);
                }

                $result = $ride->update($updateData);
                return response()->json(['success' => true, 'message' => 'Dates updated successfully']);
            }
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error updating dates: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Generate invoice for completed rides
     */
    public function generateInvoice(Request $request, $rideId)
    {
        try {
            $ride = LeadRide::with(['enquiry.client', 'enquiry.vouchers'])->find($rideId);

            if (!$ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }

            $lead = $ride->enquiry;
            if (!$lead) {
                return response()->json(['success' => false, 'message' => 'Associated lead not found'], 404);
            }

            // Try to find a voucher for this lead. Prefer the first one (most code paths expect a voucher)
            $voucher = $lead->vouchers()->first();
            if (!$voucher) {
                return response()->json(['success' => false, 'message' => 'No voucher found for this ride/lead'], 400);
            }

            // If an invoice already exists for this voucher, return it (no duplicate creation)
            $existingInvoice = \App\Models\Invoice::where('voucher_id', $voucher->id)->first();
            if ($existingInvoice) {
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice already exists',
                    'invoice_id' => $existingInvoice->invoice_id,
                    'redirect_url' => route('admin.account.invoices') . '?open_invoice=' . $voucher->id
                ]);
            }

            // Create a fresh invoice (generate invoice id matching InvoiceController format INV-YYYY-MM-####)
            $year = Carbon::now()->year;
            $month = Carbon::now()->format('m');
            DB::beginTransaction();
            try {
                $lastInvoice = DB::table('invoices')
                    ->where('invoice_id', 'like', "INV-{$year}-%")
                    ->orderByRaw("CAST(RIGHT(invoice_id,4) AS INTEGER) DESC")
                    ->lockForUpdate()
                    ->first();

                if ($lastInvoice) {
                    $lastNumber = intval(substr($lastInvoice->invoice_id, -4));
                    $newNumber = $lastNumber + 1;
                } else {
                    $newNumber = 1;
                }

                // Use year+month prefix now (INV-YYYY-MM-####)
                $invoiceId = "INV-{$year}-{$month}-" . str_pad($newNumber, 4, '0', STR_PAD_LEFT);

                // Use optional() helper to avoid trying to read properties on null
                $companyName = optional($lead->client)->company_name ?: null;
                $gstNumber = optional($lead->client)->gst_number ?: null;

                if (!$lead->client) {
                    Log::warning("generateInvoice: Lead {$lead->id} has no client. Using fallback company name and billing address.", ['lead_id' => $lead->id, 'voucher_id' => $voucher->id ?? null]);
                }

                $invoice = \App\Models\Invoice::create([
                    'id' => Str::uuid(),
                    'invoice_id' => $invoiceId,
                    'voucher_id' => $voucher->id,
                    'company_name' => $companyName,
                    'gst_number' => $gstNumber,
                    'billing_address' => optional($lead->client)->address ?? null,
                    'status' => 1
                ]);

                app(ActivityAuditService::class)->record(
                    'invoice',
                    'generated',
                    $invoice,
                    [],
                    [
                        'invoice_number' => $invoice->invoice_id,
                        'amount' => null,
                        'status' => $invoice->status,
                    ],
                    [
                        'lead_id' => $lead->id,
                        'client_id' => $lead->client_id,
                        'voucher_id' => $voucher->id,
                    ]
                );

                DB::commit();
            } catch (\Exception $ex) {
                DB::rollBack();
                throw $ex;
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'invoice_id' => $invoice->invoice_id,
                'redirect_url' => route('admin.account.invoices') . '?open_invoice=' . $voucher->id
            ]);
        } catch (\Exception $e) {
            Log::error("Error generating invoice: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error generating invoice'], 500);
        }
    }

    /**
     * Generate refund note for canceled rides
     */
    public function generateRefundNote(Request $request, $rideId)
    {
        try {
            $ride = LeadRide::with([
                'enquiry.client',
                'enquiry.leadFollowups' => function ($query) {
                    $query->where('status', 2)->orderByDesc('created_at');
                }
            ])->find($rideId);

            if (!$ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }

            $lead = $ride->enquiry;
            $latestFollowup = $lead->leadFollowups->first();

            if (!$latestFollowup || $latestFollowup->status != 2) {
                return response()->json(['success' => false, 'message' => 'Ride is not cancelled'], 400);
            }

            // Redirect to refund notes module with the ride ID
            $refundUrl = route('admin.refunds.index') . '?ride_id=' . $rideId;

            return response()->json([
                'success' => true,
                'message' => 'Redirecting to refund notes',
                'redirect_url' => $refundUrl
            ]);
        } catch (\Exception $e) {
            Log::error("Error generating refund note: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error processing refund note'], 500);
        }
    }
    // public function sendRefundEmail(Request $request, $rideId)
    //     {
    //         try {
    //             // ── 1. Load LeadRide — note: relationship is enquiry(), NOT lead() ──
    //             $ride = \App\Models\LeadRide::with([
    //                 'enquiry.client',
    //                 'enquiry.leadFollowups.refunds',
    //                 'enquiry.leadVendorPayments.vendor',
    //                 'serviceAddress',
    //             ])->findOrFail($rideId);

    //             $lead   = $ride->enquiry;          // Lead model
    //             $client = $lead->client;           // Client model

    //             // ── 2. Get the latest LeadRefund via Lead → LeadFollowup → LeadRefund ─
    //             // LeadRefund belongs to LeadFollowup via lead_followup_id
    //             // LeadFollowup belongs to Lead via lead_id
    //             $refund = \App\Models\LeadRefund::whereHas('leadFollowup', function ($q) use ($lead) {
    //                     $q->where('lead_id', $lead->id);
    //                 })
    //                 ->latest()
    //                 ->first();

    //             if (!$refund) {
    //                 return response()->json([
    //                     'success' => false,
    //                     'message' => 'No refund record found for this ride.',
    //                 ], 404);
    //             }

    //             // ── 3. Resolve the refund proof file on disk ────────────────────────
    //             $proofFilePath = null;
    //             if (!empty($refund->refund_proof)) {
    //                 $candidate = storage_path('app/public/' . ltrim($refund->refund_proof, '/'));
    //                 if (file_exists($candidate)) {
    //                     $proofFilePath = $candidate;
    //                 } else {
    //                     Log::warning('sendRefundEmail: proof file not found on disk', [
    //                         'ride_id' => $rideId,
    //                         'path'    => $candidate,
    //                     ]);
    //                 }
    //             }

    //             // ── 4. Get service name from the ride's LeadFollowup service_ids ────
    //             $serviceName = 'Service';
    //             try {
    //                 $latestFollowup = $lead->leadFollowups()->orderBy('created_at', 'desc')->first();
    //                 if ($latestFollowup && !empty($latestFollowup->service_ids)) {
    //                     $serviceIds = is_array($latestFollowup->service_ids)
    //                         ? $latestFollowup->service_ids
    //                         : json_decode($latestFollowup->service_ids, true);

    //                     if (!empty($serviceIds)) {
    //                         $firstService = \App\Models\Service::find($serviceIds[0]);
    //                         if ($firstService) {
    //                             $serviceName = $firstService->service ?? $firstService->service_name ?? 'Service';
    //                         }
    //                     }
    //                 }
    //             } catch (\Throwable $e) {
    //                 Log::warning('sendRefundEmail: could not resolve service name', ['error' => $e->getMessage()]);
    //             }

    //             // ── 5. Get service date from the ride segment ────────────────────────
    //             $serviceDate = 'N/A';
    //             try {
    //                 if (!empty($ride->from_date)) {
    //                     $serviceDate = Carbon::parse($ride->from_date)->format('jS F, Y');
    //                 }
    //             } catch (\Throwable $e) {
    //                 $serviceDate = $ride->from_date ?? 'N/A';
    //             }

    //             // ── 6. Get vendor name + email from LeadVendorPayment ───────────────
    //             $vendorName  = 'N/A';
    //             $vendorEmail = null;
    //             try {
    //                 $vendorPayment = $lead->leadVendorPayments()->with('vendor')->latest()->first();
    //                 if ($vendorPayment && $vendorPayment->vendor) {
    //                     $vendorName  = $vendorPayment->vendor->name  ?? 'N/A';
    //                     $vendorEmail = $vendorPayment->vendor->email ?? null;
    //                 }
    //             } catch (\Throwable $e) {
    //                 Log::warning('sendRefundEmail: could not load vendor', ['error' => $e->getMessage()]);
    //             }

    //             // ── 7. Format refund date for display ───────────────────────────────
    //             $refundDateFormatted = 'N/A';
    //             try {
    //                 if (!empty($refund->refund_date)) {
    //                     $refundDateFormatted = Carbon::parse($refund->refund_date)->format('jS F, Y');
    //                 }
    //             } catch (\Throwable $e) {
    //                 $refundDateFormatted = $refund->refund_date ?? 'N/A';
    //             }

    //             // ── 8. Build $data arrays for the two email templates ───────────────

    //             // Customer email: "Your refund has been processed"
    //             $customerData = [
    //                 'client_name'   => $client->name        ?? 'Customer',
    //                 'service'       => $serviceName,
    //                 'service_date'  => $serviceDate,
    //                 'refund_amount' => $refund->refund_amount,
    //                 'refund_type'   => $refund->refund_type  ?? 'N/A',
    //                 'refund_date'   => $refundDateFormatted,
    //                 'refund_reason' => $refund->refund_reason ?? '',
    //             ];

    //             // Vendor email: "Payment has been made to your account"
    //             $vendorData = [
    //                 'vendor_name'           => $vendorName,
    //                 'client_name'           => $client->name ?? 'Customer',
    //                 'service'               => $serviceName,
    //                 'service_date'          => $serviceDate,
    //                 'vendor_payment_amount' => $refund->refund_amount, // vendor sees same refund amount
    //                 'refund_type'           => $refund->refund_type    ?? 'N/A',
    //                 'refund_date'           => $refundDateFormatted,
    //                 'refund_reason'         => $refund->refund_reason  ?? '',
    //             ];

    //             $errors = [];

    //             // ── 9. Send email to customer ───────────────────────────────────────
    //             $customerEmail = $client->email ?? null;
    //             if (!empty($customerEmail) && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
    //                 try {
    //                     Mail::to($customerEmail)->send(new \App\Mail\RefundMail(
    //                         'emails.refund-customer',
    //                         'Refund Processed for Your Booking – ' . $serviceName,
    //                         $customerData,
    //                         $proofFilePath
    //                     ));
    //                     Log::info('Refund customer email sent', [
    //                         'ride_id' => $rideId,
    //                         'to'      => $customerEmail,
    //                     ]);
    //                 } catch (\Exception $e) {
    //                     Log::error('sendRefundEmail: customer mail failed', ['error' => $e->getMessage()]);
    //                     $errors[] = 'Customer email failed: ' . $e->getMessage();
    //                 }
    //             } else {
    //                 Log::warning('sendRefundEmail: missing or invalid customer email', ['email' => $customerEmail]);
    //                 $errors[] = 'Customer email is missing or invalid.';
    //             }

    //             // ── 10. Send email to vendor ────────────────────────────────────────
    //             if (!empty($vendorEmail) && filter_var($vendorEmail, FILTER_VALIDATE_EMAIL)) {
    //                 try {
    //                     Mail::to($vendorEmail)->send(new \App\Mail\RefundMail(
    //                         'emails.refund-vendor',
    //                         'Payment Notification – ' . ($client->name ?? 'Customer') . ' – ' . $serviceName,
    //                         $vendorData,
    //                         $proofFilePath
    //                     ));
    //                     Log::info('Refund vendor email sent', [
    //                         'ride_id' => $rideId,
    //                         'to'      => $vendorEmail,
    //                     ]);
    //                 } catch (\Exception $e) {
    //                     Log::error('sendRefundEmail: vendor mail failed', ['error' => $e->getMessage()]);
    //                     $errors[] = 'Vendor email failed: ' . $e->getMessage();
    //                 }
    //             } else {
    //                 // Vendor email missing is a soft warning — don't block the whole request
    //                 Log::warning('sendRefundEmail: vendor email missing or invalid', [
    //                     'vendor' => $vendorName,
    //                     'email'  => $vendorEmail,
    //                 ]);
    //                 // Not added to $errors — we still consider overall success if customer email went through
    //             }

    //             // ── 11. Return response ─────────────────────────────────────────────
    //             if (!empty($errors)) {
    //                 return response()->json([
    //                     'success' => false,
    //                     'message' => implode(' | ', $errors),
    //                 ], 422);
    //             }

    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'Refund confirmation emails sent successfully.',
    //             ]);

    //         } catch (\Exception $e) {
    //             Log::error('sendRefundEmail: unexpected error', [
    //                 'ride_id' => $rideId,
    //                 'error'   => $e->getMessage(),
    //                 'trace'   => $e->getTraceAsString(),
    //             ]);

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Error sending refund emails: ' . $e->getMessage(),
    //             ], 500);
    //         }
    // }
    //    public function sendRefundEmail(Request $request, $rideId)
    // {
    //     try {
    //         // ── 1. Load ride ─────────────────────────────────────────────────────
    //         $ride = \App\Models\LeadRide::with([
    //             'enquiry.client',
    //             'enquiry.leadFollowups',
    //             'enquiry.leadVendorPayments.vendor',
    //             'enquiry.leadVendorPayments.paymentDetails.service',
    //             'serviceAddress',
    //         ])->findOrFail($rideId);

    //         $lead   = $ride->enquiry;
    //         $client = $lead->client;

    //         Log::info('sendRefundEmail: started', ['ride_id' => $rideId, 'lead_id' => $lead->id]);

    //         // ── 2. Get latest refund ─────────────────────────────────────────────
    //         $refund = \App\Models\LeadRefund::whereHas('leadFollowup', function ($q) use ($lead) {
    //                 $q->where('lead_id', $lead->id);
    //             })
    //             ->latest()
    //             ->first();

    //         if (!$refund) {
    //             return response()->json(['success' => false, 'message' => 'No refund record found.'], 404);
    //         }

    //         Log::info('sendRefundEmail: refund found', [
    //             'refund_id' => $refund->id,
    //             'amount'    => $refund->refund_amount,
    //             'proof'     => $refund->refund_proof,
    //         ]);

    //         // ── 3. Build data fields ─────────────────────────────────────────────
    //         $firstVendorPayment = $lead->leadVendorPayments->first();
    //         $firstDetail        = $firstVendorPayment ? $firstVendorPayment->paymentDetails->first() : null;
    //         $serviceObj         = $firstDetail ? ($firstDetail->service ?? null) : null;
    //         $serviceName        = $serviceObj->service ?? ($serviceObj->service_name ?? 'N/A');

    //         $productName = 'N/A';
    //         if ($serviceObj && isset($serviceObj->products) && $serviceObj->products->first()) {
    //             $productName = $serviceObj->products->first()->product ?? 'N/A';
    //         }

    //         $pickup_date = 'N/A';
    //         $pickup_time = 'N/A';
    //         if ($ride && !empty($ride->from_date)) {
    //             try {
    //                 $cd          = Carbon::parse($ride->from_date);
    //                 $pickup_date = $cd->format('jS F, Y');
    //                 $pickup_time = !empty($ride->is_tba) ? 'TBA' : $cd->format('h:i A');
    //             } catch (\Throwable $ex) {
    //                 $pickup_date = is_string($ride->from_date) ? date('jS F, Y', strtotime($ride->from_date)) : 'N/A';
    //                 $pickup_time = is_string($ride->from_date) ? date('h:i A', strtotime($ride->from_date)) : 'N/A';
    //             }
    //         }

    //         $refundAmountFormatted = number_format($refund->refund_amount ?? 0, 2);
    //         $refundDateFormatted   = 'N/A';
    //         try {
    //             if (!empty($refund->refund_date)) {
    //                 $refundDateFormatted = Carbon::parse($refund->refund_date)->format('jS F, Y');
    //             }
    //         } catch (\Throwable $e) {}

    //         $vendorName = $firstVendorPayment && $firstVendorPayment->vendor
    //             ? ($firstVendorPayment->vendor->name ?? 'Vendor')
    //             : 'Vendor';

    //         // ── 4. Payment amounts ───────────────────────────────────────────────
    //         $paidAmount    = floatval($refund->refund_amount ?? 0);
    //         $totalAmount   = floatval(
    //             optional($firstVendorPayment)->total_amount
    //             ?? optional($firstVendorPayment)->vendor_payment_amount
    //             ?? $paidAmount
    //         );
    //         $pendingAmount = max(0, $totalAmount - $paidAmount);
    //         $balanceAmount = $pendingAmount;

    //         // ── 5. Sanitize helper ───────────────────────────────────────────────
    //         $sanitize = function ($arr) {
    //             return array_map(function ($v) {
    //                 if (is_null($v))                    return '';
    //                 if (is_array($v) || is_object($v))  return json_encode($v);
    //                 return (string) $v;
    //             }, $arr);
    //         };

    //         // ── 6. WhatsApp templates & data arrays ──────────────────────────────

    //         // CUSTOMER — refund_cust_notify_v2 (5 variables, Document header)
    //         $customerWaTemplate = 'refund_cust_notify_v2';
    //         $customerWaData = $sanitize([
    //             $client->name ?? 'Customer',   // {{1}} Customer Name
    //             $serviceName,                   // {{2}} Service Name
    //             $pickup_date,                   // {{3}} Service Date
    //             $refundAmountFormatted,         // {{4}} Refund Amount
    //             $refundDateFormatted,           // {{5}} Refund Date
    //         ]);

    //         // VENDOR — refund_vendor_notify_v2 (9 variables, Document header)
    //         $vendorWaTemplate = 'refund_vendor_notify_v2';
    //         $vendorWaData = $sanitize([
    //             $vendorName,                          // {{1}} Vendor Name
    //             $client->name ?? 'Customer',          // {{2}} Customer Name
    //             $serviceName,                         // {{3}} Service Name
    //             $pickup_date,                         // {{4}} Service Date
    //             number_format($paidAmount, 2),        // {{5}} Amount Paid
    //             number_format($pendingAmount, 2),     // {{6}} Pending
    //             number_format($balanceAmount, 2),     // {{7}} Balance
    //             $refundDateFormatted,                 // {{8}} Payment Date
    //             $refund->refund_type ?? 'N/A',        // {{9}} Payment Mode
    //         ]);

    //         // ── 7. Resolve WhatsApp file (refund proof — image or PDF) ───────────
    //         $waFileUrl     = null;
    //         $proofFilePath = null; // email attachment (local path)

    //         if (!empty($refund->refund_proof)) {
    //             $relative  = ltrim($refund->refund_proof, '/');
    //             $fullPath  = storage_path('app/public/' . $relative);
    //             $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

    //             if (file_exists($fullPath)) {
    //                 // Email attachment — always use local path
    //                 $proofFilePath = $fullPath;
    //                 Log::info('sendRefundEmail: proof file found for email', ['path' => $fullPath]);

    //                 // WhatsApp — use public URL (Document header accepts PDF + image)
    //                 $waFileUrl = rtrim(config('app.url'), '/') . '/storage/' . $relative;
    //                 Log::info('sendRefundEmail: proof file URL for WhatsApp', [
    //                     'url' => $waFileUrl,
    //                     'ext' => $extension,
    //                 ]);
    //             } else {
    //                 Log::warning('sendRefundEmail: proof file NOT found on disk', [
    //                     'path' => $fullPath,
    //                     'note' => 'File may only exist locally — upload on server to test WhatsApp',
    //                 ]);
    //             }
    //         } else {
    //             Log::warning('sendRefundEmail: no refund proof uploaded', ['refund_id' => $refund->id]);
    //         }

    //         $waType       = 2; // Document header
    //         $skipWhatsApp = empty($waFileUrl);

    //         if ($skipWhatsApp) {
    //             Log::warning('sendRefundEmail: WhatsApp skipped — no proof file available', [
    //                 'ride_id' => $rideId,
    //             ]);
    //         }

    //         // ── 8. WhatsApp numbers ──────────────────────────────────────────────
    //         $customerWhatsApp = !empty($client->alternate_number)
    //             ? $client->alternate_number
    //             : $client->contact_number;

    //         $vendorPhone = null;
    //         if ($firstVendorPayment && $firstVendorPayment->vendor) {
    //             $v           = $firstVendorPayment->vendor;
    //             $vendorPhone = $v->whatsapp_number ?? $v->alternate_number ?? $v->contact_number ?? $v->phone ?? null;
    //         }

    //         // ── 9. Email data arrays ─────────────────────────────────────────────
    //         $customerEmailData = [
    //             'client_name'   => $client->name          ?? 'Customer',
    //             'service'       => $serviceName,
    //             'service_date'  => $pickup_date,
    //             'refund_amount' => floatval($refund->refund_amount ?? 0),
    //             'refund_type'   => $refund->refund_type   ?? 'N/A',
    //             'refund_date'   => $refundDateFormatted,
    //             'refund_reason' => $refund->refund_reason ?? '',
    //         ];

    //         $vendorData = [
    //             'vendor_name'    => $vendorName,
    //             'client_name'    => $client->name          ?? 'Customer',
    //             'service'        => $serviceName,
    //             'service_date'   => $pickup_date,
    //             'paid_amount'    => $paidAmount,
    //             'pending_amount' => $pendingAmount,
    //             'balance_amount' => $balanceAmount,
    //             'payment_date'   => $refundDateFormatted,
    //             'payment_mode'   => $refund->refund_type   ?? 'N/A',
    //             'refund_reason'  => $refund->refund_reason ?? '',
    //         ];

    //         // ── 10. Notification masters ─────────────────────────────────────────
    //         $notificationMasters = \App\Models\NotificationMaster::where('status', 1)->get();
    //         Log::info('sendRefundEmail: notification masters', ['count' => $notificationMasters->count()]);

    //         $errors = [];

    //         // ════════════════════════════════════════════════════════════════════
    //         // CUSTOMER — Email
    //         // ════════════════════════════════════════════════════════════════════
    //         $customerEmail = $client->email ?? null;
    //         if (!empty($customerEmail) && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
    //             try {
    //                 Mail::to($customerEmail)->send(new RefundMail(
    //                     'emails.refund-customer',
    //                     'Refund Processed for Your Booking – ' . $serviceName,
    //                     $customerEmailData,
    //                     $proofFilePath
    //                 ));
    //                 Log::info('sendRefundEmail: customer email sent', ['to' => $customerEmail]);
    //             } catch (\Exception $e) {
    //                 Log::error('sendRefundEmail: customer email failed', ['error' => $e->getMessage()]);
    //                 $errors[] = 'Customer email failed: ' . $e->getMessage();
    //             }
    //         } else {
    //             Log::warning('sendRefundEmail: customer email missing/invalid', ['email' => $customerEmail]);
    //             $errors[] = 'Customer email is missing or invalid.';
    //         }

    //         // ════════════════════════════════════════════════════════════════════
    //         // CUSTOMER — WhatsApp (refund_cust_notify_v2 — 5 variables)
    //         // ════════════════════════════════════════════════════════════════════
    //         if ($skipWhatsApp) {
    //             Log::warning('sendRefundEmail: skipping customer WhatsApp — no proof file');
    //         } elseif (empty($customerWhatsApp)) {
    //             Log::warning('sendRefundEmail: customer WhatsApp number missing');
    //         } else {
    //             Log::info('sendRefundEmail: sending customer WhatsApp', [
    //                 'template' => $customerWaTemplate,
    //                 'number'   => $customerWhatsApp,
    //                 'type'     => $waType,
    //                 'file'     => $waFileUrl,
    //                 'data'     => $customerWaData,
    //             ]);
    //             try {
    //                 $smc      = new SendMessageController();
    //                 $waResult = $smc->sendWhatsAppMessage($waType, $customerWaTemplate, $customerWaData, $customerWhatsApp, $waFileUrl);
    //                 Log::info('sendRefundEmail: customer WhatsApp response', [
    //                     'result'  => $waResult['result']  ?? null,
    //                     'message' => $waResult['message'] ?? null,
    //                     'id'      => $waResult['id']      ?? null,
    //                     'raw'     => $waResult,
    //                 ]);
    //                 if (isset($waResult['result']) && $waResult['result'] == false) {
    //                     Log::error('sendRefundEmail: customer WhatsApp FAILED', [
    //                         'reason'  => $waResult['message'] ?? 'unknown',
    //                         'number'  => $customerWhatsApp,
    //                         'file'    => $waFileUrl,
    //                         'payload' => $customerWaData,
    //                     ]);
    //                 }
    //             } catch (\Exception $e) {
    //                 Log::error('sendRefundEmail: customer WhatsApp exception', ['error' => $e->getMessage()]);
    //             }
    //         }

    //         // ════════════════════════════════════════════════════════════════════
    //         // VENDOR — Email
    //         // ════════════════════════════════════════════════════════════════════
    //         $vendorEmail = $firstVendorPayment && $firstVendorPayment->vendor
    //             ? ($firstVendorPayment->vendor->email ?? null)
    //             : null;

    //         if (!empty($vendorEmail) && filter_var($vendorEmail, FILTER_VALIDATE_EMAIL)) {
    //             try {
    //                 Mail::to($vendorEmail)->send(new RefundMail(
    //                     'emails.refund-vendor',
    //                     'Payment Processed – ' . ($client->name ?? 'Customer') . ' – ' . $serviceName,
    //                     $vendorData,
    //                     $proofFilePath
    //                 ));
    //                 Log::info('sendRefundEmail: vendor email sent', ['to' => $vendorEmail]);
    //             } catch (\Exception $e) {
    //                 Log::error('sendRefundEmail: vendor email failed', ['error' => $e->getMessage()]);
    //             }
    //         } else {
    //             Log::warning('sendRefundEmail: vendor email missing/invalid', [
    //                 'vendor' => $vendorName,
    //                 'email'  => $vendorEmail,
    //             ]);
    //         }

    //         // ════════════════════════════════════════════════════════════════════
    //         // VENDOR — WhatsApp (refund_vendor_notify_v2 — 9 variables)
    //         // ════════════════════════════════════════════════════════════════════
    //         if ($skipWhatsApp) {
    //             Log::warning('sendRefundEmail: skipping vendor WhatsApp — no proof file');
    //         } elseif (empty($vendorPhone)) {
    //             Log::warning('sendRefundEmail: vendor WhatsApp number missing', ['vendor' => $vendorName]);
    //         } else {
    //             Log::info('sendRefundEmail: sending vendor WhatsApp', [
    //                 'template' => $vendorWaTemplate,
    //                 'number'   => $vendorPhone,
    //                 'type'     => $waType,
    //                 'file'     => $waFileUrl,
    //                 'data'     => $vendorWaData,
    //             ]);
    //             try {
    //                 $smc            = new SendMessageController();
    //                 $vendorWaResult = $smc->sendWhatsAppMessage($waType, $vendorWaTemplate, $vendorWaData, $vendorPhone, $waFileUrl);
    //                 Log::info('sendRefundEmail: vendor WhatsApp response', [
    //                     'result'  => $vendorWaResult['result']  ?? null,
    //                     'message' => $vendorWaResult['message'] ?? null,
    //                     'id'      => $vendorWaResult['id']      ?? null,
    //                     'raw'     => $vendorWaResult,
    //                 ]);
    //                 if (isset($vendorWaResult['result']) && $vendorWaResult['result'] == false) {
    //                     Log::error('sendRefundEmail: vendor WhatsApp FAILED', [
    //                         'reason'  => $vendorWaResult['message'] ?? 'unknown',
    //                         'number'  => $vendorPhone,
    //                         'file'    => $waFileUrl,
    //                         'payload' => $vendorWaData,
    //                     ]);
    //                 }
    //             } catch (\Exception $e) {
    //                 Log::error('sendRefundEmail: vendor WhatsApp exception', ['error' => $e->getMessage()]);
    //             }
    //         }

    //         // ════════════════════════════════════════════════════════════════════
    //         // NOTIFICATION MASTER — Email + WhatsApp
    //         // ════════════════════════════════════════════════════════════════════
    //         foreach ($notificationMasters as $nm) {

    //             // NM uses customer template (5 variables)
    //             $nmWaData = $sanitize([
    //                 $client->name ?? 'Customer',   // {{1}}
    //                 $serviceName,                   // {{2}}
    //                 $pickup_date,                   // {{3}}
    //                 $refundAmountFormatted,         // {{4}}
    //                 $refundDateFormatted,           // {{5}}
    //             ]);

    //             // Email
    //             $nmEmail = $nm->email_id ?? null;
    //             if (!empty($nmEmail) && filter_var($nmEmail, FILTER_VALIDATE_EMAIL)) {
    //                 try {
    //                     Mail::to($nmEmail)->send(new RefundMail(
    //                         'emails.refund-customer',
    //                         'Refund Notification – ' . $serviceName . ' – ' . ($client->name ?? 'Customer'),
    //                         $customerEmailData,
    //                         $proofFilePath
    //                     ));
    //                     Log::info('sendRefundEmail: NM email sent', ['to' => $nmEmail, 'nm_id' => $nm->id]);
    //                 } catch (\Exception $e) {
    //                     Log::error('sendRefundEmail: NM email failed', [
    //                         'nm_id' => $nm->id,
    //                         'error' => $e->getMessage(),
    //                     ]);
    //                 }
    //             }

    //             // WhatsApp
    //             $nmPhone = !empty($nm->contact_country_code)
    //                 ? $nm->contact_country_code . '-' . $nm->mobile_number
    //                 : $nm->mobile_number;

    //             if ($skipWhatsApp) {
    //                 Log::warning('sendRefundEmail: skipping NM WhatsApp — no proof file', ['nm_id' => $nm->id]);
    //             } elseif (empty($nm->mobile_number)) {
    //                 Log::warning('sendRefundEmail: NM phone missing', ['nm_id' => $nm->id]);
    //             } else {
    //                 Log::info('sendRefundEmail: sending NM WhatsApp', [
    //                     'nm_id'    => $nm->id,
    //                     'template' => $customerWaTemplate,
    //                     'number'   => $nmPhone,
    //                     'file'     => $waFileUrl,
    //                     'data'     => $nmWaData,
    //                 ]);
    //                 try {
    //                     $smc        = new SendMessageController();
    //                     $nmWaResult = $smc->sendWhatsAppMessage($waType, $customerWaTemplate, $nmWaData, $nmPhone, $waFileUrl);
    //                     Log::info('sendRefundEmail: NM WhatsApp response', [
    //                         'nm_id'   => $nm->id,
    //                         'result'  => $nmWaResult['result']  ?? null,
    //                         'message' => $nmWaResult['message'] ?? null,
    //                         'raw'     => $nmWaResult,
    //                     ]);
    //                     if (isset($nmWaResult['result']) && $nmWaResult['result'] == false) {
    //                         Log::error('sendRefundEmail: NM WhatsApp FAILED', [
    //                             'nm_id'   => $nm->id,
    //                             'reason'  => $nmWaResult['message'] ?? 'unknown',
    //                             'number'  => $nmPhone,
    //                             'payload' => $nmWaData,
    //                         ]);
    //                     }
    //                 } catch (\Exception $e) {
    //                     Log::error('sendRefundEmail: NM WhatsApp exception', [
    //                         'nm_id' => $nm->id,
    //                         'error' => $e->getMessage(),
    //                     ]);
    //                 }
    //             }
    //         }

    //         // ── 11. Return ────────────────────────────────────────────────────────
    //         if (!empty($errors)) {
    //             return response()->json(['success' => false, 'message' => implode(' | ', $errors)], 422);
    //         }

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Refund notifications sent via email and WhatsApp.',
    //         ]);

    //     } catch (\Exception $e) {
    //         Log::error('sendRefundEmail: unexpected error', [
    //             'ride_id' => $rideId,
    //             'error'   => $e->getMessage(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Error: ' . $e->getMessage(),
    //         ], 500);
    //     }
    // }

public function sendRefundEmail(
    Request $request,
    $rideId,
    ?string $transactionId = null
)
{
    try {
        $ride = \App\Models\LeadRide::with([
            'enquiry.client',
            'enquiry.leadFollowups',
            'enquiry.leadVendorPayments.vendor',
            'enquiry.leadVendorPayments.paymentDetails.service',
            'serviceAddress',
        ])->findOrFail($rideId);

        $lead = $ride->enquiry;
        $client = $lead?->client;
        if (!$lead || !$client) {
            return response()->json(['success' => false, 'message' => 'Refund lead or customer not found.'], 404);
        }

        $refund = \App\Models\LeadRefund::whereHas('leadFollowup', function ($query) use ($lead) {
            $query->where('lead_id', $lead->id);
        })->latest()->first();

        $paymentTransaction = null;

if ($transactionId !== null) {
    $paymentTransaction =
        \App\Models\CustomerRefundTransaction::query()
            ->whereKey($transactionId)
            ->whereNull('reversed_at')
            ->first();

    $settlement = $paymentTransaction
        ? \App\Models\CustomerRefundSettlement::query()
            ->whereKey($paymentTransaction->settlement_id)
            ->where('lead_id', $lead->id)
            ->first()
        : null;

    if (!$settlement) {
        return response()->json([
            'success' => false,
            'message' => 'Refund payment transaction not found for this booking.',
        ], 404);
    }

    $refund = \App\Models\LeadRefund::query()
        ->whereKey($settlement->lead_refund_id)
        ->whereHas('leadFollowup', function ($query) use ($lead) {
            $query->where('lead_id', $lead->id);
        })
        ->first();
}

        if (!$refund) {
            return response()->json(['success' => false, 'message' => 'No refund record found.'], 404);
        }

        // A two-step refund notification must be linked
            // to an actual recorded installment.
            if (
                $transactionId === null
                && \Illuminate\Support\Facades\Schema::hasTable(
                    'customer_refund_settlements'
                )
                && \App\Models\CustomerRefundSettlement::query()
                    ->where('lead_id', $lead->id)
                    ->exists()
            ) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This booking uses the two-step customer refund workflow. ' .
                        'Refund notifications must reference a recorded payment transaction.',
                ], 409);
            }

        Log::info('sendRefundEmail: started', [
            'ride_id' => $rideId, 'lead_id' => $lead->id, 'refund_id' => $refund->id,
        ]);

        $firstPayment = $lead->leadVendorPayments->first();
        $firstDetail = $firstPayment?->paymentDetails?->first();
        $service = $firstDetail?->service;
        $serviceName = $service?->service ?? $service?->service_name ?? 'N/A';

        $serviceDate = 'N/A';
        if ($ride->from_date) {
            try {
                $serviceDate = Carbon::parse($ride->from_date)->format('jS F, Y');
            } catch (\Throwable $e) {
                Log::warning('Refund service date could not be formatted', ['ride_id' => $rideId]);
            }
        }
        $refundDate = 'N/A';

        $effectiveRefundDate = $paymentTransaction
            ? $paymentTransaction->refund_date
            : $refund->refund_date;

        if ($effectiveRefundDate) {
            try {
                $refundDate = Carbon::parse($effectiveRefundDate)
                    ->format('jS F, Y');
            } catch (\Throwable $e) {
                Log::warning('Refund payment date could not be formatted', ['refund_id' => $refund->id]);
            }
        }

        // Retain the existing legacy refund amount contract. The two-step workflow
        // must eventually supply a transaction-specific amount for installment messages.
        $refundAmount = $paymentTransaction
            ? (float) $paymentTransaction->amount
            : (float) ($refund->refund_amount ?? 0);

        $effectiveRefundType = $paymentTransaction
            ? $paymentTransaction->refund_type
            : $refund->refund_type;

        $effectiveProof = $paymentTransaction
            ? $paymentTransaction->refund_proof
            : $refund->refund_proof;
        $body = array_map('strval', [
            $client->name ?? 'Customer', $serviceName, $serviceDate,
            number_format($refundAmount, 2), $refundDate,
        ]);

        $proofPath = null;
        $proofUrl = null;
        $isImage = false;
        if ($effectiveProof) {
    $relative = ltrim((string) $effectiveProof, '/');
            $candidate = storage_path('app/public/' . $relative);
            if (is_file($candidate)) {
                $proofPath = $candidate;
                $proofUrl = rtrim((string) config('app.url'), '/') . '/storage/' . $relative;
                $isImage = in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)),
                    ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
            } else {
                Log::warning('Refund proof not found on disk', ['refund_id' => $refund->id]);
            }
        }
        $template = $isImage ? 'refund_cust_notify_v2_img' : 'refund_cust_notify_v2';

        $customerNumber = $client->whatsapp_number
            ?: ($client->alternate_number ?: $client->contact_number);
        if ($customerNumber) {
            try {
                $customerNumber = WhatsAppPhoneNumber::e164(
                    $customerNumber,
                    $client->whatsapp_country_code ?: $client->contact_country_code ?: null
                );
            } catch (\InvalidArgumentException $e) {
                Log::warning('Refund customer WhatsApp number invalid', [
                    'refund_id' => $refund->id, 'error' => $e->getMessage(),
                ]);
                $customerNumber = null;
            }
        }

        $vendorEmails = $lead->leadVendorPayments
            ->map(fn ($payment) => $payment->vendor?->email)->filter()->values()->all();
        $vendorPhones = $lead->leadVendorPayments->flatMap(function ($payment) {
            $vendor = $payment->vendor;
            return $vendor ? [
                $vendor->whatsapp_number, $vendor->alternate_number,
                $vendor->contact_number, $vendor->phone,
            ] : [];
        })->filter()->values()->all();

        $masters = \App\Models\NotificationMaster::activeInternalRecipients(
            array_merge([$client->email ?? null], $vendorEmails),
            array_merge([
                $customerNumber, $client->contact_number ?? null,
                $client->alternate_number ?? null,
            ], $vendorPhones)
        );
        $ccEmails = $masters->pluck('email_id')
            ->map(fn ($email) => trim((string) $email))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique(fn ($email) => strtolower($email))->values()->all();

        // Keep delivery reporting separate from the legacy refund-queue status.
        $emailErrors = [];
        $deliveryErrors = [];
        $channels = ['customer_email' => 'skipped', 'customer_whatsapp' => 'skipped'];
        $customerEmail = $client->email ?? null;
        if (NotificationRecipientGuard::overlaps([$customerEmail], [], $vendorEmails, [])) {
            $emailErrors[] = 'Customer email matches a vendor contact.';
            Log::warning('Refund email blocked: vendor/customer contact conflict', ['refund_id' => $refund->id]);
        } elseif ($customerEmail && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                $mail = Mail::to($customerEmail);
                if ($ccEmails) $mail->cc($ccEmails);
                $mail->send(new \App\Mail\RefundMail(
                    'emails.refund-customer',
                    'Refund Processed for Your Booking – ' . $serviceName,
                    [
                        'client_name' => $client->name ?? 'Customer',
                        'service' => $serviceName,
                        'service_date' => $serviceDate,
                        'refund_amount' => $refundAmount,
                        'refund_type' => $effectiveRefundType ?? 'N/A',
                        'refund_date' => $refundDate,
                        'refund_reason' => $refund->refund_reason ?? '',
                    ],
                    $proofPath
                ));
                $channels['customer_email'] = 'accepted';
                Log::info('Refund customer email accepted by mail transport', ['refund_id' => $refund->id]);
            } catch (\Throwable $e) {
                $emailErrors[] = 'Customer email sending failed.';
                Log::error('Refund customer email failed', ['refund_id' => $refund->id, 'error' => $e->getMessage()]);
            }
        } else {
            $emailErrors[] = 'Customer email is missing or invalid.';
            Log::warning('Refund customer email missing/invalid', ['refund_id' => $refund->id]);
        }

        $sender = new SendMessageController();
        if (NotificationRecipientGuard::overlaps([], [$customerNumber], [], $vendorPhones)) {
            $deliveryErrors[] = 'Customer WhatsApp number matches a vendor contact.';
            Log::warning('Refund customer WhatsApp blocked: contact conflict', ['refund_id' => $refund->id]);
        } elseif (!$customerNumber) {
            $deliveryErrors[] = 'Customer WhatsApp number is missing or invalid.';
            Log::warning('Refund customer WhatsApp missing/invalid', ['refund_id' => $refund->id]);
        } else {
            try {
                $result = $sender->sendWhatsCrmRefundMessage(
                $customerNumber,
                $body,
                $proofUrl,
                $effectiveProof,
                $template
            );
                if (!is_array($result) || ($result['success'] ?? false) !== true) {
                    $deliveryErrors[] = 'Customer WhatsApp provider rejected the message.';
                    Log::error('Refund customer WhatsApp failed', [
                        'refund_id' => $refund->id,
                        'provider_error' => is_array($result) ? ($result['message'] ?? $result['error'] ?? null) : 'Unexpected response',
                    ]);
                } else {
                    $channels['customer_whatsapp'] = 'accepted';
                    Log::info('Refund customer WhatsApp accepted by provider', ['refund_id' => $refund->id]);
                }
            } catch (\Throwable $e) {
                $deliveryErrors[] = 'Customer WhatsApp sending failed.';
                Log::error('Refund customer WhatsApp exception', ['refund_id' => $refund->id, 'error' => $e->getMessage()]);
            }
        }

        // Internal recipient failures must not prevent other recipients being processed.
        foreach ($masters as $nm) {
            $number = null;
            if ($nm->mobile_number) {
                try {
                    $number = WhatsAppPhoneNumber::e164(
                        $nm->mobile_number, $nm->contact_country_code ?: null
                    );
                } catch (\InvalidArgumentException $e) {
                    Log::warning('Refund internal recipient WhatsApp number invalid', [
                        'refund_id' => $refund->id, 'notification_master_id' => $nm->id,
                    ]);
                }
            }
            if (!$number) continue;

            try {
               $result = $sender->sendWhatsCrmRefundMessage(
                $number,
                $body,
                $proofUrl,
                $effectiveProof,
                $template
            );
                if (!is_array($result) || ($result['success'] ?? false) !== true) {
                    Log::error('Refund internal WhatsApp failed', [
                        'refund_id' => $refund->id,
                        'notification_master_id' => $nm->id,
                        'provider_error' => is_array($result) ? ($result['message'] ?? $result['error'] ?? null) : 'Unexpected response',
                    ]);
                } else {
                    Log::info('Refund internal WhatsApp accepted by provider', [
                        'refund_id' => $refund->id, 'notification_master_id' => $nm->id,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Refund internal WhatsApp exception', [
                    'refund_id' => $refund->id,
                    'notification_master_id' => $nm->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

       // Preserve the existing legacy notification transition.
        // A notification must not reopen a completed refund.
        // Two-step refunds are controlled by their payment ledger.
       if (!$emailErrors) {
    try {
        DB::transaction(function () use ($lead, $refund) {
            // Same lock used by the refund assessment.
            Lead::whereKey($lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $isTwoStep = Schema::hasTable(
                'customer_refund_settlements'
            ) && \App\Models\CustomerRefundSettlement::query()
                ->where('lead_refund_id', $refund->id)
                ->exists();

            if (!$isTwoStep) {
                // Prevent a stale notification from resetting
                // a completed refund to status 1.
                LeadRefund::query()
                    ->whereKey($refund->id)
                    ->whereNotIn('status', [1, 2])
                    ->update([
                        'status' => 1,
                        'updated_at' => now(),
                    ]);
            }
        }, 3);
    } catch (\Throwable $e) {
        Log::warning('Refund notified status update failed', [
            'refund_id' => $refund->id,
            'error' => $e->getMessage(),
        ]);
    }
}

        $errors = array_merge($emailErrors, $deliveryErrors);
        return response()->json([
            'success' => !$errors,
            'message' => $errors
                ? 'Refund saved. Some notifications were not accepted. Review the delivery logs.'
                : 'Refund notification requests accepted by email transport and WhatsApp provider.',
            'channels' => $channels,
            'errors' => $errors,
        ], $errors ? 207 : 200);
    } catch (\Throwable $e) {
        Log::error('sendRefundEmail: unexpected error', [
            'ride_id' => $rideId, 'error' => $e->getMessage(),
        ]);
        return response()->json([
            'success' => false,
            'message' => 'Unable to send refund notifications.',
        ], 500);
    }
}


    /**
     * Save refund information from ride status page
     * This method creates or updates a refund with status = 2 (completed)
     * Only accounts can submit refunds from ride status
     */
    public function saveRefundFromRideStatus(Request $request, $rideId)
{
    if (!auth()->user()) {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized',
        ], 401);
    }

    $refundProofPath = null;

    try {
        Log::info('saveRefundFromRideStatus called', [
            'rideId' => $rideId,
            'followup_id_from_request' => $request->input('followup_id'),
            'user_id' => auth()->id(),
            'request_data' => $request->except(['refund_proof', '_token']),
        ]);

        // Keep existing role permissions unchanged.
        $currentRole = auth()->user()?->authorizationRole();

        $isAdmin = in_array(
            $currentRole,
            UserType::ADMIN_ROLES ?? []
        );

        $isAccounts = in_array(
            $currentRole,
            UserType::ACCOUNTS_ROLES ?? []
        );

        $isOperations = in_array(
            $currentRole,
            UserType::OPERATIONS_ROLES ?? []
        );

        if (!($isAccounts || $isAdmin || $isOperations)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Only Accounts, Operations or Admin can submit refunds',
            ], 403);
        }

        // Existing validation rules.
        $rules = [
            'followup_id' => 'required|string',
            'original_amount' => 'required|numeric|min:0',
            'refund_amount' => 'required|numeric|min:0|lte:original_amount',
            'refund_reason' => 'nullable|string',
        ];

        $messages = [
            'followup_id.required' => 'Required refund information is missing.',
            'original_amount.required' => 'Original amount is required.',
            'refund_amount.required' => 'Refund amount is required.',
            'refund_amount.lte' => 'Refund amount cannot be greater than the original amount.',
        ];

        // Accounts requirements remain unchanged.
        if ($isAccounts) {
            $rules['refund_type'] = 'required|string';
            $rules['refund_date'] = 'required|date';
            $rules['refund_proof'] =
                'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048';

            $messages['refund_type.required'] =
                'Please select a refund method.';

            $messages['refund_date.required'] =
                'Please provide the refund date.';

            $messages['refund_proof.mimes'] =
                'Refund proof must be a PDF or image (JPG, JPEG, PNG).';

            $messages['refund_proof.max'] =
                'Refund proof must be smaller than 2 MB.';
        } else {
            // Existing Operations/Admin rules.
            $rules['refund_type'] = 'nullable|string';
            $rules['refund_date'] = 'nullable|date';
            $rules['refund_proof'] =
                'sometimes|file|mimes:pdf,jpg,jpeg,png|max:2048';

            $messages['refund_proof.mimes'] =
                'Refund proof must be a PDF or image (JPG, JPEG, PNG).';

            $messages['refund_proof.max'] =
                'Refund proof must be smaller than 2 MB.';
        }

        $validator = \Illuminate\Support\Facades\Validator::make(
            $request->all(),
            $rules,
            $messages
        );

        if ($validator->fails()) {
            Log::warning('Refund validation failed from ride status', [
                'errors' => $validator->errors()->toArray(),
                'followup_id' => $request->input('followup_id'),
            ]);

            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $followup = LeadFollowup::find(
            $request->input('followup_id')
        );

        if (!$followup) {
            Log::error('Followup not found for refund from ride status', [
                'followup_id' => $request->input('followup_id'),
                'rideId' => $rideId,
                'available_followups' => LeadFollowup::where(
                    'id',
                    'like',
                    '%' . substr($request->input('followup_id'), 0, 8) . '%'
                )->pluck('id')->toArray(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Followup not found. The followup ID provided (' .
                    $request->input('followup_id') .
                    ') does not exist in the database.',
            ], 404);
        }

        // Existing cancellation requirement.
        if ((int) $followup->status !== 2) {
            return response()->json([
                'success' => false,
                'message' => 'Ride must be cancelled to create refund',
            ], 400);
        }

        // Early guard: avoid unnecessary proof upload.
        if (
            Schema::hasTable('customer_refund_settlements')
            && \App\Models\CustomerRefundSettlement::query()
                ->where('lead_id', $followup->lead_id)
                ->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' =>
                    'This refund is managed by the two-step customer refund workflow and cannot be changed here.',
            ], 409);
        }

        // Early completed-refund guard.
        $completedRefund = LeadRefund::query()
            ->where('lead_followup_id', $followup->id)
            ->where('status', 2)
            ->exists();

        if ($completedRefund) {
            return response()->json([
                'success' => false,
                'message' =>
                    'This customer refund is already completed. Please view the existing refund details.',
            ], 409);
        }

        // Existing optional proof upload.
        if ($request->hasFile('refund_proof')) {
            try {
                $file = $request->file('refund_proof');

                $fileName = SafeUploadName::make(
                    $file,
                    'refund'
                );

                $refundProofPath = $file->storeAs(
                    'refunds',
                    $fileName,
                    'public'
                );

                if (!$refundProofPath) {
                    throw new \RuntimeException(
                        'Refund proof could not be stored.'
                    );
                }
            } catch (\Exception $e) {
                Log::error(
                    'Error uploading refund proof from ride status',
                    [
                        'error' => $e->getMessage(),
                        'followup_id' => $followup->id,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' =>
                        'Error uploading refund proof: ' .
                        $e->getMessage(),
                ], 500);
            }
        }

        // IMPORTANT:
        // Use the SAME lead lock as CustomerRefundTwoStepController.
        $result = DB::transaction(function () use (
            $request,
            $followup,
            $refundProofPath
        ) {
            Lead::query()
                ->whereKey($followup->lead_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Recheck existing cancellation condition under lock.
            $lockedFollowup = LeadFollowup::query()
                ->whereKey($followup->id)
                ->firstOrFail();

            if ((int) $lockedFollowup->status !== 2) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'Ride must be cancelled to create refund',
                ], 400);
            }

            // Recheck settlement AFTER obtaining the lock.
            if (
                Schema::hasTable('customer_refund_settlements')
                && \App\Models\CustomerRefundSettlement::query()
                    ->where('lead_id', $followup->lead_id)
                    ->exists()
            ) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This refund is managed by the two-step customer refund workflow and cannot be changed here.',
                ], 409);
            }

            // Lock the existing refund before changing it.
            $existingRefund = LeadRefund::query()
                ->where('lead_followup_id', $followup->id)
                ->lockForUpdate()
                ->first();

            // Also protect completed sibling records.
            $hasCompletedRefund = LeadRefund::query()
                ->where('lead_followup_id', $followup->id)
                ->where('status', 2)
                ->exists();

            if ($hasCompletedRefund) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This customer refund is already completed. You can view the saved refund details, but it cannot be reopened from this form.',
                ], 409);
            }

            // Shared financial guard (under the lead lock), same rules as the
            // Refund Queue: never above current effective approved cash.
            $guardError = app(\App\Services\Rides\LegacyCustomerRefundGuard::class)->saveError(
                (string) $followup->lead_id,
                $existingRefund,
                $request->original_amount,
                $request->refund_amount
            );
            if ($guardError) {
                return response()->json([
                    'success' => false,
                    'message' => $guardError,
                    'errors' => ['refund_amount' => [$guardError]],
                ], 422);
            }

            // Preserve the existing legacy payload.
            $payload = [
                'original_amount' => $request->original_amount,
                'refund_amount' => $request->refund_amount,
                'refund_type' => $request->refund_type,
                'refund_date' => $request->refund_date,
                'refund_reason' => $request->refund_reason,
                'status' => 0,
            ];

            if ($refundProofPath) {
                $payload['refund_proof'] = $refundProofPath;
            }

            if ($existingRefund) {
                $existingRefund->update(
                    $payload + ['updated_at' => now()]
                );

                Log::info('Refund updated from ride status', [
                    'refund_id' => $existingRefund->id,
                ]);

                return [
                    'refund' => $existingRefund,
                    'message' => 'Refund updated successfully',
                ];
            }

            // Existing refund creation.
            $refund = LeadRefund::create([
                'id' => (string) Str::uuid(),
                'lead_followup_id' => $followup->id,
            ] + $payload);

            Log::info('Refund created from ride status', [
                'refund_id' => $refund->id,
            ]);

            return [
                'refund' => $refund,
                'message' => 'Refund created successfully',
            ];
        }, 3);

        // A rejected save must not leave its new upload behind.
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            if ($refundProofPath) {
                try {
    $deleted = Storage::disk('public')->delete($refundProofPath);

    if (!$deleted) {
        Log::warning('Ride refund proof cleanup returned false', [
            'ride_id' => $rideId,
            'proof_path' => $refundProofPath,
        ]);
    }
} catch (\Throwable $cleanupException) {
    Log::warning('Ride refund proof cleanup exception', [
        'ride_id' => $rideId,
        'proof_path' => $refundProofPath,
        'error' => $cleanupException->getMessage(),
    ]);
}

                $refundProofPath = null;
            }

            return $result;
        }

        // The refund database write has committed.
        $refund = $result['refund'];

        // Do not delete a successfully saved proof later.
        $refundProofPath = null;

        // Keep existing Operations integration.
        $this->mirrorRefundToOperations(
            $followup,
            (string) $rideId,
            $refund
        );

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'refund_id' => $refund->id,
        ]);

    } catch (\Exception $e) {
        // Delete only the new proof from this failed request.
       if ($refundProofPath) {
    try {
        $deleted = Storage::disk('public')->delete($refundProofPath);

        if (!$deleted) {
            Log::warning('Ride refund exception proof cleanup returned false', [
                'ride_id' => $rideId,
                'proof_path' => $refundProofPath,
            ]);
        }
    } catch (\Throwable $cleanupException) {
        Log::warning('Ride refund exception proof cleanup failed', [
            'ride_id' => $rideId,
            'proof_path' => $refundProofPath,
            'error' => $cleanupException->getMessage(),
        ]);
    }
}

        Log::error('Error processing refund from ride status', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
            'request' => $request->except(['refund_proof', '_token']),
        ]);

        return response()->json([
            'success' => false,
            'message' =>
                'Error processing refund: ' . $e->getMessage(),
        ], 500);
    }
}

  private function mirrorRefundToOperations(
    LeadFollowup $followup,
    string $rideId,
    LeadRefund $refund
): void {
    try {
        DB::transaction(function () use ($followup, $rideId, $refund) {

            // Use the same lead-level lock as the two-step
            // assessment and payment workflows.
            $lead = Lead::query()
                ->whereKey($followup->lead_id)
                ->lockForUpdate()
                ->first();

            if (!$lead) {
                return;
            }

            // Legacy refunds without a two-step settlement
            // must retain their existing Operations workflow.
            if (Schema::hasTable('customer_refund_settlements')) {

                $settlement = \App\Models\CustomerRefundSettlement::query()
                    ->where('lead_id', $lead->id)
                    ->lockForUpdate()
                    ->first();

                if ($settlement) {
                    $snapshot = app(
                        \App\Services\Rides\CustomerRefundWorkflowService::class
                    )->snapshot(
                        $settlement->fresh('transactions')
                    );

                    // A completed two-step refund must never
                    // create a new pending Operations case.
                    if ((float) $snapshot['remaining'] <= 0) {
                        Log::info(
                            'Skipping Operations refund case: settlement complete',
                            [
                                'lead_id' => $lead->id,
                                'ride_id' => $rideId,
                                'refund_id' => $refund->id,
                                'settlement_id' => $settlement->id,
                            ]
                        );

                        return;
                    }
                }
            }

            // Preserve the existing legacy case-opening behavior
            // for standalone and outstanding refunds.
            app(\App\Services\Operations\OperationCaseService::class)
                ->open(
                    $lead,
                    'refund',
                    [
                        'source' => 'existing_refund_flow',
                        'ride_id' => $rideId,
                        'refund_id' => $refund->id,
                    ],
                    auth()->id()
                );

        }, 3);

    } catch (\Throwable $e) {
        Log::error('Refund Operations mirror failed', [
            'ride_id' => $rideId,
            'refund_id' => $refund->id ?? null,
            'error' => $e->getMessage(),
        ]);
    }
}

public function saveVendorRefundFromRideStatus(
    Request $request,
    $rideId
) {
    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    $request->validate([
        'stage' =>
            'nullable|in:cancellation,refund',

        'lead_vendor_payment_id' =>
            'required|uuid',

        'cancellation_amount' =>
            'required|numeric|min:0',

        'refund_amount' =>
            'required|numeric|min:0',

        'refund_date' =>
            'nullable|date',

        'refund_type' =>
            'nullable|string|max:100',

        'refund_reason' =>
            'required|string|max:2000',

        'refund_proof' =>
            'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
    ]);

    // Calls without a stage are retained for the legacy single-submit form.
    $stage = $request->input('stage', 'legacy');


    try {

        $response = DB::transaction(
            function () use (
                $request,
                $rideId,
                $stage
            ) {
                // Use the voucher-save lock order before examining vendor liabilities.
                $rideLeadId = LeadRide::findOrFail($rideId)->lead_id;
                if ($rideLeadId) {
                    Lead::whereKey($rideLeadId)->lockForUpdate()->first();
                }

                /*
                |--------------------------------------------------------------------------
                | Lock ride
                |--------------------------------------------------------------------------
                */

                $ride =
                    LeadRide::query()
                        ->lockForUpdate()
                        ->findOrFail(
                            $rideId
                        );


                /*
                |--------------------------------------------------------------------------
                | Resolve lead
                |--------------------------------------------------------------------------
                */

                $lead =
                    $ride->enquiry
                    ??
                    $ride->lead
                    ??
                    null;


                if (!$lead) {

                    throw ValidationException::withMessages([
                        'lead' =>
                            'Lead could not be identified for this ride.',
                    ]);
                }

                $latestFollowupStatus = LeadFollowup::query()
                    ->where('lead_id', $lead->id)
                    ->latest('created_at')
                    ->value('status');

                if ((int) $latestFollowupStatus !== LeadFollowup::STATUS_CANCELLED) {
                    throw ValidationException::withMessages([
                        'ride' => 'Ride must be cancelled before recording a vendor cancellation or refund.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Lock correct vendor-payment record
                |--------------------------------------------------------------------------
                |
                | Vendor payment must belong to the same Lead.
                |
                */

                $leadVendorPayment =
                    LeadVendorPayment::query()
                        ->where(
                            'id',
                            $request->lead_vendor_payment_id
                        )
                        ->where(
                            'lead_id',
                            $lead->id
                        )
                        ->first();


                if (!$leadVendorPayment) {

                    throw ValidationException::withMessages([
                        'lead_vendor_payment_id' =>
                            'Selected vendor does not belong to this lead.',
                    ]);
                }

                $leadVendorPayment = $leadVendorPayment->lockForFinancialWrite();
                if ($leadVendorPayment->hasDuplicateParentVendor()) {
                    return response()->json([
                        'success' => false,
                        'code' => 'DUPLICATE_VENDOR_LIABILITY',
                        'message' => 'Financial Review Required. Vendor settlement is blocked until Accounts reconciles duplicate rows for this vendor on the voucher.',
                    ], 423);
                }

                $savedCancellation = VendorRefund::query()
                    ->where('lead_vendor_payment_id', $leadVendorPayment->id)
                    ->where('refund_amount', 0)
                    ->latest('created_at')
                    ->lockForUpdate()
                    ->first();

                // The original single-submit form has no stage value. Preserve its
                // update-in-place behavior when it is reconfirming an existing refund.
                if ($stage === 'legacy' && !$savedCancellation) {
                    $savedCancellation = VendorRefund::query()
                        ->where('lead_vendor_payment_id', $leadVendorPayment->id)
                        ->latest('created_at')
                        ->lockForUpdate()
                        ->first();
                }

                if ($stage === 'refund' && !$savedCancellation) {
                    throw ValidationException::withMessages([
                        'stage' => 'Save the vendor cancellation before recording a refund receipt.',
                    ]);
                }

                if ($stage === 'cancellation' && VendorRefund::query()
                    ->where('lead_vendor_payment_id', $leadVendorPayment->id)
                    ->where('refund_amount', '>', 0)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'stage' => 'Cancellation cannot be edited because a vendor refund payment has already been recorded.',
                    ]);
                }

               if ($stage === 'cancellation' && $savedCancellation && (
                (int) $savedCancellation->status === VendorRefund::STATUS_COMPLETED
                || $savedCancellation->completed_at !== null
            )) {
                    throw ValidationException::withMessages([
                        'stage' => 'Cancellation cannot be edited because this vendor refund assessment is finalized.',
                    ]);
                }

                if ($stage === 'cancellation' && $savedCancellation
                    && ($savedCancellation->refund_proof || $savedCancellation->refund_type)) {
                    throw ValidationException::withMessages([
                        'stage' => 'Cancellation cannot replace an existing refund record with payment evidence.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Original vendor service cost
                |--------------------------------------------------------------------------
                */

                $originalVendorAmount =
                    round(
                        (float)
                        (
                            $leadVendorPayment
                                ->total_vendor_service_amount
                            ?? 0
                        ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Cancellation Amount
                |--------------------------------------------------------------------------
                |
                | IMPORTANT:
                |
                | Cancellation Amount = final amount vendor is entitled to keep /
                | final amount payable to vendor after cancellation.
                |
                | Example:
                |
                | Original vendor amount = ₹70,000
                | Cancellation amount    = ₹20,000
                |
                | Vendor final liability = ₹20,000
                |
                */

                $cancellationAmount =
                    round(
                        (float)
                        ($stage === 'refund'
                            ? $savedCancellation->cancellation_amount
                            : $request->cancellation_amount),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Cancellation amount cannot exceed original vendor cost
                |--------------------------------------------------------------------------
                */

                if (
                    $cancellationAmount
                    >
                    $originalVendorAmount
                    +
                    0.009
                ) {

                    throw ValidationException::withMessages([
                        'cancellation_amount' =>
                            'Cancellation amount cannot exceed original vendor amount of ₹'
                            .
                            number_format(
                                $originalVendorAmount,
                                2
                            )
                            .
                            '.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Actual amount already paid to vendor
                |--------------------------------------------------------------------------
                */

                $totalPaid =
                    round(
                        (float)
                        VendorPayment::query()
                            ->where(
                                'lead_vendor_payment_id',
                                $leadVendorPayment->id
                            )
                            ->sum(
                                'paid_amount'
                            ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Actual refunds already received from vendor
                |--------------------------------------------------------------------------
                */

                $alreadyRefunded =
                    round(
                        (float)
                        VendorRefund::query()
                            ->where(
                                'lead_vendor_payment_id',
                                $leadVendorPayment->id
                            )
                            ->sum(
                                'refund_amount'
                            ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Calculate refund on server
                |--------------------------------------------------------------------------
                |
                | Refund =
                |
                | Amount Paid To Vendor
                | - Cancellation Amount
                | - Previous Vendor Refunds
                |
                | Example:
                |
                | Paid              ₹70,000
                | Cancellation      ₹20,000
                | Previous Refund        ₹0
                |
                | Refund Due        ₹50,000
                |
                */

                $calculatedRefundAmount =
                    round(
                        max(
                            0,
                            $totalPaid
                            -
                            $cancellationAmount
                            -
                            $alreadyRefunded
                        ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Validate received amount against server refund due
                |--------------------------------------------------------------------------
                |
                | Never trust a financial value calculated only in JavaScript.
                | The browser submits actual money received now, which may be
                | less than the total refund still due from the vendor.
                |
                */

                $submittedRefundAmount =
                    round(
                        (float)
                        $request->refund_amount,
                        2
                    );


                if (
                    $submittedRefundAmount
                    >
                    $calculatedRefundAmount
                    +
                    0.01
                ) {

                    throw ValidationException::withMessages([
                        'refund_amount' =>
                            'Received amount cannot exceed pending vendor refund of ₹'
                            .
                            number_format(
                                $calculatedRefundAmount,
                                2
                            )
                            .
                            '. Please reopen the Vendor Refund form.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Final refund amount
                |--------------------------------------------------------------------------
                */

                $refundAmount =
                    $submittedRefundAmount;

                if ($stage === 'cancellation' && $refundAmount > 0) {
                    throw ValidationException::withMessages([
                        'refund_amount' => 'Save Cancellation does not record a refund amount.',
                    ]);
                }

                if ($stage === 'refund' && $refundAmount <= 0) {
                    throw ValidationException::withMessages([
                        'refund_amount' => 'Enter the amount received from the vendor before saving the refund.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Payment proof required only when actual money comes back
                |--------------------------------------------------------------------------
                */

                if (
                    $refundAmount > 0
                    &&
                    !$request->hasFile(
                        'refund_proof'
                    )
                ) {

                    throw ValidationException::withMessages([
                        'refund_proof' =>
                            'Payment proof is required when money is received from the vendor.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Payment mode required only for real refund
                |--------------------------------------------------------------------------
                */

                if (
                    $refundAmount > 0
                    &&
                    !$request->filled(
                        'refund_type'
                    )
                ) {

                    throw ValidationException::withMessages([
                        'refund_type' =>
                            'Refund payment mode is required.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Refund date required only for real refund
                |--------------------------------------------------------------------------
                */

                if (
                    $refundAmount > 0
                    &&
                    !$request->filled(
                        'refund_date'
                    )
                ) {

                    throw ValidationException::withMessages([
                        'refund_date' =>
                            'Refund date is required.',
                    ]);
                }


                /*
                |--------------------------------------------------------------------------
                | Store payment proof
                |--------------------------------------------------------------------------
                */

                $proofPath =
                    null;


                if (
                    $stage !== 'cancellation'
                    &&
                    $request->hasFile(
                        'refund_proof'
                    )
                ) {

                    $proofPath =
                        $request
                            ->file(
                                'refund_proof'
                            )
                            ->store(
                                'vendor-refunds',
                                'public'
                            );
                }


                /*
                |--------------------------------------------------------------------------
                | ₹0 settlement
                |--------------------------------------------------------------------------
                |
                | Example:
                |
                | Nothing was paid to vendor.
                | Booking cancelled.
                | Vendor cancellation amount may be ₹0 OR some payable amount.
                |
                | No vendor refund money is being received.
                |
                | Store only one zero-settlement record and update it if required.
                |
                */

                if ($refundAmount == 0) {

                    $existingVendorSettlement = $savedCancellation;


                    if ($existingVendorSettlement) {

                        $hasActualRefund =
                            round(
                                (float)
                                $existingVendorSettlement
                                    ->refund_amount,
                                2
                            ) > 0;

                        $oldVendorRefundValues = [
                            'vendor_id' => $existingVendorSettlement->vendor_id,
                            'cancellation_amount' => $existingVendorSettlement->cancellation_amount,
                            'refund_amount' => $existingVendorSettlement->refund_amount,
                            'refund_reason' => $existingVendorSettlement->refund_reason,
                            'status' => $existingVendorSettlement->status,
                        ];
                    $vendorAssessmentChanged =
                        round((float) $existingVendorSettlement->cancellation_amount, 2)
                            !== round((float) $cancellationAmount, 2)
                        || trim((string) $existingVendorSettlement->refund_reason)
                            !== trim((string) $request->refund_reason);

                    $vendorApprovalReset = $stage === 'cancellation'
                        && $vendorAssessmentChanged
                        && \App\Support\RefundApproval::available('vendor_refunds')
                        && in_array(
                            $existingVendorSettlement->approval_status,
                            [
                                \App\Support\RefundApproval::APPROVED,
                                \App\Support\RefundApproval::REJECTED,
                            ],
                            true
                        );

                    if ($vendorApprovalReset) {
                        $oldVendorRefundValues['approval_status'] =
                            $existingVendorSettlement->approval_status;
                        $oldVendorRefundValues['approval_note'] =
                            $existingVendorSettlement->approval_note;
                    }

                        $settlementPayload = [
                            'lead_id' =>
                                $lead->id,

                            'vendor_id' =>
                                $leadVendorPayment->vendor_id,

                            'ride_id' =>
                                $ride->id,

                            'cancellation_amount' =>
                                $cancellationAmount,

                            'refund_date' =>
                                $request->refund_date
                                    ? Carbon::parse(
                                        $request->refund_date
                                    )
                                    : (
                                        $existingVendorSettlement
                                            ->refund_date
                                        ?: now()
                                    ),

                            'refund_reason' =>
                                $request->refund_reason,

                        ];


                        if (!$hasActualRefund) {

                            $settlementPayload = array_merge(
                                $settlementPayload,
                                [
                                    'refund_amount' =>
                                        0,

                                    'refund_type' =>
                                        null,

                                    'refund_proof' =>
                                        null,

                                    'no_refund_required' =>
                                        $calculatedRefundAmount <= 0.01,
                                ]
                            );

                        } else {

                            $settlementPayload[
                                'no_refund_required'
                            ] = false;
                        }

                        if ($vendorApprovalReset) {
                        $settlementPayload['approval_status'] =
                            \App\Support\RefundApproval::PENDING;

                        $settlementPayload['approval_note'] = null;
                        $settlementPayload['approval_decided_by'] = null;
                        $settlementPayload['approval_decided_at'] = null;
                    }


                        $existingVendorSettlement
                            ->update(
                                $settlementPayload
                            );


                        /*
                        |--------------------------------------------------------------------------
                        | Refresh relationships
                        |--------------------------------------------------------------------------
                        */

                        $leadVendorPayment->load([
                            'vendorPayments',
                            'vendorRefunds',
                        ]);


                        $totalRefunded =
                            round(
                                (float)
                                $leadVendorPayment
                                    ->vendorRefunds
                                    ->sum(
                                        'refund_amount'
                                    ),
                                2
                            );


                        $netPaidToVendor =
                            round(
                                max(
                                    0,
                                    $totalPaid
                                    -
                                    $totalRefunded
                                ),
                                2
                            );


                        $balanceAmount =
                            round(
                                max(
                                    0,
                                    $cancellationAmount
                                    -
                                    $netPaidToVendor
                                ),
                                2
                            );


                        if ($cancellationAmount <= 0) {

                            $paymentStatus =
                                'paid';

                        } elseif ($netPaidToVendor <= 0) {

                            $paymentStatus =
                                'unpaid';

                        } elseif (
                            $netPaidToVendor
                            >=
                            $cancellationAmount
                        ) {

                            $paymentStatus =
                                'paid';

                        } else {

                            $paymentStatus =
                                'partial';
                        }


                        $leadVendorPayment
                            ->update([
                                'payment_status' =>
                                    $paymentStatus,
                            ]);

                        app(ActivityAuditService::class)->record(
                            'vendor_refund',
                            'updated',
                            $existingVendorSettlement,
                            $oldVendorRefundValues,
                            [
                                'vendor_id' => $existingVendorSettlement->vendor_id,
                                'cancellation_amount' => $existingVendorSettlement->cancellation_amount,
                                'refund_amount' => $existingVendorSettlement->refund_amount,
                                'refund_reason' => $existingVendorSettlement->refund_reason,
                                'status' => $existingVendorSettlement->status,
                                'approval_status' => $existingVendorSettlement->approval_status,
                                'approval_note' => $existingVendorSettlement->approval_note,
                            ],
                            [
                                'lead_id' => $lead->id,
                                'client_id' => $lead->client_id,
                                'lead_vendor_payment_id' => $leadVendorPayment->id,
                            ]
                        );


                        $refundStatus =
                            $leadVendorPayment
                                ->vendor_refund_status;


                        return response()->json([
                            'success' =>
                                true,

                            'message' =>
                                $stage === 'cancellation'
                                    ? 'Vendor cancellation updated successfully.'
                                    : 'Vendor settlement updated successfully.',

                            'vendor_refund_id' =>
                                $existingVendorSettlement->id,

                            'status' =>
                                $refundStatus,

                            'payment_status' =>
                                $paymentStatus,

                            'original_vendor_amount' =>
                                $originalVendorAmount,

                            'cancellation_amount' =>
                                $cancellationAmount,

                            'adjusted_vendor_payable' =>
                                $cancellationAmount,

                            'total_paid' =>
                                $totalPaid,

                            'total_refunded' =>
                                $totalRefunded,

                            'net_paid_to_vendor' =>
                                $netPaidToVendor,

                            'balance_amount' =>
                                $balanceAmount,
                        ]);
                    }
                }


                /*
                |--------------------------------------------------------------------------
                | Create Vendor Refund / Settlement transaction
                |--------------------------------------------------------------------------
                */

                $vendorRefund =
                    VendorRefund::create([

                        'lead_id' =>
                            $lead->id,

                        'lead_vendor_payment_id' =>
                            $leadVendorPayment->id,

                        'vendor_id' =>
                            $leadVendorPayment->vendor_id,

                        'ride_id' =>
                            $ride->id,

                        'cancellation_amount' =>
                            $cancellationAmount,

                        'refund_amount' =>
                            $refundAmount,

                        'refund_date' =>
                            $request->refund_date
                                ? Carbon::parse(
                                    $request->refund_date
                                )
                                : now(),

                        'refund_type' =>
                            $refundAmount > 0
                                ? $request->refund_type
                                : null,

                        'refund_reason' =>
                            $request->refund_reason,

                        'refund_proof' =>
                            $proofPath,

                        'no_refund_required' =>
                            $refundAmount == 0
                            &&
                            $calculatedRefundAmount <= 0.01,

                        'created_by' =>
                            auth()->id(),
                    ]);


                /*
                |--------------------------------------------------------------------------
                | Re-read exact database totals
                |--------------------------------------------------------------------------
                */

                $leadVendorPayment->load([
                    'vendorPayments',
                    'vendorRefunds',
                ]);


                $newTotalPaid =
                    round(
                        (float)
                        $leadVendorPayment
                            ->vendorPayments
                            ->sum(
                                'paid_amount'
                            ),
                        2
                    );


                $newTotalRefunded =
                    round(
                        (float)
                        $leadVendorPayment
                            ->vendorRefunds
                            ->sum(
                                'refund_amount'
                            ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Net actual payment remaining with vendor
                |--------------------------------------------------------------------------
                */

                $netPaidToVendor =
                    round(
                        max(
                            0,
                            $newTotalPaid
                            -
                            $newTotalRefunded
                        ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Balance still payable to vendor
                |--------------------------------------------------------------------------
                |
                | Final Cancellation Liability - Net Paid
                |
                */

                $balanceAmount =
                    round(
                        max(
                            0,
                            $cancellationAmount
                            -
                            $netPaidToVendor
                        ),
                        2
                    );


                /*
                |--------------------------------------------------------------------------
                | Vendor payment status
                |--------------------------------------------------------------------------
                */

                if ($cancellationAmount <= 0) {

                    $paymentStatus =
                        'paid';

                } elseif (
                    $netPaidToVendor <= 0
                ) {

                    $paymentStatus =
                        'unpaid';

                } elseif (
                    $netPaidToVendor
                    >=
                    $cancellationAmount
                ) {

                    $paymentStatus =
                        'paid';

                } else {

                    $paymentStatus =
                        'partial';
                }


                /*
                |--------------------------------------------------------------------------
                | Synchronise dashboard status
                |--------------------------------------------------------------------------
                */

                $leadVendorPayment
                    ->update([
                        'payment_status' =>
                            $paymentStatus,
                    ]);

                app(ActivityAuditService::class)->record(
                    'vendor_refund',
                    'created',
                    $vendorRefund,
                    [],
                    [
                        'vendor_id' => $vendorRefund->vendor_id,
                        'amount' => $vendorRefund->refund_amount,
                        'status' => $vendorRefund->status,
                    ],
                    [
                        'lead_id' => $lead->id,
                        'client_id' => $lead->client_id,
                        'lead_vendor_payment_id' => $leadVendorPayment->id,
                    ]
                );


                /*
                |--------------------------------------------------------------------------
                | Refund / settlement status
                |--------------------------------------------------------------------------
                */

                $refundStatus =
                    $leadVendorPayment
                        ->vendor_refund_status;


                return response()->json([
                    'success' =>
                        true,

                    'message' =>
                        $refundAmount > 0
                            ? 'Vendor refund recorded successfully.'
                            : 'Vendor settlement recorded successfully.',

                    'vendor_refund_id' =>
                        $vendorRefund->id,

                    'status' =>
                        $refundStatus,

                    'payment_status' =>
                        $paymentStatus,

                    'original_vendor_amount' =>
                        $originalVendorAmount,

                    'cancellation_amount' =>
                        $cancellationAmount,

                    'adjusted_vendor_payable' =>
                        $cancellationAmount,

                    'total_paid' =>
                        $newTotalPaid,

                    'total_refunded' =>
                        $newTotalRefunded,

                    'net_paid_to_vendor' =>
                        $netPaidToVendor,

                    'balance_amount' =>
                        $balanceAmount,
                ]);
            }
        );

        $payload = method_exists($response, 'getData')
            ? $response->getData(true)
            : [];

        if (
            ($payload['success'] ?? false)
            &&
            !empty($payload['vendor_refund_id'])
        ) {
            $this->queueVendorRefundNotifications(
                (string) $payload['vendor_refund_id']
            );
        }

        return $response;


    } catch (
        ValidationException $e
    ) {

        throw $e;


    } catch (\Throwable $e) {

        Log::error(
            'Vendor refund save failed',
            [
                'ride_id' =>
                    $rideId,

                'lead_vendor_payment_id' =>
                    $request->lead_vendor_payment_id
                    ?? null,

                'error' =>
                    $e->getMessage(),

                'trace' =>
                    $e->getTraceAsString(),
            ]
        );


        return response()->json([
            'success' =>
                false,

            'message' =>
                'Unable to save vendor refund.',
        ], 500);
    }
}

public function queueVendorRefundNotifications(string $vendorRefundId): void
{
    // TODO P5: Move vendor refund notifications to queued job.
    app()->terminating(function () use ($vendorRefundId) {
        try {
            set_time_limit(300);
            $this->sendVendorRefundNotifications($vendorRefundId);
        } catch (\Throwable $e) {
            Log::warning('Vendor refund notification failed (refund still saved)', [
                'vendor_refund_id' => $vendorRefundId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    });
}

private function sendVendorRefundNotifications(string $vendorRefundId): void
{
    $vendorRefund = VendorRefund::with([
        'vendor',
        'lead.client',
        'leadVendorPayment.vendor',
        'leadVendorPayment.lead.client',
        'leadVendorPayment.vendorPayments',
        'leadVendorPayment.vendorRefunds',
        'leadVendorPayment.paymentDetails.service',
        'leadVendorPayment.paymentDetails.extraService',
        'ride',
    ])->find($vendorRefundId);

    if (!$vendorRefund) {
        Log::warning('Vendor refund notification skipped: refund not found', [
            'vendor_refund_id' => $vendorRefundId,
        ]);
        return;
    }

    $leadVendorPayment = $vendorRefund->leadVendorPayment;
    $vendor = $vendorRefund->vendor ?? $leadVendorPayment?->vendor;
    $lead = $vendorRefund->lead ?? $leadVendorPayment?->lead;
    $client = $lead?->client;
    $ride = $vendorRefund->ride
        ?? (
            $lead
                ? LeadRide::where('lead_id', $lead->id)->latest()->first()
                : null
        );

    $firstDetail = $leadVendorPayment?->paymentDetails?->first();
    $serviceObj = $firstDetail ? ($firstDetail->service ?? null) : null;
    $extraServiceObj = $firstDetail ? ($firstDetail->extraService ?? null) : null;
    $serviceName = $serviceObj->service
        ?? $serviceObj->service_name
        ?? $extraServiceObj->service
        ?? $extraServiceObj->service_name
        ?? $extraServiceObj->name
        ?? 'N/A';
    $serviceDate = $this->formatNotificationDate($ride?->from_date);
    $refundDate = $this->formatNotificationDate($vendorRefund->refund_date);

    $refundAmount = round((float) ($vendorRefund->refund_amount ?? 0), 2);
    $pendingAmount = round((float) ($leadVendorPayment?->vendor_refund_due ?? 0), 2);

    $vendorName = $vendor->name ?? 'Vendor';
    $clientName = $client->name ?? 'Customer';
    $vendorEmail = $vendor->email ?? null;
    $vendorPhone = $vendor->whatsapp_number
        ?? $vendor->alternate_number
        ?? $vendor->contact_number
        ?? $vendor->phone
        ?? null;
    $customerEmail = $client->email ?? null;
    $customerPhone = $client->alternate_number ?? $client->contact_number ?? null;

    try {
        $customerPhone = $customerPhone
            ? WhatsAppPhoneNumber::e164(
                $customerPhone,
                $client->whatsapp_country_code
                    ?? $client->contact_country_code
                    ?? null
            )
            : null;
    } catch (\InvalidArgumentException $exception) {
        Log::warning('Vendor refund customer WhatsApp number is invalid', [
            'vendor_refund_id' => $vendorRefund->id,
            'client' => $clientName,
        ]);
        $customerPhone = null;
    }

    $customerPhones = array_values(array_filter([
        $client->contact_number ?? null,
        $client->alternate_number ?? null,
        $customerPhone,
    ]));
    $vendorRefundEmailConflict = NotificationRecipientGuard::overlaps(
        [$vendorEmail],
        [],
        [$customerEmail],
        []
    );
    $vendorRefundWhatsAppConflict = NotificationRecipientGuard::overlaps(
        [],
        [$vendorPhone],
        [],
        $customerPhones
    );

    $proofFilePath = null;
    $proofFileUrl = null;
    $proofFilename = null;

    if (!empty($vendorRefund->refund_proof)) {
        $relative = ltrim($vendorRefund->refund_proof, '/');
        $fullPath = storage_path('app/public/' . $relative);

        if (file_exists($fullPath)) {
            $proofFilePath = $fullPath;
            $proofFileUrl = rtrim(config('app.url'), '/') . '/storage/' . $relative;
            $proofFilename = basename($relative);
        } else {
            Log::warning('Vendor refund notification proof missing on disk', [
                'vendor_refund_id' => $vendorRefund->id,
                'path' => $fullPath,
            ]);
        }
    }

    $vendorEmailData = [
        'vendor_name' => $vendorName,
        'client_name' => $clientName,
        'service' => $serviceName,
        'service_date' => $serviceDate,
        'paid_amount' => $refundAmount,
        'pending_amount' => $pendingAmount,
        'balance_amount' => $pendingAmount,
        'refund_date' => $refundDate,
        'refund_type' => $vendorRefund->refund_type ?? 'N/A',
        'refund_reason' => $vendorRefund->refund_reason ?? '',
    ];

    $notificationMasters = \App\Models\NotificationMaster::activeInternalRecipients(
        [$vendorEmail, $client->email ?? null],
        [
            $vendorPhone,
            $vendor->contact_number ?? null,
            $vendor->alternate_number ?? null,
            $vendor->whatsapp_number ?? null,
            $client->contact_number ?? null,
            $client->alternate_number ?? null,
        ]
    );
    $notificationMasterCcEmails = $notificationMasters
        ->pluck('email_id')
        ->map(fn ($email) => trim((string) $email))
        ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
        ->unique(fn ($email) => strtolower($email))
        ->values()
        ->all();

    if ($vendorRefundEmailConflict) {
        Log::warning('Vendor refund email blocked because it matches a customer contact', [
            'vendor_refund_id' => $vendorRefund->id,
        ]);
    } elseif (!empty($vendorEmail) && filter_var($vendorEmail, FILTER_VALIDATE_EMAIL)) {
        try {
            $mail = Mail::to($vendorEmail);
            if (!empty($notificationMasterCcEmails)) {
                $mail->cc($notificationMasterCcEmails);
            }

            $mail->send(new RefundMail(
                'emails.refund-vendor',
                'Vendor Refund Notification - ' . $clientName . ' - ' . $serviceName,
                $vendorEmailData,
                $proofFilePath
            ));
            Log::info('Vendor refund email sent', [
                'vendor_refund_id' => $vendorRefund->id,
                'to' => $vendorEmail,
            ]);
        } catch (\Throwable $e) {
            Log::error('Vendor refund vendor email failed', [
                'vendor_refund_id' => $vendorRefund->id,
                'to' => $vendorEmail,
                'error' => $e->getMessage(),
            ]);
        }
    } else {
        Log::warning('Vendor refund vendor email missing/invalid', [
            'vendor_refund_id' => $vendorRefund->id,
            'vendor' => $vendorName,
            'email' => $vendorEmail,
        ]);
    }

    $vendorRefundWhatsApp = app(\App\Services\WhatsApp\VendorRefundWhatsAppService::class);
    $waBodyData = [
        $vendorName,
        $clientName,
        $serviceName,
        $serviceDate,
        number_format($refundAmount, 2),
        number_format($pendingAmount, 2),
        number_format($pendingAmount, 2),
        $refundDate,
        $vendorRefund->refund_type ?? 'N/A',
    ];

    if ($vendorRefundWhatsAppConflict) {
        Log::warning('Vendor refund WhatsApp blocked because number matches a customer contact', [
            'vendor_refund_id' => $vendorRefund->id,
        ]);
    } elseif (!empty($vendorPhone)) {
        try {
            $waResult = $vendorRefundWhatsApp->send(
                $vendorPhone,
                $waBodyData,
                $proofFileUrl,
                $proofFilename
            );
          
            if (!is_array($waResult) || ($waResult['success'] ?? false) !== true) {
                Log::error('Vendor refund WhatsApp rejected', [
                    'vendor_refund_id' => $vendorRefund->id,
                    'to' => $vendorPhone,
                    'provider_error' => is_array($waResult)
                        ? ($waResult['message'] ?? $waResult['error'] ?? 'Unknown provider rejection')
                        : 'Unexpected provider response',
                ]);
            } else {
                Log::info('Vendor refund WhatsApp accepted by provider', [
                    'vendor_refund_id' => $vendorRefund->id,
                    'to' => $vendorPhone,
                    'provider_message_id' => $waResult['provider_message_id'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Vendor refund WhatsApp exception', [
                'vendor_refund_id' => $vendorRefund->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // if (!empty($customerPhone)) {
    //     try {
    //         $customerWaResult = $smc->sendWhatsCrmVendorRefundMessage(
    //             $customerPhone,
    //             $waBodyData,
    //             $proofFileUrl,
    //             $proofFilename
    //         );
    //         Log::info('Vendor refund customer WhatsApp response', [
    //             'vendor_refund_id' => $vendorRefund->id,
    //             'to' => $customerPhone,
    //             'success' => $customerWaResult['success'] ?? null,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Vendor refund customer WhatsApp exception', [
    //             'vendor_refund_id' => $vendorRefund->id,
    //             'error' => $e->getMessage(),
    //         ]);
    //     }
    // } else {
    //     Log::warning('Vendor refund customer WhatsApp number missing', [
    //         'vendor_refund_id' => $vendorRefund->id,
    //         'client' => $clientName,
    //     ]);
    // }

    Log::info('Vendor refund notification masters', [
        'vendor_refund_id' => $vendorRefund->id,
        'count' => $notificationMasters->count(),
    ]);

    foreach ($notificationMasters as $nm) {
        try {
            $nmPhone = WhatsAppPhoneNumber::e164(
                $nm->mobile_number,
                $nm->contact_country_code ?: null
            );
        } catch (\InvalidArgumentException $exception) {
            $nmPhone = '';
        }

        if (!empty($nmPhone)) {
            try {
                $nmWaResult = $vendorRefundWhatsApp->send(
                    $nmPhone,
                    $waBodyData,
                    $proofFileUrl,
                    $proofFilename
                );
                
            if (!is_array($nmWaResult) || ($nmWaResult['success'] ?? false) !== true) {
                Log::error('Vendor refund NM WhatsApp rejected', [
                    'vendor_refund_id' => $vendorRefund->id,
                    'nm_id' => $nm->id,
                    'provider_error' => is_array($nmWaResult)
                        ? ($nmWaResult['message'] ?? $nmWaResult['error'] ?? 'Unknown provider rejection')
                        : 'Unexpected provider response',
                ]);
            } else {
                Log::info('Vendor refund NM WhatsApp accepted by provider', [
                    'vendor_refund_id' => $vendorRefund->id,
                    'nm_id' => $nm->id,
                    'provider_message_id' => $nmWaResult['provider_message_id'] ?? null,
                ]);
            }
            } catch (\Throwable $e) {
                Log::error('Vendor refund NM WhatsApp exception', [
                    'vendor_refund_id' => $vendorRefund->id,
                    'nm_id' => $nm->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}

private function formatNotificationDate($value): string
{
    if (empty($value)) {
        return 'N/A';
    }

    try {
        return Carbon::parse($value)->format('jS F, Y');
    } catch (\Throwable $e) {
        return 'N/A';
    }
}

    /**
     * Get status text based on status code
     */
    private function getStatusText($status)
    {
        $labels = config('ride_statuses.labels', []);
        $intStatus = (int) $status;
        return $labels[$intStatus] ?? 'Unknown';
    }

    /**
     * Calculate pending amount for a lead using the same logic as Payment Review
     */
    private function calculatePendingAmount($lead)
    {
        // Keep pending amount aligned with reviewed customer payments:
        // - total amount is taken from the latest billable followup for the lead
        // - received amount is sum of approved payments (payment_status = 1) from PaymentAuditTrail

        if (!$lead) {
            return 0;
        }

        // Get all followup ids for this lead
        $followups = $lead->relationLoaded('leadFollowups')
            ? $lead->leadFollowups
            : $lead->leadFollowups()->get();

        $followupIds = $followups
            ->pluck('id')
            ->filter()
            ->toArray();

        if (empty($followupIds)) {
            return 0;
        }

       $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
            (string) $lead->id
        );

        $totalAmount = $pricingSnapshot !== null
            ? (float) $pricingSnapshot->total_amount
            : 0.0;

        // Calculate received amount only from approved payments (audit trail status = 1)
        $totalReceived = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->sum('paid_amount');

        return max(0, $totalAmount - (float) $totalReceived);
    }
}
