@extends('admin.layouts.header')
@section('content')
@php $refundMethods = ['Bank Transfer', 'UPI Payment', 'Cash', 'Cheque', 'Other']; @endphp
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/refunds.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/refunds.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/customer-refund-two-step.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/customer-refund-two-step.css')) }}">
<div class="crm-refunds crm-ride-status" id="no-ride-refund" data-vendor-url="{{ route('admin.refunds.booking.vendor', $lead->id) }}">
    <div class="refund-heading flex flex-wrap justify-between items-start gap-3 mb-4">
        <div>
            <h1>Refund: {{ $lead->client?->name ?: 'Customer' }}</h1>
            <p class="mb-0">No ride is recorded for this booking, so its refund is processed here instead of Ride Status.</p>
        </div>
        <a href="{{ route('admin.refunds.without-ride') }}" class="ti-btn ti-btn-outline-primary">All bookings without a ride</a>
    </div>

    <div class="box">
        <div class="box-header"><h5 class="font-semibold mb-0">Customer Refund</h5></div>
        <div class="box-body">
            @include('admin.account.rides.partials.customer-refund-two-step', ['refundLeadId' => $lead->id])
        </div>
    </div>

    @foreach ($vendors as $vendor)
    @php
        $assessed = $vendor['assessment_exists'];
        $refundDue = round((float) $vendor['refund_due'], 2);
        $lockReason = $assessed
            ? ($vendor['cancellation_lock_reason'] ?: ($completed ? 'Cancellation is locked because the ride is completed.' : ''))
            : ($completed ? 'The ride is completed, so a new vendor cancellation cannot be saved.' : '');
        $receiptBlock = match (true) {
            !$assessed => 'Save the cancellation first.',
            $vendor['refund_completed'] => 'This vendor refund is completed and protected. A correction needs an authorized process.',
            $refundDue <= 0 => (float) $vendor['total_refunded'] > 0
                ? 'The full vendor refund is received. Use Mark as Done in the Vendor Refund Queue.'
                : 'No Refund Required. This vendor owes nothing back.',
            $completed && $vendor['approval_status'] !== 'approved' => 'The ride is completed. Approve this vendor refund in the Vendor Refund Queue before recording a receipt.',
            default => '',
        };
    @endphp
    <div class="box cr2" id="vendor-{{ $vendor['id'] }}" data-vendor-refund="{{ $vendor['id'] }}">
        <div class="box-header"><h5 class="font-semibold mb-0">Vendor Refund: {{ $vendor['vendor_name'] }}</h5></div>
        <div class="box-body">
            <div class="cr2-alert" data-vendor-alert role="status" {{ $lockReason || $receiptBlock || $vendor['approval_label'] ? '' : 'hidden' }}>{{ trim(($vendor['approval_label'] ? 'Approval: '.$vendor['approval_label'].'. ' : '').$lockReason.' '.$receiptBlock) }}</div>
            <form class="cr2-band" data-vendor-stage="cancellation">
                @csrf
                <div class="cr2-heading"><strong>Step 1 · Vendor Cancellation</strong></div>
                <div class="cr2-grid">
                    <label>Vendor Amount<input type="text" readonly value="{{ number_format((float) $vendor['vendor_amount'], 2, '.', '') }}"></label>
                    <label>Paid To Vendor<input type="text" readonly value="{{ number_format((float) $vendor['total_paid'], 2, '.', '') }}"></label>
                    <label>Vendor Cancellation Amount *<input type="number" name="cancellation_amount" min="0" step="0.01" required value="{{ $assessed ? number_format((float) $vendor['cancellation_amount'], 2, '.', '') : '' }}" {{ $assessed || $lockReason ? 'readonly' : '' }}></label>
                    <label class="cr2-wide">Cancellation Reason *<textarea name="refund_reason" rows="2" maxlength="2000" required {{ $assessed || $lockReason ? 'readonly' : '' }}>{{ $vendor['assessment_reason'] }}</textarea></label>
                </div>
                <div class="cr2-edit-actions">
                    @if ($assessed)
                    <button type="button" class="ti-btn ti-btn-outline-primary" data-vendor-edit {{ $lockReason ? 'disabled' : '' }}>Edit Cancellation</button>
                    <button type="button" class="ti-btn ti-btn-light" data-vendor-cancel-edit hidden>Cancel Edit</button>
                    @endif
                    <button type="submit" class="ti-btn ti-btn-primary-full" {{ $assessed ? 'hidden' : '' }} {{ $lockReason ? 'disabled' : '' }}>{{ $assessed ? 'Save Changes' : 'Save Cancellation' }}</button>
                </div>
            </form>
            <form class="cr2-band" data-vendor-stage="refund">
                @csrf
                <div class="cr2-heading"><strong>Step 2 · Vendor Refund</strong></div>
                <fieldset {{ $receiptBlock ? 'disabled' : '' }} data-receipt-fields data-blocked="{{ $receiptBlock ? '1' : '0' }}">
                    <div class="cr2-grid">
                        <label>Refund Due<input type="text" readonly value="{{ number_format($refundDue, 2, '.', '') }}"></label>
                        <label>Already Received<input type="text" readonly value="{{ number_format((float) $vendor['total_refunded'], 2, '.', '') }}"></label>
                        <label>Received Amount *<input type="number" name="refund_amount" min="0.01" max="{{ number_format($refundDue, 2, '.', '') }}" step="0.01" required></label>
                        <label>Refund Method *<select name="refund_type" required><option value="">Select refund method</option>@foreach ($refundMethods as $method)<option>{{ $method }}</option>@endforeach</select></label>
                        <label>Refund Date *<input type="date" name="refund_date" required></label>
                        <label class="cr2-wide">Refund proof (PDF/JPG/PNG, up to 2MB) *<input type="file" name="refund_proof" accept=".pdf,.png,.jpg,.jpeg" required></label>
                    </div>
                    <div class="cr2-actions"><button type="submit" class="ti-btn ti-btn-primary-full">Save Refund</button></div>
                </fieldset>
            </form>
            <a href="{{ route('admin.operations.vendor-refunds.index', ['vendor_payment' => $vendor['id']]) }}" class="ti-btn ti-btn-outline-primary ti-btn-sm mt-3" style="width:auto;">Open Vendor Refund Queue</a>
        </div>
    </div>
    @endforeach
</div>
<script src="{{ asset('assets/admin/js/crm/customer-refund-two-step.js') }}?v={{ filemtime(public_path('assets/admin/js/crm/customer-refund-two-step.js')) }}" defer></script>
<script src="{{ asset('assets/admin/js/crm/no-ride-refund.js') }}?v={{ filemtime(public_path('assets/admin/js/crm/no-ride-refund.js')) }}" defer></script>
@endsection
