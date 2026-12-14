{{-- T-057: Owner Dashboard monthly attendance card + detail dialog. Data: OwnerAttendanceService. --}}
@php
    $att = $attendance ?? [];
    $attState = $att['state'] ?? 'error';
    $attSum = $att['summary'] ?? null;
    $attMonth = \Carbon\Carbon::parse($att['period']['from'] ?? now()->startOfMonth()->toDateString())->format('F Y');
    $attLatest = !empty($att['latest_available_date']) ? \Carbon\Carbon::parse($att['latest_available_date'])->format('d M Y') : null;
    $attShowCounts = $attSum !== null && in_array($attState, ['available', 'partial'], true);
    $attPct = $attShowCounts ? $attSum['percentage'] : null;
    $attChart = $attShowCounts ? max(1, $attSum['present'] + $attSum['absent'] + $attSum['leave'] + $attSum['half_day']) : 1;
    $attStops = [];
    if ($attShowCounts) {
        $cursor = 0;
        foreach (['present' => 'var(--ow-green)', 'absent' => 'var(--ow-red)', 'leave' => 'var(--ow-amber)', 'half_day' => 'var(--ow-violet)'] as $key => $colour) {
            $share = round($attSum[$key] / $attChart * 100, 2);
            if ($share > 0) {
                $attStops[] = $colour . ' ' . $cursor . '% ' . ($cursor + $share) . '%';
                $cursor += $share;
            }
        }
    }
    $attGradient = $attStops ? implode(', ', $attStops) : 'var(--ow-slate-soft) 0 100%';
@endphp

<button type="button"
        class="ow-attn-card"
        id="owner-attendance-open"
        aria-haspopup="dialog"
        aria-controls="owner-attendance-dialog"
        data-owner-attendance-open
        data-state="{{ $attState }}">
    <span class="ow-attn-head">
        <span>
            <span class="ow-attn-title">Attendance &mdash; This Month</span>
            <span class="ow-attn-sub">{{ $attMonth }}</span>
        </span>
        <span class="ow-attn-more">View details <i class="ri-arrow-right-s-line" aria-hidden="true"></i></span>
    </span>

    @if($attState === 'error')
        <span class="ow-attn-msg is-error" role="alert">Attendance data unavailable. Please check the import or logs.</span>
    @elseif(!$attShowCounts)
        <span class="ow-attn-msg" role="status">
            @if($attState === 'awaiting_import')
                {{ $att['message'] }}
            @else
                No attendance data for this month yet.
            @endif
        </span>
    @else
        <span class="ow-attn-body">
            <span class="ow-attn-donut"
                  role="img"
                  aria-label="Attendance {{ $attPct === null ? 'not available' : $attPct . '%' }}: {{ $attSum['present'] }} present, {{ $attSum['absent'] }} absent, {{ $attSum['leave'] }} leave"
                  style="background:conic-gradient({{ $attGradient }})">
                <span class="ow-attn-donut-hole">
                    <strong data-tnum>{{ $attPct === null ? '—' : preg_replace('/\.0$/', '', number_format($attPct, 1)) . '%' }}</strong>
                    <span>attendance</span>
                </span>
            </span>
            <span class="ow-attn-legend">
                <span class="ow-attn-item ok"><i aria-hidden="true"></i>Present<b data-tnum>{{ number_format($attSum['present']) }}</b></span>
                <span class="ow-attn-item bad"><i aria-hidden="true"></i>Absent<b data-tnum>{{ number_format($attSum['absent']) }}</b></span>
                <span class="ow-attn-item lv"><i aria-hidden="true"></i>Leave<b data-tnum>{{ number_format($attSum['leave']) }}</b></span>
                @if($attSum['half_day'] > 0)
                    <span class="ow-attn-item hd"><i aria-hidden="true"></i>Half-day<b data-tnum>{{ number_format($attSum['half_day']) }}</b></span>
                @endif
                <span class="ow-attn-off">Weekly off <b data-tnum>{{ number_format($attSum['weekly_off']) }}</b> &middot; Holidays <b data-tnum>{{ number_format($attSum['holiday']) }}</b>@if($attSum['off_day_worked'] > 0) &middot; Worked on off day <b data-tnum>{{ number_format($attSum['off_day_worked']) }}</b>@endif</span>
            </span>
        </span>
        @if($attState === 'partial')
            <span class="ow-attn-msg is-warn" role="status">{{ $att['message'] }}</span>
        @endif
    @endif

    <span class="ow-attn-foot">
        <span>Latest available attendance: <b>{{ $attLatest ?? 'None' }}</b></span>
        <span>{{ $att['note'] ?? "Today's attendance is normally received tomorrow." }}</span>
    </span>
</button>

<dialog id="owner-attendance-dialog"
        class="ow-attd"
        aria-labelledby="owner-attendance-title"
        data-url="{{ route('admin.owner.attendance.data') }}">
    <div class="ow-attd-head">
        <div>
            <h3 id="owner-attendance-title">Attendance details</h3>
            <p class="ow-attd-period" data-att-period-label aria-live="polite"></p>
        </div>
        <button type="button" class="ow-attd-close" data-att-close aria-label="Close attendance details">
            <i class="ri-close-line" aria-hidden="true"></i>
        </button>
    </div>

    {{-- --prevent-on-load-init: Preline must not auto-initialise these tabs (they are driven by owner-attendance.js). --}}
    <div class="ow-attd-tabs --prevent-on-load-init" role="tablist" aria-label="Attendance period">
        @foreach(['yesterday' => 'Yesterday', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly', 'custom' => 'Custom'] as $key => $label)
            <button type="button" role="tab" class="ow-attd-tab" data-att-tab="{{ $key }}"
                    aria-selected="{{ $key === 'monthly' ? 'true' : 'false' }}"
                    aria-controls="owner-attendance-panel">{{ $label }}</button>
        @endforeach
    </div>

    <div class="ow-attd-controls">
        <div class="ow-attd-nav" data-att-nav>
            <button type="button" class="ow-attd-btn" data-att-prev aria-label="Previous period"><i class="ri-arrow-left-s-line" aria-hidden="true"></i></button>
            <span data-att-nav-label></span>
            <button type="button" class="ow-attd-btn" data-att-next aria-label="Next period"><i class="ri-arrow-right-s-line" aria-hidden="true"></i></button>
        </div>
        <form class="ow-attd-custom" data-att-custom hidden novalidate>
            <label>From <input type="date" name="from" required max="{{ now()->toDateString() }}"></label>
            <label>To <input type="date" name="to" required max="{{ now()->toDateString() }}"></label>
            <button type="submit" class="ow-attd-btn primary">Apply</button>
        </form>
        <div class="ow-attd-filters">
            <label>Department
                <select data-att-department><option value="">All departments</option></select>
            </label>
            <label>Employee
                <select data-att-employee><option value="">All employees</option></select>
            </label>
        </div>
    </div>

    <div id="owner-attendance-panel" class="ow-attd-panel" role="tabpanel" aria-busy="false">
        <p class="ow-attd-msg" data-att-message role="status" hidden></p>
        <div class="ow-attd-summary" data-att-summary hidden>
            <div class="ow-attn-donut lg" data-att-donut role="img">
                <span class="ow-attn-donut-hole"><strong data-att-pct data-tnum>—</strong><span>attendance</span></span>
            </div>
            <div class="ow-attd-chips" data-att-chips></div>
        </div>
        <div class="ow-attd-table-wrap" data-att-table-wrap hidden>
            <table class="ow-attd-table">
                <thead>
                    <tr>
                        <th scope="col">Employee</th>
                        <th scope="col">Department</th>
                        <th scope="col" class="num">Present</th>
                        <th scope="col" class="num">Absent</th>
                        <th scope="col" class="num">Leave</th>
                        <th scope="col" class="num">Weekly off</th>
                        <th scope="col" class="num">Holidays</th>
                        <th scope="col" class="num">Half-days</th>
                        <th scope="col" class="num">Off-day worked</th>
                        <th scope="col" class="num">No record</th>
                        <th scope="col" class="num">Attendance %</th>
                        <th scope="col" class="num">Recorded days</th>
                    </tr>
                </thead>
                <tbody data-att-rows></tbody>
                <tfoot data-att-totals></tfoot>
            </table>
        </div>
        <div class="ow-attd-pager" data-att-pager hidden>
            <button type="button" class="ow-attd-btn" data-att-page-prev>Previous</button>
            <span data-att-page-label></span>
            <button type="button" class="ow-attd-btn" data-att-page-next>Next</button>
        </div>
        <p class="ow-attd-foot">
            <span data-att-latest></span>
            <span data-att-import></span>
            <span data-att-completeness></span>
            <span>Attendance % = Present &divide; (Present + Absent), the same rule as KPI attendance: only each employee's scheduled working days count (weekly offs, holidays and personal off days excluded). Work on an off day, leave, half-days, weekly offs and holidays are shown separately. Missing records are not counted as absent.</span>
        </p>
    </div>
</dialog>
