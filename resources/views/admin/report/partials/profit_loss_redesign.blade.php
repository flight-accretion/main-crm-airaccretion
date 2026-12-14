@php
  $money = static fn($value) => 'Rs ' . number_format(abs((float) $value), 2);
  $signedMoney = static fn($value) => ((float) $value < 0 ? '- ' : '') . 'Rs ' . number_format(abs((float) $value), 2);
  $hasFilters = request()->anyFilled(['representative_user_id', 'product_id', 'service_name', 'manager_user_id'])
    || ($financialYearLabel === null && request()->anyFilled(['from_payment_date', 'to_payment_date']));
  $maxProductProfit = max(1, (float) $productBreakdown->map(fn($row) => abs($row->profit))->max());
@endphp

<style>
  .pnl-report {
    --pnl-navy: #0f2b46;
    --pnl-green: #15803d;
    --pnl-amber: #b45309;
    --pnl-red: #c62f3b;
    --pnl-border: #e3e8ef;
    --pnl-muted: #708096;
    color: #243247
  }

  .pnl-report .pnl-heading,
  .pnl-report .pnl-section-head,
  .pnl-report .pnl-mobile-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap
  }

  .pnl-report h3,
  .pnl-report h4 {
    margin: 0;
    color: var(--pnl-navy);
    font-weight: 700
  }

  .pnl-report h3 {
    font-size: 1.45rem
  }

  .pnl-report h4 {
    font-size: 1rem
  }

  .pnl-report .pnl-heading {
    margin-bottom: 1rem
  }

  .pnl-report .pnl-heading p,
  .pnl-report .pnl-section-head p,
  .pnl-report .pnl-analysis p {
    margin: .25rem 0 0;
    color: var(--pnl-muted);
    font-size: .8rem
  }

  .pnl-report .pnl-actions,
  .pnl-report .pnl-filter-actions,
  .pnl-report .pnl-pills {
    display: flex;
    gap: .5rem;
    flex-wrap: wrap
  }

  .pnl-report .pnl-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 1rem;
    margin: 1rem 0
  }

  .pnl-report .pnl-stat {
    min-width: 0;
    background: #fff;
    border: 1px solid var(--pnl-border);
    border-top: 3px solid var(--pnl-navy);
    border-radius: .6rem;
    padding: 1rem
  }

  .pnl-report .pnl-stat--amber {
    border-top-color: var(--pnl-amber)
  }

  .pnl-report .pnl-stat--green {
    border-top-color: var(--pnl-green)
  }

  .pnl-report .pnl-stat--red {
    border-top-color: var(--pnl-red)
  }

  .pnl-report .pnl-stat-value {
    display: block;
    font-size: 1.35rem;
    font-weight: 700;
    line-height: 1.25;
    overflow-wrap: anywhere
  }

  .pnl-report .pnl-stat-label {
    display: block;
    margin-top: .3rem;
    color: #4b5b70;
    font-size: .8rem;
    font-weight: 600
  }

  .pnl-report .pnl-stat-help {
    display: block;
    margin-top: .25rem;
    color: var(--pnl-muted);
    font-size: .7rem;
    line-height: 1.35
  }

  .pnl-report .pnl-positive {
    color: var(--pnl-green)
  }

  .pnl-report .pnl-negative {
    color: var(--pnl-red)
  }

  .pnl-report .pnl-analysis-grid {
    display: grid;
    grid-template-columns: 1.4fr 1fr;
    gap: 1rem;
    margin-bottom: 1rem
  }

  .pnl-report .pnl-analysis {
    background: #fff;
    border: 1px solid var(--pnl-border);
    border-radius: .7rem;
    padding: 1rem
  }

  .pnl-report .pnl-bars {
    margin-top: 1rem
  }

  .pnl-report .pnl-bar-row {
    display: grid;
    grid-template-columns: minmax(105px, 1fr) minmax(100px, 2fr) 90px;
    align-items: center;
    gap: .65rem;
    margin: .8rem 0;
    font-size: .75rem
  }

  .pnl-report .pnl-track {
    height: .55rem;
    border-radius: 999px;
    background: #edf1f5;
    overflow: hidden
  }

  .pnl-report .pnl-fill {
    height: 100%;
    border-radius: inherit;
    background: var(--pnl-green)
  }

  .pnl-report .pnl-fill--loss {
    background: var(--pnl-red)
  }

  .pnl-report .pnl-bar-value {
    text-align: right;
    font-weight: 700;
    font-variant-numeric: tabular-nums
  }

  .pnl-report .pnl-insight {
    display: flex;
    gap: .65rem;
    padding: .7rem 0;
    border-bottom: 1px solid var(--pnl-border)
  }

  .pnl-report .pnl-insight:last-child {
    border-bottom: 0
  }

  .pnl-report .pnl-dot {
    width: .55rem;
    height: .55rem;
    border-radius: 50%;
    background: var(--pnl-green);
    margin-top: .25rem;
    flex: 0 0 auto
  }

  .pnl-report .pnl-dot--amber {
    background: var(--pnl-amber)
  }

  .pnl-report .pnl-dot--red {
    background: var(--pnl-red)
  }

  .pnl-report .pnl-insight strong {
    font-size: .78rem
  }

  .pnl-report .pnl-insight span {
    display: block;
    margin-top: .15rem;
    color: var(--pnl-muted);
    font-size: .7rem;
    line-height: 1.35
  }

  .pnl-report .pnl-pills {
    margin: 0 0 1rem
  }

  .pnl-report .pnl-pill {
    padding: .4rem .75rem;
    border: 1px solid var(--pnl-border);
    border-radius: 99px;
    background: #fff;
    color: #526176;
    font-size: .78rem
  }

  .pnl-report .pnl-pill.is-active {
    background: var(--pnl-navy);
    border-color: var(--pnl-navy);
    color: #fff;
    font-weight: 600
  }

  .pnl-report .pnl-filter-card {
    display: none;
    margin-bottom: 1rem
  }

  .pnl-report .pnl-filter-card.is-open {
    display: block
  }

  .pnl-report .pnl-filters {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: .85rem;
    align-items: end
  }

  .pnl-report .pnl-field {
    min-width: 0
  }

  .pnl-report .pnl-field label {
    display: block;
    margin: 0 0 .35rem;
    color: var(--pnl-muted);
    font-size: .75rem;
    font-weight: 600
  }

  .pnl-report .pnl-field .ti-form-input,
  .pnl-report .pnl-field .ti-form-select {
    width: 100%;
    min-height: 2.45rem
  }

  .pnl-report .pnl-filter-actions {
    align-items: end;
    height: 2.45rem
  }

  .pnl-report .pnl-section {
    border: 1px solid var(--pnl-border);
    border-radius: .7rem;
    background: #fff;
    padding: 1rem
  }

  .pnl-report .pnl-badge {
    display: inline-block;
    padding: .25rem .5rem;
    border-radius: .35rem;
    background: #eff3f8;
    color: #536278;
    font-size: .68rem;
    font-weight: 700;
    white-space: nowrap
  }

  .pnl-report .pnl-search {
    max-width: 220px;
    min-height: 2.35rem
  }

  .pnl-report .pnl-desktop-table {
    margin-top: 1rem
  }

  .pnl-report .pnl-table {
    width: 100%;
    table-layout: fixed !important;
    border-collapse: separate;
    border-spacing: 0;
    font-size: .78rem
  }

  .pnl-report .pnl-table th {
    padding: .7rem .5rem;
    color: #64748b;
    background: #f1f4f8;
    font-size: .68rem;
    font-weight: 700;
    text-align: left;
    line-height: 1.3;
    white-space: normal !important
  }

  .pnl-report .pnl-table td {
    padding: .75rem .5rem;
    border-bottom: 1px solid var(--pnl-border);
    vertical-align: top;
    overflow: hidden;
    overflow-wrap: anywhere;
    word-break: break-word;
    white-space: normal !important
  }

  .pnl-report .pnl-table tbody tr:last-child td {
    border-bottom: 0
  }

  .pnl-report .pnl-line {
    display: block;
    color: #152238;
    font-weight: 700;
    line-height: 1.35
  }

  .pnl-report .pnl-sub {
    display: block;
    margin-top: .2rem;
    color: var(--pnl-muted);
    font-size: .69rem;
    line-height: 1.35
  }

  .pnl-report .pnl-money {
    font-variant-numeric: tabular-nums;
    font-weight: 700
  }

  .pnl-report .pnl-margin {
    display: inline-block;
    padding: .2rem .45rem;
    border-radius: .3rem;
    font-size: .67rem;
    font-weight: 700;
    white-space: nowrap
  }

  .pnl-report .pnl-margin--healthy {
    background: #e4f5eb;
    color: var(--pnl-green)
  }

  .pnl-report .pnl-margin--low {
    background: #fff0d9;
    color: var(--pnl-amber)
  }

  .pnl-report .pnl-margin--loss {
    background: #fbe7e9;
    color: var(--pnl-red)
  }

  .pnl-report .pnl-detail-btn {
    border: 1px solid var(--pnl-border);
    border-radius: .35rem;
    background: #fff;
    color: var(--pnl-navy);
    font-size: .7rem;
    font-weight: 700;
    padding: .35rem .55rem
  }

  .pnl-report .pnl-empty {
    padding: 1.5rem;
    text-align: center;
    color: var(--pnl-muted)
  }

  .pnl-report .pnl-mobile-list {
    display: none
  }

  .pnl-report .pnl-mobile-card {
    border: 1px solid var(--pnl-border);
    border-radius: .55rem;
    padding: .85rem;
    margin-top: .65rem
  }

  .pnl-report .pnl-mobile-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .75rem;
    margin: .85rem 0
  }

  .pnl-report .pnl-mobile-grid span {
    display: block;
    margin-bottom: .2rem;
    color: var(--pnl-muted);
    font-size: .66rem
  }

  .pnl-report .pnl-mobile-grid b {
    display: block;
    color: #213048;
    font-size: .76rem;
    overflow-wrap: anywhere
  }

  .pnl-report .pnl-modal-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 43, 70, .45);
    z-index: 1200
  }

  .pnl-report .pnl-modal-backdrop.is-open {
    display: flex;
    justify-content: flex-end
  }

  .pnl-report .pnl-modal {
    width: min(34rem, 100%);
    height: 100%;
    overflow: auto;
    background: #fff;
    padding: 1.25rem
  }

  .pnl-report .pnl-modal-head {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--pnl-border)
  }

  .pnl-report .pnl-detail-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .75rem;
    margin-top: 1rem
  }

  .pnl-report .pnl-detail {
    border: 1px solid var(--pnl-border);
    border-radius: .45rem;
    padding: .7rem
  }

  .pnl-report .pnl-detail label {
    display: block;
    color: var(--pnl-muted);
    font-size: .7rem;
    margin-bottom: .25rem
  }

  .pnl-report .pnl-detail strong {
    font-size: .82rem;
    overflow-wrap: anywhere
  }

  @media(max-width:1100px) {
    .pnl-report .pnl-analysis-grid {
      grid-template-columns: 1fr
    }

    .pnl-report .pnl-filters {
      grid-template-columns: repeat(2, minmax(0, 1fr))
    }
  }

  @media(max-width:767px) {
    .pnl-report h3 {
      font-size: 1.25rem
    }

    .pnl-report .pnl-actions {
      width: 100%
    }

    .pnl-report .pnl-actions .ti-btn {
      flex: 1
    }

    .pnl-report .pnl-stats {
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: .6rem
    }

    .pnl-report .pnl-stat {
      padding: .75rem
    }

    .pnl-report .pnl-stat-value {
      font-size: 1.08rem
    }

    .pnl-report .pnl-filters {
      grid-template-columns: 1fr;
      gap: .7rem
    }

    .pnl-report .pnl-filter-actions {
      justify-content: flex-end
    }

    .pnl-report .pnl-section {
      padding: .8rem
    }

    .pnl-report .pnl-desktop-table {
      display: none
    }

    .pnl-report .pnl-mobile-list {
      display: block
    }

    .pnl-report .pnl-search {
      width: 100%;
      max-width: none
    }

    .pnl-report .pnl-mobile-grid {
      grid-template-columns: 1fr 1fr
    }
  }

  @media(max-width:420px) {
    .pnl-report .pnl-bar-row {
      grid-template-columns: 90px 1fr 72px;
      gap: .45rem
    }

    .pnl-report .pnl-detail-grid {
      grid-template-columns: 1fr
    }
  }
</style>

<div class="pnl-report" style="margin-top: 10px; margin-bottom: 10px;">
  <div class="pnl-heading">
    <div>
      <h3>Profit / Loss Report</h3>
      @if ($financialYearLabel !== null)
        <p>{{ $financialYearLabel }} ·
          @if (request('payment_range') === 'all')
            <a href="{{ route('admin.report.profit-loss') }}" data-pnl-range="current-fy">Current financial year</a>
          @else
            <a href="{{ route('admin.report.profit-loss', ['payment_range' => 'all']) }}" data-pnl-range="all">All time</a>
          @endif
        </p>
      @endif
    </div>
    <div class="pnl-actions"><button type="button" class="ti-btn ti-btn-outline-primary" id="toggle-pnl-filters"
        aria-expanded="{{ $hasFilters ? 'true' : 'false' }}"><i class="ri-filter-3-line"></i> Filters</button><button
        type="button" class="ti-btn ti-btn-success-full pnl-export" data-format="xlsx"><i
          class="ri-file-excel-line"></i> Excel</button><button type="button" class="ti-btn ti-btn-info-full pnl-export"
        data-format="csv"><i class="ri-file-text-line"></i> CSV</button></div>
  </div>
  <div class="pnl-stats">
    <div class="pnl-stat"><span class="pnl-stat-value">{{ $money($profitSummary['revenue']) }}</span><span
        class="pnl-stat-label">Chargeable Booking Revenue</span><span class="pnl-stat-help">Final customer booking value
        after customer refunds</span></div>
    <div class="pnl-stat pnl-stat--amber"><span
        class="pnl-stat-value">{{ $money($profitSummary['vendor_cost']) }}</span><span class="pnl-stat-label">Booking Vendor
        Cost</span><span class="pnl-stat-help">Adjusted vendor payable in the report</span></div>
    <div class="pnl-stat pnl-stat--green"><span
        class="pnl-stat-value {{ $profitSummary['gross_profit'] < 0 ? 'pnl-negative' : 'pnl-positive' }}">{{ $signedMoney($profitSummary['gross_profit']) }}</span><span
        class="pnl-stat-label">Booking Profit/Loss</span><span class="pnl-stat-help">Before overhead and operating
        expenses</span></div>
    <div class="pnl-stat pnl-stat--red"><span
        class="pnl-stat-value {{ $profitSummary['gross_margin'] < 0 ? 'pnl-negative' : '' }}">{{ number_format($profitSummary['gross_margin'], 1) }}%</span><span
        class="pnl-stat-label">Booking Profit Margin %</span><span class="pnl-stat-help">Profit divided by chargeable booking
        revenue</span></div>
  </div>
  <div class="pnl-analysis-grid">
    <section class="pnl-analysis">
      <h4>Profitability by product</h4>
      <p>Booking Profit/Loss from the records in this report.</p>
      <div class="pnl-bars">@forelse($productBreakdown as $product)
        <div class="pnl-bar-row"><span>{{ $product->product }}</span>
          <div class="pnl-track">
            <div class="pnl-fill {{ $product->profit < 0 ? 'pnl-fill--loss' : '' }}"
              style="width:{{ max(3, min(100, abs($product->profit) / $maxProductProfit * 100)) }}%"></div>
          </div><span
            class="pnl-bar-value {{ $product->profit < 0 ? 'pnl-negative' : 'pnl-positive' }}">{{ $signedMoney($product->profit) }}</span>
      </div>@empty<p class="pnl-empty">No product data for these filters.</p>@endforelse
      </div>
    </section>
    <section class="pnl-analysis">
      <h4>What needs attention</h4>
      <p>Quick signals for Accounts and management.</p>
      <div class="pnl-insight"><i class="pnl-dot pnl-dot--red"></i>
        <div><strong>{{ $marginCounts['loss'] }} loss-making
            booking{{ $marginCounts['loss'] === 1 ? '' : 's' }}</strong><span>Vendor costs exceed chargeable booking
            revenue.</span></div>
      </div>
      <div class="pnl-insight"><i class="pnl-dot pnl-dot--amber"></i>
        <div><strong>{{ $marginCounts['low'] }} booking{{ $marginCounts['low'] === 1 ? '' : 's' }} below 15%
            margin</strong><span>Review pricing and vendor cost before repeating similar deals.</span></div>
      </div>
      <div class="pnl-insight"><i class="pnl-dot"></i>
        <div><strong>Reported gross margin</strong><span>Overhead, salaries, taxes and other operating expenses are not
            included.</span></div>
      </div>
    </section>
  </div>
  
@if($errors->any())
    <div class="alert alert-danger" role="alert">
        @foreach($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif

  <div id="pnl-filter-card" class="box pnl-filter-card {{ $hasFilters ? 'is-open' : '' }}">
    <div class="box-body">
      <form method="GET" action="{{ route('admin.report.profit-loss') }}" class="pnl-filters">
        @if (request('payment_range') === 'all')<input type="hidden" name="payment_range" value="all">@endif
        <div class="pnl-field"><label for="pnl-sales">Sales person</label><select id="pnl-sales"
            name="representative_user_id" class="ti-form-select">
            <option value="">All sales persons</option>@foreach($staff as $user)
             <option value="{{ $user->id }}" {{ (string) request('representative_user_id') === (string) $user->id ? 'selected' : '' }}>
                {{ $user->name }}
            </option>
            @endforeach
          </select></div>
        <div class="pnl-field"><label for="pnl-product">Product</label><select id="pnl-product" name="product_id"
            class="ti-form-select">
            <option value="">All products</option>@foreach($products as $product)
             <option value="{{ $product->id }}" {{ (string) request('product_id') === (string) $product->id ? 'selected' : '' }}>
                {{ $product->product }}
            </option>@endforeach
          </select></div>
        <div class="pnl-field"><label for="pnl-service">Service</label><select id="pnl-service" name="service_name"
            class="ti-form-select">
            <option value="">All services</option>@foreach($services as $service)
             <option value="{{ $service->id }}" {{ (string) request('service_name') === (string) $service->id ? 'selected' : '' }}>
                {{ $service->service }}
            </option>@endforeach
          </select></div>
        <div class="pnl-field"><label for="pnl-manager">Manager</label><select id="pnl-manager" name="manager_user_id"
            class="ti-form-select">
            <option value="">All managers</option>@foreach($managers as $manager)
              <option value="{{ $manager->id }}" {{ (string) request('manager_user_id') === (string) $manager->id ? 'selected' : '' }}>
                {{ $manager->name }}
            </option>@endforeach
          </select></div>
        <div class="pnl-field"><label for="pnl-from">From payment date</label><input id="pnl-from" type="date"
            name="from_payment_date" class="ti-form-input" value="{{ request('from_payment_date') }}"></div>
        <div class="pnl-field"><label for="pnl-to">To payment date</label><input id="pnl-to" type="date"
            name="to_payment_date" class="ti-form-input" value="{{ request('to_payment_date') }}"></div>
        <div class="pnl-filter-actions"><a href="{{ route('admin.report.profit-loss') }}"
            class="ti-btn ti-btn-outline-secondary">Reset</a><button type="submit"
            class="ti-btn ti-btn-primary-full">Apply</button></div>
      </form>
    </div>
  </div>
  <div class="pnl-pills" aria-label="Margin shortcuts"><button type="button"
      class="pnl-pill pnl-margin-filter is-active" data-pnl-margin="all">All bookings</button><button type="button"
      class="pnl-pill pnl-margin-filter" data-pnl-margin="healthy">Healthy margin 15%+</button><button type="button"
      class="pnl-pill pnl-margin-filter" data-pnl-margin="low">Low margin under 15%</button><button type="button"
      class="pnl-pill pnl-margin-filter" data-pnl-margin="loss">Loss-making</button></div>
  <section class="pnl-section">
    <div class="pnl-section-head">
      <div>
        <h4>Booking profitability</h4>
        <p>Open a record for its read-only financial and booking breakdown.</p>
      </div>
      <div><input id="pnl-search" type="search" class="ti-form-input pnl-search"
          placeholder="Search customer, product or vendor" aria-label="Search records"><span class="pnl-badge"
          id="pnl-count">{{ $profitLossData->count() }} records</span></div>
    </div>
    @if($profitSummary['record_count'] > $profitLossData->count())
    <p class="pnl-sub">
        Showing {{ number_format($profitLossData->count()) }}
        of {{ number_format($profitSummary['record_count']) }}
        matching bookings. Financial totals include all matching bookings.
        Use Excel or CSV for the complete list.
    </p>
@endif
    <div class="pnl-desktop-table">
      <table class="pnl-table">
        <thead>
          <tr>
            <th style="width:22%">Customer / product</th>
            <th style="width:18%">Vendor</th>
            <th style="width:14%;text-align:right">Chargeable Booking Revenue</th>
            <th style="width:14%;text-align:right">Booking Vendor Cost</th>
            <th style="width:18%;text-align:right">Booking Profit/Loss / Booking Profit Margin %</th>
            <th style="width:14%">Details</th>
          </tr>
        </thead>
        <tbody>
          @forelse($profitLossData as $index => $row)@php($marginClass = $row->profit_loss < 0 ? 'loss' : ($row->profit_loss_percent < 15 ? 'low' : 'healthy'))
          <tr data-pnl-row="{{ $index }}" data-pnl-margin="{{ $marginClass }}">
            <td><span class="pnl-line">{{ $row->customer_name }}</span><span class="pnl-sub">{{ $row->product_name }} ·
                {{ $row->service_name }}</span></td>
            <td><span class="pnl-line">{{ $row->vendor_name }}</span><span class="pnl-sub">Paid
                {{ $row->paid_date }}</span></td>
            <td style="text-align:right"><span class="pnl-money">{{ $money($row->booking_revenue_amount) }}</span><span
                class="pnl-sub">Customer Received Amount {{ $money($row->client_received_amount) }}</span></td>
            <td style="text-align:right"><span class="pnl-money">{{ $money($row->vendor_amount) }}</span></td>
            <td style="text-align:right"><span
                class="pnl-money {{ $row->profit_loss < 0 ? 'pnl-negative' : 'pnl-positive' }}">{{ $signedMoney($row->profit_loss) }}</span><span
                class="pnl-sub"><span
                  class="pnl-margin pnl-margin--{{ $marginClass }}">{{ number_format($row->profit_loss_percent, 1) }}%
                  margin</span></span></td>
            <td><button type="button" class="pnl-detail-btn" data-pnl-detail="{{ $index }}">View details</button></td>
          </tr>@empty<tr>
            <td colspan="6" class="pnl-empty">No profit/loss data matches these filters.</td>
          </tr>@endforelse
        </tbody>
      </table>
    </div>
    <div class="pnl-mobile-list">
      @forelse($profitLossData as $index => $row)@php($marginClass = $row->profit_loss < 0 ? 'loss' : ($row->profit_loss_percent < 15 ? 'low' : 'healthy'))
      <article class="pnl-mobile-card" data-pnl-row="{{ $index }}" data-pnl-margin="{{ $marginClass }}">
        <div class="pnl-mobile-head">
          <div><span class="pnl-line">{{ $row->customer_name }}</span><span
              class="pnl-sub">{{ $row->product_name }}</span></div><span
            class="pnl-margin pnl-margin--{{ $marginClass }}">{{ number_format($row->profit_loss_percent, 1) }}%</span>
        </div>
        <div class="pnl-mobile-grid">
          <div><span>Vendor</span><b>{{ $row->vendor_name }}</b></div>
          <div><span>Paid date</span><b>{{ $row->paid_date }}</b></div>
          <div><span>Chargeable Booking Revenue</span><b>{{ $money($row->booking_revenue_amount) }}</b><span>Customer
              Received Amount</span><b>{{ $money($row->client_received_amount) }}</b></div>
          <div><span>Booking Vendor Cost</span><b>{{ $money($row->vendor_amount) }}</b></div>
          <div><span>Booking Profit/Loss</span><b
              class="{{ $row->profit_loss < 0 ? 'pnl-negative' : 'pnl-positive' }}">{{ $signedMoney($row->profit_loss) }}</b>
          </div>
          <div><span>Sales person</span><b>{{ $row->sales_person_name }}</b></div>
        </div><button type="button" class="pnl-detail-btn" data-pnl-detail="{{ $index }}">View details</button>
      </article>@empty<p class="pnl-empty">No profit/loss data matches these filters.</p>@endforelse
    </div>
  </section>
  <div class="pnl-modal-backdrop" id="pnl-detail-modal" aria-hidden="true">
    <section class="pnl-modal" role="dialog" aria-modal="true" aria-labelledby="pnl-detail-title">
      <div class="pnl-modal-head">
        <div>
          <h4 id="pnl-detail-title">Booking details</h4><span class="pnl-sub">Read-only profit and loss breakdown</span>
        </div><button type="button" class="ti-btn ti-btn-outline-secondary" id="pnl-close-detail"
          aria-label="Close details"><i class="ri-close-line"></i></button>
      </div>
      <div id="pnl-detail-content"></div>
    </section>
  </div>
</div>

@push('scripts')
  <script>
    $(function () {
      const panel = $('#pnl-filter-card'), button = $('#toggle-pnl-filters'), records = @json($profitLossData->values()); let margin = 'all';
      button.on('click', function () { const open = panel.toggleClass('is-open').hasClass('is-open'); button.attr('aria-expanded', open ? 'true' : 'false') });
     
      $('.pnl-export').on('click', function () {
          const url = new URL(
              "{{ route('admin.report.profit-loss.export') }}",
              window.location.origin
          );

          url.search = new URLSearchParams(window.location.search);

          url.searchParams.set('format', $(this).data('format'));

          const search = $('#pnl-search').val().trim();

          if (margin !== 'all') {
              url.searchParams.set('pnl_margin', margin);
          } else {
              url.searchParams.delete('pnl_margin');
          }

          if (search !== '') {
              url.searchParams.set('pnl_search', search);
          } else {
              url.searchParams.delete('pnl_search');
          }

          window.location.href = url.toString();
      });
      function match(row, q) { return [row.customer_name, row.product_name, row.service_name, row.vendor_name, row.sales_person_name, row.manager_name].join(' ').toLowerCase().includes(q) } function refresh() { const q = $('#pnl-search').val().trim().toLowerCase(); let count = 0; $('[data-pnl-row]').each(function () { const row = records[$(this).data('pnl-row')], show = (margin === 'all' || $(this).data('pnl-margin') === margin) && match(row, q); $(this).toggle(show); if (show && $(this).is('tr')) count++ }); $('#pnl-count').text(count + (count === 1 ? ' record' : ' records')) }
      $('.pnl-margin-filter').on('click', function () { margin = $(this).data('pnl-margin'); $('.pnl-margin-filter').removeClass('is-active'); $(this).addClass('is-active'); refresh() }); $('#pnl-search').on('input', refresh);
      function esc(value) { return $('<div>').text(value || 'N/A').html() } function money(value) { return 'Rs ' + Math.abs(Number(value)).toLocaleString('en-IN', { minimumFractionDigits: 2 }) }
      $('[data-pnl-detail]').on('click', function () { const row = records[$(this).data('pnl-detail')]; if (!row) return; const loss = Number(row.profit_loss) < 0, profit = (loss ? '- ' : '') + money(row.profit_loss), detail = (label, value, klass = '') => '<div class="pnl-detail"><label>' + esc(label) + '</label><strong class="' + klass + '">' + esc(value) + '</strong></div>'; $('#pnl-detail-title').text(row.customer_name); $('#pnl-detail-content').html('<div class="pnl-detail-grid">' + detail('Chargeable booking amount', money(row.booking_revenue_amount)) + detail('Cash received', money(row.client_received_amount)) + detail('Vendor cost', money(row.vendor_amount)) + detail('Gross profit', profit, loss ? 'pnl-negative' : 'pnl-positive') + detail('Margin', Number(row.profit_loss_percent).toFixed(2) + '%') + detail('Product', row.product_name) + detail('Service', row.service_name) + detail('Vendor', row.vendor_name) + detail('Paid date', row.paid_date) + detail('Sales person', row.sales_person_name) + detail('Manager', row.manager_name) + '</div>'); $('#pnl-detail-modal').addClass('is-open').attr('aria-hidden', 'false') });
      $('#pnl-close-detail,#pnl-detail-modal').on('click', function (event) { if (event.target === this || event.currentTarget.id === 'pnl-close-detail') $('#pnl-detail-modal').removeClass('is-open').attr('aria-hidden', 'true') }); $(document).on('keydown', function (event) { if (event.key === 'Escape') $('#pnl-detail-modal').removeClass('is-open').attr('aria-hidden', 'true') });
    });
  </script>
@endpush