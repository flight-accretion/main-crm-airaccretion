@php
    $refundSummary = $refundSummary
        ?? app(
            \App\Services\Operations\RefundSummaryService::class
        )->summary();
@endphp
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/refunds.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/refunds.css')) }}">
<header class="refund-heading">
    <h1>Refunds</h1>
    <p>Customer and vendor refunds</p>
</header>
<section class="refund-summary" aria-label="Refund summary">
    
    <div class="refund-stat">
        <strong>
            {{ number_format($refundSummary['customer_pending']) }}
        </strong>
        <span>Customer refund pending</span>
        <small>
            @if(($refundSummary['customer_pending_scope'] ?? 'global') === 'filtered')
                Matching pending customer refund rows
            @else
                All pending customer refunds
            @endif
            @if(!empty($refundSummary['customer_rejected']))
                &middot; <a class="refund-rejected-link" href="{{ route('admin.refunds.index', ['refund_status' => 'rejected']) }}">{{ number_format($refundSummary['customer_rejected']) }} rejected</a>
            @endif
        </small>
    </div>
    <div class="refund-stat"><strong>{{ number_format($refundSummary['vendor_pending']) }}</strong><span>Vendor refund
            pending</span><small>Not yet completed</small></div>
    <div class="refund-stat">
        <strong>{{ $refundSummary['waiting_approval'] === null ? '--' : number_format($refundSummary['waiting_approval']) }}</strong><span>Waiting
            approval</span><small>{{ $refundSummary['waiting_approval'] === null ? 'Approval tracking not set up' : 'Open customer + vendor refunds' }}</small>
    </div>
    <div class="refund-stat">
        <strong>{{ $refundSummary['average_days'] === null ? '--' : $refundSummary['average_days'] . ' days' }}</strong><span>Avg
            time to process</span><small>Completed vendor refunds only</small>
    </div>
</section>
<nav class="refund-tabs" aria-label="Refund type">
    <a href="{{ route('admin.refunds.index') }}"
        class="{{ request()->routeIs('admin.refunds.*') ? 'active' : '' }}">Customer refunds</a>
    <a href="{{ route('admin.operations.vendor-refunds.index') }}"
        class="{{ request()->routeIs('admin.operations.vendor-refunds.*') || request()->routeIs('admin.account.vendor-refunds') ? 'active' : '' }}">Vendor
        refunds</a>
</nav>
<script src="{{ asset('assets/admin/js/crm/refunds.js') }}?v={{ filemtime(public_path('assets/admin/js/crm/refunds.js')) }}" defer></script>