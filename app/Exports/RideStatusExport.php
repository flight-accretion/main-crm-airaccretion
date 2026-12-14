<?php

namespace App\Exports;

use App\Models\Service;
use App\Models\ExtraService;
use App\Models\PaymentAuditTrail;
use App\Models\Invoice;
use App\Models\Voucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromGenerator;
use App\Exports\Concerns\StreamsLeadGroups;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use App\Models\LeadFollowup;

class RideStatusExport implements FromGenerator, WithHeadings, WithMapping, WithStyles, WithEvents
{
    use StreamsLeadGroups;

    protected $filters;
    protected $exportData = [];

    public function __construct($filters = [])
    {
        $this->filters = $filters;
    }

    /**
     * Prepare export data using the same logic as rideStatus() controller method
     */
    private function exportQuery()
    {
        return app(\App\Services\Rides\RideStatusQuery::class)->build($this->filters);
    }

    private function prepareData()
    {
        $ridesQuery = $this->exportQuery();
        if ($this->leadBatchIds !== null) {
            $ridesQuery->whereIn('lead_id', $this->leadBatchIds);
        }
        // Get and group by lead_id (CRITICAL: group after query, not in DB)
        $rides = $ridesQuery->orderBy('created_at', 'desc')->get()->groupBy('lead_id');

        // Batch-load authoritative current pricing revisions.
            $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads(
                $rides->keys()
            );

        // T-064: one query for the batch; leads with a reversed/deleted installment export their effective payment status.
        $effectiveStatusResolver = app(\App\Services\Payments\EffectivePaymentStatusResolver::class);
        $effectiveAffectedLeads = $effectiveStatusResolver->affectedAmong($rides->keys());

        // Transform the grouped data (same as controller)
        $processedData = [];
        foreach ($rides as $leadId => $rideGroup) {
            $mainRide = $rideGroup->first();
            $lead = $mainRide->enquiry;
            $client = $lead->client ?? null;
            $latestFollowup = $lead->leadFollowups->first(fn ($followup) => !in_array((int) $followup->status, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true));

            // Get service names from latest followup
            $serviceNames = [];
            $extraServiceNames = [];
            if ($latestFollowup && $latestFollowup->service_ids) {
                $serviceIds = is_array($latestFollowup->service_ids)
                    ? $latestFollowup->service_ids
                    : json_decode($latestFollowup->service_ids, true);
                if ($serviceIds) {
                    $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                }
            }

            // Get extra service names from latest followup
            if ($latestFollowup && $latestFollowup->extra_service_ids) {
                $extraServiceIds = is_array($latestFollowup->extra_service_ids)
                    ? $latestFollowup->extra_service_ids
                    : json_decode($latestFollowup->extra_service_ids, true);
                if ($extraServiceIds) {
                    $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                }
            }

            // Calculate total amount
            // T-069: Respect explicit zero-price voucher corrections.
                $pricingSnapshot = $pricingSnapshots->get($leadId);

                $totalAmount = $pricingSnapshot !== null
                    ? (float) $pricingSnapshot->total_amount
                    : 0.0;

            // Get total received amount from approved payment audit trail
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

            // Get all rides for this lead
            $allRides = $rideGroup->sortBy('from_date')->values();

            $currentStatus = $latestFollowup ? $latestFollowup->status : 6;
            $effectiveStatus = isset($effectiveAffectedLeads[(string) $leadId])
                ? $effectiveStatusResolver->effectiveStatus((string) $leadId, (int) $currentStatus)
                : $currentStatus;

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
            if ($lead->representative) {
                $assignedRep = $lead->representative->name ?? 'N/A';
            }

            // Get created date
            $createdDate = $lead->created_at ? $lead->created_at->format('d-m-Y') : 'N/A';

            $processedData[] = (object) [
                'id' => $mainRide->id,
                'lead_id' => $leadId,
                'invoice_id' => $invoiceId,
                'vendor_name' => $vendorName,
                'assigned_rep' => $assignedRep,
                'created_date' => $createdDate,
                'client_name' => $client ? $client->name : 'N/A',
                'company_name' => $client ? ($client->company_name ?: 'N/A') : 'N/A',
                'gst_number' => $client ? ($client->gst_number ?: 'N/A') : 'N/A',
                'contact_number' => $client ? $client->contact_number : 'N/A',
                'service_date' => $allRides->first()->from_date ? $allRides->first()->from_date->format('d-m-Y') : 'N/A',
                'service_names' => implode(', ', $serviceNames),
                'extra_service_names' => implode(', ', $extraServiceNames),
                'total_amount' => $totalAmount,
                'received_amount' => $totalReceivedAmount,
                'balance_amount' => $balanceAmount,
                'payment_method' => $paymentMethod,
                'status' => $currentStatus,
                'status_text' => $effectiveStatus === \App\Services\Payments\EffectivePaymentStatusResolver::PAYMENT_VOIDED
                    ? \App\Services\Payments\EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL
                    : $this->getStatusText($effectiveStatus),
            ];
        }

        $this->exportData = $processedData;
    }

    private function getStatusText($status)
    {
        $statusMap = [
            1 => 'Active',
            2 => 'Cancelled',
            3 => 'Full Payment Received',
            4 => 'Partial Payment Received',
            5 => LeadFollowup::statusLabels()[LeadFollowup::STATUS_RIDE_COMPLETED],
            7 => 'Reschedule',
            8 => 'Approved',
        ];
        return $statusMap[$status] ?? 'Unknown';
    }

    public function collection()
    {
        $this->prepareData();
        return collect($this->exportData);
    }

    public function headings(): array
    {
        return [
            'S.No',
            'Client Name',
            'Company Name',
            'GST Number',
            'Phone',
            'Service Date',
            'Services',
            'Invoice ID',
            'Vendor Name',
            'Assigned Rep',
            'Created Date',
            'Customer Received Amount / Total Customer Amount',
            'Status',
            'Pending Amount',
        ];
    }

    public function map($row): array
    {
        static $count = 0;
        $count++;

        return [
            $count,
            $row->client_name,
            $row->company_name,
            $row->gst_number,
            $row->contact_number,
            $row->service_date,
            $row->service_names,
            $row->invoice_id,
            $row->vendor_name,
            $row->assigned_rep,
            $row->created_date,
            '₹' . number_format($row->received_amount, 2) . '/₹' . number_format($row->total_amount, 2),
            $row->status_text,
            $row->balance_amount,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '4472C4']],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $event->sheet->getColumnDimension('A')->setWidth(8);
                $event->sheet->getColumnDimension('B')->setWidth(15);
                $event->sheet->getColumnDimension('C')->setWidth(20);
                $event->sheet->getColumnDimension('D')->setWidth(18);
                $event->sheet->getColumnDimension('E')->setWidth(15);
                $event->sheet->getColumnDimension('F')->setWidth(20);
                $event->sheet->getColumnDimension('G')->setWidth(18);
                $event->sheet->getColumnDimension('H')->setWidth(15);
                $event->sheet->getColumnDimension('I')->setWidth(25);
                $event->sheet->getColumnDimension('J')->setWidth(20);
                $event->sheet->getColumnDimension('K')->setWidth(18);
                $event->sheet->getColumnDimension('L')->setWidth(20);
                $event->sheet->getColumnDimension('M')->setWidth(18);
            },
        ];
    }
}
