<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The one Sales Report "Paid Date" rule, shared by the HTML Sales Report
 * (ReportController) and the CSV/XLSX export (SalesReportExport), which also
 * feeds the incentive workbook's sales detail.
 *
 * Paid Date = the EARLIEST SURVIVING effective approved receipt:
 * - the earliest dated (paid_date) approved payment that is not reversed;
 * - otherwise an undated legacy survivor, shown by its record date (created_at);
 * - otherwise "Unknown": a receipt survives but carries no timestamp at all.
 *   No date is invented and the booking is NOT excluded.
 *
 * Returns null only when no approved receipt survives at all; callers drop
 * those rows (a fully reversed booking is not a current sale).
 *
 * Display only: booking selection still comes from the original cohort month
 * (first approved payment incl. reversed, SalesBookingCohortService), and
 * cash-by-date accounting is unaffected.
 */
class SurvivingReceiptDate
{
    public const UNKNOWN = 'Unknown';

    /**
     * @param Collection $approvedPayments effective (non-reversed) approved PaymentAuditTrail rows of one booking
     */
    public static function display(Collection $approvedPayments): ?string
    {
        if ($approvedPayments->isEmpty()) {
            return null;
        }

        $dated = $approvedPayments->filter(fn ($payment) => !empty($payment->paid_date))->sortBy('paid_date');
        foreach ($dated as $payment) {
            try {
                return Carbon::parse($payment->paid_date)->format('d-m-Y');
            } catch (\Exception $e) {
                // Unparseable legacy value: fall through to the record date.
            }
        }

        $recorded = $approvedPayments->filter(fn ($payment) => !empty($payment->created_at))->sortBy('created_at')->first();
        if ($recorded) {
            return Carbon::parse($recorded->created_at)->format('d-m-Y');
        }

        return self::UNKNOWN;
    }
}
