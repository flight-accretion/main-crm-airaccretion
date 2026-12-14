@php
    $currentLeadFollowup =
        $followups->first();

    $statusLead = $lead ?? $currentLeadFollowup?->enquiry;
    $currentLeadStatusLabel = $statusLead
        ? app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatusLabel($statusLead, 'Initiated')
        : 'Initiated';

    /*
     * "keep" remains the internal default.
     * It is no longer exposed as "Keep current status".
     */
    $selectedLeadStatus =
        (string) old(
            'status',
            'keep'
        );

    $statusLabels =
        \App\Models\LeadFollowup::statusLabels();

    $allowedStatusOptions =
        $allowedStatusOptions
        ?? [1, 2, 3, 4, 10, 11];

       /*
        * Super Admin:
        * All statuses visible and selectable.
        * Backend grants full status access to Super Admin only.
        * Other role permissions remain unchanged.
        */
        $isSuperAdminStatusUser =
            auth()->user()?->authorizationRole()
            === \App\Models\UserType::SUPER_ADMIN;

        $isRideCompletedStatus =
            $statusLead
            && app(
                \App\Services\LeadStatusTransitionService::class
            )->displayedBusinessStatus($statusLead)
                === \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED;

    /*
     * Defense-in-depth for Sales UI.
     *
    * allowedSalesStatuses() should already enforce this,
    * but never expose Active/Cancelled to Sales after an
    * approved payment even if upstream data changes.
     */
    if (
        ($isSalesUser ?? false)
        && ($hasApprovedPayment ?? false)
    ) {
        $allowedStatusOptions =
            array_values(
                array_diff(
                    $allowedStatusOptions,
                    [
                        \App\Models\LeadFollowup::STATUS_ACTIVE,
                        \App\Models\LeadFollowup::STATUS_CANCELLED,
                    ]
                )
            );
    }

    $visibleStatusOptions = $isSuperAdminStatusUser ? array_keys($statusLabels) : $allowedStatusOptions;
@endphp


{{-- Current commercial/business status --}}
<div class="mb-2">
    <span class="text-xs text-gray-500">
        Current Status
    </span>

    <div class="mt-1">
        <span class="badge bg-primary/10 text-primary px-3 py-2">
            {{ $currentLeadStatusLabel }}
        </span>
    </div>
</div>


<select
    class="ti-form-select rounded-sm form-control-sm"
    name="status"
    id="status"
    required
>
    {{--
        IMPORTANT:
        value="keep" is intentionally retained internally.

        To the user this simply means:
        no status-changing action selected.
    --}}
    <option
        value="keep"
        {{ $selectedLeadStatus === 'keep' ? 'selected' : '' }}
    >
        Select action
    </option>

   @foreach($visibleStatusOptions as $statusOption)

    @php
        $canSelectStatus = in_array(
            (int) $statusOption,
            $allowedStatusOptions,
            true
        );
    @endphp

    <option
        value="{{ $statusOption }}"
        @if(!$canSelectStatus) disabled @endif
        {{ $selectedLeadStatus === (string) $statusOption && $canSelectStatus ? 'selected' : '' }}
    >
        {{ $statusLabels[$statusOption] ?? 'Unknown status' }}

        @if(!$canSelectStatus)
            (Locked)
        @endif
    </option>

@endforeach
</select>

@if(
    $statusLead
    && $isSuperAdminStatusUser
    && in_array(
        \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED,
        $allowedStatusOptions,
        true
    )
)
    @php
        $hasHistoricalCompletion = $statusLead
            ->leadFollowups()
            ->where(
                'status',
                \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED
            )
            ->exists();

        $completionRides = $hasHistoricalCompletion
            ? collect()
            : \App\Models\LeadRide::query()
                ->where('lead_id', $statusLead->id)
                ->whereNull('cancelled_at')
                ->orderBy('from_date')
                ->orderBy('id')
                ->get();
    @endphp

    <div
        id="ride_completion_fields"
        class="mt-3"
        style="display: none;"
    >
        @if($hasHistoricalCompletion)

            <p class="text-xs text-gray-500">
                Historical status restoration only.
                Existing payments, refunds, invoices
                and Airpoints will remain unchanged.
            </p>

        @else

            <label
                for="completion_ride_id"
                class="ti-form-label"
            >
                Select Travel Segment
                <span class="text-danger">*</span>
            </label>

            <select
                name="completion_ride_id"
                id="completion_ride_id"
                class="ti-form-select rounded-sm form-control-sm"
                disabled
            >
                <option value="">
                    Select Travel Segment
                </option>

                @foreach($completionRides as $completionRide)
                    <option
                        value="{{ $completionRide->id }}"
                        {{
                            (string) old(
                                'completion_ride_id',
                                $completionRides->count() === 1
                                    ? $completionRide->id
                                    : ''
                            ) === (string) $completionRide->id
                                ? 'selected'
                                : ''
                        }}
                    >
                        {{ $completionRide->from_place }}
                        -
                        {{ $completionRide->to_place }}
                        |
                        {{
                            $completionRide->is_tba
                                ? 'TBA'
                                : $completionRide->from_date
                        }}
                    </option>
                @endforeach
            </select>

            @if($completionRides->isEmpty())
                <p class="text-danger text-xs mt-1">
                    No active travel segment is available.
                </p>
            @endif

            @error('completion_ride_id')
                <p class="text-danger mt-1">
                    {{ $message }}
                </p>
            @enderror

        @endif

        <p class="text-xs text-gray-500 mt-2">
            Completion or correction reason is mandatory.
            Enter the reason in the existing Notes field.
        </p>
    </div>

    <script>
        (function () {
            function initializeRideCompletionFields() {
                const status = document.getElementById('status');

                const container = document.getElementById(
                    'ride_completion_fields'
                );

                const rideSelect = document.getElementById(
                    'completion_ride_id'
                );

                if (!status || !container) {
                    return;
                }

                function updateCompletionFields() {
                    const isCompletion = status.value === '5';

                    container.style.display = isCompletion
                        ? ''
                        : 'none';

                    if (rideSelect) {
                        rideSelect.disabled = !isCompletion;
                        rideSelect.required = isCompletion;
                    }
                }

                status.addEventListener(
                    'change',
                    updateCompletionFields
                );

                updateCompletionFields();
            }

            if (document.readyState === 'loading') {
                document.addEventListener(
                    'DOMContentLoaded',
                    initializeRideCompletionFields
                );
            } else {
                initializeRideCompletionFields();
            }
        })();
    </script>
@endif

@if(
    ($isSalesUser ?? false)
    && ($hasApprovedPayment ?? false)
)
    <p class="text-xs text-gray-500 mt-2">
        Active and Cancelled are unavailable because a payment has already been approved.
        Full/Partial Payment Received records a new payment attempt and requires payment details; it does not approve a payment.
    </p>
@endif
