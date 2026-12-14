@extends('admin.layouts.header')

@section('content')
    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/vendor-followups.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/vendor-followup-detail.css') }}">

    @php
        $metadata = $case->metadata ?? [];
        $resolution = data_get($metadata, 'resolution');
        $status = $resolution ? ucfirst($resolution) : ucfirst(str_replace('_', ' ', $case->status));
        $statusClass = $resolution === 'cancelled' ? 'vf-red' : ($case->completed_at ? 'vf-green' : 'vf-amber');
        $clientName = optional(optional($case->lead)->client)->name ?? 'Customer';
        $vendorName = data_get($metadata, 'vendor_name_snapshot', 'Not recorded');
    @endphp

    <div class="vf-page vf-detail-page">
        <header class="vf-heading vf-heading-card">
            <div>
                <p class="vf-eyebrow">Vendor Follow-ups</p>
                <h1>Vendor Follow-up</h1>
                <p>{{ $clientName }} · {{ $vendorName }}</p>
            </div>
            <div class="vf-actions">
                <span class="vf-badge {{ $statusClass }}">{{ $status }}</span>
                <a href="{{ route('admin.operations.vendor-followups.index') }}" class="vf-button"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to queue</a>
            </div>
        </header>

        @if (session('success'))<div class="vf-notice" role="status">{{ session('success') }}</div>@endif
        @if ($errors->any())<div class="vf-notice vf-red" role="alert">{{ $errors->first() }}</div>@endif

        <div class="vf-detail-layout">
            <main>
                <section class="vf-card vf-summary-card">
                    <header class="vf-card-header"><div><h2>Follow-up Summary</h2><p>Check the vendor details before recording the next action.</p></div><span class="vf-section-tag">Current task</span></header>
                    <div class="vf-card-body">
                        <div class="vf-summary-grid">
                            <div class="vf-summary-item"><small>Vendor</small><strong>{{ $vendorName }}</strong></div>
                            <div class="vf-summary-item"><small>Purpose</small><strong>{{ data_get($metadata, 'purpose', 'Not recorded') }}</strong></div>
                            <div class="vf-summary-item"><small>Assigned to</small><strong>{{ $case->assignee?->name ?: 'Unassigned' }}</strong></div>
                            <div class="vf-summary-item"><small>Next follow-up</small><strong>{{ optional($case->next_followup_at)->format('d M Y') ?? 'Not scheduled' }}</strong></div>
                            <div class="vf-summary-item"><small>Tentative ride</small><strong>{{ data_get($metadata, 'tentative_ride_at') ? \Carbon\Carbon::parse(data_get($metadata, 'tentative_ride_at'))->format('d M Y · H:i') : 'Not recorded' }}</strong></div>
                            <div class="vf-summary-item"><small>Confirmed ride</small><strong>{{ data_get($metadata, 'confirmed_ride_at') ? \Carbon\Carbon::parse(data_get($metadata, 'confirmed_ride_at'))->format('d M Y · H:i') : 'Not recorded' }}</strong></div>
                            <div class="vf-summary-item vf-full"><small>Vendor response</small><strong>{{ data_get($metadata, 'vendor_response', 'Not recorded') ?: 'Not recorded' }}</strong></div>
                            <div class="vf-summary-item vf-full"><small>Initial remark</small><strong>{{ $case->note ?: 'Not recorded' }}</strong></div>
                        </div>
                    @php
                        $billRole = auth()->user()?->userType?->user_type;
                        $canSeeBill = $billRole === \App\Models\UserType::SUPER_ADMIN
                            || $billRole === \App\Models\UserType::OWNER
                            || in_array($billRole, \App\Models\UserType::OPERATIONS_ROLES, true)
                            || in_array($billRole, \App\Models\UserType::ACCOUNTS_ROLES, true);
                    @endphp
                    @if($canSeeBill && data_get($metadata, 'kind') === 'vendor_bill' && data_get($metadata, 'bill_path'))
                        <a class="vf-button" href="{{ route('admin.operations.vendor-followups.download-bill', $case) }}">Download Vendor Bill</a>
                    @endif
                    </div>
                </section>

                <section class="vf-card vf-timeline-card">
                    <header class="vf-card-header"><div><h2>Activity Timeline</h2><p>Audit trail of vendor follow-up activity.</p></div></header>
                    <div class="vf-card-body">
                        <div class="vf-timeline">
                            @forelse ($case->activities->sortByDesc('created_at') as $activity)
                                <article class="vf-timeline-item">
                                    <span class="vf-timeline-dot" aria-hidden="true"></span>
                                    <div class="vf-timeline-head"><strong>{{ optional($activity->user)->name ?? 'System' }}</strong><span>{{ optional($activity->created_at)->format('d M Y · H:i') }}</span></div>
                                    <div class="vf-timeline-action">{{ ucwords(str_replace('_', ' ', $activity->action)) }}</div>
                                    <p class="vf-timeline-note">{{ $activity->note ?: 'No additional note recorded.' }}</p>
                                </article>
                            @empty
                                <p class="vf-empty">No activity has been recorded yet.</p>
                            @endforelse
                        </div>
                    </div>
                </section>
            </main>

            <aside>
                  @if ($canManage && !$isClosed && data_get($metadata, 'kind') === \App\Services\Operations\VendorBillFollowupService::KIND)
                   
                    <section class="vf-card vf-update-card">
                        <header class="vf-card-header">
                            <div>
                                <h2>Collect Vendor Bills</h2>
                                <p>Upload bills or record reimbursement exemption.</p>
                            </div>
                        </header>

                        <div class="vf-card-body">
                            <form method="POST"
                                id="vf-bill-form"
                                enctype="multipart/form-data"
                                action="{{ route('admin.operations.vendor-followups.complete-bill', $case) }}">
                                @csrf

                                <label for="vf-reimbursement"
                                    class="vf-bill-reimbursement">
                                    <input type="checkbox"
                                        id="vf-reimbursement"
                                        name="reimbursment_from_customer"
                                        value="1"
                                        @if(old('reimbursment_from_customer')) checked @endif>

                                    <span>Reimbursement from Customer</span>
                                </label>

                                <div id="vf-bill-upload">
                                    <div class="vf-bill-upload-box">
                                        <label for="vf-bill-files">
                                            <strong>Upload Vendor Bills</strong>

                                            <small>
                                                PDF, JPG, JPEG or PNG.
                                                Maximum 10 files, 10 MB each,
                                                50 MB combined.
                                            </small>
                                        </label>

                                        <input type="file"
                                            id="vf-bill-files"
                                            name="vendor_bill[]"
                                            accept=".pdf,.jpg,.jpeg,.png"
                                            multiple>
                                    </div>

                                    <div id="vf-bill-list"
                                        class="vf-bill-list"></div>

                                    <p id="vf-bill-count"
                                    aria-live="polite">
                                        No files selected.
                                    </p>

                                    <p class="vf-bill-help">
                                        All selected bills will be merged into
                                        one PDF in the displayed order.
                                    </p>
                                </div>

                                <div id="vf-bill-exemption"
                                    class="vf-bill-exemption"
                                    hidden>
                                    Bill upload is not required when
                                    Reimbursement from Customer is selected.
                                </div>

                                <p id="vf-bill-error"
                                class="vf-bill-error"
                                role="alert"
                                hidden></p>

                                <button type="submit"
                                        id="vf-bill-submit"
                                        class="vf-button vf-primary vf-bill-submit">
                                    Complete Vendor Bill Follow-up
                                </button>
                            </form>
                        </div>
                    </section>
                @elseif ($canManage && !$isClosed)
                    <section class="vf-card vf-update-card">
                        <header class="vf-card-header"><div><h2>What happened with the vendor?</h2><p>Select one action below. Only the selected action will be saved.</p></div></header>
                        <div class="vf-card-body">
                            
<div class="vf-action-tabs --prevent-on-load-init" role="tablist" aria-label="Vendor follow-up actions">
    <button type="button"
            class="vf-action-tab is-active"
            role="tab"
            aria-selected="true"
            aria-controls="vf-timeslot-panel"
            data-vf-action-tab="timeslot">
        <span class="vf-action-number">1</span>
        <span>
            <strong>Time slot followup</strong>
            <small>Schedule the next time slot follow-up</small>
        </span>
    </button>

    <button type="button"
            class="vf-action-tab"
            role="tab"
            aria-selected="false"
            aria-controls="vf-refund-panel"
            data-vf-action-tab="refund">
        <span class="vf-action-number">2</span>
        <span>
            <strong>Vendor refund followup</strong>
            <small>Schedule the next refund follow-up</small>
        </span>
    </button>
</div>

<div id="vf-timeslot-panel"
     class="vf-action-panel"
     role="tabpanel"
     data-vf-action-panel="timeslot">

    <div class="vf-panel-heading">
        <strong>Time slot followup</strong>
        <span>Schedule the next follow-up with the vendor.</span>
    </div>

    <form method="POST"
          action="{{ route('admin.operations.vendor-followups.reschedule', $case) }}">
        @csrf

        <input type="hidden" name="followup_kind" value="timeslot">

        <label>Next follow-up date
            <span class="vf-required">Required</span>
            <input type="date"
                   name="followup_date"
                   min="{{ now()->toDateString() }}"
                   required>
        </label>

        <label>Remarks
            <span class="vf-required">Required</span>
            <textarea name="reason" rows="4" maxlength="5000" required></textarea>
        </label>

        <button type="submit" class="vf-button vf-primary vf-action-submit">
            Save time slot follow-up
        </button>
    </form>
</div>

<div id="vf-refund-panel"
     class="vf-action-panel"
     role="tabpanel"
     data-vf-action-panel="refund"
     hidden>

    <div class="vf-panel-heading">
        <strong>Vendor refund followup</strong>
        <span>Schedule the next refund follow-up. The case remains open.</span>
    </div>

    <form method="POST"
          action="{{ route('admin.operations.vendor-followups.reschedule', $case) }}">
        @csrf

        <input type="hidden" name="followup_kind" value="refund">

        <label>Next follow-up date
            <span class="vf-required">Required</span>
            <input type="date"
                   name="followup_date"
                   min="{{ now()->toDateString() }}"
                   required>
        </label>

        <label>Remarks
            <span class="vf-required">Required</span>
            <textarea name="reason" rows="4" maxlength="5000" required></textarea>
        </label>

        <button type="submit" class="vf-button vf-primary vf-action-submit">
            Save vendor refund follow-up
        </button>
    </form>
</div>


                            <div class="vf-danger-action">
                                <div class="vf-danger-heading"><strong>Cannot continue this vendor follow-up?</strong><span>Cancel only when this task is no longer required. This cannot be undone.</span></div>
                                <form method="POST" action="{{ route('admin.operations.vendor-followups.cancel', $case) }}">
                                    @csrf
                                    <label>Cancellation reason <span class="vf-required">Required</span><textarea name="reason" rows="3" required placeholder="Example: Vendor is no longer required for this booking."></textarea></label>
                                    <button class="vf-danger-button" type="submit" onclick="return confirm('Cancel this Vendor Follow-up?')"><i class="ri-close-circle-line" aria-hidden="true"></i> Cancel vendor follow-up</button>
                                </form>
                            </div>
                        </div>
                    </section>
                @elseif (!$canManage)
                    <section class="vf-card"><div class="vf-card-body vf-muted-message">You have read-only access to this vendor follow-up.</div></section>
                @else
                    <section class="vf-card"><div class="vf-card-body vf-muted-message">This vendor follow-up is closed and cannot be updated.</div></section>
                @endif
            </aside>
        </div>
    </div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-vf-action-tab]').forEach(function (tab) {
        tab.addEventListener('click', function () {
            var selected = tab.dataset.vfActionTab;
            document.querySelectorAll('[data-vf-action-tab]').forEach(function (item) {
                var active = item.dataset.vfActionTab === selected;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            document.querySelectorAll('[data-vf-action-panel]').forEach(function (panel) {
                panel.hidden = panel.dataset.vfActionPanel !== selected;
            });
        });
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('vf-bill-form');

    if (!form) return;

    const input = document.getElementById('vf-bill-files');
    const checkbox = document.getElementById('vf-reimbursement');
    const upload = document.getElementById('vf-bill-upload');
    const exemption = document.getElementById('vf-bill-exemption');
    const list = document.getElementById('vf-bill-list');
    const count = document.getElementById('vf-bill-count');
    const error = document.getElementById('vf-bill-error');
    const submit = document.getElementById('vf-bill-submit');

    const maxFileSize = 10 * 1024 * 1024;
    const maxTotalSize = 50 * 1024 * 1024;

    let files = [];

    function showError(message) {
        error.textContent = message || '';
        error.hidden = !message;
    }

    function syncInput() {
        const transfer = new DataTransfer();

        files.forEach(function (file) {
            transfer.items.add(file);
        });

        input.files = transfer.files;
    }

    function renderFiles() {
        list.replaceChildren();

        files.forEach(function (file, index) {
            const row = document.createElement('div');
            row.className = 'vf-bill-file-row';

            const name = document.createElement('span');

            name.textContent =
                (index + 1) + '. ' + file.name
                + ' (' + (file.size / 1024 / 1024)
                    .toFixed(2) + ' MB)';

            const remove = document.createElement('button');

            remove.type = 'button';
            remove.className = 'vf-button';
            remove.textContent = 'Remove';

            remove.setAttribute(
                'aria-label',
                'Remove ' + file.name
            );

            remove.addEventListener('click', function () {
                files.splice(index, 1);

                syncInput();
                renderFiles();
                showError('');
            });

            row.appendChild(name);
            row.appendChild(remove);
            list.appendChild(row);
        });

        const total = files.reduce(function (sum, file) {
            return sum + file.size;
        }, 0);

        count.textContent =
            files.length + '/10 files selected · '
            + (total / 1024 / 1024).toFixed(2)
            + ' MB / 50 MB';

        submit.disabled =
            !checkbox.checked && files.length === 0;
    }

    function updateReimbursement() {
        const checked = checkbox.checked;

        upload.hidden = checked;
        exemption.hidden = !checked;

        input.disabled = checked;
        input.required = !checked;

        showError('');
        renderFiles();
    }

    input.addEventListener('change', function () {
        const incoming = Array.from(input.files);

        const combined = files.concat(incoming);

        let message = '';

        if (combined.length > 10) {
            message = 'Maximum 10 vendor bills are allowed.';
        }

        if (!message) {
            for (const file of combined) {
                if (!/\.(pdf|jpg|jpeg|png)$/i.test(file.name)) {
                    message = 'Unsupported file: ' + file.name;
                    break;
                }

                if (file.size === 0 || file.size > maxFileSize) {
                    message =
                        file.name + ' must be non-empty and '
                        + 'must not exceed 10 MB.';
                    break;
                }
            }
        }

        const total = combined.reduce(function (sum, file) {
            return sum + file.size;
        }, 0);

        if (!message && total > maxTotalSize) {
            message = 'Combined file size exceeds 50 MB.';
        }

        if (!message) {
            files = combined;
        }

        syncInput();
        renderFiles();
        showError(message);
    });

    checkbox.addEventListener(
        'change',
        updateReimbursement
    );

    form.addEventListener('submit', function (event) {
        if (!checkbox.checked && files.length === 0) {
            event.preventDefault();

            showError('Please upload at least one vendor bill.');

            return;
        }

        submit.disabled = true;

        submit.textContent = checkbox.checked
            ? 'Completing follow-up...'
            : 'Processing vendor bills...';
    });

    window.addEventListener('pageshow', function () {
        submit.textContent = 'Complete Vendor Bill Follow-up';
        updateReimbursement();
    });

    updateReimbursement();
});
</script>
@endpush
