@extends('admin.layouts.header')
@section('content')
    @php
        $rupees = fn($amount) => number_format((float) $amount, 2);
        $compact = fn($amount) => abs($amount) >= 10000000 ? number_format($amount / 10000000, 2) . ' Cr' : (abs($amount) >= 100000 ? number_format($amount / 100000, 2) . ' L' : number_format($amount, 2));
        $deltaPill = function ($delta) {
            if ($delta === null)
                return '<span class="ow-delta flat">—</span>';
            $up = $delta >= 0;
            return '<span class="ow-delta ' . ($up ? 'up' : 'down') . '"><i class="ri-arrow-' . ($up ? 'up' : 'down') . '-line"></i>' . abs($delta) . '%</span>';
        };
        // Sparkline points from the selected month's daily sales series.
        $sparkPoints = function (array $series, int $w = 96, int $h = 36) {
        if (empty($series)) {
            return '';
        }

        $max = max(1, max($series));
        $step = $w / max(1, count($series) - 1);
        $pts = [];

        foreach (array_values($series) as $i => $v) {
            $pts[] = round($i * $step, 1)
                . ','
                . round($h - 2 - ($v / $max) * ($h - 6), 1);
        }

        return implode(' ', $pts);
    };
        $sparkline = function (array $series, string $color) use ($sparkPoints) {
            $pts = $sparkPoints($series);
            return '<svg width="96" height="36" viewBox="0 0 96 36" fill="none" aria-hidden="true">'
                . '<polyline points="' . $pts . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        };
        $attTone = fn($pct) => $pct === null ? 'flat' : ($pct >= 80 ? 'up' : ($pct >= 50 ? 'flat' : 'down'));
        $attFill = fn($pct) => $pct === null ? '#98a2b3' : ($pct >= 80 ? '#178a4c' : ($pct >= 50 ? '#2f6fed' : '#e5484d'));
        $attBar = fn($pct) => $pct === null ? '#98a2b3' : ($pct >= 80 ? '#178a4c' : ($pct >= 50 ? '#2f6fed' : '#e5484d'));
        $casePalette = ['#2f6fed', '#d97706', '#178a4c', '#7c3aed', '#e5484d', '#0ea5e9'];
        // Automation & Queue Health: AutomationHealthSummaryService (same read model as /admin/automation-health).
        $ah = $automation['health'] ?? \App\Services\Automation\AutomationHealthSummaryService::unavailable('error');
        $ahOverall = match ($ah['state']) {
            'not_migrated' => ['Monitoring unavailable', 'na'],
            'error' => ['Health data unavailable', 'na'],
            'not_initialized' => ['Monitoring not started', 'na'],
            default => match ($ah['overall']) {
                'healthy' => ['Healthy', 'ok'],
                'degraded' => ['Degraded', 'warn'],
                'critical' => ['Critical', 'bad'],
                default => ['Unknown', 'na'],
            },
        };
        $ahCanOpen = auth()->user()?->authorizationRole() === \App\Models\UserType::SUPER_ADMIN;
        $ownerDashboardName = config('crm.owner_dashboard_name', 'Rahul');
        $attentionCount = array_sum(array_map(fn($item) => (int) ($item['count'] ?? 0), $attention));
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/dashboards/owner-dashboard.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/dashboards/owner-dashboard.css')) }}">

    <main class="od2">
        <div class="ow-wrap">

            {{-- ================= GREETING ================= --}}
            <header class="ow-head">
                <div>
                    <h1><i class="ri-vip-crown-line" aria-hidden="true"></i> <span id="ow-greeting">Good day</span>, Owner {{ $ownerDashboardName }} ji</h1>
                    <p>Live executive snapshot &middot; &#8377;{{ $rupees($health['net']) }} net cash inflow in {{ $period['short_label'] }}
                        &middot; {{ number_format($health['active_bookings']) }} bookings &middot;
                        {{ number_format($attentionCount) }} items need attention</p>
                </div>
                <div class="ow-head-controls">
                    <span class="ow-live {{ $ah['scheduler']['status'] === 'running' ? '' : 'stale' }}" data-ah-head-scheduler>
                        {{ ['running' => 'Scheduler heartbeat current', 'stale' => 'Scheduler heartbeat stale'][$ah['scheduler']['status']] ?? 'Scheduler heartbeat unavailable' }}</span>

                    @php
                        $isCustomPeriod = $period['period'] === 'custom';
                        $periodError = $errors->first('period') ?: $errors->first('month') ?: $errors->first('from_month') ?: $errors->first('to_month');
                    @endphp
                    {{-- Owner reporting period: Monthly or Custom (whole months, both included). --}}
                    <form method="GET" action="{{ route('admin.owner.dashboard') }}" class="ow-period"
                        id="owner-period-filter" aria-label="Reporting period">
                        <div class="ow-period-field">
                            <label for="owner-period">Period</label>
                            <select name="period" id="owner-period">
                                <option value="monthly" {{ $isCustomPeriod ? "" : "selected" }}>Monthly</option>
                                <option value="custom" {{ $isCustomPeriod ? "selected" : "" }}>Custom</option>
                            </select>
                        </div>
                        <div class="ow-period-field" data-period-mode="monthly" @if($isCustomPeriod) hidden @endif>
                            <label for="owner-month">Month</label>
                            <input type="month" id="owner-month" name="month" value="{{ $period['month'] }}"
                                min="2000-01" max="2099-12" required {{ $isCustomPeriod ? "disabled" : "" }}>
                        </div>
                        <div class="ow-period-field" data-period-mode="custom" @if(!$isCustomPeriod) hidden @endif>
                            <label for="owner-from-month">From</label>
                            <input type="month" id="owner-from-month" name="from_month" value="{{ $period['from_month'] }}"
                                min="2000-01" max="2099-12" required {{ $isCustomPeriod ? "" : "disabled" }}>
                        </div>
                        <div class="ow-period-field" data-period-mode="custom" @if(!$isCustomPeriod) hidden @endif>
                            <label for="owner-to-month">To</label>
                            <input type="month" id="owner-to-month" name="to_month" value="{{ $period['to_month'] }}"
                                min="{{ $period['from_month'] }}" max="2099-12" required {{ $isCustomPeriod ? "" : "disabled" }}>
                        </div>
                        <button type="submit" class="ow-period-apply" title="Apply period">
                            <i class="ri-check-line" aria-hidden="true"></i><span>Apply</span>
                        </button>
                        <a href="{{ route('admin.owner.dashboard') }}"
                        class="ow-period-apply"
                        title="Reset to current month" style="color: white;">
                            <i class="ri-refresh-line" aria-hidden="true"></i>
                            <span>Reset</span>
                        </a>
                        <p class="ow-period-error" id="owner-period-error" role="alert" @if(!$periodError) hidden @endif>{{ $periodError }}</p>
                    </form>
                    <span class="ow-period-current" id="owner-period-label" title="Selected reporting period">
                        <i class="ri-calendar-line" aria-hidden="true"></i> {{ $period['label'] }}
                    </span>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('owner-period-filter');
    if (!form) return;

    const period = form.querySelector('#owner-period');
    const from = form.querySelector('#owner-from-month');
    const to = form.querySelector('#owner-to-month');
    const error = form.querySelector('#owner-period-error');

    function updatePeriod() {
        const mode = period.value === 'custom' ? 'custom' : 'monthly';

        form.querySelectorAll('[data-period-mode]').forEach(function (field) {
            const active = field.dataset.periodMode === mode;
            field.hidden = !active;
            field.querySelectorAll('input').forEach(function (input) {
                input.disabled = !active;
            });
        });
    }

    period.addEventListener('change', updatePeriod);
    from.addEventListener('change', function () {
        to.min = from.value || '2000-01';
    });

    form.addEventListener('submit', function (event) {
        if (period.value !== 'custom') return;

        if (!from.value || !to.value || from.value > to.value) {
            event.preventDefault();
            error.textContent = 'Choose a From month and a To month that is the same or later.';
            error.hidden = false;
            to.focus();
        }
    });

    updatePeriod();
});
</script>
                </div>
            </header>

            {{-- ================= KPI ROW ================= --}}
            <section class="ow-grid ow-kpi-row" aria-label="Business health">

            {{-- Booking Profit: centralized ProfitLossSummaryService (final chargeable amount
                 less final adjusted vendor cost) for bookings first approved in the selected period. --}}
            <a
                class="ow-card ow-kpi s3"
                href="{{ route('admin.report.profit-loss', $period['query']) }}"
                aria-label="Open Booking Profit/Loss in the Profit and Loss Report"
                style="display:block;text-decoration:none;color:inherit"
            >
                <div class="ow-kpi-top">
                    <span class="ow-kpi-label">Booking Profit/Loss</span>
                    <span class="ow-kpi-ico green">
                        <i class="ri-line-chart-line" aria-hidden="true"></i>
                    </span>
                </div>

                <div class="ow-kpi-mid">
                    <span
                        class="ow-kpi-value"
                        data-tnum
                        title="&#8377;{{ $rupees($health['booking_profit']) }}"
                    >
                        &#8377;{!! $compact($health['booking_profit']) !!}
                    </span>
                </div>

                <div>
                    {!! $deltaPill($health['booking_profit_delta']) !!}
                    <span class="ow-kpi-foot">
                        Final chargeable booking amount less final vendor cost
                        &middot; bookings first paid in {{ $period['short_label'] }}
                        &middot; vs {{ $period['previous_label'] }}
                    </span>
                </div>

                @if (($health['booking_profit_review_pending'] ?? 0) > 0)
                    <div class="ow-kpi-foot">
                        {{ number_format($health['booking_profit_review_pending']) }} cancelled booking(s) awaiting settlement review
                    </div>
                @endif
            </a>

            <a
                class="ow-card ow-kpi s3"
                href="{{ route('admin.report.profit-loss', $period['query']) }}"
                aria-label="Open booking profitability in the Profit and Loss Report"
                style="display:block;text-decoration:none;color:inherit"
            >
                <div class="ow-kpi-top">
                    {{-- T-048: exact owner-requested spelling "Commision earned". --}}
                    <span class="ow-kpi-label">Earned Revenue Profit/Loss</span>
                    <span class="ow-kpi-ico green">
                        <i class="ri-funds-line" aria-hidden="true"></i>
                    </span>
                </div>

                <div class="ow-kpi-mid">
                    <span
                        class="ow-kpi-value"
                        data-tnum
                        title="&#8377;{{ $rupees($health['profit_loss']) }}"
                    >
                        &#8377;{!! $compact($health['profit_loss']) !!}
                    </span>
                </div>

                <div>
                    {!! $deltaPill($health['profit_loss_delta']) !!}
                    <span class="ow-kpi-foot">
                        Effective approved receipts capped at chargeable revenue, less adjusted vendor cost
                        &middot; vs {{ $period['previous_label'] }}
                    </span>
                </div>

                <div class="ow-kpi-foot">
                    View Booking Profit in the Profit and Loss Report
                </div>
            </a>

                <div class="ow-card ow-kpi s3">
                    <div class="ow-kpi-top"><span class="ow-kpi-label">Approved Customer Collections (Period)</span><span class="ow-kpi-ico brand"><i
                                class="ri-bank-card-line" aria-hidden="true"></i></span></div>
                    <div class="ow-kpi-mid">
                        <span class="ow-kpi-value" data-tnum
                            title="&#8377;{{ $rupees($health['collected']) }}">&#8377;{!! $compact($health['collected']) !!}</span>
                        <span class="ow-spark">{!! $sparkline($salesChart['company'], '#2f6fed') !!}</span>
                    </div>
                    <div>{!! $deltaPill($health['collected_delta']) !!} <span class="ow-kpi-foot">approved payments</span>
                    </div>
                </div>
                <div class="ow-card ow-kpi s3">
                    <div class="ow-kpi-top"><span class="ow-kpi-label">Total Disbursements (Period)</span><span class="ow-kpi-ico red"><i
                                class="ri-money-rupee-circle-line" aria-hidden="true"></i></span></div>
                    <div class="ow-kpi-mid">
                        <span class="ow-kpi-value" data-tnum
                            title="&#8377;{{ $rupees($health['paid_out']) }}">&#8377;{!! $compact($health['paid_out']) !!}</span>
                        <span class="ow-spark">{!! $sparkline($salesChart['company'], '#e5484d') !!}</span>
                    </div>
                    <div>{!! $deltaPill($health['paid_out_delta']) !!} <span class="ow-kpi-foot">vendors + customer
                            refunds</span></div>
                </div>
                
                <div class="ow-card ow-kpi s3">
                    <div class="ow-kpi-top">
                        <span class="ow-kpi-label">Bookings</span>
                        <span class="ow-kpi-ico violet">
                            <i class="ri-plane-line" aria-hidden="true"></i>
                        </span>
                    </div>

                    <div class="ow-kpi-mid">
                        <span class="ow-kpi-value" data-tnum>
                            {{ number_format($health['active_bookings']) }}
                        </span>

                        <!-- <span class="ow-spark">
                            {!! $sparkline($salesChart['company'], '#7c3aed') !!}
                        </span> -->
                    </div>

                    <div>
                        <span class="ow-delta flat">
                            <i class="ri-check-line"></i>
                            Approved
                        </span>

                        <span class="ow-kpi-foot">
                            Partial + full payment bookings
                        </span>
                    </div>
                </div>
            </section>

            {{-- ================= NEEDS ATTENTION ================= --}}
            <h2 style="font-size:13px;font-weight:700;margin:24px 2px 12px;display:flex;align-items:center;gap:10px">
                Needs your attention
                <span
                    style="font-size:11px;font-weight:650;color:var(--ow-amber);background:var(--ow-amber-soft);border-radius:99px;padding:3px 10px">
                    {{ $attention['payments']['count'] + $attention['vendor_overdue']['count'] + $attention['customer_refunds']['count'] + $attention['vendor_refunds']['count'] }}
                    open items
                </span>
            </h2>
            <section class="ow-grid" aria-label="Needs attention">
                <a class="ow-card ow-att amber s3"
                    href="{{ route('admin.account.payment-review', ['payment_status' => 'pending']) }}">
                    <div class="ow-att-top">
                        <span class="ow-att-ico"><i class="ri-wallet-3-line" aria-hidden="true"></i></span>
                        <div>
                            <div class="ow-att-num" data-tnum>{{ number_format($attention['payments']['count']) }}</div>
                            <div class="ow-att-amt">&#8377;{{ $compact($attention['payments']['amount']) }} waiting</div>
                        </div>
                    </div>
                    <h3>Customer Payments Awaiting Approval</h3>
                    <div class="ow-att-sub">
                        @if($attention['payments']['oldest_days'] !== null)<span class="ow-tag hot">oldest
                        {{ $attention['payments']['oldest_days'] }} days</span>@else<span class="ow-tag">none
                            waiting</span>@endif
                    </div>
                    <span class="ow-att-link">Review payments <i class="ri-arrow-right-line" aria-hidden="true"></i></span>
                </a>
                <a class="ow-card ow-att red s3" href="{{ route('admin.account.vendor-payments') }}">
                    <div class="ow-att-top">
                        <span class="ow-att-ico"><i class="ri-alert-line" aria-hidden="true"></i></span>
                        <div>
                            <div class="ow-att-num" data-tnum>{{ number_format($attention['vendor_overdue']['count']) }}
                            </div>
                            <div class="ow-att-amt">&#8377;{{ $compact($attention['vendor_overdue']['amount']) }} overdue
                            </div>
                        </div>
                    </div>
                    <h3>Vendor Balance Amount</h3>
                    <div class="ow-att-sub"><span class="ow-tag hot">past service date</span></div>
                    <span class="ow-att-link">Vendor payments <i class="ri-arrow-right-line" aria-hidden="true"></i></span>
                </a>
                <a class="ow-card ow-att amber s3"
                    href="{{ route('admin.refunds.index', ['refund_status' => 'pending']) }}">
                    <div class="ow-att-top">
                        <span class="ow-att-ico"><i class="ri-refund-2-line" aria-hidden="true"></i></span>
                        <div>
                            <div class="ow-att-num" data-tnum>{{ number_format($attention['customer_refunds']['count']) }}
                            </div>
                            <div class="ow-att-amt">&#8377;{{ $compact($attention['customer_refunds']['amount']) }} outstanding payable
                            </div>
                        </div>
                    </div>
                    <h3>Actionable Customer Refunds</h3>
                    <div class="ow-att-sub">
                        @if($attention['customer_refunds']['oldest_days'] !== null)<span class="ow-tag hot">oldest
                        {{ $attention['customer_refunds']['oldest_days'] }} days</span>@else<span class="ow-tag">none
                            waiting</span>@endif
                    </div>
                    <span class="ow-att-link">Review refunds <i class="ri-arrow-right-line" aria-hidden="true"></i></span>
                </a>
                <a class="ow-card ow-att amber s3" href="{{ route('admin.operations.vendor-refunds.index') }}">
                    <div class="ow-att-top">
                        <span class="ow-att-ico"><i class="ri-bank-line" aria-hidden="true"></i></span>
                        <div>
                            <div class="ow-att-num" data-tnum>{{ number_format($attention['vendor_refunds']['count']) }}
                            </div>
                            <div class="ow-att-amt">&#8377;{{ $compact($attention['vendor_refunds']['amount']) }} due</div>
                        </div>
                    </div>
                    <h3>Vendor Refund Due</h3>
                    <div class="ow-att-sub"><span class="ow-tag">open cases</span></div>
                    <span class="ow-att-link">Vendor refunds <i class="ri-arrow-right-line" aria-hidden="true"></i></span>
                </a>
            </section>

            {{-- ================= SALES CHART + SOURCES ================= --}}
            <section class="ow-grid ow-row" aria-label="Sales and lead sources">
                <div class="ow-card s8">
                    <div class="ow-card-head">
                        <div>
                            <h2>Sales Amount</h2>
                            <p>
                            Sales Amount &middot;
                            {{ $period['label'] }}
                        </p>
                        </div>
                        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                            <select id="ow-person-select" class="ow-person-select" style="display:none"
                                aria-label="Choose salesperson">
                                @foreach(collect($salesChart['people_options'])->groupBy('group') as $group => $people)
                                    <optgroup label="{{ $group }}">
                                        @foreach($people as $person)
                                            <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <div class="ow-seg" role="group" aria-label="Sales scope">
                                <button type="button" class="ow-seg-btn active" data-scope="company"
                                    aria-pressed="true">Company</button>
                                <button type="button" class="ow-seg-btn" data-scope="managers"
                                    aria-pressed="false">Managers</button>
                                <button type="button" class="ow-seg-btn" data-scope="people"
                                    aria-pressed="false">People</button>
                            </div>
                        </div>
                    </div>
                    <div style="display:flex;align-items:baseline;gap:9px;margin:-4px 0 8px">
                        <strong id="ow-sales-total" style="font-size:21px;font-weight:700;letter-spacing:-.3px"
                            data-tnum></strong>
                        <span id="ow-sales-total-sub" style="font-size:11.5px;color:var(--ow-muted)"></span>
                    </div>
                    <div id="ow-sales-chart" class="ow-chart-box" aria-label="Daily sales chart"></div>
                </div>
                <div class="ow-card s4">
                    <div class="ow-card-head">
                        <div>
                            <h2>Lead sources</h2>
                            <p>Where enquiries come from</p>
                        </div>
                        <span class="ow-pill">{{ $period['short_label'] }}</span>
                    </div>
                    <div class="ow-donut-wrap">
                        <div id="ow-source-chart" aria-label="Lead source donut chart"></div>
                        <div class="ow-donut-center">
                            <div><strong data-tnum>{{ number_format($sources['total']) }}</strong><span>leads this
                                    month</span></div>
                        </div>
                    </div>
                    <div class="ow-legend">
                        @foreach($sources['buckets'] as $bucket)
                            @if($sources['total'] > 0)
                                <div class="ow-legend-row"><i style="background:{{ $bucket['color'] }}"></i>{{ $bucket['label'] }}
                                    <span>&middot; {{ round($bucket['count'] / $sources['total'] * 100) }}%</span><b
                                        data-tnum>{{ number_format($bucket['count']) }}</b></div>
                            @endif
                        @endforeach
                    </div>
                </div>
            </section>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const root = document.getElementById('ow-product-sales');

    if (!root) return;

    const form = root.querySelector('#ps-filter-form');
    const scope = root.querySelector('#ps-scope');
    // The widget reports the dashboard's selected period (Monthly or Custom).
    const periodFields = root.querySelectorAll('[data-ps-period]');
    const manager = root.querySelector('#ps-manager');
    const person = root.querySelector('#ps-person');
    const product = root.querySelector('#ps-product');

    const tabs = root.querySelectorAll('[data-product-scope]');
    const loading = root.querySelector('#ps-loading');
    const error = root.querySelector('#ps-error');

    const endpoint = @json(
        route('admin.owner.sales-by-product.data')
    );

    const colors = [
        '#2f6fed',
        '#d97706',
        '#178a4c',
        '#7c3aed',
        '#e5484d',
        '#0ea5e9',
        '#94a3b8',
        '#6366f1'
    ];

    let activeRequest = null;
    let requestVersion = 0;

    let lastFilters = {
        scope: scope.value,
        manager: manager.value,
        person: person.value,
        product: product.value
    };

    function money(value) {
        return '₹' + Number(value || 0).toLocaleString(
            'en-IN',
            {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }
        );
    }

    function compact(value) {
        value = Number(value || 0);

        if (Math.abs(value) >= 10000000) {
            return '₹' + (value / 10000000).toFixed(2) + ' Cr';
        }

        if (Math.abs(value) >= 100000) {
            return '₹' + (value / 100000).toFixed(2) + ' L';
        }

        return money(value);
    }

    function percentage(value) {
        return value === null || value === undefined
            ? 'N/A'
            : Number(value).toFixed(2) + '%';
    }

    function setText(id, value) {
        const element = root.querySelector('#' + id);

        if (element) {
            element.textContent = value;
        }
    }

    function createElement(tag, className, text) {
        const element = document.createElement(tag);

        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;

        return element;
    }

    function detailsUrl(base, key) {
        const url = new URL(base, window.location.origin);

        if (key && key !== '__others') {
            url.searchParams.set('product', key);
        }

        return url.toString();
    }

    function updateScopeControls() {
        const managerScope = scope.value === 'managers';
        const peopleScope = scope.value === 'people';

        manager.hidden = !managerScope;
        manager.disabled = !managerScope;

        person.hidden = !peopleScope;
        person.disabled = !peopleScope;

        tabs.forEach(function (tab) {
            const selected =
                tab.dataset.productScope === scope.value;

            tab.classList.toggle('active', selected);

            tab.setAttribute(
                'aria-pressed',
                selected ? 'true' : 'false'
            );
        });
    }

    function refreshOptions(select, options, placeholder) {
        const selected = select.value;

        select.replaceChildren(
            new Option(placeholder, '')
        );

        options.forEach(function (item) {
            select.add(new Option(item.name, item.id));
        });

        if (options.some(item => item.id === selected)) {
            select.value = selected;
        }
    }

    function updateKpis(report) {
        setText('ps-achieved-sales', money(report.total));
        setText('ps-received', money(report.received));
        setText('ps-vendor-cost', money(report.vendor_cost));
        setText('ps-profit-amount', money(report.profit_amount));

        setText(
            'ps-distinct-bookings',
            Number(report.bookings).toLocaleString('en-IN')
        );

        setText(
            'ps-profit-percentage',
            percentage(report.profit_percentage)
        );

        setText(
            'ps-booking-percentage',
            percentage(report.booking_percentage)
        );

        setText(
            'ps-conversion-count',
            report.bookings + ' / ' +
                report.total_leads + ' leads'
        );

        const profit = root.querySelector(
            '#ps-profit-percentage'
        );

        profit.classList.toggle(
            'ow-ps-negative',
            report.profit_percentage !== null &&
                Number(report.profit_percentage) < 0
        );
    }

    function chartRows(rows) {
        const result = rows.slice(0, 7);

        if (rows.length > 7) {
            const remaining = rows.slice(7);

            result.push({
                key: '__others',
                product: 'Other products',
                amount: remaining.reduce(
                    (sum, row) =>
                        sum + Number(row.amount),
                    0
                ),
                count: remaining.reduce(
                    (sum, row) =>
                        sum + Number(row.count),
                    0
                )
            });
        }

        return result;
    }

    function renderBars(rows, url) {
        const container = root.querySelector('#ps-bars');

        container.replaceChildren();

        if (!rows.length) {
            container.appendChild(
                createElement(
                    'p',
                    'ow-ps-empty',
                    'No approved bookings for this selection.'
                )
            );

            return;
        }

        const maximum = Math.max(
            1,
            ...rows.map(row => Math.abs(Number(row.amount)))
        );

        rows.forEach(function (row, index) {
            const link = createElement('a', 'ow-ps-bar');

            link.href = detailsUrl(url, row.key);

            link.target = '_blank';
            link.rel = 'noopener';

            const label = createElement(
                'div',
                'ow-ps-bar-label'
            );

            label.appendChild(
                createElement('span', '', row.product)
            );

            label.appendChild(
                createElement('b', '', compact(row.amount))
            );

            const track = createElement(
                'div',
                'ow-ps-bar-track'
            );

            const fill = createElement(
                'div',
                'ow-ps-bar-fill'
            );

            const amount = Number(row.amount);

            fill.style.width =
                Math.abs(amount) / maximum * 100 + '%';

            fill.style.background = amount < 0
                ? '#e5484d'
                : colors[index % colors.length];

            track.appendChild(fill);
            link.appendChild(label);
            link.appendChild(track);

            container.appendChild(link);
        });
    }

    function renderDonut(report, rows, url) {
        const donut = root.querySelector('#ps-donut');

        const container = root.querySelector(
            '#ps-share-content'
        );

        container.replaceChildren();

        donut.href = url;

        setText(
            'ps-donut-total',
            compact(report.total)
        );

        const total = rows.reduce(
            (sum, row) => sum + Number(row.amount),
            0
        );

        const hasNegative = report.rows.some(
            row => Number(row.amount) < 0
        );

        if (total <= 0 || hasNegative) {
            donut.style.background =
                'var(--ow-slate-soft)';

            container.appendChild(
                createElement(
                    'p',
                    'ow-ps-empty',
                    'Product share unavailable. View Details for all amounts.'
                )
            );

            return;
        }

        let offset = 0;
        const stops = [];

        const legend = createElement(
            'div',
            'ow-legend ow-ps-legend'
        );

        rows.forEach(function (row, index) {
            const share =
                Number(row.amount) / total * 100;

            const color = colors[index % colors.length];

            if (share > 0) {
                stops.push(
                    color + ' ' + offset + '% ' +
                    (offset + share) + '%'
                );

                offset += share;
            }

            const link = createElement(
                'a',
                'ow-legend-row'
            );

            link.href = detailsUrl(url, row.key);

            link.target = '_blank';
            link.rel = 'noopener';

            const dot = createElement('i');
            dot.style.background = color;

            const label = createElement(
                'div',
                'ow-ps-legend-label',
                row.product + ' · ' + share.toFixed(1) + '%'
            );

            const amount = createElement(
                'b',
                '',
                compact(row.amount)
            );

            link.appendChild(dot);
            link.appendChild(label);
            link.appendChild(amount);

            legend.appendChild(link);
        });

        donut.style.background =
            'conic-gradient(' + stops.join(',') + ')';

        container.appendChild(legend);
    }

    async function loadData() {
        const version = ++requestVersion;

        if (activeRequest) {
            activeRequest.abort();
        }

        activeRequest = new AbortController();

        loading.hidden = false;
        error.hidden = true;

        root.setAttribute('aria-busy', 'true');

        const requested = {
            scope: scope.value,
            manager: manager.value,
            person: person.value,
            product: product.value
        };

        const params = new URLSearchParams({ scope: requested.scope });

        periodFields.forEach(function (field) {
            params.set(field.name, field.value);
        });

        if (requested.scope === 'managers') {
            params.set('manager_id', requested.manager);
        }

        if (requested.scope === 'people') {
            params.set('person_id', requested.person);
        }

        if (requested.product) {
            params.set('product', requested.product);
        }

        try {
            const response = await fetch(
                endpoint + '?' + params.toString(),
                {
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    signal: activeRequest.signal,
                    cache: 'no-store'
                }
            );

            if (!response.ok) {
                throw new Error(
                    'Unable to load product sales.'
                );
            }

            const data = await response.json();

            if (version !== requestVersion) return;

            const report = data.report;
            const rows = chartRows(report.rows);

            updateKpis(report);

            renderBars(rows, data.details_url);

            renderDonut(
                report,
                rows,
                data.details_url
            );

            setText(
                'ps-period-label',
                data.period_label
            );

            setText(
                'ps-heading-period',
                data.period_label
            );

            root.querySelector(
                '#ps-details-link'
            ).href = data.details_url;

            refreshOptions(
                manager,
                report.managers,
                'All Managers'
            );

            refreshOptions(
                person,
                report.people,
                'All People'
            );

            lastFilters = requested;

        } catch (exception) {
            if (
                exception.name === 'AbortError' ||
                version !== requestVersion
            ) {
                return;
            }

            scope.value = lastFilters.scope;
            manager.value = lastFilters.manager;
            person.value = lastFilters.person;
            product.value = lastFilters.product;

            updateScopeControls();

            error.textContent =
                'Unable to update sales. Please try again.';

            error.hidden = false;

        } finally {
            if (version === requestVersion) {
                loading.hidden = true;
                root.setAttribute('aria-busy', 'false');
            }
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            scope.value = tab.dataset.productScope;

            manager.value = '';
            person.value = '';

            updateScopeControls();
            loadData();
        });
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        loadData();
    });

    manager.addEventListener('change', loadData);
    person.addEventListener('change', loadData);
    product.addEventListener('change', loadData);

    updateScopeControls();
});
</script>



{{-- ================= PRODUCT SALES ================= --}}

@php
    $ps = $productReport;
    $psFilters = $ps['filters'];
    $psScope = $psFilters['scope'];

    $psQuery = array_filter(array_merge(
        $period['query'],
        $psFilters
    ));

    $psColors = [
        '#2f6fed',
        '#d97706',
        '#178a4c',
        '#7c3aed',
        '#e5484d',
        '#0ea5e9',
        '#94a3b8',
        '#6366f1',
    ];

    // Group remaining products into a single visual bucket.
    // The detailed report still contains every product.
    $psRows = collect($ps['rows']);
    $psChartRows = $psRows->take(7)->values();

    if ($psRows->count() > 7) {
        $remaining = $psRows->slice(7);

        $psChartRows->push([
            'key' => '__others',
            'product' => 'Other products',
            'count' => $remaining->sum('count'),
            'amount' => $remaining->sum('amount'),
        ]);
    }

    $psMax = max(
    1,
    $psChartRows->max(
        fn ($row) => abs((float) $row['amount'])
    ) ?? 0
);

    $psDonutAvailable = $ps['total'] > 0
        && !$psRows->contains(
            fn ($row) => $row['amount'] < 0
        );

    $psOffset = 0;
    $psStops = [];

    if ($psDonutAvailable) {
        foreach ($psChartRows as $index => $row) {

            $share = max(0, $row['amount'])
                / $psChartRows->sum('amount') * 100;

            if ($share <= 0) {
                continue;
            }

            $end = $psOffset + $share;

            $psStops[] = $psColors[$index]
                . ' ' . $psOffset . '% '
                . $end . '%';

            $psOffset = $end;
        }
    }

    $psGradient = count($psStops)
        ? 'conic-gradient('
            . implode(',', $psStops)
            . ')'
        : 'var(--ow-slate-soft)';
@endphp

<section
    class="ow-grid ow-row ow-ps-section"
    id="ow-product-sales"
    aria-label="Product-wise sales"
>

    {{-- LEFT: PRODUCT SALES GRAPH --}}

    <div class="ow-card s8 ow-ps-main">

        <div class="ow-card-head ow-ps-header">

            <div>
                <h2>Sales by Product</h2>

                <p>
                Achieved sales &middot;

                <span id="ps-heading-period">
                    {{ $period['label'] }}
                </span>
            </p>
            </div>


<div class="ow-seg" aria-label="Product sales scope">

    @foreach([
        'company' => 'Company',
        'managers' => 'Managers',
        'people' => 'People'
    ] as $key => $label)

        <button
            type="button"
            class="ow-ps-tab {{ $psScope === $key ? 'active' : '' }}"
            data-product-scope="{{ $key }}"
            aria-pressed="{{ $psScope === $key ? 'true' : 'false' }}"
        >
            {{ $label }}
        </button>

    @endforeach

</div>

        </div>

        
<form
    id="ps-filter-form"
    class="ow-ps-filters"
    method="GET"
    action="{{ route('admin.owner.dashboard') }}#ow-product-sales"
>
    <input
        type="hidden"
        id="ps-scope"
        name="scope"
        value="{{ $psScope }}"
    >

    @foreach($period['query'] as $periodKey => $periodValue)
        <input type="hidden" name="{{ $periodKey }}" value="{{ $periodValue }}" data-ps-period>
    @endforeach

    <select
        id="ps-manager"
        name="manager_id"
        aria-label="Choose manager"
        @if($psScope !== 'managers') hidden disabled @endif
    >
        <option value="">All Managers</option>

        @foreach($ps['managers'] as $manager)
            <option
                value="{{ $manager['id'] }}"
                {{ $psFilters['manager_id'] === $manager['id']
                    ? 'selected' : '' }}
            >
                {{ $manager['name'] }}
            </option>
        @endforeach
    </select>

    <select
        id="ps-person"
        name="person_id"
        aria-label="Choose salesperson"
        @if($psScope !== 'people') hidden disabled @endif
    >
        <option value="">All People</option>

        @foreach($ps['people'] as $person)
            <option
                value="{{ $person['id'] }}"
                {{ $psFilters['person_id'] === $person['id']
                    ? 'selected' : '' }}
            >
                {{ $person['name'] }}
            </option>
        @endforeach
    </select>

    <select id="ps-product" name="product" aria-label="Choose product">
        <option value="">All Products</option>
        @foreach($ps['products'] as $product)
            <option value="{{ $product['key'] }}" @if($psFilters['product'] === $product['key']) selected @endif>
                {{ $product['product'] }}
            </option>
        @endforeach
    </select>

    <button type="submit" class="ow-ps-button">
        Apply
    </button>

    <span
        id="ps-loading"
        class="ow-ps-loading"
        role="status"
        hidden
    >
        Updating...
    </span>

    <span
        id="ps-error"
        class="ow-ps-error"
        role="alert"
        hidden
    ></span>
</form>

        
<div class="ow-ps-kpis">

    <div class="ow-ps-kpi">
        <div class="ow-ps-kpi-top">
            <span>Sales Amount</span>
            <i class="ri-funds-line"></i>
        </div>

        <strong id="ps-achieved-sales">
            &#8377;{{ number_format($ps['total'], 2) }}
        </strong>

        <small>Approved booking sales</small>
    </div>

    <div class="ow-ps-kpi">
        <div class="ow-ps-kpi-top">
            <span>Distinct Bookings</span>
            <i class="ri-calendar-check-line"></i>
        </div>

        <strong id="ps-distinct-bookings">
            {{ number_format($ps['bookings']) }}
        </strong>

        <small>Excluding approved or refunded customer refunds</small>
    </div>

    <div class="ow-ps-kpi">
        <div class="ow-ps-kpi-top">
            <span>Product Sales Profit Margin %</span>
            <i class="ri-line-chart-line"></i>
        </div>

        <strong id="ps-profit-percentage">
            {{ $ps['profit_percentage'] !== null
                ? number_format($ps['profit_percentage'], 2) . '%'
                : 'N/A' }}
        </strong>

        <small>Customer Received Amount <span id="ps-received">&#8377;{{ number_format($ps['received'], 2) }}</span></small>
        <small>Adjusted Vendor Cost <span id="ps-vendor-cost">&#8377;{{ number_format($ps['vendor_cost'], 2) }}</span></small>
        <small>Product Sales Profit Amount <span id="ps-profit-amount">&#8377;{{ number_format($ps['profit_amount'], 2) }}</span></small>
    </div>

    <div class="ow-ps-kpi">
        <div class="ow-ps-kpi-top">
            <span>Booking Conversion</span>
            <i class="ri-pie-chart-line"></i>
        </div>

        <strong id="ps-booking-percentage">
            {{ $ps['booking_percentage'] !== null
                ? number_format($ps['booking_percentage'], 2) . '%'
                : 'N/A' }}
        </strong>

        <small id="ps-conversion-count">
            {{ $ps['bookings'] }}
            /
            {{ $ps['total_leads'] }} leads
        </small>
    </div>

</div>

        <div class="ow-ps-bars" id="ps-bars">

            @forelse($psChartRows as $index => $row)

                @php
                   $width = max(
                            0,
                            min(
                                100,
                                abs((float) $row['amount'])
                                    / $psMax * 100
                            )
                        );

                    $rowQuery = $row['key'] === '__others'
                        ? $psQuery
                        : array_merge(
                            $psQuery,
                            ['product' => $row['key']]
                        );
                @endphp

                <a
                    class="ow-ps-bar"
                    target="_blank"
                    href="{{ route(
                        'admin.owner.sales-by-product',
                        $rowQuery
                    ) }}"
                >

                    <div class="ow-ps-bar-label">

                        <span>{{ $row['product'] }}</span>

                        <b data-tnum>
                            &#8377;{{ $compact($row['amount']) }}
                        </b>

                    </div>

                    <div class="ow-ps-bar-track">

                        <div
                            class="ow-ps-bar-fill"
                            style="width:{{ $width }}%;
                               background:{{ $row['amount'] < 0
                                ? '#e5484d'
                                : $psColors[$index] }}"
                        ></div>

                    </div>

                </a>

            @empty

                <p class="ow-ps-empty">
                    No approved bookings for this selection.
                </p>

            @endforelse

        </div>

        <div class="ow-ps-footer">

            <span>First approved payment cohort</span>

                <a
                    id="ps-details-link"
                    class="ow-ps-button"
                    target="_blank"
                    rel="noopener"
                    href="{{ route(
                        'admin.owner.sales-by-product',
                        $psQuery
                    ) }}"
                >
                    View Details
                    <i class="ri-arrow-right-line"></i>
                </a>

        </div>

    </div>

    {{-- RIGHT: PRODUCT SHARE DONUT --}}

    <div class="ow-card s4 ow-ps-share">

        <div class="ow-card-head">

            <div>
                <h2>Product Share</h2>

                <p>Product-wise sales distribution</p>
            </div>

            <span class="ow-pill" id="ps-period-label">
                {{ $period['short_label'] }}
            </span>

        </div>

        <div class="ow-ps-donut-wrap">

           <a
            id="ps-donut"
            class="ow-ps-donut"
            target="_blank"
            rel="noopener"
                style="background:{{ $psGradient }}"
                href="{{ route(
                    'admin.owner.sales-by-product',
                    $psQuery
                ) }}"
                aria-label="View product sales details"
            >

                <div class="ow-ps-donut-center">

                   <strong id="ps-donut-total" data-tnum>
                    &#8377;{{ $compact($ps['total']) }}
                </strong>

                    <span>Sales Amount</span>

                </div>

            </a>

        </div>
<div id="ps-share-content">
        @if($psDonutAvailable)

            <div class="ow-legend ow-ps-legend">

                @foreach($psChartRows as $index => $row)

                    @php
                        $share = round(
                            $row['amount']
                                / $psChartRows->sum('amount')
                                * 100,
                            1
                        );

                        $rowQuery = $row['key'] === '__others'
                            ? $psQuery
                            : array_merge(
                                $psQuery,
                                ['product' => $row['key']]
                            );
                    @endphp

                    <a
                        class="ow-legend-row"
                        target="_blank"
                        href="{{ route(
                            'admin.owner.sales-by-product',
                            $rowQuery
                        ) }}"
                    >

                        <i style="background:{{ $psColors[$index] }}"></i>

                        <div class="ow-ps-legend-label">
                            {{ $row['product'] }}

                            <span>
                                &middot; {{ $share }}%
                            </span>
                        </div>

                        <b data-tnum>
                            &#8377;{{ $compact($row['amount']) }}
                        </b>

                    </a>

                @endforeach

            </div>

        @else

            <p class="ow-ps-empty">
                Product share is unavailable for zero
                or negative sales totals.
                View Details for complete amounts.
            </p>

        @endif
        </div>

    </div>

</section>

            {{-- ================= SALES PIPELINE + OPS ================= --}}
            <section class="ow-grid ow-row" aria-label="Sales pipeline and operations">
                <div class="ow-card s7">
                    <div class="ow-card-head">
                        <div>
                            <h2>Sales pipeline</h2>
                            <p>{{ $period['label'] }} &middot; {{ number_format($funnel['new']) }} leads</p>
                        </div>
                        @if($funnel['new'] > 0)<span
                            class="ow-pill">{{ round($funnel['booked'] / $funnel['new'] * 100) }}%
                        conversion</span>@endif
                    </div>
                    <div class="ow-funnel">
                      @php
                    
                $funnelRows = [
                    'new' => 'New',
                    'active' => 'Active',
                    'booked' => 'Booked',
                    'partial' => 'Paid Partial',
                    'full' => 'paid full',
                    'cancelled' => 'Cancelled',
                ];
                @endphp

                @foreach($funnelRows as $key => $label)
                    @php
                        $pct = $funnel['new'] > 0
                            ? round($funnel[$key] / $funnel['new'] * 100)
                            : 0;
                    @endphp

                    <div class="ow-funnel-row">
                        <span>{{ $label }}</span>
                        <div class="ow-funnel-track">
                            <div class="ow-funnel-fill"
                                style="width:{{ $pct > 0 ? max(4, $pct) : 0 }}%">
                                {{ $pct }}%
                            </div>
                        </div>
                        <b data-tnum>{{ number_format($funnel[$key]) }}</b>
                    </div>
                @endforeach
                    </div>
                    <div class="ow-team">
                        <div class="ow-team-head">Manager target attainment</div>
                        
                    @foreach($attainment as $manager)
                        @php
                            $targetAmount = (float) ($manager['target'] ?? 0);
                            $achievedAmount = (float) ($manager['achieved'] ?? 0);

                            $progressPercent = $targetAmount > 0
                                ? max(0, min(100, ($achievedAmount / $targetAmount) * 100))
                                : 0;

                            $actualPercent = $targetAmount > 0
                                ? round(($achievedAmount / $targetAmount) * 100, 1)
                                : null;
                        @endphp

                        <div class="ow-team-row">
                            <span
                                class="ow-avatar"
                                style="background:{{ $attFill($actualPercent) }}"
                            >
                                {{ $manager['initials'] }}
                            </span>

                            <div class="ow-team-meta">
                                <div class="ow-team-name">
                                    {{ $manager['name'] }}
                                    <small>{{ $manager['role'] }}</small>
                                </div>

                                <div
                                    class="ow-team-track"
                                    role="progressbar"
                                    aria-label="{{ $manager['name'] }} target progress"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                    aria-valuenow="{{ round($progressPercent, 1) }}"
                                >
                                    <span
                                        class="ow-team-fill"
                                        style="width:{{ $progressPercent }}%;background:{{ $attBar($actualPercent) }}"
                                    ></span>
                                </div>
                            </div>

                            <span
                                class="ow-team-pct"
                                data-tnum
                                title="{{ $actualPercent === null ? 'No target assigned' : $actualPercent . '% achieved' }}"
                            >
                                &#8377;{{ number_format($achievedAmount, 2) }}
                                /
                                &#8377;{{ number_format($targetAmount, 2) }}
                            </span>
                        </div>
                    @endforeach
                        @if(empty($attainment))
                        <p style="font-size:12px;color:var(--ow-muted)">No sales managers found.</p>@endif
                    </div>
                </div>

                <div class="ow-card s5">
                    <div class="ow-card-head">
                        <div>
                            <h2>Operations &amp; people</h2>
                            <p>Today &middot; {{ now()->format('d M') }}</p>
                        </div>
                    </div>
                    <div class="ow-stats">
                        <div class="ow-stat">
                            <h4>Rides today</h4><strong data-tnum>{{ number_format($operations['rides_today']) }}</strong>
                        </div>
                        <div class="ow-stat">
                            <h4>Rides next 48h</h4><strong data-tnum>{{ number_format($operations['rides_48h']) }}</strong>
                        </div>
                        <div class="ow-stat">
                            <h4>Open cases</h4><strong data-tnum>{{ number_format($operations['cases_total']) }}</strong>
                        </div>
                        <div class="ow-stat">
                            <h4>Daily updates</h4><strong
                                data-tnum>{{ $operations['updates_submitted'] }}<small>/{{ $operations['updates_expected'] }}</small></strong>
                        </div>
                    </div>
                    @if(!empty($operations['cases_by_type']))
                        <div style="margin-top:16px">
                            <h4
                                style="font-size:11px;font-weight:650;text-transform:uppercase;letter-spacing:.5px;color:var(--ow-faint)">
                                Open cases by type</h4>
                            <div class="ow-stagebar" role="img" aria-label="Open cases by type">
                                @foreach($operations['cases_by_type'] as $type => $count)
                                    <span
                                        style="width:{{ round($count / max(1, $operations['cases_total']) * 100, 1) }}%;background:{{ $casePalette[$loop->index % count($casePalette)] }}"></span>
                                @endforeach
                            </div>
                            <div class="ow-stages">
                                @foreach($operations['cases_by_type'] as $type => $count)
                                    <div><i
                                            style="background:{{ $casePalette[$loop->index % count($casePalette)] }}"></i>{{ ucfirst(str_replace('_', ' ', $type)) }}
                                        <b>{{ $count }}</b></div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @include('admin.pages.dashboards.partials.owner-attendance', ['attendance' => $operations['attendance'] ?? []])
                    <div class="ow-kpirow">
                        @php
                        $kpiScore = $operations['kpi_avg'];
                        $kpiPct = $kpiScore === null
                            ? 0
                            : min(100, max(0, ($kpiScore / 5) * 100));
                    @endphp

                    <div class="ow-ring"
                        role="img"
                        aria-label="{{ $kpiScore === null
                            ? 'Average team KPI not configured'
                            : 'Average team KPI score ' . $kpiScore . ' out of 5' }}"
                        style="background:conic-gradient(
                            var(--ow-blue) 0 {{ $kpiPct }}%,
                            var(--ow-slate-soft) {{ $kpiPct }}% 100%
                        )">

                        <div data-tnum>
                            {{ $kpiScore === null
                                ? '—'
                                : number_format($kpiScore, 2) }}
                        </div>
                    </div>
                        <div class="ow-ring-meta">
                            <h4>Average team KPI score</h4>
                            <p>Morning daily updates submitted by {{ $operations['updates_submitted'] }} of
                                {{ $operations['updates_expected'] }} salespeople</p>
                            @php $updPct = $operations['updates_expected'] > 0 ? round($operations['updates_submitted'] / $operations['updates_expected'] * 100) : 0; @endphp
                            <div class="ow-mini-track"><span class="ow-mini-fill" style="width:{{ $updPct }}%"></span></div>
                        </div>
                    </div>
                </div>
            </section>

            {{-- ================= AUTOMATION + QUICK LINKS ================= --}}
            <section class="ow-grid ow-row" aria-label="Automation and queue health and quick links">
                @php
                    $ahFmt = fn ($v) => $v === null ? 'Unavailable' : number_format((int) $v);
                    $ahTime = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d M Y, H:i') : null;
                    $ahLabel = fn ($v) => $v === null ? '—' : ucfirst(str_replace('_', ' ', $v));
                    $ahComponentTypes = [
                        'scheduler' => 'Scheduled task', 'queue' => 'Queue job', 'worker' => 'Queue worker',
                        'provider' => 'AI provider', 'application' => 'Business automation', 'monitoring' => 'Monitoring',
                    ];
                    $ahWorker = fn (array $w) => match ($w['status']) {
                        'running' => ['Running · ' . $w['workers'] . ' worker' . ($w['workers'] === 1 ? '' : 's'), 'ok'],
                        'no_worker' => ['No live worker', 'bad'],
                        default => ['Unavailable', 'na'],
                    };
                    $ahScheduler = match ($ah['scheduler']['status']) {
                        'running' => ['Running', 'ok'],
                        'stale' => ['Stale / not running', 'bad'],
                        default => ['Unavailable', 'na'],
                    };
                @endphp
                <div class="ow-card s7 ow-ah" data-owner-automation-health data-state="{{ $ah['state'] }}"
                    data-overall="{{ $ah['overall'] }}" @if($ahCanOpen) data-href="{{ route('admin.automation-health.index') }}" @endif>
                    <div class="ow-card-head">
                        <div>
                            <h2>Automation &amp; Queue Health</h2>
                            <p>Current state &middot; not affected by the period filter</p>
                        </div>
                        <span class="ow-pill ow-ah-overall {{ $ahOverall[1] }}" data-ah-overall>{{ $ahOverall[0] }}</span>
                    </div>

                    @if($ah['state'] === 'not_migrated')
                        <p class="ow-ah-note" role="status" data-ah-note>Monitoring tables are not installed in this environment. Values are shown as unavailable, not as zero.</p>
                    @elseif($ah['state'] === 'error')
                        <p class="ow-ah-note" role="status" data-ah-note>Monitoring data could not be read right now. Values are shown as unavailable, not as zero.</p>
                    @elseif($ah['state'] === 'not_initialized')
                        <p class="ow-ah-note" role="status" data-ah-note>Monitoring has not recorded any queue snapshot yet. Values appear after the first snapshot; nothing is shown as zero.</p>
                    @elseif($ah['queues_stale'])
                        <p class="ow-ah-note" role="status" data-ah-note>Queue snapshot is stale (latest {{ $ahTime($ah['latest_update_at']) ?? 'unknown' }}). Queue counts may not reflect the current state.</p>
                    @endif

                    <div class="ow-ah-kpis" aria-label="Queue jobs">
                        @foreach(['pending' => 'Pending', 'running' => 'Running', 'retrying' => 'Retrying', 'failed' => 'Failed'] as $ahKey => $ahText)
                            <div class="ow-ah-kpi {{ $ah['queues'][$ahKey] === null ? 'na' : '' }}" data-ah-metric="{{ $ahKey }}">
                                <span>{{ $ahText }}</span>
                                <b data-tnum>{{ $ahFmt($ah['queues'][$ahKey]) }}</b>
                            </div>
                        @endforeach
                    </div>

                    <div class="ow-ah-rows">
                        @foreach(['default' => 'Default queue worker', 'google_chat' => 'Google Chat worker'] as $ahKey => $ahText)
                            @php [$ahWorkerText, $ahWorkerTone] = $ahWorker($ah['workers'][$ahKey]); @endphp
                            <div class="ow-ah-row" data-ah-worker="{{ $ahKey }}" data-status="{{ $ah['workers'][$ahKey]['status'] }}">
                                <span>{{ $ahText }}</span>
                                <span class="ow-ah-tag {{ $ahWorkerTone }}">{{ $ahWorkerText }}</span>
                            </div>
                        @endforeach
                        <div class="ow-ah-row" data-ah-scheduler data-status="{{ $ah['scheduler']['status'] }}">
                            <span>Scheduler
                                <small>Last heartbeat: {{ $ahTime($ah['scheduler']['heartbeat_at']) ?? 'Unavailable' }}</small></span>
                            <span class="ow-ah-tag {{ $ahScheduler[1] }}">{{ $ahScheduler[0] }}</span>
                        </div>
                    </div>

                    <div class="ow-ah-kpis ow-ah-kpis--incidents" aria-label="Incidents">
                        <div class="ow-ah-kpi {{ $ah['incidents']['open'] === null ? 'na' : ($ah['incidents']['open'] > 0 ? 'bad' : '') }}" data-ah-metric="open_incidents">
                            <span>Open incidents</span>
                            <b data-tnum>{{ $ahFmt($ah['incidents']['open']) }}</b>
                            @if($ah['incidents']['open'] !== null)
                                <small>{{ $ah['incidents']['critical'] }} critical &middot; {{ $ah['incidents']['warning'] }} warning</small>
                            @endif
                        </div>
                        <div class="ow-ah-kpi {{ $ah['incidents']['business_open'] === null ? 'na' : ($ah['incidents']['business_open'] > 0 ? 'bad' : '') }}" data-ah-metric="business_failures">
                            <span>Business automation failures</span>
                            <b data-tnum>{{ $ahFmt($ah['incidents']['business_open']) }}</b>
                            <small>open &middot; {{ $ah['incidents']['business_failures_today'] === null ? 'today\'s job outcomes unavailable' : number_format($ah['incidents']['business_failures_today']) . ' failed job outcomes today' }}</small>
                        </div>
                        <div class="ow-ah-kpi {{ $ah['incidents']['recovered_today'] === null ? 'na' : '' }}" data-ah-metric="recovered_today">
                            <span>Recovered today</span>
                            <b data-tnum>{{ $ahFmt($ah['incidents']['recovered_today']) }}</b>
                            <small>incidents with verified recovery</small>
                        </div>
                    </div>

                    @if(!empty($ah['issues']))
                        <ul class="ow-ah-issues" aria-label="Active issues" data-ah-issues>
                            @foreach($ah['issues'] as $ahIssue)
                                <li data-ah-issue data-component-type="{{ $ahIssue['component_type'] }}" data-error-type="{{ $ahIssue['error_type'] }}">
                                    <span class="ow-ah-tag {{ $ahIssue['severity'] === 'critical' ? 'bad' : 'warn' }}">{{ ucfirst($ahIssue['severity']) }}</span>
                                    <div>
                                        <strong>{{ \Illuminate\Support\Str::limit($ahIssue['component'], 70) }}</strong>
                                        <p>{{ $ahComponentTypes[$ahIssue['component_type']] ?? $ahLabel($ahIssue['component_type']) }}
                                            &middot; {{ $ahLabel($ahIssue['error_type']) }}
                                            &middot; {{ number_format((int) $ahIssue['failure_count']) }} failure{{ (int) $ahIssue['failure_count'] === 1 ? '' : 's' }}
                                            &middot; last {{ $ahTime($ahIssue['last_failed_at']) ?? '—' }}</p>
                                        @if($ahIssue['suggested_check'])
                                            <p class="ow-ah-check">Suggested check: {{ $ahIssue['suggested_check'] }}</p>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                        @if(($ah['incidents']['open'] ?? 0) > count($ah['issues']))
                            <p class="ow-ah-more">{{ $ah['incidents']['open'] - count($ah['issues']) }} more open incident(s) in Automation Health.</p>
                        @endif
                    @endif

                    <div class="ow-ah-foot">
                        <span data-ah-updated>Latest monitoring update: {{ $ahTime($ah['latest_update_at']) ?? 'Unavailable' }}</span>
                        @if($ahCanOpen)
                            <a class="ow-ah-link" href="{{ route('admin.automation-health.index') }}" data-ah-open>View Automation Health <i class="ri-arrow-right-line" aria-hidden="true"></i></a>
                        @endif
                    </div>

                    <h3 class="ow-ah-sub">Automation activity today</h3>
                    <div class="ow-auto">
                        @if($automation['whatsapp_ai'] !== null)
                            <div class="ow-auto-row">
                                <span class="ow-auto-ico"><i class="ri-whatsapp-line" aria-hidden="true"></i></span>
                                <div><strong>WhatsApp AI agents</strong>
                                    <p>Auto-reply batches processed today</p>
                                </div>
                                <div class="ow-auto-state"><b data-tnum>{{ number_format($automation['whatsapp_ai']) }}</b><span
                                        class="ow-status ok">Running</span></div>
                            </div>
                        @endif
                        @if($automation['call_summaries'] !== null)
                            <div class="ow-auto-row">
                                <span class="ow-auto-ico"><i class="ri-mic-line" aria-hidden="true"></i></span>
                                <div><strong>Call summaries</strong>
                                    <p>IVR calls waiting to be processed</p>
                                </div>
                                <div class="ow-auto-state"><b data-tnum>{{ number_format($automation['call_summaries']) }}
                                        queued</b><span
                                        class="ow-status {{ $automation['call_summaries'] > 20 ? 'warn' : 'ok' }}">{{ $automation['call_summaries'] > 20 ? 'Catching up' : 'Processing' }}</span>
                                </div>

                        @if($automation['call_summaries'] > 20)
                            <button
                                type="button"
                                class="ti-btn ti-btn-sm ti-btn-outline-primary"
                                data-owner-warning="owner-call-summary-warning"
                                aria-controls="owner-call-summary-warning"
                            >
                                View
                            </button>
                            <dialog
                                id="owner-call-summary-warning"
                                aria-labelledby="owner-call-summary-warning-title"
                            >
                                <h3 id="owner-call-summary-warning-title">
                                    Call summary backlog
                                </h3>
                                <p>Queued: {{ number_format($automation['call_summaries']) }}</p>
                                <p>Warning threshold: 20</p>
                                <form method="dialog">
                                    <button type="submit">Close</button>
                                </form>
                            </dialog>
                        @endif
                            </div>
                        @endif
                        @if($automation['email_leads_fetched'] !== null)
                            <div class="ow-auto-row">
                                <span class="ow-auto-ico"><i class="ri-mail-open-line" aria-hidden="true"></i></span>
                                <div><strong>Email lead fetch</strong>
                                    <p>Mailbox leads received today</p>
                                </div>
                                <div class="ow-auto-state"><b data-tnum>{{ number_format($automation['email_leads_fetched']) }}
                                        today</b><span class="ow-status ok">Running</span></div>
                            </div>
                        @endif
                        @if($automation['lead_ai_scoring'] !== null)
                            <div class="ow-auto-row">
                                <span class="ow-auto-ico"><i class="ri-brain-line" aria-hidden="true"></i></span>
                                <div><strong>Lead AI scoring</strong>
                                    <p>Priority scoring of new leads</p>
                                </div>
                                <div class="ow-auto-state"><b data-tnum>{{ number_format($automation['lead_ai_scoring']) }}
                                        pending</b><span
                                        class="ow-status {{ $automation['lead_ai_scoring'] > 10 ? 'warn' : 'ok' }}">{{ $automation['lead_ai_scoring'] > 10 ? 'Catching up' : 'Running' }}</span>
                                </div>

                        @if($automation['lead_ai_scoring'] > 10)
                            <button
                                type="button"
                                class="ti-btn ti-btn-sm ti-btn-outline-primary"
                                data-owner-warning="owner-lead-ai-warning"
                                aria-controls="owner-lead-ai-warning"
                            >
                                View
                            </button>
                            <dialog
                                id="owner-lead-ai-warning"
                                aria-labelledby="owner-lead-ai-warning-title"
                            >
                                <h3 id="owner-lead-ai-warning-title">
                                    Lead AI scoring backlog
                                </h3>
                                <p>Pending or processing:
                                    {{ number_format($automation['lead_ai_scoring']) }}
                                </p>
                                <p>Warning threshold: 10</p>
                                <form method="dialog">
                                    <button type="submit">Close</button>
                                </form>
                            </dialog>
                        @endif
                            </div>
                        @endif
                    </div>
                </div>

                <div class="ow-card s5">
                    <div class="ow-card-head">
                        <div>
                            <h2>Jump back in</h2>
                            <p>Places you'll want to check</p>
                        </div>
                    </div>
                    <div class="ow-links">
                        <a class="ow-link-row"
                            href="{{ route('admin.account.payment-review', ['payment_status' => 'pending']) }}">
                            <span class="ow-link-ico" style="background:var(--ow-blue-soft);color:var(--ow-blue)"><i
                                    class="ri-wallet-3-line" aria-hidden="true"></i></span>
                            <div><strong>Payment Review</strong>
                                <p>Payments waiting for accounts</p>
                            </div>
                            @if($quickLinks['payment_review'] > 0)<span
                            class="ow-link-badge">{{ $quickLinks['payment_review'] }}</span>@else<i
                                class="ri-arrow-right-s-line chev" aria-hidden="true"></i>@endif
                        </a>
                        <a class="ow-link-row" href="{{ route('admin.refunds.index', ['refund_status' => 'pending']) }}">
                            <span class="ow-link-ico" style="background:var(--ow-red-soft);color:var(--ow-red)"><i
                                    class="ri-refund-2-line" aria-hidden="true"></i></span>
                            <div><strong>Customer Refunds</strong>
                                <p>Refunds pending action</p>
                            </div>
                            @if($quickLinks['customer_refunds'] > 0)<span
                            class="ow-link-badge">{{ $quickLinks['customer_refunds'] }}</span>@else<i
                                class="ri-arrow-right-s-line chev" aria-hidden="true"></i>@endif
                        </a>
                        <a class="ow-link-row" href="{{ route('admin.account.vendor-refunds') }}">
                            <span class="ow-link-ico" style="background:var(--ow-amber-soft);color:var(--ow-amber)"><i
                                    class="ri-bank-line" aria-hidden="true"></i></span>
                            <div><strong>Vendor Refunds</strong>
                                <p>Vendor refund cases</p>
                            </div>
                            @if($quickLinks['vendor_refunds'] > 0)<span
                            class="ow-link-badge">{{ $quickLinks['vendor_refunds'] }}</span>@else<i
                                class="ri-arrow-right-s-line chev" aria-hidden="true"></i>@endif
                        </a>
                        <a class="ow-link-row" href="{{ route('admin.report.profit-loss', $period['query']) }}">
                            <span class="ow-link-ico" style="background:var(--ow-green-soft);color:var(--ow-green)"><i
                                    class="ri-funds-line" aria-hidden="true"></i></span>
                            <div><strong>Profit / Loss</strong>
                                <p>{{ $period['label'] }} P&amp;L report</p>
                            </div>
                            <i class="ri-arrow-right-s-line chev" aria-hidden="true"></i>
                        </a>
                        <a class="ow-link-row" href="{{ route('admin.report.sales', [
                            'month' => (int) $month->format('m'),
                            'year' => (int) $month->format('Y'),
                        ]) }}">
                            <span class="ow-link-ico" style="background:var(--ow-violet-soft);color:var(--ow-violet)"><i
                                    class="ri-file-chart-line" aria-hidden="true"></i></span>
                            <div><strong>Sales Report</strong>
                                <p>Team-wise numbers for {{ $month->format('F') }}</p>
                            </div>
                            <i class="ri-arrow-right-s-line chev" aria-hidden="true"></i>
                        </a>
                        <a class="ow-link-row" href="{{ route('admin.account.exceptional') }}">
                            <span class="ow-link-ico" style="background:var(--ow-slate-soft);color:var(--ow-brand)"><i
                                    class="ri-alert-line" aria-hidden="true"></i></span>
                            <div><strong>Exceptional Dashboard</strong>
                                <p>Customer overpayments &amp; adjustments</p>
                            </div>
                            <i class="ri-arrow-right-s-line chev" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>
            </section>

        </div>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var h = new Date().getHours();
            var g = h < 12 ? 'Good morning' : (h < 17 ? 'Good afternoon' : 'Good evening');
            var el = document.getElementById('ow-greeting');
            if (el) el.textContent = g;

            // Automation & Queue Health card: the whole card opens the detailed
            // dashboard; inner links, buttons and dialogs keep their own action.
            document.querySelectorAll('[data-owner-automation-health][data-href]').forEach(function (card) {
                card.addEventListener('click', function (event) {
                    if (event.target.closest('a, button, dialog, summary, input, select, textarea')) return;
                    window.location.href = card.dataset.href;
                });
            });

            // Open Automation Health warning details
            document.querySelectorAll('[data-owner-warning]').forEach(function (button) {
                button.addEventListener('click', function () {
                    const dialog = document.getElementById(
                        button.dataset.ownerWarning
                    );

                    if (dialog && !dialog.open) {
                        dialog.showModal();
                    }
                });
            });

            var days = @json($salesChart['days']);
            var companySeries = @json([['name' => 'Company sales', 'data' => $salesChart['company']]]);
            var managerSeries = @json($salesChart['managers']);
            var peopleSeries = @json($salesChart['people']);
            var managerColors = ['#2f6fed', '#7c3aed', '#178a4c', '#d97706'];

            function rupeeL(v) { return '\u20B9' + (v / 100000).toFixed(1) + 'L'; }
            function totalOf(series) {
                return series.reduce(function (a, s) { return a + s.data.reduce(function (x, y) { return x + y; }, 0); }, 0);
            }
            function fmtTotal(series) { return rupeeL(totalOf(series)); }

            var chartEl = document.getElementById('ow-sales-chart');
            if (!chartEl || !window.ApexCharts) return;

            var salesChart = new ApexCharts(chartEl, {
                chart: { type: 'area', height: 300, toolbar: { show: false }, fontFamily: '"Segoe UI", Arial, sans-serif', animations: { speed: 500 } },
                series: companySeries,
                xaxis: {
                    categories: days,
                    axisBorder: { show: false }, axisTicks: { show: false },
                    labels: { style: { colors: '#98a2b3', fontSize: '11px' }, rotate: 0, hideOverlappingLabels: true }
                },
                yaxis: { labels: { formatter: rupeeL, style: { colors: '#98a2b3', fontSize: '11px' } } },
                stroke: { curve: 'smooth', width: 2.5 },
                colors: ['#102e49'],
                fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: 0.3, opacityTo: 0.02, stops: [0, 100] } },
                grid: { borderColor: '#eef1f5', strokeDashArray: 4, padding: { left: 6, right: 6 } },
                dataLabels: { enabled: false },
                markers: { size: 0, hover: { size: 5 } },
                tooltip: {
                    theme: 'light', shared: true, intersect: false,
                    style: { fontSize: '12px' },
                    y: { formatter: function (v) { return '\u20B9' + Number(v).toLocaleString('en-IN'); } },
                    marker: { show: false }
                },
                legend: { show: false }
            });
            salesChart.render();

            var totalEl = document.getElementById('ow-sales-total');
            var totalSubEl = document.getElementById('ow-sales-total-sub');
            var personSelect = document.getElementById('ow-person-select');

            function setSalesScope(scope) {
                document.querySelectorAll('.ow-seg-btn').forEach(function (b) {
                    var on = b.getAttribute('data-scope') === scope;
                    b.classList.toggle('active', on);
                    b.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
                personSelect.style.display = scope === 'people' ? '' : 'none';

                var series, colors, legend, fillOpacity, sub;
                if (scope === 'company') {
                    series = companySeries; colors = ['#102e49']; legend = false; fillOpacity = 0.3;
                    sub = 'Net Customer Collections \u00B7 ' + @json($period['short_label']) + ' \u00B7 all teams';
                } else if (scope === 'managers') {
                    series = managerSeries; colors = managerColors; legend = true; fillOpacity = 0.12;
                    sub = 'combined \u00B7 ' + managerSeries.length + ' sales managers';
                } else {
                    var p = peopleSeries[personSelect.value] || { name: 'Sales', data: [] };
                    series = [{ name: p.name + ' \u2014 sales', data: p.data }];
                    colors = ['#2f6fed']; legend = false; fillOpacity = 0.3;
                    sub = p.name;
                }
                salesChart.updateOptions({
                    colors: colors,
                    fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: fillOpacity, opacityTo: 0.02, stops: [0, 100] } },
                    stroke: { curve: 'smooth', width: scope === 'managers' ? 2.2 : 2.5 },
                    legend: { show: legend, position: 'top', horizontalAlign: 'left', fontSize: '11px', fontWeight: 600, markers: { radius: 99 }, itemMargin: { horizontal: 14, vertical: 4 } }
                });
                salesChart.updateSeries(series);
                totalEl.textContent = fmtTotal(series);
                totalSubEl.textContent = sub;
            }

            document.querySelectorAll('.ow-seg-btn').forEach(function (btn) {
                btn.addEventListener('click', function () { setSalesScope(btn.getAttribute('data-scope')); });
            });
            personSelect.addEventListener('change', function () { setSalesScope('people'); });
            setSalesScope('company');

            @if($sources['total'] > 0)
                new ApexCharts(document.getElementById('ow-source-chart'), {
                    chart: { type: 'donut', height: 235, fontFamily: '"Segoe UI", Arial, sans-serif', animations: { speed: 700 } },
                    series: @json(collect($sources['buckets'])->pluck('count')->all()),
                    labels: @json(collect($sources['buckets'])->pluck('label')->all()),
                    colors: @json(collect($sources['buckets'])->pluck('color')->all()),
                    dataLabels: { enabled: false },
                    legend: { show: false },
                    stroke: { width: 3, colors: ['#ffffff'] },
                    plotOptions: { pie: { donut: { size: '74%', labels: { show: false } } } },
                    tooltip: { style: { fontSize: '12px' }, y: { formatter: function (v) { return v + ' leads'; } } },
                    states: { hover: { filter: { type: 'none' } } }
                }).render();
            @endif

            

        });
    </script>
    <script src="{{ asset('assets/admin/js/crm/owner-attendance.js') }}?v={{ filemtime(public_path('assets/admin/js/crm/owner-attendance.js')) }}" defer></script>
@endsection
