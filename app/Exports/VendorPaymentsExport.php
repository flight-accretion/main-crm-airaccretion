<?php

namespace App\Exports;

use App\Models\LeadVendorPayment;
use App\Models\PaymentAuditTrail;
use Maatwebsite\Excel\Concerns\FromGenerator;
use App\Exports\Concerns\StreamsLeadGroups;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class VendorPaymentsExport implements FromGenerator, WithHeadings, WithMapping, WithStyles, WithEvents
{
    use StreamsLeadGroups;

    protected $filters;

    public function __construct($filters = [])
    {
        $this->filters = $filters;
    }

    private function exportQuery()
    {
        // Build query with same filtering logic as controller
        $query = LeadVendorPayment::with([
            'lead.client',
            'lead.leadFollowups.paymentAuditTrail',
            'lead.leadFollowups.followedBy',
            'lead.rideSegments',
            'vendor',
            'voucher.invoice',
            'paymentDetails.service',
            'paymentDetails.extraService',
            'vendorPayments',
            'vendorRefunds'
        ]);

        // Apply filters (capture values locally so closures can use them)
        $clientId = $this->filters['client_id'] ?? null;
        $vendorId = $this->filters['vendor_id'] ?? null;
        $serviceId = $this->filters['service_id'] ?? null;

        if (!empty($clientId)) {
            $query->whereHas('lead.client', function ($q) use ($clientId) {
                $q->where('id', $clientId);
            });
        }

        if (!empty($vendorId)) {
            $query->where('vendor_id', $vendorId);
        }

        if (!empty($serviceId)) {
            $query->whereHas('paymentDetails', function ($q) use ($serviceId) {
                $q->where('service_id', $serviceId);
            });
        }

        if (!empty($this->filters['status'])) {
            $status = strtolower(trim($this->filters['status']));
            if (in_array($status, ['paid', 'full paid', 'full_paid', 'full'])) {
                $query->where('payment_status', 'paid');
            } elseif (in_array($status, ['partial', 'partial paid', 'partial_paid'])) {
                $query->where('payment_status', 'partial');
            } elseif (in_array($status, ['unpaid', 'not paid', 'not_paid'])) {
                $query->where(function ($q) {
                    $q->whereNull('payment_status')->orWhere('payment_status', 'unpaid');
                });
            } else {
                $query->where('payment_status', $this->filters['status']);
            }
        }

        return $query;
    }

    public function collection()
    {
        $query = $this->exportQuery();
        if ($this->leadBatchIds !== null) {
            $query->whereIn('lead_id', $this->leadBatchIds);
        }

        $vendorPayments = $query->get();

        // Group by lead and prepare data
        $groupedByLead = $vendorPayments->groupBy('lead_id');
        $exportData = collect();
        
        $groupedByLead->each(function ($vendorPaymentsGroup, $leadId) use (&$exportData) {
            $lead = $vendorPaymentsGroup->first()->lead;
            $clientName = $lead->client->name ?? 'N/A';
            $clientEmail = $lead->client->email ?? 'N/A';
            $clientContact = $lead->client->contact_number ?? 'N/A';
            
            // Calculate client's total paid amount from confirmed payments in Payment Review
            $clientPaidAmount = $this->getClientConfirmedPayments($lead);
            
            $vendorPaymentsGroup->each(function ($vendorPayment) use (&$exportData, $clientName, $clientEmail, $clientContact, $clientPaidAmount) {
                $vendorName = $vendorPayment->vendor->name ?? 'N/A';
                
                // Get vendor specific service info
                $vendorServiceInfo = $this->getVendorSpecificServiceInfo($vendorPayment);
                
                $originalVendorAmount = round((float) (
                    $vendorPayment->total_vendor_service_amount
                    ?? $vendorPayment->total_service_amount
                    ?? 0
                ), 2);
                $vendorServiceCost = round((float) $vendorPayment->adjusted_vendor_payable, 2);
                $grossPaidAmount = round((float) $vendorPayment->total_paid, 2);
                $refundedAmount = round((float) $vendorPayment->total_refunded, 2);
                $paidAmount = round((float) $vendorPayment->net_paid_to_vendor, 2);
                $balanceAmount = round((float) $vendorPayment->vendor_payment_balance, 2);
                $refundDueAmount = round((float) $vendorPayment->vendor_refund_due, 2);
                
                // Get latest paid date
                $vendorPaidDates = $vendorPayment->vendorPayments->pluck('paid_date')->filter();
                $latestPaidDate = 'Not Paid';
                if ($vendorPaidDates->isNotEmpty()) {
                    $latest = $vendorPaidDates->sort()->last();
                    try {
                        $latestPaidDate = \Carbon\Carbon::parse($latest)->format('d M Y');
                    } catch (\Exception $e) {
                        $latestPaidDate = $latest;
                    }
                }
                
                $status = $this->formatVendorPaymentStatus($vendorPayment->derived_payment_status);
                
                $serviceDisplay = $vendorServiceInfo['service_display'];
                if (!empty($vendorServiceInfo['extra_service_display'])) {
                    $serviceDisplay .= ', ' . $vendorServiceInfo['extra_service_display'];
                }
                
                // Get Booking Slip Number from Invoice
                $bookingSlipNumber = 'N/A';
                if ($vendorPayment->voucher && $vendorPayment->voucher->invoice) {
                    $bookingSlipNumber = $vendorPayment->voucher->invoice->invoice_id ?? 'N/A';
                }
                
                // Get Lead Created By (followup with status = 0)
                $leadCreatedBy = 'N/A';
                $createdByFollowup = $vendorPayment->lead->leadFollowups
                    ->where('status', 0)
                    ->first();
                if ($createdByFollowup && $createdByFollowup->followedBy) {
                    $leadCreatedBy = $createdByFollowup->followedBy->name;
                }
                
                // Get Ride Status
                // Priority: use lead followup status when present and one of [1,2,5,7]
                // Mapping: 1 = Active, 2 = Cancelled, 7 = Reschedule, 5 = Confirm/Complete
                // Otherwise fallback to ride segment dates or 'Pending'
                $rideStatus = 'Pending';
                // Ensure we always have first ride available for fallback and service date
                $firstRide = $vendorPayment->lead->rideSegments->first();
                // Check followups for a status in priority order (use latest followup by created_at if available)
                $followupStatusRecord = $vendorPayment->lead->leadFollowups()->orderByDesc('created_at')->first();
                if ($followupStatusRecord && in_array($followupStatusRecord->status, [1,2,5,7])) {
                    switch ($followupStatusRecord->status) {
                        case 1:
                            $rideStatus = 'Active';
                            break;
                        case 2:
                            $rideStatus = 'Cancelled';
                            break;
                        case 7:
                            $rideStatus = 'Rescheduled';
                            break;
                        case 5:
                            $rideStatus = \App\Models\LeadFollowup::statusLabels()[\App\Models\LeadFollowup::STATUS_RIDE_COMPLETED];
                            break;
                    }
                } else {
                    // Fallback: use ride segment dates (we already have $firstRide)
                    if ($firstRide) {
                        if (!empty($firstRide->is_tba)) {
                            $rideStatus = 'TBA';
                        } elseif ($firstRide->from_date && $firstRide->to_date) {
                            $now = \Carbon\Carbon::now();
                            $fromDate = \Carbon\Carbon::parse($firstRide->from_date);
                            $toDate = \Carbon\Carbon::parse($firstRide->to_date);
                            if ($now->lt($fromDate)) {
                                $rideStatus = 'Upcoming';
                            } elseif ($now->between($fromDate, $toDate)) {
                                $rideStatus = 'In Progress';
                            } else {
                                $rideStatus = 'Completed';
                            }
                        } else {
                            $rideStatus = 'Pending';
                        }
                    }
                }
                
                // Get No. of Passengers from Lead
                $noOfPassengers = $vendorPayment->lead->number_of_passengers ?? 'N/A';
                
                // Get Booking Date (first payment date from PaymentAuditTrail)
                $bookingDate = 'N/A';
                $firstPaymentDate = null;
                foreach ($vendorPayment->lead->leadFollowups as $followup) {
                    $firstPayment = $followup->paymentAuditTrail
                        ->sortBy('paid_date')
                        ->first();
                    if ($firstPayment && $firstPayment->paid_date) {
                        if (!$firstPaymentDate || \Carbon\Carbon::parse($firstPayment->paid_date)->lt(\Carbon\Carbon::parse($firstPaymentDate))) {
                            $firstPaymentDate = $firstPayment->paid_date;
                        }
                    }
                }
                if ($firstPaymentDate) {
                    try {
                        $bookingDate = \Carbon\Carbon::parse($firstPaymentDate)->format('d M Y');
                    } catch (\Exception $e) {
                        $bookingDate = $firstPaymentDate;
                    }
                }
                
                // Get Service Date from LeadRide
                $serviceDate = 'N/A';
                if ($firstRide && $firstRide->from_date) {
                    try {
                        $serviceDate = \Carbon\Carbon::parse($firstRide->from_date)->format('d M Y');
                    } catch (\Exception $e) {
                        $serviceDate = $firstRide->from_date;
                    }
                }
                
                $exportData->push([
                    'client_name' => $clientName,
                    'client_email' => $clientEmail,
                    'client_contact' => $clientContact,
                    'client_paid_amount' => $clientPaidAmount,
                    'vendor_name' => $vendorName,
                    'service_display' => $serviceDisplay,
                    'original_vendor_amount' => $originalVendorAmount,
                    'vendor_service_cost' => $vendorServiceCost,
                    'balance_amount' => $balanceAmount,
                    'gross_paid_amount' => $grossPaidAmount,
                    'refunded_amount' => $refundedAmount,
                    'paid_amount' => $paidAmount,
                    'refund_due_amount' => $refundDueAmount,
                    'paid_date' => $latestPaidDate,
                    'status' => $status,
                    'booking_slip_number' => $bookingSlipNumber,
                    'lead_created_by' => $leadCreatedBy,
                    'ride_status' => $rideStatus,
                    'no_of_passengers' => $noOfPassengers,
                    'booking_date' => $bookingDate,
                    'service_date' => $serviceDate,
                ]);
            });
        });

        return $exportData;
    }

    public function headings(): array
    {
        return [
            'S. No',
            'Client Name',
            'Client Email',
            'Client Contact',
            'Customer Received Amount',
            'Vendor Name',
            'Service (Including Extra)',
            'Original Vendor Amount',
            'Final Vendor Payable',
            'Vendor Balance Amount',
            'Gross Vendor Paid Amount',
            'Vendor Refund Received',
            'Net Vendor Paid Amount',
            'Vendor Refund Due',
            'Date Paid',
            'Status',
            'Booking Slip Number',
            'Lead Created By',
            'Ride Status',
            'No. of Passengers',
            'Booking Date',
            'Service Date'
        ];
    }

    public function map($row): array
    {
        static $index = 0;
        $index++;

        return [
            $index,
            $row['client_name'],
            $row['client_email'],
            $this->formatPhoneNumber($row['client_contact']),
            $this->formatCurrency($row['client_paid_amount']),
            $row['vendor_name'],
            $row['service_display'],
            $this->formatCurrency($row['original_vendor_amount']),
            $this->formatCurrency($row['vendor_service_cost']),
            $this->formatCurrency($row['balance_amount']),
            $this->formatCurrency($row['gross_paid_amount']),
            $this->formatCurrency($row['refunded_amount']),
            $this->formatCurrency($row['paid_amount']),
            $this->formatCurrency($row['refund_due_amount']),
            $row['paid_date'],
            $row['status'],
            $row['booking_slip_number'],
            $row['lead_created_by'],
            $row['ride_status'],
            $row['no_of_passengers'],
            $row['booking_date'],
            $row['service_date']
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // Minimal static styles here; AfterSheet will apply full formatting
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * Format phone number: remove non-digits and country code if present
     * Keep the last 10 digits for local number
     */
    private function formatPhoneNumber($number)
    {
        if (empty($number)) {
            return '';
        }
        $digits = preg_replace('/\D+/', '', $number);
        if (!$digits) {
            return '';
        }
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }
        return $digits;
    }

    private function formatCurrency($amount): string
    {
        return "\u{20B9}" . number_format((float) $amount, 2);
    }

    private function formatVendorPaymentStatus(?string $status): string
    {
        if ($status === 'paid') {
            return 'Full Paid';
        }

        if ($status === 'partial') {
            return 'Partial Paid';
        }

        return 'Unpaid';
    }

    /**
     * Register events to style sheet after it's created (column widths, autofilter, alignments)
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                // Apply header style: bold white text on blue background
                $sheet->getStyle('A1:V1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '4F81BD']
                    ],
                ]);

                // Set sensible column widths
                $sheet->getColumnDimension('A')->setWidth(8);   // S. No
                $sheet->getColumnDimension('B')->setWidth(30);  // Client Name
                $sheet->getColumnDimension('C')->setWidth(30);  // Client Email
                $sheet->getColumnDimension('D')->setWidth(20);  // Client Contact
                $sheet->getColumnDimension('E')->setWidth(20);  // Client Received Amount
                $sheet->getColumnDimension('F')->setWidth(25);  // Vendor Name
                $sheet->getColumnDimension('G')->setWidth(45);  // Service
                $sheet->getColumnDimension('H')->setWidth(18);  // Original Vendor Amount
                $sheet->getColumnDimension('I')->setWidth(18);  // Final Vendor Payable
                $sheet->getColumnDimension('J')->setWidth(18);  // Balance Amount
                $sheet->getColumnDimension('K')->setWidth(18);  // Gross Paid Amount
                $sheet->getColumnDimension('L')->setWidth(18);  // Vendor Refund Received
                $sheet->getColumnDimension('M')->setWidth(18);  // Net Paid Amount
                $sheet->getColumnDimension('N')->setWidth(18);  // Refund Due
                $sheet->getColumnDimension('O')->setWidth(16);  // Date Paid
                $sheet->getColumnDimension('P')->setWidth(14);  // Status
                $sheet->getColumnDimension('Q')->setWidth(18);  // Booking Slip Number
                $sheet->getColumnDimension('R')->setWidth(20);  // Lead Created By
                $sheet->getColumnDimension('S')->setWidth(15);  // Ride Status
                $sheet->getColumnDimension('T')->setWidth(18);  // No. of Passengers
                $sheet->getColumnDimension('U')->setWidth(16);  // Booking Date
                $sheet->getColumnDimension('V')->setWidth(16);  // Service Date

                // Apply number formats and alignment for data rows
                $highestRow = $sheet->getHighestRow();
                $dataRange = 'A2:V' . $highestRow;

                // Right align numeric currency columns (E, H:N) and center A, T
                $sheet->getStyle('A2:A' . $highestRow)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('E2:E' . $highestRow)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle('H2:N' . $highestRow)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle('T2:T' . $highestRow)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

                // Wrap text for service column
                $sheet->getStyle('G2:G' . $highestRow)->getAlignment()->setWrapText(true)->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);

                // Apply autofilter
                $sheet->setAutoFilter('A1:V' . $highestRow);

                // Freeze the header row
                $sheet->freezePane('A2');
            },
        ];
    }

    /**
     * Get client's total confirmed payments from Payment Audit Trail
     */
    private function getClientConfirmedPayments($lead)
    {
        $totalPaidAmount = 0;

        // Get all lead followups for this lead
        $leadFollowups = $lead->leadFollowups;

        foreach ($leadFollowups as $followup) {
            // Get all approved payment audit trail entries for this followup
            $confirmedPayments = $followup->paymentAuditTrail()
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->get();

            // Sum up all confirmed payments
            $totalPaidAmount += $confirmedPayments->sum('paid_amount');
        }

        return $totalPaidAmount;
    }

    private function getVendorSpecificServiceInfo($vendorPayment)
    {
        $services = [];
        $extraServices = [];

        // Get services and extra services specific to this vendor payment
        foreach ($vendorPayment->paymentDetails as $detail) {
            if ($detail->is_extra_service) {
                // This is an extra service
                if ($detail->relationLoaded('extraService') && $detail->extraService) {
                    $extraServices[] = $detail->extraService->extra_service;
                } elseif (!empty($detail->service_name)) {
                    $extraServices[] = $detail->service_name;
                }
            } else {
                // This is a regular service
                if ($detail->relationLoaded('service') && $detail->service) {
                    $services[] = $detail->service->service;
                } elseif (!empty($detail->service_name)) {
                    $services[] = $detail->service_name;
                }
            }
        }

        // Remove duplicates and filter empty values
        $services = array_unique(array_filter($services));
        $extraServices = array_unique(array_filter($extraServices));

        return [
            'services' => $services,
            'extra_services' => $extraServices,
            'service_display' => implode(', ', $services),
            'extra_service_display' => implode(', ', $extraServices),
        ];
    }
}
