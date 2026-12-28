<?php

namespace App\Exports;

use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\Service;
use App\Models\ExtraService;
use App\Models\Product;
use App\Models\User;
use App\Services\SalesAmountCalculator;
use App\Services\Sales\SalesBookingCohortService;
use function App\Helpers\extractPhoneWithoutCountryCode;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class SalesReportExport implements FromGenerator, WithHeadings, WithMapping, WithStyles, WithEvents, WithStrictNullComparison
{
    protected $filters;
    private ?Collection $requestedLeadIds;

    public function __construct($filters = [], ?Collection $leadIds = null)
    {
        $this->filters = $filters;
        $this->requestedLeadIds = $leadIds;
    }

    private $leadBatchIds;
    private $referenceData;

    private function exportQuery()
    {
        $statusArray = array_intersect_key(
            LeadFollowup::statusLabels(),
            array_flip(LeadFollowup::SALES_REPORT_ROW_STATUSES)
        );

        // Build query with same filtering logic as controller
        $query = LeadFollowup::with([
            'enquiry.client.country',
            'enquiry.client.city',
            'enquiry.rideSegments',
            'enquiry.representative.userType',
            'followedBy.userType'
        ])->whereIn('status', array_keys($statusArray));

        $allowedRepresentativeIds = $this->filters['_allowed_representative_ids'] ?? null;
        if (array_key_exists('_allowed_representative_ids', $this->filters)) {
            if (empty($allowedRepresentativeIds) && $allowedRepresentativeIds !== null) {
                $query->whereRaw('1 = 0');
            } elseif ($allowedRepresentativeIds !== null) {
                $query->whereHas('enquiry', function ($leadQuery) use ($allowedRepresentativeIds) {
                    $leadQuery->whereIn('representative_user_id', $allowedRepresentativeIds);
                });
            }
        }

        if (!empty($this->filters['month']) || !empty($this->filters['year'])) {
            $year = !empty($this->filters['year']) ? (int) $this->filters['year'] : (int) now()->year;
            $month = !empty($this->filters['month']) ? (int) $this->filters['month'] : null;
            $from = $month
                ? Carbon::create($year, $month, 1)->startOfMonth()
                : Carbon::create($year, 1, 1)->startOfYear();
            $to = $month ? $from->copy()->endOfMonth() : $from->copy()->endOfYear();

            $query->whereIn(
                'lead_id',
                app(SalesBookingCohortService::class)->leadIdsForPeriod(
                    $from,
                    $to,
                    $allowedRepresentativeIds
                )
            );
        }

        // Sales Manager Filter
        if (!empty($this->filters['manager_user_id'])) {
            $managerUserId = $this->filters['manager_user_id'];
            $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerUserId);
            $assignedExecutiveIds = $assignedExecutives->pluck('id')->toArray();
            $assignedExecutiveIds[] = $managerUserId;

            $query->whereHas('enquiry', function ($q) use ($assignedExecutiveIds) {
                $q->whereIn('representative_user_id', $assignedExecutiveIds);
            });
        }

        // Apply filters
        if (!empty($this->filters['from_date'])) {
            $fromDate = Carbon::parse($this->filters['from_date'])->startOfDay();
            $query->whereHas('enquiry.rideSegments', function ($q) use ($fromDate) {
                $q->where('from_date', '>=', $fromDate);
            });
        }

        if (!empty($this->filters['to_date'])) {
            $toDate = Carbon::parse($this->filters['to_date'])->endOfDay();
            $query->whereHas('enquiry.rideSegments', function ($q) use ($toDate) {
                $q->where('to_date', '<=', $toDate);
            });
        }

        if (!empty($this->filters['from_create_date'])) {
            $fromDate = Carbon::parse($this->filters['from_create_date'])->startOfDay();
            $query->where('created_at', '>=', $fromDate);
        }

        if (!empty($this->filters['to_create_date'])) {
            $toDate = Carbon::parse($this->filters['to_create_date'])->endOfDay();
            $query->where('created_at', '<=', $toDate);
        }

        if (!empty($this->filters['service_name'])) {
            $serviceName = $this->filters['service_name'];
            $query->where(function ($q) use ($serviceName) {
                $q->where('service_ids', 'like', '%' . $serviceName . '%')
                    ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
            });
        }

        if (isset($this->filters['status']) && $this->filters['status'] != '') {
            $query->whereSalesReportStatus((int) $this->filters['status']);
        }

        if (!empty($this->filters['name'])) {
            $query->whereHas('enquiry.client', function ($q) {
                $q->where('name', 'like', '%' . $this->filters['name'] . '%');
            });
        }

        if (!empty($this->filters['email'])) {
            $query->whereHas('enquiry.client', function ($q) {
                $q->where('email', 'like', '%' . $this->filters['email'] . '%');
            });
        }

        if (!empty($this->filters['phone'])) {
            $query->whereHas('enquiry.client', function ($q) {
                $q->where('contact_number', 'like', '%' . $this->filters['phone'] . '%');
            });
        }

        if (!empty($this->filters['representative_user_id'])) {
            $representativeUserId = $this->filters['representative_user_id'];
            $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
                $q->where('representative_user_id', $representativeUserId);
            });
        }

        if (!empty($this->filters['product_id'])) {
            $query->whereHas('enquiry', function ($q) {
                $q->where('product_ids', 'like', '%' . $this->filters['product_id'] . '%');
            });
        }


        return $query;
    }

    public function generator(): \Generator
    {
        if ($this->requestedLeadIds !== null) {
            try {
                foreach ($this->requestedLeadIds->unique()->chunk(200) as $ids) {
                    $this->leadBatchIds = $ids;
                    foreach ($this->collection() as $row) yield $row;
                }
            } finally {
                $this->leadBatchIds = null;
            }
            return;
        }
        // Chunk lead IDs rather than follow-ups to preserve grouped amounts.
        $leadQuery = $this->exportQuery()->setEagerLoads([])
            ->select('lead_id')->selectRaw('MAX(created_at) AS latest_created_at')
            ->groupBy('lead_id')->orderByDesc('latest_created_at')->orderBy('lead_id');
        try {
            for ($page = 1; ; $page++) {
                $ids = (clone $leadQuery)->forPage($page, 200)->pluck('lead_id');
                if ($ids->isEmpty()) {
                    break;
                }
                $this->leadBatchIds = $ids;
                foreach ($this->collection() as $row) {
                    yield $row;
                }
            }
        } finally {
            $this->leadBatchIds = null;
        }
    }

    public function collection()
    {
        $statusArray = array_intersect_key(
            LeadFollowup::statusLabels(),
            array_flip(LeadFollowup::SALES_REPORT_ROW_STATUSES)
        );

        $query = $this->exportQuery();
        if ($this->leadBatchIds !== null) {
            $query->whereIn('lead_id', $this->leadBatchIds);
        } elseif ($this->requestedLeadIds !== null) {
            $query->whereIn('lead_id', $this->requestedLeadIds);
        }
        $allSalesData = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get();

        // Get all services, extra services, and products for reference
        [$allServices, $allExtraServices, $allProducts] = $this->referenceData ??= [
            Service::all()->keyBy('id'), ExtraService::all()->keyBy('id'), Product::all()->keyBy('id'),
        ];
        $leadIds = $allSalesData->pluck('lead_id')->filter()->unique()->values();
        $cancellationCharges = SalesAmountCalculator::cancellationChargesForLeads($leadIds);
        $followupIdsByLead = LeadFollowup::whereIn('lead_id', $leadIds)
            ->get(['id', 'lead_id'])
            ->groupBy('lead_id')
            ->map(fn($items) => $items->pluck('id'));
        $allFollowupIds = $followupIdsByLead->flatten()->unique()->values();
        $paymentsByFollowup = PaymentAuditTrail::whereIn('lead_followup_id', $allFollowupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->get()
            ->groupBy('lead_followup_id');
        // Only approved or effectively paid refunds reduce Sales Amount (shared rule); the
        // Sales-Adjusted Refund Amount column shows exactly these refunds (approved 2026-12-25).
        $deductibleRefundsByFollowup = \App\Models\LeadRefund::whereIn('lead_followup_id', $allFollowupIds)
            ->deductibleFromSalesAmount()
            ->get(['lead_followup_id', 'refund_amount'])
            ->groupBy('lead_followup_id')
            ->map(fn ($items) => (float) $items->sum('refund_amount'));
        $managerAssignments = \App\Models\SalesExecutiveAssignment::with('manager')
            ->whereIn('sales_executive_id', $allSalesData->pluck('enquiry.representative_user_id')->filter()->unique())
            ->where('status', 1)
            ->get()
            ->keyBy('sales_executive_id');

        // Capture filter month/year for use inside closure
        $filterMonth = !empty($this->filters['month']) ? $this->filters['month'] : null;
        $filterYear = !empty($this->filters['year']) ? $this->filters['year'] : null;

            $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads(
                $leadIds
            );

        // Process sales data
        $salesData = $allSalesData->groupBy('lead_id')->map(function ($group) use ($allServices, $allExtraServices, $allProducts, $statusArray, $filterMonth, $filterYear, $followupIdsByLead, $paymentsByFollowup, $deductibleRefundsByFollowup, $managerAssignments, $pricingSnapshots, $cancellationCharges) {
            $latest = $group->sortByDesc('created_at')->first();
            $bookingDate = $latest->created_at;
            if ($latest->isHistoricalRideRestoration()) {
                $bookingDate = $group->first(fn ($followup) => !$followup->isHistoricalRideRestoration())?->created_at
                    ?? $latest->enquiry?->created_at;
            }

            $pricingFollowup = $pricingSnapshots->get($latest->lead_id)
                ?? $latest;

            $client = $latest->enquiry->client ?? null;
            $ride = $latest->enquiry->rideSegments->first() ?? null;

            $totalAmount = SalesAmountCalculator::grossTotalForFollowup(
                $pricingFollowup
            );

            // Get ALL followup IDs for this lead (not just current group)
            // This is important because payment might be in an earlier followup
            $allFollowupIdsForLead = $followupIdsByLead->get($latest->lead_id, collect());

            // Get approved payments from ALL followups of this lead
            $approvedPayments = $allFollowupIdsForLead
                ->flatMap(fn($followupId) => $paymentsByFollowup->get($followupId, collect()));

            $totalReceived = $approvedPayments->sum('paid_amount');
            $pendingAmount = $totalAmount - $totalReceived;
            $deductibleRefund = $allFollowupIdsForLead
                ->sum(fn ($followupId) => (float) $deductibleRefundsByFollowup->get($followupId, 0));

            // A saved assessment replaces the booking basis before the fee deduction.
            $charge = $cancellationCharges->get($latest->lead_id);
            $salesAmount = SalesAmountCalculator::salesAmountForFollowup(
                $pricingFollowup,
                (float) $deductibleRefund,
                $charge === null ? null : (float) $charge
            );

            // Paid Date policy (identical to the HTML Sales Report, ReportController):
            // the FIRST SURVIVING approved receipt = earliest dated approved payment
            // that is not reversed ($approvedPayments are effective rows only); an
            // undated legacy survivor only when no dated one survives, shown by its
            // record date. This is a display date, independent of the filter, and
            // distinct from the cohort month (first approval incl. reversed), which
            // selects the rows. A booking with no surviving receipt still drops.
            // Shared rule (App\Support\SurvivingReceiptDate). 'N/A' = no surviving
            // receipt (row dropped below); 'Unknown' = survivor without any timestamp (kept).
            $paidDate = \App\Support\SurvivingReceiptDate::display($approvedPayments) ?? 'N/A';

            // Get sales person (representative)
            $salesPerson = $latest->enquiry->representative ?? null;
            $salesPersonName = $salesPerson ? $salesPerson->name : 'N/A';

            // Get manager name from SalesExecutiveAssignment table
            $managerName = 'N/A';
            if ($salesPerson) {
                $assignment = $managerAssignments->get($salesPerson->id);
                if ($assignment && $assignment->manager) {
                    $managerName = $assignment->manager->name;
                }
            }

            // Get product names
            $productNames = [];
            if (!empty($latest->enquiry->product_ids)) {
                $productIds = is_array($latest->enquiry->product_ids)
                    ? $latest->enquiry->product_ids
                    : json_decode($latest->enquiry->product_ids, true);
                if (is_array($productIds)) {
                    foreach ($productIds as $pid) {
                        if (isset($allProducts[$pid])) {
                            $productNames[] = $allProducts[$pid]->product;
                        }
                    }
                }
            }

            // Get service names
            $serviceNames = [];
            if (!empty($latest->service_ids)) {
                $serviceIds = is_array($latest->service_ids)
                    ? $latest->service_ids
                    : json_decode($latest->service_ids, true);
                if (is_array($serviceIds)) {
                    foreach ($serviceIds as $sid) {
                        if (isset($allServices[$sid])) {
                            $serviceNames[] = $allServices[$sid]->service;
                        }
                    }
                }
            }

            // Get extra service names
            $extraServiceNames = [];
            if (!empty($latest->extra_service_ids)) {
                $extraServiceIds = is_array($latest->extra_service_ids)
                    ? $latest->extra_service_ids
                    : json_decode($latest->extra_service_ids, true);
                if (is_array($extraServiceIds)) {
                    foreach ($extraServiceIds as $esid) {
                        if (isset($allExtraServices[$esid])) {
                            $extraServiceNames[] = $allExtraServices[$esid]->extra_service;
                        }
                    }
                }
            }

            return (object) [
                'lead_id' => (string) $latest->lead_id,
                'client_name' => $client->name ?? 'N/A',
                'email' => $client->email ?? 'N/A',
                'contact' => extractPhoneWithoutCountryCode($client->contact_number ?? ''),
                'received_amount' => $totalReceived,
                'pending_amount' => $pendingAmount,
                'total_amount' => $totalAmount,
                'refund_amount' => (float) $deductibleRefund,
                'sales_amount' => $salesAmount,
                'sales_person_name' => $salesPersonName,
                'product_name' => implode(', ', $productNames) ?: 'N/A',
                'service' => implode(', ', $serviceNames) ?: 'N/A',
                'extra_service' => implode(', ', $extraServiceNames) ?: 'N/A',
                'paid_date' => $paidDate,
                'ride_status' => $statusArray[$latest->status] ?? 'Unknown',
                'booking_date' => $bookingDate?->format('Y-m-d') ?? 'N/A',
                'service_date' => $ride && $ride->from_date ? $ride->from_date : 'N/A',
                'manager_name' => $managerName,
            ];
        })->filter(function ($row) {
            return isset($row->paid_date) && $row->paid_date !== 'N/A';
        })->values();

        return $salesData;
    }

    // Note: use global helper extractPhoneWithoutCountryCode() from App\Helpers\helper.php

    public function headings(): array
    {
        return [
            'Client Name',
            'Email',
            'Contact',
            'Customer Received Amount',
            'Customer Balance (Signed)',
            'Total Customer Amount',
            'Sales-Adjusted Refund Amount',
            'Sales Amount',
            'Sales Person Name',
            'Product Name',
            'Service',
            'Extra Service',
            'Paid Date',
            'Ride Status',
            'Booking Date',
            'Service Date',
            'Manager Name',
        ];
    }

    public function map($row): array
    {
        return [
            $row->client_name,
            $row->email,
            $row->contact,
            $row->received_amount,
            $row->pending_amount,
            $row->total_amount,
            $row->refund_amount,
            $row->sales_amount,
            $row->sales_person_name,
            $row->product_name,
            $row->service,
            $row->extra_service,
            $row->paid_date,
            $row->ride_status,
            $row->booking_date,
            $row->service_date,
            $row->manager_name,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            // Style the header row
            1 => [
                'font' => ['bold' => true, 'size' => 12],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4CAF50']
                ],
                'alignment' => [
                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                // Set specific column widths for readability
                $sheet = $event->sheet->getDelegate();
                $sheet->getColumnDimension('A')->setWidth(30); // Client Name
                $sheet->getColumnDimension('B')->setWidth(30); // Email
                $sheet->getColumnDimension('C')->setWidth(16); // Contact
                $sheet->getColumnDimension('D')->setWidth(16); // Received Amount
                $sheet->getColumnDimension('E')->setWidth(16); // Pending Amount
                $sheet->getColumnDimension('F')->setWidth(16); // Total Amount
                $sheet->getColumnDimension('G')->setWidth(16); // Refund Amount
                $sheet->getColumnDimension('H')->setWidth(16); // Sales Amount
                $sheet->getColumnDimension('I')->setWidth(20); // Sales Person
                $sheet->getColumnDimension('J')->setWidth(28); // Product Name
                $sheet->getColumnDimension('K')->setWidth(24); // Service
                $sheet->getColumnDimension('L')->setWidth(24); // Extra Service
                $sheet->getColumnDimension('M')->setWidth(14); // Paid Date
                $sheet->getColumnDimension('N')->setWidth(16); // Ride Status
                $sheet->getColumnDimension('O')->setWidth(14); // Booking Date
                $sheet->getColumnDimension('P')->setWidth(14); // Service Date
                $sheet->getColumnDimension('Q')->setWidth(20); // Manager Name

                // Add borders to all cells and format numbers/dates
                $lastRow = $sheet->getHighestRow();
                $sheet->getStyle('A1:Q' . $lastRow)->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                            'color' => ['rgb' => '000000'],
                        ],
                    ],
                ]);

                if ($lastRow < 2) {
                    return;
                }

                // Format numeric columns (D: Received, E: Pending, F: Total, G: Refund, H: Sales)
                $sheet->getStyle('D2:H' . $lastRow)
                    ->getNumberFormat()
                    ->setFormatCode(($this->filters['format'] ?? 'xlsx') === 'csv' ? '0.00' : '#,##0.00');

                // Ensure contact column is treated as text to avoid Excel formatting
                foreach ($sheet->getRowIterator(2, $lastRow) as $row) {
                    $cell = $sheet->getCell('C' . $row->getRowIndex());
                    $cell->setValueExplicit((string) $cell->getValue(), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            },
        ];
    }
}
