<?php

namespace App\Exports;

use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\Service;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\Payments\PaymentReferenceExtractor;
use App\Services\Payments\EffectivePaymentStatusResolver;

class PaymentReportExport extends DefaultValueBinder implements FromGenerator, WithHeadings, WithMapping, WithStyles, WithEvents, WithCustomValueBinder
{
    protected $filters;
    protected $servicesById;

    public function __construct($filters = [], private bool $matchReviewVisibility = false)
    {
        $this->filters = $filters;
    }

    private $leadBatchIds;
    private ?array $effectiveAffected = null;

    private function exportQuery()
    {
 
        $serviceDate = $this->filters['service_date'] ?? null;
        $serviceName = $this->filters['service_name'] ?? null;
        $status = $this->filters['status'] ?? null;
        $fromDate = $this->filters['from_date'] ?? null;
        $toDate = $this->filters['to_date'] ?? null;
        $approvedFrom = $this->filters['approved_from'] ?? null;
        $approvedTo = $this->filters['approved_to'] ?? null;
        $hasApprovalDateFilter = filled($approvedFrom) || filled($approvedTo);
         // Build query with same filtering logic as controller
         $query = LeadFollowup::with([
                'enquiry.client.country',
                'enquiry.client.city',
                'enquiry.rideSegments'
            ]);
         // Same payment rows as the list, including Approve All installments.
         \App\Support\PaymentReviewSearch::applyPaymentRows($query);
  
 
            // Apply service name filter
            if ($serviceName) {
                $query->where(function ($q) use ($serviceName) {
                    // Handle both array and JSON string formats
                    $q->where('service_ids', 'like', '%' . $serviceName . '%')
                        ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
                });
            }

            // Apply status filter
            if (
            $status !== null &&
            $status !== '' &&
            $status !== 'all'
        ) {
            $query->where('status', (int) $status);
        }

// Match PaymentReviewController date-filter semantics.
// from_date / to_date filter PAYMENT FOLLOW-UP created_at,
// not the ride date or approved-payment paid_date.

if ($fromDate && $toDate) {
    $query->whereBetween('created_at', [
        \Carbon\Carbon::parse($fromDate)->startOfDay(),
        \Carbon\Carbon::parse($toDate)->endOfDay(),
    ]);
} elseif ($fromDate) {
    $query->where(
        'created_at',
        '>=',
        \Carbon\Carbon::parse($fromDate)->startOfDay()
    );
} elseif ($toDate) {
    $query->where(
        'created_at',
        '<=',
        \Carbon\Carbon::parse($toDate)->endOfDay()
    );
}


if ($hasApprovalDateFilter) {
    $query->whereHas('paymentAuditTrail', function ($auditQuery) use (
        $approvedFrom,
        $approvedTo
    ) {
        $auditQuery->where(
            'payment_status',
            PaymentAuditTrail::STATUS_APPROVED
        );

        $auditQuery->whereExists(function ($eventQuery) use (
            $approvedFrom,
            $approvedTo
        ) {
            $eventQuery->selectRaw('1')
                ->from('activity_audits as approval_events')
                ->whereColumn(
                    'approval_events.entity_id',
                    'payment_audit_trail.id'
                )
                ->where(
                    'approval_events.entity_type',
                    PaymentAuditTrail::class
                )
                ->where('approval_events.module', 'payment')
                ->where('approval_events.action', 'approved');

            if ($approvedFrom) {
                $eventQuery->whereDate(
                    'approval_events.created_at',
                    '>=',
                    $approvedFrom
                );
            }

            if ($approvedTo) {
                $eventQuery->whereDate(
                    'approval_events.created_at',
                    '<=',
                    $approvedTo
                );
            }
        });
    });
}

// Match PaymentReviewController service_date filter.
// This filters by the ride segment's from_date.
if ($serviceDate) {
    $query->whereHas(
        'enquiry.rideSegments',
        function ($rideQuery) use ($serviceDate) {
            $rideQuery->whereDate(
                'from_date',
                $serviceDate
            );
        }
    );
}


$paymentStatus = $this->filters['payment_status'] ?? null;
$search = trim((string) ($this->filters['search'] ?? ''));

$referenceLeadIds = [];

if ($search !== '') {
    // Same search as the Payment Review list; LIKE wildcards are literal.
    $referenceLeadIds = \App\Support\PaymentReviewSearch::apply($query, $search);
}

if ($paymentStatus === 'approved') {
    $query->whereHas('paymentAuditTrail', function ($q) {
        $q->where(
            'payment_status',
            PaymentAuditTrail::STATUS_APPROVED
        );
    });
} elseif ($paymentStatus === 'rejected') {
    $query->whereHas('paymentAuditTrail', function ($q) {
        $q->where(
            'payment_status',
            PaymentAuditTrail::STATUS_REJECTED
        );
    });
} elseif ($paymentStatus === 'pending') {
    $query->whereDoesntHave('paymentAuditTrail', function ($q) {
        $q->withReversed()
            ->whereIn(
                'payment_status',
                PaymentAuditTrail::FINAL_REVIEW_STATUSES
            );
    });
}

// The Payment Review download must mirror the on-screen queue.
if (!$hasApprovalDateFilter && $this->matchReviewVisibility && (
    $status === null
    || (
        $status !== ''
        && $status !== 'all'
        && (string) $status !== '3'
        && (string) $status !== '4'
    )
)) {
    $visibleLeadIds = (clone $query)
        ->setEagerLoads([])
        ->select('lead_id')
        ->whereDoesntHave('paymentAuditTrail', function ($q) {
            $q->withReversed()
                ->whereIn(
                    'payment_status',
                    PaymentAuditTrail::FINAL_REVIEW_STATUSES
                );
        });

    $query->where(function ($q) use (
        $visibleLeadIds,
        $referenceLeadIds
    ) {
        $q->whereIn('lead_id', $visibleLeadIds);

        if (!empty($referenceLeadIds)) {
            $q->orWhereIn('lead_id', $referenceLeadIds);
        }
    });
}
        return $query;
    }

    public function generator(): \Generator
    {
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
                // T-064: one lookup per batch for leads with a reversed/deleted installment.
                $this->effectiveAffected = app(EffectivePaymentStatusResolver::class)->affectedAmong($ids);
                foreach ($this->collection() as $row) {
                    yield $row;
                }
            }
        } finally {
            $this->leadBatchIds = null;
            $this->effectiveAffected = null;
        }
    }

    /**
     * T-064: Status column label. Leads without a reversed/deleted installment
     * keep the stored follow-up label unchanged.
     */
    private function statusLabel(array $row, string $storedLabel): string
    {
        if (!is_numeric($row['status'] ?? null) || empty($row['lead_id'])) {
            return $storedLabel;
        }

        return app(EffectivePaymentStatusResolver::class)
            ->label((string) $row['lead_id'], (int) $row['status'], $storedLabel, $this->effectiveAffected);
    }

    public function collection()
    {
        $status = $this->filters['status'] ?? null;
        $this->servicesById = Service::select('id', 'service')->get()->keyBy('id');
        $exportData = collect();
        $query = $this->exportQuery();
        if ($this->leadBatchIds !== null) {
            $query->whereIn('lead_id', $this->leadBatchIds);
        }

            $allPayments = $query->orderBy('created_at', 'desc')->get();


$batchLeadIds = $allPayments
    ->pluck('lead_id')
    ->filter()
    ->unique()
    ->values();

$referencesByLead = PaymentAuditTrail::withReversed()
    ->join(
        'lead_followups as reference_followups',
        'reference_followups.id',
        '=',
        'payment_audit_trail.lead_followup_id'
    )
    ->whereIn('reference_followups.lead_id', $batchLeadIds)
    ->get([
        'reference_followups.lead_id',
        PaymentAuditTrail::hasPaymentReferenceColumn()
            ? 'payment_audit_trail.payment_reference'
            : DB::raw('NULL AS payment_reference'),
        'payment_audit_trail.narration',
    ])
    ->groupBy('lead_id')
    ->map(function ($audits) {
        return $audits
            ->flatMap(fn ($audit) =>
                PaymentReferenceExtractor::forPayment(
                    $audit->payment_reference,
                    $audit->narration
                )
            )
            ->unique()
            ->values()
            ->all();
    });
            // T-069: Current booking price comes from the latest valid
            // pricing revision, not the latest payment submission.
            $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads(
                $allPayments->pluck('lead_id')
            );
            $followupIds = $allPayments->pluck('id')->filter()->unique()->values();
            $approvedByLead = app(\App\Services\EffectiveCustomerPayments::class)
    ->approvedTotalsByLead($batchLeadIds);
            $latestAuditByFollowup = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                ->orderBy('created_at', 'desc')
                ->get()
                ->groupBy('lead_followup_id')
                ->map(fn($items) => $items->first());

            // Group by lead_id and process
            $payments = $allPayments
                ->groupBy('lead_id')
                ->map(function ($group) use (
                    $exportData,
                    $approvedByLead,
                    $latestAuditByFollowup,
                    $pricingSnapshots,
                    $referencesByLead,
                ) {
                    // Get the latest followup entry
                    $latest = $group->sortByDesc('created_at')->first();
                    $client = $latest->enquiry->client ?? null;
                    $ride = $latest->enquiry->rideSegments->first() ?? null;
                    $pricingSnapshot = $pricingSnapshots->get($latest->lead_id);

                    $totalAmount = $pricingSnapshot !== null
                        ? (float) $pricingSnapshot->total_amount
                        : (float) ($latest->total_amount ?? 0);

                    // Calculate received amount only from approved payments (audit trail status = 1)
                   $totalReceived = round((float) $approvedByLead->get($latest->lead_id, 0), 2);

                    // Determine payment status based on approved amount
                    $paymentStatus = 'Unpaid';
                    if ($totalReceived >= $totalAmount && $totalAmount > 0) {
                        $paymentStatus = 'Full Paid';
                    } elseif ($totalReceived > 0) {
                        $paymentStatus = 'Partial Paid';
                    }

                    // Get latest audit trail
                    $latestAudit = $latestAuditByFollowup->get($latest->id);

                    // Determine audit status: prefer latest audit, but if total received meets or
                    // exceeds total amount treat it as approved so the UI shows completed.
                    $auditStatus = $latestAudit ? $latestAudit->payment_status : null;
                    if ($totalAmount > 0 && $totalReceived >= $totalAmount) {
                        $auditStatus = 1; // approved
                    }

                    $exportData->push([
                        'followup_id' => $latest->id,
                        'lead_id' => $latest->lead_id,
                        'first_name' => $client->name ?? '',
                        'phone_number' => $client->contact_number ?? '',
                        'email' => $client->email ?? '',
                        'whatsapp_number' => $client->alternate_number ?? '',
                        'address' => $client->address ?? '',
                        'country_name' => $client->country->name ?? 'N/A',
                        'city_name' => $client->city->name ?? 'N/A',
                        'from_date' => $ride->from_date ?? null,
                        'to_date' => $ride->to_date ?? null,
                        'from_place' => $ride->from_place ?? '',
                        'to_place' => $ride->to_place ?? '',
                        'total_amount' => $totalAmount,
                        'received_amount' => $totalReceived, // Only approved payments
                        'balance' => $totalAmount - $totalReceived,
                        'status' => $latest->status ?? 'pending',
                        'created_at' => $latest->created_at,
                        'payment_status' => $paymentStatus,
                        'service_ids' => $latest->service_ids,
                        'audit_status' => $auditStatus,
                        'payment_references' => $referencesByLead->get(
                            $latest->lead_id,
                            []
                        ),
                    ]);

                    return [
                       'followup_id' => $latest->id,
                        'lead_id' => $latest->lead_id,
                        'first_name' => $client->name ?? '',
                        'phone_number' => $client->contact_number ?? '',
                        'email' => $client->email ?? '',
                        'whatsapp_number' => $client->alternate_number ?? '',
                        'address' => $client->address ?? '',
                        'country_name' => $client->country->name ?? 'N/A',
                        'city_name' => $client->city->name ?? 'N/A',
                        'from_date' => $ride->from_date ?? null,
                        'to_date' => $ride->to_date ?? null,
                        'from_place' => $ride->from_place ?? '',
                        'to_place' => $ride->to_place ?? '',
                        'total_amount' => $totalAmount,
                        'received_amount' => $totalReceived, // Only approved payments
                        'balance' => $totalAmount - $totalReceived,
                        'status' => $latest->status ?? 'pending',
                        'created_at' => $latest->created_at,
                        'payment_status' => $paymentStatus,
                        'service_ids' => $latest->service_ids,
                        'audit_status' => $auditStatus,
                        'payment_references' => $referencesByLead->get(
                        $latest->lead_id,
                        []
                        ),
                    ];
                })
                ->values(); // Reset keys for view

           
        if (!$this->matchReviewVisibility && (int) $status !== LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED) {
            return $exportData->filter(fn ($row) =>
                $row['total_amount'] <= 0 || $row['received_amount'] < $row['total_amount']
            )->values();
        }

        return $exportData;
  
    }


    public function headings(): array
{
    return [
        'S. No',
        'Name',
        'Phone',
        'Service Date',
        'Service',
        'Payment Reference',
        'Customer Received Amount',
        'Total Customer Amount',
        'Status',
        'Payment Status',
    ];
}

    public function map($row): array
    {
        static $index = 0;
        $index++;
        $followupStatusLabels = LeadFollowup::statusLabels();
        $payment_status = 'Pending';
       
        if(isset($row['audit_status'])){
            $received = (float) $row['received_amount'];
            $total = (float) $row['total_amount'];
            if($row['audit_status'] == PaymentAuditTrail::STATUS_APPROVED && $received >= $total && $total > 0){
                $payment_status = 'Approved';
            }elseif($row['audit_status'] == PaymentAuditTrail::STATUS_REJECTED){
                $payment_status = 'Rejected';
            }
        }

        $services =  'N/A';
        $serviceIds = is_string($row['service_ids']) ? json_decode($row['service_ids'], true) : $row['service_ids'];

        if ($serviceIds) {
            $services = collect($serviceIds)
                ->map(fn($id) => $this->servicesById->get((string) $id) ?? $this->servicesById->get($id))
                ->filter()
                ->pluck('service')
                ->toArray();

            $services = Str::limit(implode(', ', $services), 50); // yaha limit laga diya
        }

        return [
            $index,
            $row['first_name'],
            $row['phone_number'],
            $row['from_date']
                ? \Carbon\Carbon::parse($row['from_date'])->format('d-m-Y')
                : 'N/A',
            $services,
            implode(', ', $row['payment_references'] ?? []),
            '₹' . number_format($row['received_amount'], 2),
            '₹' . number_format($row['total_amount'], 2),
            $this->statusLabel($row, $followupStatusLabels[$row['status']] ?? 'Unknown'),
            $payment_status,
        ];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if ($cell->getColumn() === 'F' && is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet)
    {
        // Minimal static styles here; AfterSheet will apply full formatting
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

      public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                // Apply header style: bold white text on blue background
                $sheet->getStyle('A1:J1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '4F81BD']
                    ],
                ]);

                // Set sensible column widths
                $sheet->getColumnDimension('A')->setWidth(8);   // S. No
                $sheet->getColumnDimension('B')->setWidth(30);  // Name
                $sheet->getColumnDimension('C')->setWidth(20);  // phone
                $sheet->getColumnDimension('D')->setWidth(20);  // service date
                $sheet->getColumnDimension('E')->setWidth(25);  // service
                $sheet->getColumnDimension('F')->setWidth(35); // Reference
                $sheet->getColumnDimension('G')->setWidth(25); // Received
                $sheet->getColumnDimension('H')->setWidth(25); // Total
                $sheet->getColumnDimension('I')->setWidth(18); // Status
                $sheet->getColumnDimension('J')->setWidth(18); // Payment status
          

                
                // Apply number formats and alignment for data rows
                $highestRow = $sheet->getHighestRow();
                $dataRange = 'A2:J' . $highestRow;

                // Center serial number
                $sheet->getStyle('A2:A' . $highestRow)
                    ->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

                // Left-align Status and Payment Status
                $sheet->getStyle('I2:J' . $highestRow)
                    ->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);

                // Right-align Received Amount and Total Amount
                $sheet->getStyle('G2:H' . $highestRow)
                    ->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);

                // Enable filtering across all 10 columns
                $sheet->setAutoFilter('A1:J' . $highestRow);

                // Freeze the header row
                $sheet->freezePane('A2');

            },
        ];
    }
}
