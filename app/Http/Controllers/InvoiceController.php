<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Voucher;
use App\Services\Reports\ProfitLossSummaryService;
use App\Models\Lead;
use App\Models\Client;
use App\Models\LeadPayment;
use App\Models\LeadPaymentDetail;
use App\Models\LeadVendorPayment;
use App\Models\Service;
use App\Models\ExtraService;
use App\Models\PaymentAuditTrail;
use App\Models\LeadFollowup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use App\Services\ActivityAuditService;
use App\Models\InvoiceRegenerationLog;
use App\Models\UserType;
use App\Services\Operations\InvoiceVendorBillService;
use App\Models\InvoiceVersion;
use Illuminate\Support\Facades\Storage;
use App\Services\EffectiveCustomerPayments;

class InvoiceController extends Controller
{
    private function voucherIsInvoiceReady(Voucher $voucher): bool
    {
        $voucher->loadMissing('lead.leadFollowups');

        if (!$voucher->lead) {
            return false;
        }

        $followupIds = $voucher->lead->leadFollowups->pluck('id');

        if ($followupIds->isEmpty()) {
            return false;
        }

        $query = PaymentAuditTrail::query()
            ->whereIn('lead_followup_id', $followupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where(function ($query) {
                $query->where('paid_amount', '>', 0);

                if (Schema::hasColumn('payment_audit_trail', 'amount_received')) {
                    $query->orWhere('amount_received', '>', 0);
                }
            });

        return $query->exists();
    }

    private function invoiceIsFinalized(?Invoice $invoice): bool
    {
        return $invoice && (int) $invoice->status === 2;
    }

    private function ensureVoucherCanRenderInvoice(Voucher $voucher): void
    {
        if (LeadVendorPayment::duplicateParentVendorIds($voucher->id)->isEmpty()) {
            return;
        }

        $message = 'Financial Review Required. This voucher has duplicate vendor-payment records. '
            .'Ask Accounts to reconcile the voucher before generating a current invoice.';

        throw new HttpResponseException(request()->expectsJson()
            ? response()->json(['success' => false, 'message' => $message], 422)
            : redirect()->route('admin.account.invoices')->with('error', $message));
    }

    /**
     * Display a listing of invoices.
     */
    public function index(Request $request)
    {
        $request->validate(array_fill_keys(['invoice_created_from', 'invoice_created_to', 'finalized_from', 'finalized_to', 'service_from', 'service_to'], 'nullable|date_format:Y-m-d'));
        try {
            // Get query parameters for filtering
            $clientId = $request->input('client_id');
            $serviceName = $request->input('service_name');
            $status = $request->input('status');
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $serviceDate = $request->input('service_date');
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);

            // Build base voucher query
            $query = Voucher::with([
                'invoice',
                'lead.client.country',
                'lead.client.city',
                'lead.representative',
                'lead.rideSegments',
                'lead.leadFollowups' => function($q) {
                    $q->whereNotNull('received_amount')
                      ->where('received_amount', '>', 0)
                      ->orderBy('created_at', 'desc');
                },
                'vendorPayments.vendor',
                'vendorPayments.paymentDetails.service',
                'vendorPayments.paymentDetails.extraService',
                'paymentDetails.service',
                'paymentDetails.extraService',
                    'service',
                    'leadPassengers'
                ]);

            // Only include vouchers that have associated payments
            $query->whereHas('lead.leadFollowups', function ($q) {
                $q->whereNotNull('received_amount')
                  ->where('received_amount', '>', 0);
            });

            // Keep pagination aligned with rendered invoice rows by applying
            // invoice eligibility before paginate(), not inside the display loop.
            $query->whereHas('lead.client')
    ->whereHas('lead.leadFollowups', function ($q) {
        $q->where(
            'status',
            LeadFollowup::STATUS_CONFIRMED
        );
    });

            // Date filters
            // Service Date should filter vouchers by the ride's from_date (service date), not the voucher created_at
            if ($serviceDate) {
                try {
                    $query->whereHas('lead.rideSegments', function ($q) use ($serviceDate) {
                        $q->whereDate('from_date', Carbon::parse($serviceDate)->toDateString());
                    });
                } catch (\Exception $e) {
                    // ignore invalid date
                }
            } else {
                if ($fromDate && $toDate) {
                    $query->whereBetween('created_at', [
                        Carbon::parse($fromDate)->startOfDay(),
                        Carbon::parse($toDate)->endOfDay()
                    ]);
                } elseif ($fromDate) {
                    $query->where('created_at', '>=', Carbon::parse($fromDate)->startOfDay());
                } elseif ($toDate) {
                    $query->where('created_at', '<=', Carbon::parse($toDate)->endOfDay());
                }
            }

            // Client filter
            if ($clientId) {
                $query->whereHas('lead.client', function ($q) use ($clientId) {
                    $q->where('id', $clientId);
                });
            }

            if ($request->filled('search')) {
                $search = trim($request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('naration', 'ilike', '%' . $search . '%')
                        ->orWhereHas('invoice', function ($invoiceQuery) use ($search) {
                            $invoiceQuery->where('invoice_id', 'ilike', '%' . $search . '%');
                        })
                        ->orWhereHas('lead', function ($leadQuery) use ($search) {
                            $leadQuery->where('description', 'ilike', '%' . $search . '%')
                                ->orWhere('occasion', 'ilike', '%' . $search . '%')
                                ->orWhereHas('client', function ($clientQuery) use ($search) {
                                    $clientQuery->where('name', 'ilike', '%' . $search . '%')
                                        ->orWhere('company_name', 'ilike', '%' . $search . '%')
                                        ->orWhere('gst_number', 'ilike', '%' . $search . '%')
                                        ->orWhere('email', 'ilike', '%' . $search . '%')
                                        ->orWhere('contact_number', 'ilike', '%' . $search . '%')
                                        ->orWhere('alternate_number', 'ilike', '%' . $search . '%');
                                })
                                ->orWhereHas('representative', function ($repQuery) use ($search) {
                                    $repQuery->where('name', 'ilike', '%' . $search . '%');
                                })
                                ->orWhereHas('rideSegments', function ($rideQuery) use ($search) {
                                    $rideQuery->where('from_place', 'ilike', '%' . $search . '%')
                                        ->orWhere('to_place', 'ilike', '%' . $search . '%');
                                });
                        })
                        ->orWhereHas('paymentDetails.service', function ($serviceQuery) use ($search) {
                            $serviceQuery->where('service', 'ilike', '%' . $search . '%');
                        })
                        ->orWhereHas('paymentDetails.extraService', function ($extraServiceQuery) use ($search) {
                            $extraServiceQuery->where('extra_service', 'ilike', '%' . $search . '%');
                        })
                        ->orWhereHas('vendorPayments.vendor', function ($vendorQuery) use ($search) {
                            $vendorQuery->where('name', 'ilike', '%' . $search . '%')
                                ->orWhere('email', 'ilike', '%' . $search . '%')
                                ->orWhere('contact_number', 'ilike', '%' . $search . '%');
                        });
                });
            }

            // Service filter
            if ($serviceName) {
                $query->whereHas('lead', function ($q) use ($serviceName) {
                    $q->where('service_ids', 'like', '%' . $serviceName . '%')
                      ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
                });
            }

            foreach (['invoice_created' => 'created_at', 'finalized' => 'finalized_date'] as $prefix => $column) {
                if ($request->filled($prefix.'_from') || $request->filled($prefix.'_to')) {
                    $query->whereHas('invoice', function ($invoiceQuery) use ($request, $prefix, $column) {
                        if ($request->filled($prefix.'_from')) $invoiceQuery->whereDate($column, '>=', $request->input($prefix.'_from'));
                        if ($request->filled($prefix.'_to')) $invoiceQuery->whereDate($column, '<=', $request->input($prefix.'_to'));
                    });
                }
            }
            if ($request->filled('service_from') || $request->filled('service_to')) {
                $query->whereHas('lead.rideSegments', function ($rideQuery) use ($request) {
                    if ($request->filled('service_from')) $rideQuery->whereDate('from_date', '>=', $request->input('service_from'));
                    if ($request->filled('service_to')) $rideQuery->whereDate('from_date', '<=', $request->input('service_to'));
                });
            }
            $invoiceStats = [
                'total' => (clone $query)->count(),
                'awaiting' => (clone $query)->whereDoesntHave('invoice')->count(),
                'generated' => (clone $query)->whereHas('invoice', fn ($q) => $q->where('status', 1))->count(),
                'finalized' => (clone $query)->whereHas('invoice', fn ($q) => $q->where('status', 2))->count(),
            ];

            // Invoice status handling:
            // - If explicit status filter provided, honor it:
            //     '2' or 'completed' => show only finalized (invoice.status = 2)
            //     '1' or 'active'    => show only active (invoice.status = 1) or vouchers without invoice
            // - If no status filter provided, exclude finalized invoices by default
            if ($status) {
                if ($status === 'awaiting') {
                    $query->whereDoesntHave('invoice');
                } elseif ($status === 'generated') {
                    $query->whereHas('invoice', fn ($q) => $q->where('status', 1));
                } elseif ($status === 'completed' || $status == 2 || $status === '2') {
                    $query->whereHas('invoice', function ($q) {
                        $q->where('status', 2);
                    });
                } elseif ($status === 'active' || $status == 1 || $status === '1') {
                    $query->where(function($q) {
                        $q->whereDoesntHave('invoice')
                          ->orWhereHas('invoice', function($qq) { $qq->where('status', 1); });
                    });
                } else {
                    // leave other (payment) status filtering to existing logic if any
                }
            } else {
                // Default: don't show finalized invoices (status = 2)
                $query->where(function($q) {
                    $q->whereDoesntHave('invoice')
                      ->orWhereHas('invoice', function($qq) { $qq->where('status', '!=', 2); });
                });
            }

            $vouchers = $query->orderBy('created_at', 'desc')
                ->paginate($perPage)
                ->appends($request->query());
$latestInvoiceVersions = collect();

if (Schema::hasTable('invoice_versions')) {
    $invoiceIds = $vouchers->getCollection()
        ->pluck('invoice.id')
        ->filter()
        ->unique()
        ->values()
        ->all();

    if (!empty($invoiceIds)) {
        $latestInvoiceVersions = InvoiceVersion::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->orderByDesc('version_number')
            ->get()
            ->unique('invoice_id')
            ->keyBy('invoice_id');
    }
}
            $invoicesData = collect();
            foreach ($vouchers as $voucher) {
                $lead = $voucher->lead;
                $client = $lead->client ?? null;
                if (!$client) continue;

                // Get latest payment (only followups that have received_amount > 0)
                $latestPayment = $lead->leadFollowups()
                    ->whereNotNull('received_amount')
                    ->where('received_amount', '>', 0)
                    ->orderBy('created_at', 'desc')
                    ->first();
                if (!$latestPayment) continue;


                $requiresReview = $voucher->vendorPayments->toBase()->duplicatesStrict('vendor_id')->isNotEmpty();
                $totalAmount = null;
                if (!$requiresReview) {
                    $voucherInvoiceData = $this->getVoucherCustomerInvoiceData($voucher);
                    $voucherTotal = !empty($voucherInvoiceData['items'])
                        ? (float) $voucherInvoiceData['total_amount']
                        : $this->fallbackInvoiceBookingTotal($lead, $latestPayment);
                    $discountInfo = $this->reconciledInvoiceDiscount($lead, $voucherTotal);
                    $totalAmount = round((float) ($discountInfo['net'] ?? $voucherTotal), 2);
                }
                $totalReceived = (float) app(EffectiveCustomerPayments::class)
                    ->approvedForLead((string) $lead->id);

                $paymentStatus = 'Unpaid';
                if ($requiresReview) {
                    $paymentStatus = 'Financial Review Required';
                } elseif ($totalReceived >= $totalAmount && $totalAmount > 0) {
                    $paymentStatus = 'Full Paid';
                } elseif ($totalReceived > 0) {
                    $paymentStatus = 'Partial Paid';
                }

                $serviceInfo = $this->getServiceInformation($lead, $voucher);
                $vendorInfo = $requiresReview ? [] : $this->getVendorInformation($voucher);
                $currentPricing = LeadFollowup::latestPricingSnapshot(
                (string) $lead->id
               );

                $profitLoss = $requiresReview ? null : app(ProfitLossSummaryService::class)
                    ->forFollowup($currentPricing ?? $latestPayment)['booking_profit'];
                $rideInfo = $this->getRideInformation($lead);
                $allRides = $this->getAllRideSegments($lead);
                $existingInvoiceModel = Invoice::where('voucher_id', $voucher->id)->first();
                $displayCompanyName = $existingInvoiceModel ? ($existingInvoiceModel->company_name ?: 'N/A') : ($client->company_name ?: 'N/A');
                $displayGstNumber = $existingInvoiceModel ? ($existingInvoiceModel->gst_number ?: 'N/A') : ($client->gst_number ?: 'N/A');

                $invoiceData = [
                    'id' => $voucher->id,
                    'client' => [
                        'name' => $client->name,
                        'company_name' => $client->company_name,
                        'gst_number' => $client->gst_number,
                        'email' => $client->email,
                        'phone' => $client->contact_number,
                        'whatsapp' => $client->alternate_number ?? $client->alternate_number,
                        'country' => $client->country->country ?? 'N/A',
                        'city' => $client->city->city ?? 'N/A',
                        'address' => $client->address ?? 'N/A'
                    ],
                    'invoice_company_name' => $displayCompanyName,
                    'invoice_gst_number' => $displayGstNumber,
                    'sales_person_name' => $lead->representative->name ?? 'N/A',
                    'service' => $serviceInfo,
                    'ride' => $rideInfo,
                    'all_rides' => $allRides,
                    'vendor' => $vendorInfo,
                    'payment' => [
                        'total_amount' => $totalAmount,
                        'received_amount' => $totalReceived,
                        'balance' => $requiresReview ? null : $totalAmount - $totalReceived,
                        'status' => $paymentStatus,
                        'latest_payment_date' => $latestPayment->created_at ?? null
                    ],
                    'profit_loss' => $profitLoss,
                    'status' => $paymentStatus,
                    'created_at' => $voucher->created_at
                ];

                // Attach existing invoice metadata so view can disable quick-generate button
                $invoiceData['existing_invoice'] = $existingInvoiceModel ? true : false;
                $invoiceData['existing_invoice_id'] = $existingInvoiceModel->invoice_id ?? null;
                $invoiceData['invoice_status'] = $existingInvoiceModel ? (int) $existingInvoiceModel->status : null;
                $invoiceData['invoice_created_at'] = $existingInvoiceModel?->created_at;
                $invoiceData['finalized_date'] = $existingInvoiceModel?->finalized_date;
$invoiceSyncStatus = 'not_generated';
$savedInvoiceAmount = null;
$latestInvoiceVersion = null;

if ($existingInvoiceModel) {
    $invoiceSyncStatus = 'legacy_unverified';

    $latestVersion = $latestInvoiceVersions->get(
        $existingInvoiceModel->id
    );

    if ($latestVersion) {
        $savedInvoiceAmount = round(
            (float) $latestVersion->customer_amount,
            2
        );

        $latestInvoiceVersion = (int) $latestVersion->version_number;

        $invoiceSyncStatus = abs(
            $totalAmount - $savedInvoiceAmount
        ) > 0.01
            ? 'regeneration_required'
            : 'amount_matched';
    }
}

$invoiceData['invoice_sync_status'] = $requiresReview ? 'financial_review_required' : $invoiceSyncStatus;
$invoiceData['saved_invoice_amount'] = $savedInvoiceAmount;
$invoiceData['latest_invoice_version'] = $latestInvoiceVersion;
                $invoicesData->push($invoiceData);
            }

            $clients = Client::where('status', 1)->select('id', 'name')->get();
            $services = Service::where('status', 1)->select('id', 'service')->get();
            return view('admin.account.invoices.invoices', compact('invoicesData', 'vouchers', 'clients', 'services', 'invoiceStats'));
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@index: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'An error occurred while loading invoices.');
        }
    }

    /**
     * Show specific invoice details.
     */
    public function show($id)
    {
        try {
            $voucher = Voucher::with([
                'lead.client.country',
                'lead.client.city',
                'lead.rideSegments',
                'lead.leadFollowups' => function($q) {
                    $q->whereNotNull('received_amount')
                      ->where('received_amount', '>', 0)
                      ->orderBy('created_at', 'desc');
                },
                'vendorPayments.vendor',
                'vendorPayments.paymentDetails.service',
                'vendorPayments.paymentDetails.extraService',
                'vendorPayments.vendorPayments',
                'paymentDetails.service',
                'paymentDetails.extraService'
            ])->findOrFail($id);

            $lead = $voucher->lead;
            $client = $lead->client;

            // Get payment history
            $paymentHistory = $this->getPaymentHistory($lead->id);
            
            // Get comprehensive invoice data
            $requiresReview = $voucher->vendorPayments->toBase()->duplicatesStrict('vendor_id')->isNotEmpty();
            $invoiceData = $requiresReview
                ? [
                    'payment' => ['total_amount' => null, 'balance' => null],
                    'profit_loss' => null,
                ]
                : $this->getComprehensiveInvoiceData($voucher);

            // Check if invoice already exists
            $existingInvoice = Invoice::where('voucher_id', $voucher->id)->first();
            $invoiceVersions = ($existingInvoice && Schema::hasTable('invoice_versions'))
    ? $existingInvoice->versions()->get()->map(function ($version) {
        return [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'customer_amount' => $version->customer_amount,
            'generated_at' => $version->generated_at,
            'download_url' => route(
                'admin.account.invoices.versions.download',
                $version->id
            ),
        ];
    })
    : collect();

$invoiceSync = [
    'status' => 'not_generated',
    'regeneration_required' => false,
    'current_amount' => round(
        (float) ($invoiceData['payment']['total_amount'] ?? 0),
        2
    ),
    'saved_amount' => null,
    'latest_version' => null,
];
if ($existingInvoice) {
    $invoiceSync['status'] = 'legacy_unverified';
}

if ($existingInvoice && Schema::hasTable('invoice_versions')) {
    $latestVersion = $existingInvoice->versions()
        ->orderByDesc('version_number')
        ->first();

    if (!$latestVersion) {
        // Legacy invoices have no saved version to compare.
        $invoiceSync['status'] = 'legacy_unverified';
    } else {
        $savedAmount = round(
            (float) $latestVersion->customer_amount,
            2
        );

        $invoiceSync['saved_amount'] = $savedAmount;
        $invoiceSync['latest_version'] =
            (int) $latestVersion->version_number;

        $changed = abs(
            $invoiceSync['current_amount'] - $savedAmount
        ) > 0.01;

        $invoiceSync['regeneration_required'] = $changed;
        $invoiceSync['status'] = $changed
            ? 'regeneration_required'
            : 'amount_matched';
    }
}
            if ($requiresReview) {
                $invoiceSync['status'] = 'financial_review_required';
                $invoiceSync['current_amount'] = null;
                $invoiceSync['regeneration_required'] = false;
                $voucher->unsetRelation('vendorPayments');
            }
            $regenerationHistory = $existingInvoice
                ? InvoiceRegenerationLog::with('regeneratedBy')
                    ->where('invoice_id', $existingInvoice->id)
                    ->orderByDesc('regenerated_at')
                    ->get()
                : collect();

            // Return JSON for AJAX requests
            if (request()->ajax()) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'voucher' => $voucher,
                        'invoiceData' => $invoiceData,
                        'paymentHistory' => $paymentHistory,
                        'existingInvoice' => $existingInvoice,
                        'regenerationHistory' => $regenerationHistory,
                        'lead' => $lead,
                        'client' => $client,
                        'invoiceVersions' => $invoiceVersions,
                        'invoiceSync' => $invoiceSync,
                    ]
                ]);
            }

            // For non-AJAX requests, redirect to the invoices index and pass the voucher id
            // so the front-end can open the same invoices view and load details via AJAX.
            return redirect()->route('admin.account.invoices', ['open_invoice' => $voucher->id]);
            
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@show: ' . $e->getMessage());
            
            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice not found or error occurred.'
                ]);
            }
            
            return back()->with('error', 'Invoice not found or error occurred.');
        }
    }

    /**
     * Generate and store invoice.
     */
    public function generateInvoice(Request $request, $voucherId)
    {
         $filesWritten = [];
        try {
            DB::beginTransaction();

            $voucher = Voucher::with('lead.client')
            ->lockForUpdate()
            ->findOrFail($voucherId);

            $this->ensureVoucherCanRenderInvoice($voucher);

            if (!$this->voucherIsInvoiceReady($voucher)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice can be generated only after approved payment.',
                ], 422);
            }
            
            // Check if invoice already exists -> return existing invoice instead of treating as error
            $existingInvoice = Invoice::where('voucher_id', $voucher->id)->first();
            if ($existingInvoice) {
                DB::commit();
                return response()->json([
                    'success' => true,
                    'message' => 'Invoice already exists for this voucher.',
                    'invoice_id' => $existingInvoice->invoice_id,
                    'invoice' => $existingInvoice
                ]);
            }

            // Generate invoice ID
            $invoiceId = $this->generateInvoiceId();

            // Get invoice data. company_name may be omitted when quick-generating from the list.
            $invoiceData = $request->validate([
                'company_name' => 'nullable|string|max:255',
                'gst_number' => 'nullable|string|max:50',
                'billing_address' => 'nullable|string'
            ]);

            // Default company/GST to the linked client when present; company remains nullable.
            $client = $voucher->lead?->client;
            $companyName = $invoiceData['company_name'] ?? null;
            if (is_string($companyName)) {
                $companyName = trim($companyName);
            }
            if ($companyName === '') {
                $companyName = null;
            }
            if ($companyName === null && !empty($client?->company_name)) {
                $companyName = $client->company_name;
            }
            $gstNumber = $invoiceData['gst_number'] ?? null;
            if (empty($gstNumber)) {
                $gstNumber = $client?->gst_number;
            }

            // Create invoice using direct assignment to ensure required fields (like voucher_id)
            // are saved even if the model's $fillable does not include them.
            $invoice = new Invoice();
            $invoice->id = Str::uuid();
            $invoice->invoice_id = $invoiceId;
            $invoice->voucher_id = $voucher->id;
            $invoice->company_name = $companyName;
            $invoice->gst_number = $gstNumber;
            $invoice->billing_address = $invoiceData['billing_address'] ?? ($client?->address);
            $invoice->status = 1;
            $invoice->save();
            // Preserve the first rendered invoice as Version 1.
          $this->captureInvoiceVersion(
            $invoice,
            $voucher,
            $filesWritten
        );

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
                    'lead_id' => $voucher->lead?->id,
                    'client_id' => $voucher->lead?->client_id,
                    'voucher_id' => $voucher->id,
                ]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice generated successfully.',
                'invoice_id' => $invoice->invoice_id
            ]);

        } catch (HttpResponseException $e) {
            DB::rollBack();
            return $e->getResponse();
        } catch (\Throwable $e) {
            DB::rollBack();

            $this->cleanupInvoiceVersionFiles($filesWritten);
            Log::error('Error in InvoiceController@generateInvoice: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate invoice.'
            ]);
        }
    }

   
private function captureInvoiceVersion(
    Invoice $invoice,
    Voucher $voucher,
    array &$filesWritten
): InvoiceVersion {
    $lastVersion = InvoiceVersion::where('invoice_id', $invoice->id)
        ->max('version_number');

    $nextVersion = ((int) $lastVersion) + 1;

    $invoiceData = $this->getComprehensiveInvoiceData($voucher);

    $logo = public_path('assets/admin/images/logo.png');

    $pdfBytes = \Barryvdh\DomPDF\Facade\Pdf::loadView(
        'admin.account.invoices.invoices-preview',
        [
            'voucher' => $voucher,
            'invoiceData' => $invoiceData,
            'logo' => $logo,
            'existingInvoice' => $invoice,
        ]
    )
        ->setPaper('a4', 'portrait')
        ->output();

    if (empty($pdfBytes)) {
        throw new \RuntimeException('Generated invoice PDF is empty.');
    }

    $path = 'invoice-versions/'
        . $invoice->id
        . '/v'
        . $nextVersion
        . '-'
        . Str::uuid()
        . '.pdf';

    $disk = Storage::disk('local');

    if (!$disk->put($path, $pdfBytes)) {
        throw new \RuntimeException(
            'Could not store invoice version PDF.'
        );
    }

    // Register the file immediately so the caller can clean it up
    // if any later DB action or commit fails.
    $filesWritten[] = $path;

    return InvoiceVersion::create([
        'id' => (string) Str::uuid(),
        'invoice_id' => $invoice->id,
        'version_number' => $nextVersion,
        'invoice_number' => $invoice->invoice_id,
        'customer_amount' => round(
            (float) ($invoiceData['payment']['total_amount'] ?? 0),
            2
        ),
        'pdf_path' => $path,
        'pdf_sha256' => hash('sha256', $pdfBytes),
        'generated_by' => auth()->id(),
        'generated_at' => now(),
    ]);
}

private function cleanupInvoiceVersionFiles(array $files): void
{
    foreach (array_unique($files) as $path) {
        try {
            Storage::disk('local')->delete($path);
        } catch (\Throwable $cleanupError) {
            Log::error('Invoice version file cleanup failed', [
                'path' => $path,
                'error' => $cleanupError->getMessage(),
            ]);
        }
    }
}


    public function regenerateInvoice(Request $request, $id)
    {
        $filesWritten = [];
    try {
        $currentUser = auth()->user();

        if (!$currentUser) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $role = optional(
            $currentUser->userType
        )->user_type;

        $canRegenerate =
            in_array(
                $role,
                UserType::ACCOUNTS_ROLES ?? [],
                true
            )
            ||
            in_array(
                $role,
                UserType::ADMIN_ROLES ?? [],
                true
            )
            || $role === UserType::OWNER;

        if (!$canRegenerate) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to regenerate invoices.',
            ], 403);
        }

        /*
         * Route may pass:
         * - invoice UUID
         * - voucher UUID
         * depending on current UI implementation.
         *
         * Support both safely.
         */
        $invoice = Invoice::where('id', $id)
            ->orWhere('voucher_id', $id)
            ->orWhere('invoice_id', $id)
            ->first();

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        $regeneratedAt = now();
        $statusBefore = $invoice->status;
        $invoiceNumberBefore = $invoice->invoice_id;

        $invoiceData = DB::transaction(function () use (
            $invoice,
            $currentUser,
            $regeneratedAt,
            $statusBefore,
            $invoiceNumberBefore,
            &$filesWritten,
        ) {
            $voucher = Voucher::with('lead.client')->lockForUpdate()->find($invoice->voucher_id);
            if (!$voucher) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'message' => 'Voucher not found for invoice.',
                ], 404));
            }

            $this->ensureVoucherCanRenderInvoice($voucher);
            $invoiceData = $this->getVoucherCustomerInvoiceData($voucher);

            if (empty($invoiceData['items'])) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'message' => 'Cannot regenerate invoice because no voucher service details were found.',
                ], 422));
            }

            // Regeneration deliberately refreshes the rendered source only. The
            // invoice identity, status and finalized date must remain untouched.
            // Keep invoice identity, status and finalized date unchanged.
$lockedInvoice = Invoice::whereKey($invoice->id)
    ->lockForUpdate()
    ->firstOrFail();

// Preserve the PDF generated from the current corrected voucher.
$version = $this->captureInvoiceVersion(
    $lockedInvoice,
    $voucher,
    $filesWritten
);

$lockedInvoice->touch();

            $userName = $currentUser->name
                ?? $currentUser->email
                ?? 'User';

            $note = 'Invoice regenerated by '
                . $userName
                . ' on '
                . $regeneratedAt->format('d M Y h:i A')
                . '. Version '
                . $version->version_number
                . ' saved from current voucher.';

            InvoiceRegenerationLog::create([
                'id' => (string) Str::uuid(),
                'invoice_id' => $invoice->id,
                'regenerated_by' => $currentUser->id,
                'regenerated_at' => $regeneratedAt,
                'note' => $note,
                
            ]);

            app(ActivityAuditService::class)->record(
                'invoice',
                'regenerated',
                $invoice,
                [
                    'invoice_number' => $invoiceNumberBefore,
                    'status' => $statusBefore,
                ],
                [
                    'invoice_number' => $invoice->invoice_id,
                    'status' => $invoice->status,
                    'customer_amount' => $invoiceData['total_amount'],
                    'regenerated_at' => $regeneratedAt->toDateTimeString(),
                ],
                [
                    'lead_id' => $voucher->lead?->id,
                    'client_id' => $voucher->lead?->client_id,
                    'voucher_id' => $voucher->id,
                ]
            );

            return $invoiceData;
        });

        Log::info(
            'Invoice regenerated',
            [
                'invoice_id' =>
                    $invoice->invoice_id,

                'invoice_uuid' =>
                    $invoice->id,

                'voucher_id' =>
                    $invoice->voucher_id,

                'regenerated_by' =>
                    $currentUser->id,

                'customer_total' =>
                    $invoiceData['total_amount'],

                'status_preserved' =>
                    $invoice->status,
            ]
        );

        return response()->json([
            'success' => true,

            'message' =>
                'Invoice regenerated successfully.',

            'invoice_id' =>
                $invoice->invoice_id,

            'invoice_uuid' =>
                $invoice->id,

            'total_amount' =>
                $invoiceData['total_amount'],

            'status' =>
                $invoice->status,

            'regenerated_at' =>
                $regeneratedAt->toDateTimeString(),

            'preview_url' =>
                route(
                    'admin.account.invoices.preview',
                    $invoice->voucher_id
                ),

            'pdf_url' =>
                route(
                    'admin.account.invoices.pdf',
                    $invoice->voucher_id
                ),
        ]);

    } catch (HttpResponseException $e) {
        return $e->getResponse();
    } catch (\Throwable $e) {
        $this->cleanupInvoiceVersionFiles($filesWritten);

        Log::error(
            'Invoice regeneration failed',
            [
                'invoice_reference' =>
                    $id,

                'message' =>
                    $e->getMessage(),

                'trace' =>
                    $e->getTraceAsString(),
            ]
        );

        return response()->json([
            'success' => false,
            'message' =>
                'Unable to regenerate invoice.',
        ], 500);
    }
    }

    /**
     * Update invoice GST information.
     */
   
public function updateGstInfo(Request $request, $voucherId)
{
    $validator = \Illuminate\Support\Facades\Validator::make(
        $request->all(),
        [
            'company_name' => 'nullable|string|max:255',
            'gst_number' => 'nullable|string|max:50',
            'billing_address' => 'nullable|string',
        ]
    );

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'message' => 'Validation failed',
            'errors' => $validator->errors(),
        ], 422);
    }

    $validatedData = $validator->validated();
    $filesWritten = [];

    try {
        return DB::transaction(function () use (
            $voucherId,
            $validatedData,
            &$filesWritten
        ) {
            $voucher = Voucher::with('lead.client')
            ->lockForUpdate()
            ->findOrFail($voucherId);   

            $this->ensureVoucherCanRenderInvoice($voucher);

            $invoice = Invoice::where('voucher_id', $voucher->id)
                ->lockForUpdate()
                ->first();

            $isNewInvoice = !$invoice;

            if ($isNewInvoice) {
                if (!$this->voucherIsInvoiceReady($voucher)) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'Invoice can be created only after approved payment.',
                    ], 422);
                }

                $invoice = Invoice::create([
                    'id' => (string) Str::uuid(),
                    'invoice_id' => $this->generateInvoiceId(),
                    'voucher_id' => $voucher->id,
                    'company_name' =>
                        $validatedData['company_name'] ?? null,
                    'gst_number' =>
                        $validatedData['gst_number'] ?? null,
                    'billing_address' =>
                        $validatedData['billing_address'] ?? null,
                    'status' => 1,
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
                        'lead_id' => $voucher->lead?->id,
                        'client_id' => $voucher->lead?->client_id,
                        'voucher_id' => $voucher->id,
                    ]
                );
            } else {
                if ($this->invoiceIsFinalized($invoice)) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'Finalized invoice cannot be edited.',
                    ], 423);
                }
            }

            $oldValues = $isNewInvoice
                ? [
                    'gst_number' => null,
                    'company_name' => null,
                    'billing_address' => null,
                ]
                : [
                    'gst_number' => $invoice->gst_number,
                    'company_name' => $invoice->company_name,
                    'billing_address' => $invoice->billing_address,
                ];

            if (!$isNewInvoice) {
                $invoice->fill($validatedData);
                $changed = $invoice->isDirty();
                $invoice->save();
            } else {
                $changed = true;
            }

            if ($changed) {
                // Store initial PDF or preserve GST-edited PDF as
                // a new immutable invoice version.
                $this->captureInvoiceVersion(
                    $invoice,
                    $voucher,
                    $filesWritten
                );
            }

            app(ActivityAuditService::class)->record(
                'invoice',
                'gst_updated',
                $invoice,
                $oldValues,
                [
                    'gst_number' => $invoice->gst_number,
                    'company_name' => $invoice->company_name,
                    'billing_address' => $invoice->billing_address,
                ],
                [
                    'lead_id' => $voucher->lead?->id,
                    'client_id' => $voucher->lead?->client_id,
                    'voucher_id' => $voucher->id,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'GST information saved successfully.',
            ]);
        });
    } catch (HttpResponseException $e) {
        return $e->getResponse();
    } catch (\Throwable $e) {
        $this->cleanupInvoiceVersionFiles($filesWritten);

        Log::error('Invoice GST update failed', [
            'voucher_id' => $voucherId,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Failed to update GST information.',
        ], 500);
    }
}

    /**
     * Finalize (mark completed) an invoice.
     */
    public function finalizeInvoice(Request $request, $voucherId)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), ['finalized_date' => 'nullable|date_format:Y-m-d']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Enter a valid invoice finalize date.', 'errors' => $validator->errors()], 422);
        }
        try {
            return DB::transaction(function () use ($request, $voucherId) {
                $voucher = Voucher::findOrFail($voucherId);

                $invoice = Invoice::where('voucher_id', $voucher->id)->lockForUpdate()->first();
                if (!$invoice) {
                    return response()->json([ 'success' => false, 'message' => 'Invoice not found for this voucher' ], 404);
                }
                if ($this->invoiceIsFinalized($invoice)) {
                    return response()->json(['success' => true, 'message' => 'Invoice is already finalized.', 'finalized_date' => $invoice->finalized_date?->toDateString()]);
                }

                $this->ensureVoucherCanRenderInvoice($voucher);

                // mark as finalized/completed (use status = 2 for completed)
                $oldStatus = $invoice->status;
                $invoice->status = 2;
                $invoice->finalized_date = $request->input('finalized_date') ?: now()->toDateString();
                $invoice->save();

                app(ActivityAuditService::class)->record(
                    'invoice',
                    'finalized',
                    $invoice,
                    [
                        'status' => $oldStatus,
                    ],
                    [
                        'status' => $invoice->status,
                        'finalized_at' => now()->toDateTimeString(),
                        'finalized_date' => $invoice->finalized_date->toDateString(),
                    ],
                    [
                        'lead_id' => $voucher->lead?->id,
                        'client_id' => $voucher->lead?->client_id,
                        'voucher_id' => $voucher->id,
                    ]
                );

                return response()->json(['success' => true, 'message' => 'Invoice finalized successfully.', 'finalized_date' => $invoice->finalized_date->toDateString()]);
            });
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@finalizeInvoice: ' . $e->getMessage());
            return response()->json([ 'success' => false, 'message' => 'Failed to finalize invoice.' ], 500);
        }
    }

  
public function downloadVersion($versionId)
{
    $user = auth()->user();

    abort_unless($user, 401);

    $role = $user->userType?->user_type;

    $allowedRoles = array_merge(
        UserType::ADMIN_ROLES,
        UserType::ACCOUNTS_ROLES,
        UserType::OPERATIONS_ROLES,
        UserType::OWNER_ROLES
    );

    abort_unless(
        in_array($role, $allowedRoles, true),
        403
    );

    $version = InvoiceVersion::with('invoice')
        ->findOrFail($versionId);

    $invoice = $version->invoice;

    abort_unless($invoice, 404);

    // Verify that the PDF belongs to a valid voucher.
    $voucher = Voucher::query()
        ->findOrFail($invoice->voucher_id);

    $disk = Storage::disk('local');

    if (!$disk->exists($version->pdf_path)) {
        abort(404, 'Invoice version PDF not found.');
    }

    $bytes = $disk->get($version->pdf_path);

    if (!hash_equals(
        (string) $version->pdf_sha256,
        hash('sha256', $bytes)
    )) {
        Log::error('Invoice version hash mismatch', [
            'version_id' => $version->id,
            'invoice_id' => $invoice->id,
            'voucher_id' => $voucher->id,
        ]);

        abort(
            409,
            'Stored invoice PDF failed integrity verification.'
        );
    }

    $filename = preg_replace(
        '/[^A-Za-z0-9._-]/',
        '_',
        (string) $version->invoice_number
    ) . '-v' . (int) $version->version_number . '.pdf';

    return response($bytes, 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' =>
            'attachment; filename="' . $filename . '"',
        'Content-Length' => strlen($bytes),
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
    ]);
}

    /**
     * Get service information for a lead.
     */
    private function getServiceInformation($lead, ?Voucher $voucher = null)
    {
        $serviceIds = $lead->service_ids_array;
        $services = [];
        $extraServices = [];
        $totalServiceCost = 0;

        if (!empty($serviceIds)) {
            $services = Service::whereIn('id', $serviceIds)->where('status', 1)->get();
        }


        // Get payment details for services and extra services from LeadPaymentDetail (client-side)
        $voucherIds = $voucher
            ? [$voucher->id]
            : $lead->vouchers()->pluck('id')->toArray();
        if (!empty($voucherIds)) {
            $paymentDetails = LeadPaymentDetail::whereHas('leadPayment', function($q) use ($voucherIds) {
                $q->whereIn('voucher_id', $voucherIds);
            })->with(['service', 'extraService'])->get();
        } else {
            $paymentDetails = collect();
        }

        // Build per-item data keyed by type and id so we can map to masters and followups
        $detailedItems = [];
        $serviceIdsSeen = [];
        $extraIdsSeen = [];

        foreach ($paymentDetails as $detail) {
            $totalServiceCost += $detail->amount;

            $sid = $detail->service_id ?? null;
            $type = !empty($detail->is_extra_service) ? 'extra' : 'service';

            // collect id lists for later master lookups
            if ($type === 'extra' && $sid) $extraIdsSeen[] = $sid;
            if ($type === 'service' && $sid) $serviceIdsSeen[] = $sid;

            $key = $type . '|' . ($sid ?? 'unknown');
            if (!isset($detailedItems[$key])) {
                $name = 'Unknown';
                if ($type === 'extra' && $detail->extraService) $name = $detail->extraService->extra_service;
                if ($type === 'service' && $detail->service) $name = $detail->service->service;

                $detailedItems[$key] = [
                    'id' => $sid,
                    'type' => $type,
                    'name' => trim($name),
                    'selling_price' => 0.0,
                    'cost_price' => 0.0,
                    'vendor_amount' => 0.0,
                    'has_voucher_customer_amount' => false,
                ];
            }
            $detailedItems[$key]['selling_price'] += (float) $detail->amount;

            // collect names for summary lists
            if ($type === 'extra') {
                $extraServices[] = $detailedItems[$key]['name'];
            } else {
                $services[] = $detailedItems[$key]['name'];
            }
        }

            // Also collect services/extra services from LeadVendorPayment details (vendor-side)
        try {
            $leadVendorPayments = \App\Models\LeadVendorPayment::where('lead_id', $lead->id)
                ->when($voucher, function ($query) use ($voucher) {
                    $query->where('voucher_id', $voucher->id);
                })
                ->with(['paymentDetails.service', 'paymentDetails.extraService'])
                ->get();

            // Collect vendor-side costs as fallback if followup does not provide cost
            foreach ($leadVendorPayments as $vendorPayment) {
                foreach ($vendorPayment->paymentDetails as $detail) {
                    $sid = $detail->service_id ?? null;
                    $type = !empty($detail->is_extra_service) ? 'extra' : 'service';
                    $key = $type . '|' . ($sid ?? 'unknown');

                    // vendor_service_amount is what we pay to vendor
                    // service_amount is what we charge the client (cost price)
                    $vendorAmount = $detail->vendor_service_amount ?? 0;
                    $costPrice = $detail->service_amount ?? 0;
                    if (!isset($detailedItems[$key])) {
                        $name = $detail->service_name ?? ($detail->service->service ?? ($detail->extraService->extra_service ?? 'Unknown'));
                        $detailedItems[$key] = [
                            'id' => $sid,
                            'type' => $type,
                            'name' => trim($name),
                            'selling_price' => 0.0,
                            'cost_price' => 0.0,
                            'vendor_amount' => 0.0,
                            'has_voucher_customer_amount' => false,
                        ];
                    }
                    $detailedItems[$key]['cost_price'] += (float) $costPrice;
                    if ($detail->service_amount !== null) {
                        $detailedItems[$key]['has_voucher_customer_amount'] = true;
                    }
                    $detailedItems[$key]['vendor_amount'] = (isset($detailedItems[$key]['vendor_amount']) ? $detailedItems[$key]['vendor_amount'] : 0) + (float) $vendorAmount;
                }
            }            // At this point we have selling_price aggregated from LeadPaymentDetail and cost_price aggregated from vendor details
            // Next: attempt to get cost_price from the latest followup (preferred source per request)
            // Prefer the latest followup that contains `service_details` (even if received_amount not present)
            $lastFollowupWithServiceDetails = $lead->leadFollowups()
                ->whereNotNull('service_details')
                ->orderBy('created_at', 'desc')
                ->first();

            $followupCosts = [];
            if ($lastFollowupWithServiceDetails && $lastFollowupWithServiceDetails->service_details) {
                $decoded = is_string($lastFollowupWithServiceDetails->service_details) ? json_decode($lastFollowupWithServiceDetails->service_details, true) : $lastFollowupWithServiceDetails->service_details;
                if (is_array($decoded)) {
                    foreach ($decoded as $d) {
                        $t = ($d['type'] ?? 'service');
                        // normalize type names to 'service'|'extra'
                        $normType = $t === 'extra_service' ? 'extra' : 'service';
                        $id = $d['id'] ?? null;
                        // Prefer final_amount if present; otherwise compute final = original_amount - discount_amount when available
                        if (isset($d['final_amount'])) {
                            $orig = $d['final_amount'];
                        } elseif (isset($d['original_amount'])) {
                            $orig = (float)$d['original_amount'] - (float)($d['discount_amount'] ?? 0);
                        } else {
                            $orig = $d['amount'] ?? null;
                        }
                        if ($id !== null) {
                            $followupCosts[$normType . '|' . $id] = (float) $orig;
                        }
                    }
                }
            }

            // Ensure any followup-only IDs are represented in $detailedItems even if no payment/vendor details exist
            foreach ($followupCosts as $fk => $fv) {
                list($t, $id) = explode('|', $fk) + [null, null];
                if (!$id) continue;
                $key = ($t === 'extra' ? 'extra' : 'service') . '|' . $id;
                if (!isset($detailedItems[$key])) {
                    // try lookup in masters
                    $name = 'Unknown';
                    if (isset($serviceMasters[$id])) {
                        $name = $serviceMasters[$id]->service ?? $serviceMasters[$id]->service_name ?? $name;
                    } elseif (isset($extraMasters[$id])) {
                        $name = $extraMasters[$id]->extra_service ?? $name;
                    } elseif (isset($leadMasters[$id])) {
                        $name = $leadMasters[$id]->service ?? $leadMasters[$id]->service_name ?? $name;
                    }

                    $detailedItems[$key] = [
                        'id' => $id,
                        'type' => ($t === 'extra' ? 'extra' : 'service'),
                        'name' => $name,
                        'selling_price' => 0.0,
                        'cost_price' => 0.0,
                        'vendor_amount' => 0.0,
                        'has_voucher_customer_amount' => false,
                    ];
                }
                // Apply followup cost immediately so it appears even if no vendor/payment rows
                // Current voucher customer pricing takes priority.
                // Historical follow-up amounts are only a fallback.
                if (
                    !($detailedItems[$key]['has_voucher_customer_amount'] ?? false)
                ) {
                    $detailedItems[$key]['cost_price'] = (float) $fv;
                }
            }

            // Now apply followupCosts (preferred) and then master selling prices
            // Load master prices for any seen IDs. Also include IDs found in followupCosts and lead service_ids.
            $serviceIdsToLoad = array_values(array_unique($serviceIdsSeen));
            $extraIdsToLoad = array_values(array_unique($extraIdsSeen));

            // include IDs from followupCosts keys
            foreach ($followupCosts as $fk => $fv) {
                $parts = explode('|', $fk);
                if (count($parts) === 2) {
                    $t = $parts[0];
                    $id = $parts[1];
                    if ($t === 'service' && $id && !in_array($id, $serviceIdsToLoad)) $serviceIdsToLoad[] = $id;
                    if ($t === 'extra' && $id && !in_array($id, $extraIdsToLoad)) $extraIdsToLoad[] = $id;
                }
            }

            // include IDs from lead->service_ids_array as a fallback
            try {
                $leadServiceIds = $lead->service_ids_array ?? [];
                if (!empty($leadServiceIds) && is_array($leadServiceIds)) {
                    foreach ($leadServiceIds as $lsid) {
                        if ($lsid && !in_array($lsid, $serviceIdsToLoad)) $serviceIdsToLoad[] = $lsid;
                    }
                }
                // extra service ids from latest followup or lead followup arrays
                if (!empty($lastFollowupWithServiceDetails)) {
                    $lfExtraIds = is_string($lastFollowupWithServiceDetails->extra_service_ids) ? json_decode($lastFollowupWithServiceDetails->extra_service_ids, true) : ($lastFollowupWithServiceDetails->extra_service_ids ?? []);
                    if (is_array($lfExtraIds)) {
                        foreach ($lfExtraIds as $eId) {
                            if ($eId && !in_array($eId, $extraIdsToLoad)) $extraIdsToLoad[] = $eId;
                        }
                    }
                }
            } catch (\Throwable $_) {
                // ignore
            }
            $serviceMasters = [];
            $extraMasters = [];
            if (!empty($serviceIdsToLoad)) {
                $serviceMasters = Service::whereIn('id', $serviceIdsToLoad)->get()->keyBy('id');
            }
            if (!empty($extraIdsToLoad)) {
                $extraMasters = ExtraService::whereIn('id', $extraIdsToLoad)->get()->keyBy('id');
            }

            // also map services loaded at the top (lead->service_ids_array) as masters fallback
            $leadMasters = [];
            try {
                if (!empty($services) && is_iterable($services)) {
                    foreach ($services as $s) {
                        if (isset($s->id)) $leadMasters[$s->id] = $s;
                    }
                }
            } catch (\Throwable $_) {}

            foreach ($detailedItems as $k => &$it) {
                $keyId = $it['id'] ?? null;
                $type = $it['type'] ?? 'service';
                // selling price from master
                $masterSell = 0;
                if ($type === 'service' && $keyId) {
                    if (isset($serviceMasters[$keyId])) {
                        $masterSell = (float) ($serviceMasters[$keyId]->service_amount ?? 0);
                    } elseif (isset($leadMasters[$keyId])) {
                        $masterSell = (float) ($leadMasters[$keyId]->service_amount ?? 0);
                    }
                }
                if ($type === 'extra' && $keyId) {
                    if (isset($extraMasters[$keyId])) {
                        $masterSell = (float) ($extraMasters[$keyId]->extra_service_amount ?? 0);
                    }
                }
                // override selling price with master if available
                if ($masterSell > 0) {
                    $it['selling_price'] = $masterSell;
                }

                // cost price from followup if available, else keep existing (vendor-based) or zero
                $followKey = ($type === 'extra' ? 'extra' : 'service') . '|' . ($keyId ?? 'unknown');
                if (
                    !$it['has_voucher_customer_amount']
                    && isset($followupCosts[$followKey])
                ) {
                    $it['cost_price'] = $followupCosts[$followKey];
                }

                // Fall back to master record names if we could not resolve a name earlier
                if (empty($it['name']) || strtolower($it['name']) === 'unknown') {
                    // Try master extra service
                    if ($type === 'extra' && $keyId && isset($extraMasters[$keyId])) {
                        $it['name'] = trim($extraMasters[$keyId]->extra_service ?? $extraMasters[$keyId]->service ?? $it['name']);
                    }

                    // Try master service
                    if (($type === 'service' || empty($it['name']) || strtolower($it['name']) === 'unknown') && $keyId && isset($serviceMasters[$keyId])) {
                        $it['name'] = trim($serviceMasters[$keyId]->service ?? $serviceMasters[$keyId]->service_name ?? $it['name']);
                    }

                    // Last-ditch: use lead masters loaded from `lead->service_ids_array`
                    if (($type === 'service' || empty($it['name']) || strtolower($it['name']) === 'unknown') && $keyId && isset($leadMasters[$keyId])) {
                        $it['name'] = trim($leadMasters[$keyId]->service ?? $leadMasters[$keyId]->service_name ?? $it['name']);
                    }
                }
            }
            unset($it);
        } catch (\Exception $e) {
            // ignore vendor detail read errors
        }

        // Rebuild `services` & `extraServices` lists using resolved item names
        $services = [];
        $extraServices = [];
        foreach ($detailedItems as $d) {
            if (($d['type'] ?? 'service') === 'extra') {
                $extraServices[] = $d['name'] ?? null;
            } else {
                $services[] = $d['name'] ?? null;
            }
        }

        // Normalize names: services may be mixed collections/strings depending on source
        $serviceNames = [];
        foreach ($services as $s) {
            if (is_object($s) && isset($s->service)) {
                $serviceNames[] = trim($s->service);
            } elseif (is_string($s)) {
                $serviceNames[] = trim($s);
            }
        }

        $extraServiceNames = [];
        foreach ($extraServices as $es) {
            if (is_object($es) && isset($es->extra_service)) {
                $extraServiceNames[] = trim($es->extra_service);
            } elseif (is_string($es)) {
                $extraServiceNames[] = trim($es);
            }
        }

        // Deduplicate while preserving order
        $serviceNames = array_values(array_unique(array_filter($serviceNames)));
        $extraServiceNames = array_values(array_unique(array_filter($extraServiceNames)));

        // The marker only controls this aggregation step and must not become
        // part of the invoice data returned to views or documents.
        foreach ($detailedItems as &$detailedItem) {
            unset($detailedItem['has_voucher_customer_amount']);
        }
        unset($detailedItem);

        // Normalize detailed items to sequential array
        $detailedItemsList = array_values($detailedItems);

        return [
            'services' => $services,
            'extra_services' => $extraServices,
            'total_cost' => $totalServiceCost,
            'service_names' => !empty($serviceNames) ? implode(', ', $serviceNames) : null,
            'extra_service_names' => !empty($extraServiceNames) ? implode(', ', $extraServiceNames) : null,
            'detailed_items' => $detailedItemsList
        ];
    }

    /**
     * Get vendor information for a voucher.
     */
    private function getVendorInformation($voucher)
    {
        $voucher->loadMissing([
            'vendorPayments.vendor',
            'vendorPayments.vendorPayments',
            'vendorPayments.vendorRefunds',
        ]);

        $vendorPayments = $voucher->vendorPayments;
        $totalVendorCost = 0;
        $totalOriginalVendorCost = 0;
        $totalGrossPaid = 0;
        $totalRefunded = 0;
        $totalPaid = 0;
        $totalBalance = 0;
        $totalRefundDue = 0;
        $vendors = [];


        foreach ($vendorPayments as $vendorPayment) {
            $originalVendorCost = round(
                (float) (
                    $vendorPayment->total_vendor_service_amount
                    ?? $vendorPayment->total_service_amount
                    ?? 0
                ),
                2
            );

            $vendorCost = round(
                (float) $vendorPayment->adjusted_vendor_payable,
                2
            );

            $grossPaidAmount = round(
                (float) $vendorPayment->total_paid,
                2
            );

            $refundedAmount = round(
                (float) $vendorPayment->total_refunded,
                2
            );

            $paidAmount = round(
                (float) $vendorPayment->net_paid_to_vendor,
                2
            );

            $balanceAmount = round(
                (float) $vendorPayment->vendor_payment_balance,
                2
            );

            $refundDueAmount = round(
                (float) $vendorPayment->vendor_refund_due,
                2
            );

            $totalOriginalVendorCost += $originalVendorCost;
            $totalVendorCost += $vendorCost;
            $totalGrossPaid += $grossPaidAmount;
            $totalRefunded += $refundedAmount;
            $totalPaid += $paidAmount;
            $totalBalance += $balanceAmount;
            $totalRefundDue += $refundDueAmount;

            if ($vendorPayment->vendor) {
                $vendors[] = [
                    'id' => $vendorPayment->id,
                    'name' => $vendorPayment->vendor->name,
                    'original_amount' => $originalVendorCost,
                    'total_amount' => $vendorCost,
                    'gross_paid_amount' => $grossPaidAmount,
                    'refunded_amount' => $refundedAmount,
                    'paid_amount' => $paidAmount,
                    'balance' => $balanceAmount,
                    'refund_due_amount' => $refundDueAmount,
                    'payment_status' => $vendorPayment->derived_payment_status,
                    'refund_status' => $vendorPayment->vendor_refund_status,
                    // expose original field if present
                    'raw_total_service_amount' => $vendorPayment->total_service_amount ?? null,
                    'raw_total_vendor_service_amount' => $vendorPayment->total_vendor_service_amount ?? null
                ];
            }
        }

        return [
            'vendors' => $vendors,
            'totalOriginalVendorCost' => round($totalOriginalVendorCost, 2),
            'totalVendorCost' => round($totalVendorCost, 2),
            'totalGrossPaid' => round($totalGrossPaid, 2),
            'totalRefunded' => round($totalRefunded, 2),
            'totalPaid' => round($totalPaid, 2),
            'totalBalance' => round($totalBalance, 2),
            'totalRefundDue' => round($totalRefundDue, 2),
            // legacy key to make it explicit in invoice templates
            'total_service_amount' => round($totalVendorCost, 2)
        ];
    }

    /**
     * Get ride information for a lead.
     */
    private function getRideInformation($lead)
    {
        $rideSegments = $lead->rideSegments;
        
        if ($rideSegments->isEmpty()) {
            return [
                'from_date' => null,
                'to_date' => null,
                'from_place' => null,
                'to_place' => null
            ];
        }

        $firstSegment = $rideSegments->first();
        $lastSegment = $rideSegments->last();

        return [
            'from_date' => $firstSegment->from_date ?? null,
            'to_date' => $lastSegment->to_date ?? $firstSegment->to_date ?? null,
            'from_place' => $firstSegment->from_place ?? null,
            'to_place' => $lastSegment->to_place ?? $firstSegment->to_place ?? null
        ];
    }

    /**
     * Get all ride segments for multiple trips display.
     */
    private function getAllRideSegments($lead)
    {
        $rideSegments = $lead->rideSegments()->orderBy('from_date', 'asc')->get();
        
        return $rideSegments->map(function ($ride) {
            return [
                'id' => $ride->id,
                'from_date' => $ride->from_date,
                'to_date' => $ride->to_date,
                'from_place' => $ride->from_place,
                'to_place' => $ride->to_place,
                'total_time' => $ride->total_time,
                'is_tba' => $ride->is_tba
            ];
        })->toArray();
    }

    /**
     * Get payment history for a lead.
     */
    private function getPaymentHistory($leadId)
    {
                // 'leadFollowup' is available, but the LeadFollowup model does not define a
                // 'user' relationship in this codebase. Avoid eager-loading the nested
                // relation to prevent runtime errors. If you later add a 'user'
                // relationship on LeadFollowup, change this to eager-load it.
                return PaymentAuditTrail::whereHas('leadFollowup', function($q) use ($leadId) {
                        $q->where('lead_id', $leadId);
                })->with('leadFollowup')
                    ->orderBy('created_at', 'desc')
                    ->get();
    }

    /**
     * Get comprehensive invoice data.
     */
   
private function getComprehensiveInvoiceData($voucher)
{
    $lead = $voucher->lead;
    $client = $lead->client;

    // Get latest payment follow-up
    $latestPayment = $lead->leadFollowups()
        ->whereNotNull('received_amount')
        ->where('received_amount', '>', 0)
        ->orderBy('created_at', 'desc')
        ->first();

    $voucherInvoiceData = $this->getVoucherCustomerInvoiceData($voucher);

    $voucherTotal = !empty($voucherInvoiceData['items'])
        ? (float) $voucherInvoiceData['total_amount']
        : $this->fallbackInvoiceBookingTotal($lead, $latestPayment);

    $discountInfo = $this->reconciledInvoiceDiscount(
        $lead,
        $voucherTotal
    );

    $totalAmount = $discountInfo['net'] ?? $voucherTotal;

    // Effective approved payments: reversed installments excluded.
    $totalReceived = (float) app(
        \App\Services\EffectiveCustomerPayments::class
    )->approvedForLead((string) $lead->id);

    // Latest effective approved payment for date and method.
    $latestApprovedAudit = PaymentAuditTrail::query()
        ->whereHas('leadFollowup', function ($query) use ($lead) {
            $query->where('lead_id', $lead->id);
        })
        ->where(
            'payment_status',
            PaymentAuditTrail::STATUS_APPROVED
        )
        ->orderByDesc('paid_date')
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->first();

    // Service and vendor information
    $service = $this->getServiceInformation($lead, $voucher);
    $vendor = $this->getVendorInformation($voucher);

    $vendorBills = app(InvoiceVendorBillService::class)
        ->forVoucher($voucher);

    $currentPricing = LeadFollowup::latestPricingSnapshot(
        (string) $lead->id
    );

    $profitSource = $currentPricing ?? $latestPayment;

    $financial = $profitSource
        ? app(ProfitLossSummaryService::class)
            ->forFollowup($profitSource)
        : null;

    // Preserve existing service total compatibility.
    if (!isset($service['total_service_amount'])) {
        $service['total_service_amount'] =
            $vendor['total_service_amount']
            ?? $vendor['totalVendorCost']
            ?? 0;
    }

    return [
        'voucher' => $voucher,
        'client' => $client,
        'service' => $service,
        'vendor' => $vendor,
        'ride' => $this->getRideInformation($lead),
        'all_rides' => $this->getAllRideSegments($lead),

        'payment' => [
            'total_amount' => $totalAmount,
            'received_amount' => $totalReceived,
            'balance' => $totalAmount - $totalReceived,
            'latest_payment' => $latestPayment,

            // New payment details
            'approved_paid_date' => $latestApprovedAudit?->paid_date,
            'approved_payment_method' => $latestApprovedAudit?->payment_method,
        ],

        'voucher_customer_items' => $voucherInvoiceData['items'],
        'profit_loss' => $financial['booking_profit'] ?? null,
        'vendor_bills' => $vendorBills,
        'invoice_discount' => $discountInfo,
    ];
}

    /**
     * Generate unique invoice ID.
     */
   
private function generateInvoiceId(): string
{
    if (DB::transactionLevel() < 1) {
        throw new \LogicException(
            'Invoice number must be generated inside a transaction.'
        );
    }

    $prefix = 'INV-' . now()->format('Y-m') . '-';

    // PostgreSQL transaction-level lock.
    // All invoice creation paths must use this method.
    DB::select(
        'SELECT pg_advisory_xact_lock(hashtext(?))',
        ['invoice-number:' . $prefix]
    );

    $lastNumber = DB::table('invoices')
        ->where('invoice_id', 'like', $prefix . '%')
        ->selectRaw(
            'MAX(CAST(SUBSTRING(invoice_id FROM ?) AS INTEGER)) AS last_number',
            [strlen($prefix) + 1]
        )
        ->value('last_number');

    $nextNumber = ((int) $lastNumber) + 1;

    return $prefix . str_pad(
        (string) $nextNumber,
        4,
        '0',
        STR_PAD_LEFT
    );
}

    /**
     * Generate PDF for invoice.
     */
    public function generatePDF($id)
    {

       $voucher = Voucher::findOrFail($id);

       $existingInvoice = Invoice::where('voucher_id', $voucher->id)
    ->first();

if ($existingInvoice && Schema::hasTable('invoice_versions')) {
    $version = InvoiceVersion::where('invoice_id', $existingInvoice->id)
        ->orderByDesc('version_number')
        ->first();

    if ($version) {
        $disk = Storage::disk('local');

        if (!$disk->exists($version->pdf_path)) {
            abort(404, 'Saved invoice PDF not found.');
        }

        $bytes = $disk->get($version->pdf_path);

        if (!hash_equals($version->pdf_sha256, hash('sha256', $bytes))) {
            abort(409, 'Invoice PDF integrity verification failed.');
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'
                . $existingInvoice->invoice_id . '.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

        $this->ensureVoucherCanRenderInvoice($voucher);

        try {

            Log::info("Generating PDF for voucher ID: " . $id);
            
            Log::info("Found voucher: " . $voucher->id);
            
            $invoiceData = $this->getComprehensiveInvoiceData($voucher);
            $existingInvoice = Invoice::where('voucher_id', $voucher->id)->first();

            // Provide absolute filesystem path for logo so DomPDF can embed the image
            $logo = public_path('assets/admin/images/logo.png');
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.account.invoices.invoices-preview', compact(
                'voucher', 
                'invoiceData', 
                'existingInvoice',
                'logo'
            ));

            Log::info("PDF generated successfully for voucher: " . $voucher->id);
            $response = $pdf->setPaper('a4', 'portrait')->stream('invoice-' . $voucher->id . '.pdf');
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');

            return $response;
            
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@generatePDF: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error generating PDF: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Download PDF for invoice.
     */
    public function downloadPDF($id)
    {
        $voucher = Voucher::findOrFail($id);
        $existingInvoice = Invoice::where('voucher_id', $voucher->id)
    ->first();

if ($existingInvoice && Schema::hasTable('invoice_versions')) {
    $version = InvoiceVersion::where(
        'invoice_id',
        $existingInvoice->id
    )
        ->orderByDesc('version_number')
        ->first();

    if ($version) {
        $disk = Storage::disk('local');

        if (!$disk->exists($version->pdf_path)) {
            abort(404, 'Saved invoice PDF not found.');
        }

        $bytes = $disk->get($version->pdf_path);

        if (!hash_equals(
            $version->pdf_sha256,
            hash('sha256', $bytes)
        )) {
            abort(409, 'Invoice PDF integrity verification failed.');
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                . $existingInvoice->invoice_id . '.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
        $this->ensureVoucherCanRenderInvoice($voucher);

        try {
            Log::info("Downloading PDF for voucher ID: " . $id);
            
            Log::info("Found voucher for download: " . $voucher->id);
            
            $invoiceData = $this->getComprehensiveInvoiceData($voucher);
            $existingInvoice = Invoice::where('voucher_id', $voucher->id)->first();

            // Provide absolute filesystem path for logo so DomPDF can embed the image
            $logo = public_path('assets/admin/images/logo.png');
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.account.invoices.invoices-preview', compact(
                'voucher', 
                'invoiceData', 
                'existingInvoice',
                'logo'
            ));

            Log::info("PDF download generated successfully for voucher: " . $voucher->id);
            $response = $pdf->setPaper('a4', 'portrait')->download('invoice-' . $voucher->id . '.pdf');
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');

            return $response;
            
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@downloadPDF: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error downloading PDF: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Preview invoice as HTML.
     */
    public function previewHTML($id)
    {
        $voucher = Voucher::findOrFail($id);
        $this->ensureVoucherCanRenderInvoice($voucher);

        try {
            Log::info("Previewing HTML for voucher ID: " . $id);
            
            $invoiceData = $this->getComprehensiveInvoiceData($voucher);
            $existingInvoice = Invoice::where('voucher_id', $voucher->id)->first();

            // Use HTTP-accessible asset URL for logo when rendering HTML preview in browser
            $logo = asset('assets/admin/images/logo.png');
            Log::info("HTML preview generated successfully for voucher: " . $voucher->id);
            $response = response()->view('admin.account.invoices.invoices-preview', compact(
                'voucher', 
                'invoiceData', 
                'existingInvoice',
                'logo'
            ));
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');

            return $response;
            
        } catch (\Exception $e) {
            Log::error('Error in InvoiceController@previewHTML: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error generating preview: ' . $e->getMessage()], 500);
        }
    }


    /**
 * One source of truth for the customer invoice value.
 *
 * Priority:
 * 1. Latest saved service/payment breakdown (`service_details`)
 *    including service, extra services and discounts.
 * 2. Legacy fallback: latest payment follow-up total_amount.
 */
private function getCanonicalInvoiceTotal(Lead $lead): float
{
    $pricingFollowup = $lead->leadFollowups()
        ->whereNotNull('service_details')
        ->orderByDesc('created_at')
        ->first();

    if ($pricingFollowup && !empty($pricingFollowup->service_details)) {
        $details = is_string($pricingFollowup->service_details)
            ? json_decode($pricingFollowup->service_details, true)
            : $pricingFollowup->service_details;

        if (is_array($details)) {
            $total = 0.0;
            $hasAmount = false;

            foreach ($details as $item) {
                if (!is_array($item)) {
                    continue;
                }

                // Use final amount first so discounts and extras are included.
                if (array_key_exists('final_amount', $item) && is_numeric($item['final_amount'])) {
                    $amount = (float) $item['final_amount'];
                    $hasAmount = true;
                } elseif (
                    array_key_exists('original_amount', $item)
                    && is_numeric($item['original_amount'])
                ) {
                    $amount = (float) $item['original_amount']
                        - (float) ($item['discount_amount'] ?? 0);

                    $hasAmount = true;
                } elseif (array_key_exists('amount', $item) && is_numeric($item['amount'])) {
                    $amount = (float) $item['amount'];
                    $hasAmount = true;
                } else {
                    continue;
                }

                $total += $amount;
            }

            // A valid ₹0 total remains ₹0. Do not silently replace it.
            if ($hasAmount) {
                return round($total, 2);
            }
        }
    }

    // Backward-compatible fallback for older bookings with no service_details.
    $latestPayment = $lead->leadFollowups()
        ->whereNotNull('received_amount')
        ->where('received_amount', '>', 0)
        ->orderByDesc('created_at')
        ->first();

    return (float) ($latestPayment->total_amount ?? 0);
}

/**
 * Invoice total when the voucher has no customer detail rows (legacy vouchers).
 * Uses the authoritative booking-pricing snapshot, so a pricing revision saved
 * after the last payment (or a rejected/approval child copy) is not ignored.
 * Falls back to the previous "latest payment follow-up" total only when no
 * snapshot exists.
 */
private function fallbackInvoiceBookingTotal(Lead $lead, ?LeadFollowup $latestPayment): float
{
    $snapshot = LeadFollowup::latestPricingSnapshot((string) $lead->id);

    if ($snapshot !== null) {
        return round(max(0, (float) $snapshot->total_amount), 2);
    }

    return (float) ($latestPayment->total_amount ?? 0);
}

/**
 * Discount presentation only. Return null for unreconciled/legacy data.
 * Voucher items can already contain discounted prices, so never subtract twice.
 */
private function reconciledInvoiceDiscount(Lead $lead, float $voucherTotal): ?array
{
    $pricing = $lead->leadFollowups()
        ->whereNotNull('service_details')
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->first();

    if (!$pricing) {
        return null;
    }

    $details = $pricing->service_details_array;
    if (!is_array($details) || !$details) {
        return null;
    }

    $gross = 0.0;
    $discount = 0.0;
    foreach ($details as $line) {
        if (!is_array($line)
            || !isset($line['original_amount'])
            || !is_numeric($line['original_amount'])
            || !is_numeric($line['discount_amount'] ?? 0)) {
            return null;
        }
        $original = (float) $line['original_amount'];
        $lineDiscount = (float) ($line['discount_amount'] ?? 0);
        if ($original < 0 || $lineDiscount < 0 || $lineDiscount > $original) {
            return null;
        }
        $gross += $original;
        $discount += $lineDiscount;
    }

    $gross = round($gross, 2);
    $discount = round($discount, 2);
    $net = round($gross - $discount, 2);
    if ($discount <= 0 || abs((float) $pricing->total_amount - $net) > 0.01) {
        return null;
    }

    // Either voucher has the undiscounted gross or already-discounted net.
    if (abs($voucherTotal - $gross) > 0.01 && abs($voucherTotal - $net) > 0.01) {
        return null;
    }

    return compact('gross', 'discount', 'net');
}

/**
 * Build authoritative customer-facing invoice items from Voucher data.
 *
 * Priority:
 * 1. LeadVendorPaymentDetail.service_amount from this Voucher
 * 2. Caller may use existing follow-up/master fallback only if this returns empty
 *
 * IMPORTANT:
 * vendor_service_amount must NEVER be used for customer invoice totals.
 */
private function getVoucherCustomerInvoiceData(Voucher $voucher): array
{
    $voucher->loadMissing([
        'vendorPayments.paymentDetails.service',
        'vendorPayments.paymentDetails.extraService',
    ]);

    $items = [];
    $total = 0.0;

    foreach ($voucher->vendorPayments as $vendorPayment) {
        foreach ($vendorPayment->paymentDetails as $detail) {

            $amount = (float) ($detail->service_amount ?? 0);

            /*
             * Extra Service
             */
            if ((bool) $detail->is_extra_service) {
                $extraService = $detail->extraService;

                /*
                 * Vendor-only extras are vendor costs,
                 * not customer invoice items.
                 */
                if (
                    $extraService
                    && defined(ExtraService::class . '::SCOPE_VENDOR')
                    && $extraService->usage_scope === ExtraService::SCOPE_VENDOR
                ) {
                    continue;
                }

                $name = $extraService->extra_service
                    ?? $detail->service_name
                    ?? 'Extra Service';

                $items[] = [
                    'service_id' => $detail->service_id,
                    'type' => 'extra_service',
                    'name' => $name,
                    'amount' => $amount,
                ];

                $total += $amount;

                continue;
            }

            /*
             * Regular Service
             */
            $service = $detail->service;

            $name = $service->service
                ?? $service->service_name
                ?? $detail->service_name
                ?? 'Service';

            $items[] = [
                'service_id' => $detail->service_id,
                'type' => 'service',
                'name' => $name,
                'amount' => $amount,
            ];

            $total += $amount;
        }
    }

    return [
        'items' => $items,
        'total_amount' => round($total, 2),
    ];
}

}
