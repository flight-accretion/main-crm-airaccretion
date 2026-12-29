<?php

namespace App\Http\Controllers;

use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Services\EffectiveCustomerPayments;
use App\Services\LeadStatusTransitionService;
use App\Services\Rides\NoRideRefundService;
use Illuminate\Http\Request;

/**
 * Pages for refunding a cancelled booking that has no ride record. Saving,
 * approval and payment use the same endpoints and rules as Ride Status.
 */
class NoRideRefundController extends Controller
{
    private NoRideRefundService $bookings;

    public function __construct(NoRideRefundService $bookings)
    {
        $this->bookings = $bookings;
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));

        $bookings = $this->bookings->eligible()
            ->with('client')
            ->when($search !== '', fn ($query) => $query->whereHas('client', fn ($client) => $client
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhere('contact_number', 'like', '%'.$search.'%')))
            ->orderByDesc('leads.created_at')
            ->orderBy('leads.id')
            ->paginate(25)
            ->withQueryString();

        $leadIds = $bookings->getCollection()->pluck('id');
        $received = app(EffectiveCustomerPayments::class)->approvedTotalsByLead($leadIds);
        $started = LeadFollowup::whereIn('lead_id', $leadIds)
            ->whereIn('id', LeadRefund::query()->select('lead_followup_id'))
            ->pluck('lead_id')->flip();

        return view('admin.pages.refund-notes.no-ride-index', compact('bookings', 'received', 'started', 'search'));
    }

    public function show(string $leadId)
    {
        $lead = $this->bookings->open($leadId);
        $lead->load(['client', 'leadVendorPayments.vendor', 'leadVendorPayments.vendorPayments', 'leadVendorPayments.vendorRefunds']);

        return view('admin.pages.refund-notes.no-ride-show', [
            'lead' => $lead,
            'completed' => app(LeadStatusTransitionService::class)->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED,
            'vendors' => $lead->leadVendorPayments->map(fn ($payment) => app(RideController::class)->vendorRefundState($payment)),
        ]);
    }
}
