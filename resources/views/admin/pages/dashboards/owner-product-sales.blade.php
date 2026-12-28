@extends('admin.layouts.header')

@section('content')

<link
    rel="stylesheet"
    href="{{ asset(
        'assets/admin/css/crm/dashboards/owner-dashboard.css'
    ) }}?v={{ filemtime(public_path('assets/admin/css/crm/dashboards/owner-dashboard.css')) }}"
>

@php
    $filters = $report['filters'];
    $scope = $filters['scope'];

    $backQuery = array_filter(array_merge(
        $period['query'],
        $filters
    ));

@endphp

<main class="od2">

    <div class="ow-wrap ow-ps-report">

        {{-- HEADER AND BACK BUTTON --}}

        <header class="ow-head">

            <div>

                <h1>
                    Sales by Product Details
                </h1>

                <p>
                   {{ $period['label'] }}
                    &middot; First approved payment cohort
                </p>

            </div>

            <a
                class="ow-ps-button"
                href="{{ route(
                    'admin.owner.dashboard',
                    $backQuery
                ) }}#ow-product-sales"
            >
                <i class="ri-arrow-left-line"></i>
                Back to Dashboard
            </a>

        </header>

        {{-- FILTERS --}}

        <section class="ow-card">

            <div class="ow-card-head">

                <div>
                    <h2>Filters</h2>
                    <p>Company, team and individual sales</p>
                </div>

            </div>

            <form
                method="GET"
                action="{{ route(
                    'admin.owner.sales-by-product'
                ) }}"
                class="ow-ps-report-filters"
            >

                
<label>
    Reporting Period

    <select name="period" id="ps-period-type">

      @foreach([
        'monthly' => 'Monthly',
        'custom' => 'Custom',
        ] as $key => $label)

            <option
                value="{{ $key }}"
                {{ $period['period'] === $key
                    ? 'selected' : '' }}
            >
                {{ $label }}
            </option>

        @endforeach

    </select>
</label>

<label id="ps-month-wrap">
    Month & Year

    <input
        type="month"
        name="month"
        min="2000-01"
        max="2099-12"
        value="{{ $period['month'] }}"
    >
</label>

<label id="ps-from-wrap">
    From Month / Year
    <input
        type="month"
        name="from_month"
        value="{{ $period['from_month'] }}"
        min="2000-01"
        max="2099-12"
    >
</label>

<label id="ps-to-wrap">
    To Month / Year
    <input
        type="month"
        name="to_month"
        value="{{ $period['to_month'] }}"
        min="2000-01"
        max="2099-12"
    >
</label>

                <label>
                    Sales Scope

                    <select name="scope" id="ps-report-scope">

                        @foreach([
                            'company' => 'Company',
                            'managers' => 'Managers',
                            'people' => 'People'
                        ] as $key => $name)

                            <option
                                value="{{ $key }}"
                                {{ $scope === $key
                                    ? 'selected' : '' }}
                            >
                                {{ $name }}
                            </option>

                        @endforeach

                    </select>
                </label>

                <label id="ps-report-manager-wrap">
                    Manager / Team

                    <select
                        name="manager_id"
                        id="ps-report-manager"
                    >

                        <option value="">All Managers</option>

                        @foreach($report['managers'] as $manager)

                            <option
                                value="{{ $manager['id'] }}"
                                {{ $filters['manager_id']
                                    === $manager['id']
                                    ? 'selected' : '' }}
                            >
                                {{ $manager['name'] }}
                            </option>

                        @endforeach

                    </select>
                </label>

                <label id="ps-report-person-wrap">
                    Salesperson

                    <select
                        name="person_id"
                        id="ps-report-person"
                    >

                        <option value="">All People</option>

                        @foreach($report['people'] as $person)

                            <option
                                value="{{ $person['id'] }}"
                                {{ $filters['person_id']
                                    === $person['id']
                                    ? 'selected' : '' }}
                            >
                                {{ $person['name'] }}
                            </option>

                        @endforeach

                    </select>
                </label>

                <label>
                    Product

                    <select name="product">

                        <option value="">All Products</option>

                        @foreach($report['products'] as $product)

                            <option
                                value="{{ $product['key'] }}"
                                {{ $filters['product']
                                    === $product['key']
                                    ? 'selected' : '' }}
                            >
                                {{ $product['product'] }}
                            </option>

                        @endforeach

                    </select>
                </label>

                <div class="ow-ps-filter-actions">

                    <button
                        type="submit"
                        class="ow-ps-button"
                    >
                        Apply Filters
                    </button>

                    <a href="{{ route(
                        'admin.owner.sales-by-product',
                        $period['query']
                    ) }}">
                        Reset
                    </a>

                </div>

            </form>

        </section>

        {{-- SUMMARY CARDS --}}

        <section class="ow-grid ow-row">

            <div class="ow-card s4">

                <div class="ow-ps-stat">

                    <span>Sales Amount</span>

                    <strong>
                        &#8377;{{ number_format(
                            $report['total'], 2
                        ) }}
                    </strong>

                </div>

            </div>

            <div class="ow-card s4">

                <div class="ow-ps-stat">

                    {{-- Owner rule E population: excludes approved or effectively paid customer refunds. --}}
                    <span title="Excluding approved or refunded customer refunds">Eligible Distinct Bookings</span>

                    <strong data-eligible-bookings>
                        {{ number_format($report['bookings']) }}
                    </strong>

                </div>

            </div>

            <div class="ow-card s4">

                <div class="ow-ps-stat">

                    <span>Average Booking Value</span>

                    {{-- Final chargeable customer amount / distinct eligible bookings (filtered scope). --}}
                    <strong data-average-booking-value>
                        &#8377;{{ number_format(
                            $report['bookings'] > 0
                                ? $report['chargeable_amount']
                                    / $report['bookings']
                                : 0,
                            2
                        ) }}
                    </strong>

                </div>

            </div>

        </section>

        <section class="ow-grid ow-row" aria-label="Product sales financial metrics">
            @php
                $productMetricLabels = [
                    'Effective Received Cash' => 'Customer Received Amount',
                    'Profit Amount' => 'Product Sales Profit Amount',
                    'Profit %' => 'Product Sales Profit Margin %',
                ];
            @endphp
            @foreach([
                'Effective Received Cash' => $report['received'],
                'Adjusted Vendor Cost' => $report['vendor_cost'],
                'Profit Amount' => $report['profit_amount'],
            ] as $label => $amount)
                <div class="ow-card s4">
                    <div class="ow-ps-stat">
                        <span>{{ $productMetricLabels[$label] ?? $label }}</span>
                        <strong>&#8377;{{ number_format($amount, 2) }}</strong>
                    </div>
                </div>
            @endforeach
            @foreach([
                'Profit %' => $report['profit_percentage'],
                'Booking Conversion' => $report['booking_percentage'],
            ] as $label => $percentage)
                <div class="ow-card s4">
                    <div class="ow-ps-stat">
                        <span>{{ $productMetricLabels[$label] ?? $label }}</span>
                        <strong>{{ $percentage === null ? 'N/A' : number_format($percentage, 2) . '%' }}</strong>
                    </div>
                </div>
            @endforeach
        </section>

        {{-- PRODUCT SUMMARY TABLE --}}

        <section class="ow-card ow-row">

            <div class="ow-card-head">

                <div>
                    <h2>Product-wise Summary</h2>
                    <p>Sales for the selected filters</p>
                </div>

            </div>

            <div class="ow-ps-table-wrap">

                <table class="ow-ps-table">

                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Sales Bookings</th>
                            <th>Amount</th>
                            <th>Share</th>
                        </tr>
                    </thead>

                    <tbody>

                        @forelse($report['rows'] as $row)

                            <tr>
                                <td>{{ $row['product'] }}</td>

                                <td>{{ $row['count'] }}</td>

                                <td>
                                    &#8377;{{ number_format(
                                        $row['amount'], 2
                                    ) }}
                                </td>

                                <td>{{ $row['share'] }}%</td>
                            </tr>

                        @empty

                            <tr>
                                <td colspan="4">
                                    No approved bookings found.
                                </td>
                            </tr>

                        @endforelse

                    </tbody>

                    <tfoot>
                        <tr>
                            <th>Total</th>

                            <th>{{ $report['bookings'] }}</th>

                            <th>
                                &#8377;{{ number_format(
                                    $report['total'], 2
                                ) }}
                            </th>

                            <th>
                                {{ $report['total'] > 0
                                    ? '100%' : '—' }}
                            </th>
                        </tr>
                    </tfoot>

                </table>

            </div>

        </section>

        {{-- SALESPERSON BREAKDOWN TABLE --}}

        <section class="ow-card ow-row">

            <div class="ow-card-head">

                <div>
                    <h2>Salesperson Breakdown</h2>

                    <p>
                        Product-wise sales by employee and team
                    </p>
                </div>

            </div>

            <div class="ow-ps-table-wrap">

                <table class="ow-ps-table">

                    <thead>
                        <tr>
                            <th>Salesperson</th>
                            <th>Manager / Team</th>
                            <th>Product</th>
                            <th>Sales Bookings</th>
                            <th>Amount</th>
                        </tr>
                    </thead>

                    <tbody>

                        @forelse($report['details'] as $row)

                            <tr>
                                <td>{{ $row['person'] }}</td>
                                <td>{{ $row['team'] }}</td>
                                <td>{{ $row['product'] }}</td>
                                <td>{{ $row['count'] }}</td>

                                <td>
                                    &#8377;{{ number_format(
                                        $row['amount'], 2
                                    ) }}
                                </td>
                            </tr>

                        @empty

                            <tr>
                                <td colspan="5">
                                    No matching salesperson data.
                                </td>
                            </tr>

                        @endforelse

                    </tbody>

                </table>

            </div>

            <p class="ow-ps-note">
                Multiple-product bookings are shown separately
                until verified product-level amounts are available.
                Team reporting uses current CRM team assignments.
            </p>

        </section>

    </div>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const scope = document.getElementById('ps-report-scope');
    const manager = document.getElementById('ps-report-manager');
    const person = document.getElementById('ps-report-person');

    const managerWrap =
        document.getElementById('ps-report-manager-wrap');

    const personWrap =
        document.getElementById('ps-report-person-wrap');

    const managers = @json($report['managers']);
    const people = @json($report['people']);

    function refreshFilters(resetPerson = false) {

        const managerScope = scope.value === 'managers';
        const companyScope = scope.value === 'company';

        managerWrap.hidden = !managerScope;
        manager.disabled = !managerScope;

        personWrap.hidden = companyScope;
        person.disabled = companyScope;

        const selectedPerson = resetPerson
            ? ''
            : person.value;

        let options = people;

        if (managerScope && manager.value) {

            const team = managers.find(
                item => item.id === manager.value
            );

            const members = team ? team.members : [];

            options = people.filter(
                item => members.includes(item.id)
            );
        }

        person.replaceChildren(
            new Option('All People', '')
        );

        options.forEach(item => {
            person.add(new Option(item.name, item.id));
        });

        if (options.some(
            item => item.id === selectedPerson
        )) {
            person.value = selectedPerson;
        }
    }

    scope.addEventListener('change', function () {
        refreshFilters(true);
    });

    manager.addEventListener('change', function () {
        refreshFilters(true);
    });

    refreshFilters();

});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const period = document.getElementById(
        'ps-period-type'
    );

    if (!period) return;

    function toggleField(id, visible) {
        const wrapper = document.getElementById(id);

        if (!wrapper) return;

        wrapper.hidden = !visible;

        wrapper.querySelectorAll(
            'input, select'
        ).forEach(function (field) {
            field.disabled = !visible;
            field.required = visible;
        });
    }

    function updatePeriod() {
        const value = period.value;

        toggleField(
            'ps-month-wrap',
            value === 'monthly'
        );

        toggleField(
            'ps-from-wrap',
            value === 'custom'
        );

        toggleField(
            'ps-to-wrap',
            value === 'custom'
        );
    }

    period.addEventListener(
        'change',
        updatePeriod
    );

    const from = document.querySelector(
        '#ps-from-wrap input'
    );

    const to = document.querySelector(
        '#ps-to-wrap input'
    );

    function updateMinimumDate() {
        to.min = from.value || '2000-01';

        if (
            from.value &&
            to.value &&
            to.value < from.value
        ) {
            to.value = from.value;
        }
    }

    from.addEventListener(
        'change',
        updateMinimumDate
    );

    updatePeriod();
    updateMinimumDate();
});
</script>

@endsection
