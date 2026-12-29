@extends('admin.layouts.header')
@section('content')
<div class="crm-refunds">
    <div class="refund-heading flex flex-wrap justify-between items-start gap-3 mb-4">
        <div>
            <h1>Cancelled bookings without a ride</h1>
            <p class="mb-0">Cancelled bookings with approved customer payments and no ride record. Start or continue their refund here.</p>
        </div>
        <a href="{{ route('admin.refunds.index') }}" class="ti-btn ti-btn-outline-primary">Customer Refund Queue</a>
    </div>
    <div class="box">
        <div class="box-body">
            <form method="GET" class="flex flex-wrap gap-2 mb-4">
                <input type="search" name="search" value="{{ $search }}" class="form-control" style="max-width: 280px;" placeholder="Customer name or phone" aria-label="Customer name or phone">
                <button type="submit" class="ti-btn ti-btn-primary-full">Search</button>
            </form>
            <div class="table-responsive">
                <table class="table table-bordered refund-list-table w-full">
                    <thead><tr><th>Customer</th><th>Phone</th><th>Approved Payments</th><th>Customer Refund</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($bookings as $booking)
                        <tr data-no-ride-lead="{{ $booking->id }}">
                            <td data-label="Customer">{{ $booking->client?->name ?: '-' }}</td>
                            <td data-label="Phone">{{ $booking->client?->contact_number ?: '-' }}</td>
                            <td data-label="Approved Payments">₹{{ number_format((float) $received->get($booking->id, 0), 2) }}</td>
                            <td data-label="Customer Refund">{{ $started->has($booking->id) ? 'Assessed' : 'Not started' }}</td>
                            <td data-label="Action"><a class="refund-action-link" href="{{ route('admin.refunds.booking.page', $booking->id) }}">{{ $started->has($booking->id) ? 'Open Refund' : 'Start Refund' }}</a></td>
                        </tr>
                        @empty
                        <tr><td colspan="5">No cancelled bookings without a ride need a refund.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $bookings->links() }}
        </div>
    </div>
</div>
<link rel="stylesheet" href="{{ asset('assets/admin/css/crm/refunds.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/refunds.css')) }}">
@endsection
