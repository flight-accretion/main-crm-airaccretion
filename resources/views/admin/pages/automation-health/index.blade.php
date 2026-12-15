@extends('admin.layouts.header')
@section('content')
    @php
        // Presentation helpers only; every number comes from AutomationReportingService.
        $num = fn($v) => $v === null ? '—' : number_format((int) $v);
        $dt = fn($v) => $v ? \Carbon\Carbon::parse($v)->format('d M Y, H:i') : '—';
        $ago = fn($v) => $v ? \Carbon\Carbon::parse($v)->diffForHumans() : 'never';
        // Stored errors are re-masked on display (covers rows written before masking).
        $safeText = fn($v, $limit = 300) => ($v === null || $v === '') ? '—'
            : (\App\Services\Automation\AutomationFailureClassifier::sanitize((string) $v, $limit) ?? '—');
        $dur = function ($ms) {
            if ($ms === null)
                return '—';
            $s = (int) round($ms / 1000);
            return $s < 60 ? $s . 's' : (intdiv($s, 60) . 'm ' . ($s % 60) . 's');
        };
        $secs = function ($s) {
            if ($s === null)
                return '—';
            return $s < 60 ? $s . 's' : ($s < 3600 ? intdiv($s, 60) . 'm' : round($s / 3600, 1) . 'h');
        };
        $tone = function ($status) {
            return match ($status) {
                'success', 'completed', 'healthy', 'recovered', 'closed' => 'green',
                'failed', 'missed', 'critical', 'unresponsive', 'abandoned', 'open' => 'red',
                'retrying', 'released', 'potentially_stuck', 'unknown', 'stale', 'degraded', 'warning', 'half_open' => 'amber',
                'running', 'processing' => 'blue',
                default => 'neutral',
            };
        };
        $label = fn($s) => $s === null ? '—' : ucfirst(str_replace('_', ' ', $s));
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/shared/kimi-tokens.css') }}">
    <link rel="stylesheet"
        href="{{ asset('assets/admin/css/crm/dashboards/automation-health.css') }}?v={{ filemtime(public_path('assets/admin/css/crm/dashboards/automation-health.css')) }}">

    <main class="crm-kimi ah" data-automation-health>
        <header class="ah-head">
            <div>
                <h1>Automation &amp; Queue Health</h1>
                <p class="k-muted">Cron, queue, worker and provider health. Times are Asia/Kolkata.</p>
            </div>
            @unless ($unavailable)
                <div class="ah-updated">
                    <span class="k-muted">Generated</span> {{ $dt($live['generated_at']) }}
                    <a class="k-ghost k-sm" href="{{ request()->fullUrl() }}"><i class="ri-refresh-line"></i> Refresh</a>
                </div>
            @endunless
        </header>

        @if (session('success'))
            <div class="ah-alert ok" role="status">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="ah-alert bad" role="alert">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <div class="ah-alert bad" role="alert">{{ $errors->first() }}</div>
        @endif

        @if ($unavailable)
            <section class="k-section ah-empty" data-state="unavailable">
                <h2>Monitoring data unavailable</h2>
                <p class="k-muted">The automation monitoring tables are not migrated yet. Run the pending migrations, then this
                    page will populate. No values are shown to avoid misleading zeros.</p>
            </section>
        @else
            {{-- Filters (GET; values persist in the URL) --}}
            <form class="k-filt ah-filters" method="GET" action="{{ route('admin.automation-health.index') }}" data-ah-filters>
                <div class="k-fg">
                    <label for="ah-period">Period</label>
                    <select id="ah-period" name="period">
                        @foreach (['daily' => 'Daily', 'weekly' => 'Weekly (Mon–Sun)', 'monthly' => 'Monthly'] as $value => $text)
                            <option value="{{ $value }}" {{ ($filters['period'] === $value) ? "selected" : "" }}>{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="k-fg">
                    <label for="ah-date">Date</label>
                    <input id="ah-date" type="date" name="date" value="{{ $filters['date'] }}">
                </div>
                <div class="k-fg">
                    <label for="ah-queue">Queue</label>
                    <select id="ah-queue" name="queue">
                        <option value="">All queues</option>
                        @foreach ($filterOptions['queues'] as $queue)
                            <option value="{{ $queue }}" {{ ($filters['queue'] === $queue) ? "selected" : "" }}>{{ $queue }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="k-fg">
                    <label for="ah-worker">Worker</label>
                    <select id="ah-worker" name="worker">
                        <option value="">All workers</option>
                        @foreach ($filterOptions['workers'] as $key => $text)
                            <option value="{{ $key }}" {{ ($filters['worker'] === $key) ? "selected" : "" }}>{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="k-fg">
                    <label for="ah-automation">Automation / cron</label>
                    <select id="ah-automation" name="automation">
                        <option value="">All automations</option>
                        @foreach ($filterOptions['automations'] as $key => $text)
                            <option value="{{ $key }}" {{ ($filters['automation'] === $key) ? "selected" : "" }}>
                                {{ \Illuminate\Support\Str::limit($text, 70) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="k-fg">
                    <label for="ah-status">Status</label>
                    <select id="ah-status" name="status">
                        <option value="">Any status</option>
                        @foreach ($filterOptions['statuses'] as $status)
                            <option value="{{ $status }}" {{ ($filters['status'] === $status) ? "selected" : "" }}>
                                {{ $label($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="k-fg">
                    <label for="ah-error">Error category</label>
                    <select id="ah-error" name="error_type">
                        <option value="">Any category</option>
                        @foreach ($filterOptions['error_types'] as $type)
                            <option value="{{ $type }}" {{ ($filters['error_type'] === $type) ? "selected" : "" }}>{{ $label($type) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="ah-filter-actions">
                    <button class="k-primary" type="submit">Apply</button>
                    <a class="k-ghost" href="{{ route('admin.automation-health.index') }}">Reset</a>
                </div>
            </form>

            {{-- A. Health summary --}}
            <section class="ah-summary" aria-label="Health summary">
                <article class="ah-card ah-card--{{ $tone($live['overall']) }}" data-metric="overall">
                    <span class="ah-card-label">Overall automation health</span>
                    <strong>{{ $label($live['overall']) }}</strong>
                    <span class="k-muted">{{ $live['open_incidents']['critical'] }} critical ·
                        {{ $live['open_incidents']['warning'] }} warning open</span>
                </article>
                <article class="ah-card ah-card--{{ $live['scheduler']['stale'] ? 'red' : 'green' }}" data-metric="scheduler">
                    <span class="ah-card-label">Scheduler</span>
                    <strong>{{ $live['scheduler']['stale'] ? 'Not running / stale' : 'Running' }}</strong>
                    <span class="k-muted">Last heartbeat {{ $ago($live['scheduler']['heartbeat_at']) }}</span>
                </article>
                @php $missingQueues = collect($live['required_queues'])->where('available', false); @endphp
                <article class="ah-card ah-card--{{ $missingQueues->isEmpty() ? 'green' : 'red' }}" data-metric="workers">
                    <span class="ah-card-label">Required workers</span>
                    <strong>{{ collect($live['required_queues'])->where('available', true)->count() }} /
                        {{ count($live['required_queues']) }} queues covered</strong>
                    <span class="k-muted">
                        @forelse ($missingQueues as $missing)
                            No worker: {{ $missing['queue'] }}@if (!$loop->last), @endif
                        @empty
                            {{ $live['active_workers'] }} healthy worker(s)
                        @endforelse
                    </span>
                </article>
                <article class="ah-card ah-card--{{ $live['open_incidents']['critical'] > 0 ? 'red' : 'green' }}"
                    data-metric="critical">
                    <span class="ah-card-label">Open critical incidents</span>
                    <strong>{{ $live['open_incidents']['critical'] }}</strong>
                    <span class="k-muted">Last reconciliation {{ $ago(data_get($live, 'last_reconciliation.at')) }}</span>
                </article>
            </section>

            @if ($live['snapshot_stale'])
                <div class="ah-alert warn" role="status" data-state="stale">
                    Queue snapshots are stale or missing (latest: {{ $dt($live['latest_snapshot_at']) }}). Live queue numbers below
                    may not reflect the current state.
                </div>
            @endif

            {{-- B. Live queue health --}}
            <section class="k-section">
                <div class="k-section-head">
                    <h2>Live queue health</h2>
                </div>
                <p class="k-section-meta">Point-in-time snapshot per physical queue. "Processing" means a worker holds an
                    unexpired reservation; it does not by itself prove the worker is alive.</p>
                <div class="ah-kpis">
                    @foreach ([
                            'pending' => 'Pending',
                            'processing' => 'Processing / reserved',
                            'delayed' => 'Delayed',
                            'retrying' => 'Awaiting retry',
                            'failed_retained' => 'Failed (retained)',
                        ] as $key => $text)
                        <div class="ah-kpi" data-metric="{{ $key }}">
                            <span>{{ $text }}</span>
                            <strong>{{ $num($live['totals'][$key]) }}</strong>
                        </div>
                    @endforeach
                    <div class="ah-kpi" data-metric="active-workers"><span>Active
                            workers</span><strong>{{ $live['active_workers'] }}</strong></div>
                </div>
                <div class="k-tblwrap">
                    <table class="ah-table">
                        <thead>
                            <tr>
                                <th>Queue</th>
                                <th>Pending</th>
                                <th>Processing</th>
                                <th>Expired res.</th>
                                <th>Delayed</th>
                                <th>Awaiting retry</th>
                                <th>Failed retained</th>
                                <th>Oldest pending</th>
                                <th>Captured</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($live['queues'] as $queue)
                                <tr>
                                    <td><strong>{{ $queue['queue'] }}</strong> <span
                                            class="k-muted">{{ $queue['connection'] }}</span></td>
                                    @if (!$queue['available'])
                                        <td colspan="7"><span class="k-tag amber">No data</span> <span class="k-muted">No usable
                                                snapshot.</span></td>
                                    @else
                                        <td>{{ $num($queue['pending']) }}</td>
                                        <td>{{ $num($queue['processing']) }}</td>
                                        <td>{{ $num($queue['expired_reservations']) }}</td>
                                        <td>{{ $num($queue['delayed']) }}</td>
                                        <td>{{ $num($queue['retrying']) }}</td>
                                        <td>{{ $num($queue['failed_retained']) }}</td>
                                        <td>{{ $secs($queue['oldest_pending_seconds']) }}</td>
                                    @endif
                                    <td>{{ $dt($queue['captured_at']) }} @if ($queue['stale'])<span
                                    class="k-tag amber">stale</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- C. Cron health --}}
            <section class="k-section">
                <div class="k-section-head">
                    <h2>Cron &amp; scheduled command health</h2>
                </div>
                <p class="k-section-meta">Registered schedules from app/Console/Kernel.php. Skips by time-window/condition or
                    overlap are not failures.</p>
                @if (empty($scheduledTasks))
                    <p class="ah-empty-row" data-state="empty">No schedule registry yet — it is populated by
                        <code>crm:reconcile-automation-health</code> (every 5 minutes).</p>
                @else
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Command</th>
                                    <!-- <th>Frequency</th> -->
                                    <th>Last execution</th>
                                    <th>Last success</th>
                                    <th>Last failure</th>
                                    <th>Status</th>
                                    <th>Duration</th>
                                    <th>Reason</th>
                                    <th>Recovery</th>
                                    <th>Next expected</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($scheduledTasks as $task)
                                    <tr>
                                        <td class="ah-cmd">{{ $task['summary'] }} @if ($task['conditional'])<span class="k-tag neutral"
                                        title="Has time-window or condition filters">conditional</span>@endif
                                            @if ($task['background'])<span class="k-tag neutral">background</span>@endif</td>
                                        <!-- <td><code>{{ $task['expression'] }}</code> <span class="k-muted">{{ $task['timezone'] }}</span>
                                        </td> -->
                                        <td>{{ $dt(optional($task['last_run'])->started_at ?? optional($task['last_run'])->scheduled_at) }}
                                        </td>
                                        <td>{{ $dt(optional($task['last_success'])->finished_at) }}</td>
                                        <td>{{ $dt(optional($task['last_failure'])->finished_at ?? optional($task['last_failure'])->scheduled_at) }}
                                        </td>
                                        <td><span class="k-tag {{ $tone($task['status']) }}">{{ $label($task['status']) }}</span></td>
                                        <td>{{ $dur(optional($task['last_run'])->duration_ms) }}</td>
                                        <td class="ah-reason">{{ $safeText(optional($task['last_failure'])->error_message) }}</td>
                                        <td>
                                            @if ($task['open_incident'])
                                                <span class="k-tag red">Incident open</span>
                                            @elseif ($task['last_failure'])
                                                <span class="k-tag green">No open incident</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>{{ $dt($task['next_due_at']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            {{-- D. Worker health --}}
            <section class="k-section">
                <div class="k-section-head">
                    <h2>Worker health</h2>
                </div>
                <p class="k-section-meta">A busy worker cannot heartbeat mid-job; it is judged by its job timeout, not by its
                    last heartbeat. Killed workers appear as unresponsive.</p>
                <div class="ah-required">
                    @foreach ($live['required_queues'] as $required)
                        <span class="k-tag {{ $required['available'] ? 'green' : 'red' }}">{{ $required['queue'] }}:
                            {{ $required['workers'] }} worker(s)</span>
                    @endforeach
                </div>
                @if ($live['workers']->isEmpty())
                    <p class="ah-empty-row" data-state="empty">No worker heartbeat recorded in the last 24 hours.</p>
                @else
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Worker</th>
                                    <th>Connection</th>
                                    <th>Queues</th>
                                    <th>Status</th>
                                    <th>Last heartbeat</th>
                                    <th>Current job</th>
                                    <th>Running for</th>
                                    <th>Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($live['workers'] as $worker)
                                    <tr>
                                        <td>{{ $worker['identity'] }}</td>
                                        <td>{{ $worker['connection'] }}</td>
                                        <td>{{ implode(', ', $worker['queues']) }}</td>
                                        <td><span class="k-tag {{ $tone($worker['health']) }}">{{ $label($worker['health']) }}</span>
                                        </td>
                                        <td>{{ $ago($worker['last_seen_at']) }}</td>
                                        <td>{{ $worker['current_job'] ?? '—' }}</td>
                                        <td>{{ $secs($worker['current_job_seconds']) }}</td>
                                        <td>{{ $label($worker['stale_reason']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            @if ($live['circuits']->isNotEmpty())
                <section class="k-section">
                    <div class="k-section-head">
                        <h2>Provider protection</h2>
                    </div>
                    @if ($circuitEnforcementEnabled ?? false)
                        <p class="k-section-meta">While a circuit is open no request is sent to that provider profile. A probe uses the
                            next real call; the circuit closes only if it succeeds.</p>
                    @else
                        <p class="k-section-meta" data-circuit-enforcement="disabled"><span class="k-tag neutral">Enforcement
                                disabled</span> Provider calls are never blocked. The states below are historical records only; provider
                            failures are still tracked as incidents.</p>
                    @endif
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Provider scope</th>
                                    <th>State</th>
                                    <th>Category</th>
                                    <th>Consecutive failures</th>
                                    <th>Opened</th>
                                    <th>Next probe</th>
                                    <th>Last success</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($live['circuits'] as $circuit)
                                    <tr>
                                        <td>{{ $circuit->scope_label }}</td>
                                        <td><span
                                                class="k-tag {{ $circuit->state === 'closed' ? 'green' : ($circuit->state === 'open' ? 'red' : 'amber') }}">{{ $label($circuit->state) }}</span>
                                        </td>
                                        <td>{{ $label($circuit->failure_category) }}</td>
                                        <td>{{ $circuit->consecutive_failures }}</td>
                                        <td>{{ $dt($circuit->opened_at) }}</td>
                                        <td>{{ $dt($circuit->open_until) }}</td>
                                        <td>{{ $dt($circuit->last_success_at) }}</td>
                                        <td>
                                            @if (($circuitEnforcementEnabled ?? false) && $circuit->state !== 'closed')
                                                <form method="POST"
                                                    action="{{ route('admin.automation-health.circuits.probe', $circuit) }}">
                                                    @csrf
                                                    <button class="k-rowbtn" type="submit">Allow one probe</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            {{-- E. Incidents --}}
            <section class="k-section" id="incidents">
                <div class="k-section-head">
                    <h2>Incident history</h2>
                    <form method="GET" class="ah-inline" action="{{ route('admin.automation-health.index') }}#incidents">
                        @foreach (collect($filters)->except(['incident_status', 'component_type']) as $key => $value)
                            @if ($value !== null)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
                        @endforeach
                        <select name="incident_status" aria-label="Incident status" onchange="this.form.submit()">
                            <option value="">All statuses</option>
                            @foreach (['open', 'recovered', 'resolved'] as $s)
                                <option value="{{ $s }}" {{ ($filters['incident_status'] === $s) ? "selected" : "" }}>
                                    {{ ucfirst($s) }}</option>
                            @endforeach
                        </select>
                        <select name="component_type" aria-label="Component type" onchange="this.form.submit()">
                            <option value="">All components</option>
                            @foreach (\App\Models\AutomationIncident::COMPONENT_TYPES as $type)
                                <option value="{{ $type }}" {{ ($filters['component_type'] === $type) ? "selected" : "" }}>
                                    {{ ucfirst($type) }}</option>
                            @endforeach
                        </select>
                    </form>
                </div>
                <p class="k-section-meta">Open incidents plus incidents active in the selected period. Recovery requires a
                    verified later success.</p>
                @if ($incidents->isEmpty())
                    <p class="ah-empty-row" data-state="empty">No incidents for these filters.</p>
                @else
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Automation</th>
                                    <th>Category</th>
                                    <th>Severity</th>
                                    <th>First failure</th>
                                    <th>Latest failure</th>
                                    <th>Failures</th>
                                    <th>Status</th>
                                    <th>Recovered / resolved</th>
                                    <th>Error (sanitized)</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($incidents as $incident)
                                    <tr>
                                        <td><span class="k-tag neutral">{{ $incident->component_type }}</span>
                                            {{ $incident->component_name ?: \Illuminate\Support\Str::limit($incident->component_key, 40) }}
                                        </td>
                                        <td>{{ $label($incident->error_type) }}</td>
                                        <td><span
                                                class="k-tag {{ $incident->severity === 'critical' ? 'red' : 'amber' }}">{{ ucfirst($incident->severity) }}</span>
                                        </td>
                                        <td>{{ $dt($incident->first_failed_at) }}</td>
                                        <td>{{ $dt($incident->last_failed_at) }}</td>
                                        <td>{{ number_format($incident->failure_count) }}</td>
                                        <td><span class="k-tag {{ $tone($incident->status) }}"
                                                data-incident-status="{{ $incident->status }}">{{ $incident->status === 'resolved' ? 'Resolved manually' : ucfirst($incident->status) }}</span>
                                        </td>
                                        <td>{{ $dt($incident->recovered_at ?? $incident->resolved_at) }}</td>
                                        <td class="ah-reason">{{ $safeText($incident->last_error, 160) }}</td>
                                        <td class="ah-actions">
                                            <button class="k-rowbtn" type="button"
                                                data-ah-detail="{{ route('admin.automation-health.incidents.show', $incident) }}">Details</button>
                                            @if ($incident->status === 'open')
                                                <details class="ah-resolve">
                                                    <summary class="k-rowbtn">Resolve</summary>
                                                    <form method="POST"
                                                        action="{{ route('admin.automation-health.incidents.resolve', $incident) }}">
                                                        @csrf
                                                        <label class="k-muted" for="reason-{{ $incident->id }}">Reason (stored with your
                                                            user id)</label>
                                                        <input id="reason-{{ $incident->id }}" name="reason" required minlength="5"
                                                            maxlength="500">
                                                        <button class="k-primary k-sm" type="submit">Mark resolved</button>
                                                    </form>
                                                </details>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="ah-pager">{{ $incidents->fragment('incidents')->links() }}</div>
                @endif
            </section>

            {{-- F. Historical reporting --}}
            <section class="k-section" id="history">
                <div class="k-section-head">
                    <h2>History: {{ ucfirst($filters['period']) }}
                        {{ $periodStart->format('d M Y') }}@if ($filters['period'] !== 'daily') –
                        {{ $periodEnd->format('d M Y') }}@endif</h2>
                    <span class="k-tag neutral">Source: {{ $history['source'] }}</span>
                </div>
                @unless ($history['has_data'])
                    <div class="ah-alert warn" data-state="no-history">Monitoring was not recording during this period. Values are
                        shown as “—”, not zero.</div>
                @endunless
                <div class="ah-kpis">
                    <div class="ah-kpi" data-metric="unique-completed"><span>Completed jobs
                            (unique)</span><strong>{{ $num($history['queue']['unique_completed']) }}</strong></div>
                    <div class="ah-kpi" data-metric="attempts"><span>Execution
                            attempts</span><strong>{{ $num($history['queue']['attempts']) }}</strong></div>
                    <div class="ah-kpi" data-metric="retries"><span>Retry
                            attempts</span><strong>{{ $num($history['queue']['retry_attempts']) }}</strong></div>
                    <div class="ah-kpi" data-metric="terminal-failures"><span>Terminal
                            failures</span><strong>{{ $num($history['queue']['terminal_failures']) }}</strong></div>
                    <div class="ah-kpi" data-metric="business-failures"><span>Business failures (technical
                            success)</span><strong>{{ $num($history['queue']['business_failures']) }}</strong></div>
                    <div class="ah-kpi" data-metric="cron-success"><span>Cron
                            successes</span><strong>{{ $num($history['scheduler']['succeeded']) }}</strong></div>
                    <div class="ah-kpi" data-metric="cron-failed"><span>Cron failures /
                            unknown</span><strong>{{ $num($history['scheduler']['failed']) }}</strong></div>
                    <div class="ah-kpi" data-metric="cron-missed">
                        <span>Missed</span><strong>{{ $num($history['scheduler']['missed']) }}</strong></div>
                    <div class="ah-kpi" data-metric="cron-skipped">
                        <span>Skipped</span><strong>{{ $num($history['scheduler']['skipped']) }}</strong></div>
                    <div class="ah-kpi" data-metric="recovered"><span>Incidents
                            recovered</span><strong>{{ $history['has_data'] ? $history['incidents_recovered'] : '—' }}</strong>
                    </div>
                </div>

                <h3 class="ah-sub">Pending backlog (point-in-time snapshots — never summed)</h3>
                @if ($backlog['samples'] === 0)
                    <p class="ah-empty-row" data-state="no-snapshots">No queue snapshots in this period.</p>
                @else
                    <div class="ah-kpis">
                        <div class="ah-kpi" data-metric="opening"><span>Opening
                                pending</span><strong>{{ $num($backlog['opening']) }}</strong><small>{{ $dt($backlog['opening_at']) }}</small>
                        </div>
                        <div class="ah-kpi" data-metric="closing"><span>Closing
                                pending</span><strong>{{ $num($backlog['closing']) }}</strong><small>{{ $dt($backlog['closing_at']) }}</small>
                        </div>
                        <div class="ah-kpi" data-metric="peak"><span>Peak
                                pending</span><strong>{{ $num($backlog['peak']) }}</strong></div>
                        <div class="ah-kpi" data-metric="observed-avg"><span>Average of observed
                                snapshots</span><strong>{{ $backlog['observed_average'] }}</strong></div>
                        <div class="ah-kpi" data-metric="weighted-avg"><span>Time-weighted
                                average</span><strong>{{ $backlog['time_weighted_average'] ?? '—' }}</strong></div>
                        <div class="ah-kpi" data-metric="coverage"><span>Snapshot
                                coverage</span><strong>{{ $backlog['coverage_percent'] }}%</strong><small>{{ $backlog['samples'] }}
                                samples</small></div>
                    </div>
                    @if (count($backlog['series']) > 1)
                        @php $maxPeak = max(1, collect($backlog['series'])->max('peak')); @endphp
                        <div class="ah-trend" role="img" aria-label="Daily pending trend: average and peak per day">
                            @foreach ($backlog['series'] as $point)
                                <div class="ah-trend-col"
                                    title="{{ $point['date'] }}: avg {{ $point['average'] }}, peak {{ $point['peak'] }} ({{ $point['samples'] }} samples)">
                                    <div class="ah-trend-bar">
                                        <span class="peak" style="height: {{ round($point['peak'] / $maxPeak * 100) }}%"></span>
                                        <span class="avg" style="height: {{ round($point['average'] / $maxPeak * 100) }}%"></span>
                                    </div>
                                    <small>{{ \Carbon\Carbon::parse($point['date'])->format('d') }}</small>
                                </div>
                            @endforeach
                        </div>
                        <p class="k-muted ah-legend"><span class="sw peak"></span> Daily peak <span class="sw avg"></span> Daily
                            observed average</p>
                    @endif
                @endif

                @if ($history['queue_by_component']->isNotEmpty())
                    <h3 class="ah-sub">Queue jobs by automation</h3>
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Job</th>
                                    <th>Attempts</th>
                                    <th>Completed (unique)</th>
                                    <th>Retries</th>
                                    <th>Terminal failures</th>
                                    <th>Business failures</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($history['queue_by_component'] as $row)
                                    <tr>
                                        <td>{{ $row['name'] }}</td>
                                        <td>{{ $num($row['attempts']) }}</td>
                                        <td>{{ $num($row['unique_completed']) }}</td>
                                        <td>{{ $num($row['retry_attempts']) }}</td>
                                        <td>{{ $num($row['terminal_failures']) }}</td>
                                        <td>{{ $num($row['business_failures']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <h3 class="ah-sub" id="executions">Queue attempts</h3>
                @if ($executions->isEmpty())
                    <p class="ah-empty-row" data-state="empty">No queue attempts recorded in this period.</p>
                @else
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Job</th>
                                    <th>Queue</th>
                                    <th>Attempt</th>
                                    <th>Status</th>
                                    <th>Business</th>
                                    <th>Started</th>
                                    <th>Duration</th>
                                    <th>Error</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($executions as $execution)
                                    <tr>
                                        <td>{{ class_basename($execution->job_class) }}</td>
                                        <td>{{ $execution->queue }}</td>
                                        <td>{{ $execution->attempt }}{{ $execution->max_attempts ? ' / ' . $execution->max_attempts : '' }}@if ($execution->is_manual_retry)
                                        <span class="k-tag blue">manual retry</span>@endif</td>
                                        <td><span class="k-tag {{ $tone($execution->status) }}">{{ $label($execution->status) }}</span>
                                        </td>
                                        <td>@if ($execution->business_status)<span
                                        class="k-tag {{ $execution->business_status === 'failed' ? 'red' : 'green' }}">{{ $label($execution->business_status) }}</span>@else
                                                — @endif</td>
                                        <td>{{ $dt($execution->started_at) }}</td>
                                        <td>{{ $dur($execution->duration_ms) }}</td>
                                        <td class="ah-reason">{{ $safeText($execution->error_message) }}</td>
                                        <td><button class="k-rowbtn" type="button"
                                                data-ah-detail="{{ route('admin.automation-health.executions.show', $execution) }}">Details</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="ah-pager">{{ $executions->fragment('executions')->links() }}</div>
                @endif

                <h3 class="ah-sub" id="runs">Scheduled executions</h3>
                @if ($runs->isEmpty())
                    <p class="ah-empty-row" data-state="empty">No scheduled executions recorded in this period.</p>
                @else
                    <div class="k-tblwrap">
                        <table class="ah-table">
                            <thead>
                                <tr>
                                    <th>Command</th>
                                    <th>Scheduled</th>
                                    <th>Started</th>
                                    <th>Status</th>
                                    <th>Exit</th>
                                    <th>Duration</th>
                                    <th>Error</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($runs as $run)
                                    <tr>
                                        <td class="ah-cmd">{{ $run->task_summary ?: $run->command }}</td>
                                        <td>{{ $dt($run->scheduled_at) }}</td>
                                        <td>{{ $dt($run->started_at) }}</td>
                                        <td><span class="k-tag {{ $tone($run->status) }}">{{ $label($run->status) }}</span></td>
                                        <td>{{ $run->exit_code ?? '—' }}</td>
                                        <td>{{ $dur($run->duration_ms) }}</td>
                                        <td class="ah-reason">{{ $safeText($run->error_message) }}</td>
                                        <td><button class="k-rowbtn" type="button"
                                                data-ah-detail="{{ route('admin.automation-health.runs.show', $run) }}">Details</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="ah-pager">{{ $runs->fragment('runs')->links() }}</div>
                @endif
            </section>

            <dialog class="ah-dialog" data-ah-dialog aria-labelledby="ah-dialog-title">
                <div class="ah-dialog-head">
                    <h2 id="ah-dialog-title">Details</h2>
                    <button class="k-ghost k-sm" type="button" data-ah-close>Close</button>
                </div>
                <div class="ah-dialog-body" data-ah-dialog-body aria-live="polite"></div>
            </dialog>
        @endif
    </main>

    <script
        src="{{ asset('assets/admin/js/crm/automation-health.js') }}?v={{ filemtime(public_path('assets/admin/js/crm/automation-health.js')) }}"
        defer></script>
@endsection