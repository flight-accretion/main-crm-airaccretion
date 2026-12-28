@extends('admin.layouts.header')
@section('content')
    @php
        $operationsMode = (bool) ($operationsMode ?? false);
        $operationCase = $operationCase ?? null;
        $followupFormAction = $operationsMode && $operationCase
            ? route('admin.operations.followups.store', $operationCase)
            : (isset($lead) ? route('admin.leads.follow-up.store', $lead->id) : route('admin.clients.follow-up.store', $client->id));
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/admin/css/crm/leads/lead-workspace.css') }}?v3={{ filemtime(public_path('assets/admin/css/crm/leads/lead-workspace.css')) }}">
    <!-- Page Header -->
    <div class="block justify-between page-header md:flex">
        <div class="flex items-center gap-3 flex-wrap">

    <h3
        class="!text-defaulttextcolor dark:!text-defaulttextcolor/70 dark:text-white dark:hover:text-white text-[1.125rem] font-semibold"
    >
        {{ $operationsMode ? 'Operations Follow Up' : 'Lead Workspace' }}
    </h3>

    @include(
        'admin.pages.follow-ups.partials.lead-ai-score'
    )

</div>
        <ol class="flex items-center whitespace-nowrap min-w-0">
            <li class="text-[0.813rem] ps-[0.5rem]">
                <a class="flex items-center text-primary hover:text-primary dark:text-primary truncate"
                    href="{{ route('admin.clients.index') }}">
                    Follow Up
                    <i
                        class="ti ti-chevrons-right flex-shrink-0 text-[#8c9097] dark:text-white/50 px-[0.5rem] overflow-visible rtl:rotate-180"></i>
                </a>
            </li>
            <li class="text-[0.813rem] text-defaulttextcolor font-semibold hover:text-primary dark:text-[#8c9097] dark:text-white/50 "
                aria-current="page">
                {{ $operationsMode ? 'Operations Follow Up' : 'Lead Workspace' }}
            </li>
        </ol>
    </div>
    <!-- Registration Link Section -->

    <!-- Page Header Close -->
    @if (session('success'))
        <div class="alert alert-success mb-4">
            @if (session('success') === 'image_updated')
                Image updated successfully!
            @else
                {{ session('success') }}
            @endif
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger mb-4">
            {{ session('error') }}
        </div>
    @endif
    <div class="crm-lead-workspace">
    @unless($operationsMode)
        @php
            $contactParts = explode('-', (string) $client->contact_number, 2);
            $alternateParts = explode('-', (string) $client->alternate_number, 2);
            $contactCountryCode = count($contactParts) === 2 ? $contactParts[0] : '+91';
            $contactNumber = count($contactParts) === 2 ? $contactParts[1] : $contactParts[0];
            $whatsappCountryCode = count($alternateParts) === 2 ? $alternateParts[0] : '+91';
            $alternateNumber = count($alternateParts) === 2 ? $alternateParts[1] : '';
            $primaryTrip = $workspaceTrips->first();
            $topPlace = $primaryTrip
                ? trim(($primaryTrip['from_place'] ?: 'Not set') . ' → ' . ($primaryTrip['to_place'] ?: 'Not set'))
                : 'Not scheduled';
        @endphp
        <section class="lw-card lw-lead-hero unified-followup-page">
            <div class="lw-lead-identity">
                <div class="lw-lead-avatar" aria-hidden="true">{{ strtoupper(mb_substr($client->name ?: 'C', 0, 1)) }}</div>
                <div class="lw-lead-copy">
                    <h1 class="lw-lead-name">{{ $client->name }}</h1>
                    <div class="lw-lead-meta">
                        <span><strong>Phone:</strong> {{ $clientInfo['phone'] ?? 'Not selected' }}</span>
                        <span><strong>Product:</strong> {{ $clientInfo['products'] ?? 'Not selected' }}</span>
                        <span><strong>Service:</strong> {{ $clientInfo['services'] ?? 'Not selected' }}</span>
                        <span><strong>Place:</strong> {{ $topPlace }}</span>
                        <span><strong>Travel:</strong> {{ $clientInfo['trip_from'] ?? 'Not scheduled' }}</span>
                    </div>
                    <div class="lw-lead-badges">
                        <span class="lw-pill lw-pill--green">{{ app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatusLabel($lead, 'Initiated') }}</span>
                        <span class="lw-pill lw-pill--blue">{{ $clientInfo['passengers'] ?? 0 }} passengers</span>
                        @if(!empty($clientInfo['occasion']) && $clientInfo['occasion'] !== 'N/A')
                            <span class="lw-pill lw-pill--amber">{{ $clientInfo['occasion'] }}</span>
                        @endif
                    </div>
                </div>
            </div>
            <div class="lw-lead-hero-action"><a class="lw-btn lw-btn--primary" href="#workspace-followup-form" data-focus-followup>Add Follow-up</a></div>

        </section>
    @endunless
    @php
        $workspaceUser = auth()->user();
        $showLeadChat = $workspaceUser && isset($lead)
            ? app(\App\Services\LeadChat\LeadChatAccessService::class)->canAccess($workspaceUser, $lead)
            : false;
        $workspaceServiceProductMap = $workspaceServiceProductMap ?? [];
    @endphp
    <div class="lead-workspace-layout lw-workspace">
        <div class="lead-workspace-registration">
            <div class="box lw-card lw-passenger-card">
                <div class="box-header !p-0 border-0">
                    <h5 class="box-title">Passenger Registration</h5>
                </div>
                <div class="box-body">
                    <div class="grid grid-cols-12 gap-6">
                        <div class="xl:col-span-12 col-span-12">
                            <p class="text-sm text-gray-600 mb-3">Booking communication and passenger details.</p>

                            <div class="flex gap-2 mb-3 lw-passenger-actions">
                                <button type="button" id="send-booking-confirmation-email-btn"
                                    class="lw-btn lw-btn--primary" data-lead-id="{{ $lead->id }}">
                                    Send Booking Email
                                </button>
                                <button type="button" id="generate-registration-link-btn"
                                    class="lw-btn" data-client-id="{{ $client->id }}"
                                    data-lead-id="{{ $lead->id }}">
                                    Generate Registration Link
                                </button>
                                <button type="button" id="copy-registration-link-btn" class="ti-btn ti-btn-info ti-btn"
                                    style="display: none;">
                                    Copy Link
                                </button>
                            </div>

                            <div id="registration-link-container" style="display: none;">
                                <label class="ti-form-label dark:text-defaulttextcolor/70">Registration Link:</label>
                                <div class="flex rounded-sm">
                                    <input type="text" id="registration-link-input"
                                        class="ti-form-input rounded-none rounded-s-sm focus:z-10" readonly>
                                    <button type="button"
                                        class="py-2 px-3 inline-flex flex-shrink-0 justify-center items-center gap-2 rounded-e-sm border border-transparent font-semibold bg-primary text-white hover:bg-primary focus:z-10 focus:outline-none focus:ring-0 focus:ring-primary transition-all text-sm"
                                        onclick="copyToClipboard()">
                                        <i class="ri-file-copy-line"></i> Copy
                                    </button>
                                </div>
                                <small class="text-muted">Share this link with your client to collect passenger details
                                    before
                                    voucher
                                    creation.</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @unless($operationsMode)
            <aside class="lead-workspace-right-rail">
                @if($showLeadChat)
                    <div class="lead-workspace-chat">
                        @include('admin.pages.follow-ups.partials.lead-chat')
                    </div>
                @endif
                <section class="lw-card lw-section lead-workspace-actions" aria-label="Lead actions">
                    <div class="lw-section-head"><h2>Lead Actions</h2></div>
                    <div class="lw-section-body">
                        <div class="lw-lead-actions">
                            <a class="lw-btn" href="{{ route('admin.leads.transfers.index') }}">Transfer Lead</a>
                            <!-- @if(
                                !($isSalesUser ?? false)
                                || !($hasApprovedPayment ?? false)
                            )
                                <button
                                    type="button"
                                    class="lw-btn lw-btn--danger"
                                    data-workspace-cancel-lead
                                >
                                    Cancel Lead
                                </button>
                            @endif -->
                        </div>
                        <p class="lw-action-help">Only actions permitted for your role are available.</p>
                    </div>
                </section>
            </aside>
        @endunless
        <div class="xl:col-span-12 col-span-12 lead-workspace-client-details">
            <div class="box">
                <div class="box-header justify-between">
                    <div class="box-title">
                        Client Details
                    </div>
                    <div class="ms-2">
                        <button type="button" class="ti-btn lw-btn--primary ti-btn-sm ti-btn-light lead-workspace-edit-link"
                            data-workspace-editor="client-details-editor">Edit Client</button>
                    </div>
                </div>
                <div class="box-body">
                    <div class="grid grid-cols-12 gap-6">
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Name</label>
                            <p class="text-gray-800 dark:text-white">{{ $clientInfo['name'] }}</p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Email</label>
                            <p class="text-gray-800 dark:text-white">{{ $clientInfo['email'] }}</p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Phone</label>
                            <p class="text-gray-800 dark:text-white">{{ $clientInfo['phone'] }}</p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Company / GST</label>
                            <p class="text-gray-800 dark:text-white">{{ $client->company_name ?: ($client->gst_number ?: 'Not provided') }}</p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Location</label>
                            <p class="text-gray-800 dark:text-white">{{ $client->country_id ? 'Country selected' : 'Not set' }}{{ $client->city_id ? ' · City selected' : '' }}</p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Representative</label>
                            <p class="text-gray-800 dark:text-white">{{ $lead->representative?->name ?: 'Unassigned' }}</p>
                        </div>
                    </div>
                </div>
            </div>
            <div id="client-details-editor" class="lw-edit-panel {{ old('workspace_section') === 'client-details-editor' || session('workspace_section') === 'client-details-editor' ? 'is-open' : '' }}">
                <form method="POST" action="{{ route('admin.leads.update', $lead) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="workspace_section" value="client-details-editor">
                    <input type="hidden" name="contact_country_code" value="{{ $contactCountryCode }}">
                    <input type="hidden" name="whatsapp_country_code" value="{{ $whatsappCountryCode }}">
                    <input type="hidden" name="company_name" value="{{ $client->company_name }}">
                    <input type="hidden" name="gst_number" value="{{ $client->gst_number }}">
                    <input type="hidden" name="country_id" value="{{ $client->country_id }}">
                    <input type="hidden" name="city" value="{{ $client->city_id }}">
                    <input type="hidden" name="address" value="{{ $client->address }}">
                    <input type="hidden" name="date_of_birth" value="{{ $client->date_of_birth ? \Illuminate\Support\Carbon::parse($client->date_of_birth)->format('Y-m-d') : '' }}">
                    <input type="hidden" name="number_of_passengers" value="{{ $lead->number_of_passengers }}">
                    <input type="hidden" name="occasion" value="{{ $lead->occasion }}">
                    <input type="hidden" name="representative_user_id" value="{{ $lead->representative_user_id }}">
                    <input type="hidden" name="requirement_description" value="{{ $lead->description }}">
                    @foreach($workspaceProductIds as $productId)<input type="hidden" name="product_ids[]" value="{{ $productId }}">@endforeach
                    @foreach($workspaceServiceIds as $serviceId)<input type="hidden" name="service_ids[]" value="{{ $serviceId }}">@endforeach
                    @foreach($workspaceTrips as $tripIndex => $trip)
                        <input type="hidden" name="trips[{{ $tripIndex }}][id]" value="{{ $trip['id'] }}">
                        <input type="hidden" name="trips[{{ $tripIndex }}][from_date]" value="{{ \Illuminate\Support\Carbon::parse($trip['from_date'])->format('Y-m-d H:i') }}">
                        <input type="hidden" name="trips[{{ $tripIndex }}][to_date]" value="{{ \Illuminate\Support\Carbon::parse($trip['to_date'])->format('Y-m-d H:i') }}">
                        <input type="hidden" name="trips[{{ $tripIndex }}][from_place]" value="{{ $trip['from_place'] }}">
                        <input type="hidden" name="trips[{{ $tripIndex }}][to_place]" value="{{ $trip['to_place'] }}">
                    @endforeach
                    <div class="lw-grid-2">
                        <div class="lw-field"><label for="client-editor-name">Name</label><input id="client-editor-name" name="name" value="{{ old('name', $client->name) }}" required></div>
                        <div class="lw-field"><label for="client-editor-phone">Phone</label><input id="client-editor-phone" name="contact_number" inputmode="numeric" value="{{ old('contact_number', $contactNumber) }}" required></div>
                        <div class="lw-field"><label for="client-editor-email">Email</label><input id="client-editor-email" name="email" type="email" value="{{ old('email', $client->email) }}"></div>
                        <div class="lw-field"><label for="client-editor-whatsapp">WhatsApp</label><input id="client-editor-whatsapp" name="alternate_number" inputmode="numeric" value="{{ old('alternate_number', $alternateNumber) }}"></div>
                    </div>
                    @if (old('workspace_section') === 'client-details-editor' || session('workspace_section') === 'client-details-editor')
                        <div class="lw-save-feedback {{ $errors->any() ? 'lw-save-feedback--error' : 'lw-save-feedback--success' }}" role="status" aria-live="polite">
                            {{ $errors->any() ? $errors->first() : session('success') }}
                        </div>
                    @endif
                    <div class="lw-edit-actions">
                        <button type="submit" class="lw-btn lw-btn--primary">Save Client Details</button>
                        <button type="button" class="lw-btn" data-close-workspace-editor="client-details-editor">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
        <div class="lead-workspace-travel">
            <div class="box lw-card lw-section">
                <div class="box-header lw-section-head justify-between">
                    <div class="box-title">Travel Details</div>
                    <button type="button" class="lw-btn lw-btn--primary lw-btn--small" data-workspace-editor="travel-details-editor">Edit Travel</button>
                </div>
                <div class="box-body lw-section-body">
                    <div class="lw-summary-grid">
                        <div class="lw-info"><small>Passengers</small><strong>{{ $clientInfo['passengers'] ?? 'N/A' }}</strong></div>
                        <div class="lw-info"><small>Occasion</small><strong>{{ $clientInfo['occasion'] ?? 'N/A' }}</strong></div>
                        <div class="lw-info"><small>Segments</small><strong>{{ $workspaceTrips->count() }} travel {{ Illuminate\Support\Str::plural('segment', $workspaceTrips->count()) }}</strong></div>
                    </div>
                 
                   
@php
    $travelUser = auth()->user();

    // T-064: same authority as ClientController::destroyTravelSegment (effective payments + voucher).
    $canManageTravelSegmentsAfterPayment =
        $travelUser
        && app(\App\Services\LeadStatusTransitionService::class)
            ->canManageTravelSegmentsAfterPayment($lead, $travelUser);
@endphp

<div class="lw-travel-list mt-3">
    @foreach($workspaceTrips as $trip)
        <div class="lw-travel-segment">
            <div>
                <small>From date</small>
                <strong>
                    {{ \Illuminate\Support\Carbon::parse($trip['from_date'])->format('d M · H:i') }}
                </strong>
            </div>

            <div>
                <small>From place</small>
                <strong>{{ $trip['from_place'] ?: 'Not set' }}</strong>
            </div>

            <div>
                <small>To date</small>
                <strong>
                    {{ \Illuminate\Support\Carbon::parse($trip['to_date'])->format('d M · H:i') }}
                </strong>
            </div>

            <div>
                <small>To place</small>
                <strong>{{ $trip['to_place'] ?: 'Not set' }}</strong>
            </div>

            <div class="lw-segment-actions">
                <button
                    type="button"
                    class="lw-btn lw-btn--small"
                    data-workspace-editor="travel-details-editor">
                    Edit
                </button>

                @if(
                    $canManageTravelSegmentsAfterPayment
                    && !empty($trip['id'])
                )
                    <form
                        method="POST"
                        action="{{ route('admin.leads.travel-segments.destroy', [$lead, $trip['id']]) }}"
                        onsubmit="return confirm('Are you sure you want to delete this travel segment?');">
                        @csrf
                        @method('DELETE')

                        <button
                            type="submit"
                            class="lw-btn lw-btn--small"
                            style="color:#dc2626;border-color:#fecaca;">
                            <i class="ri-delete-bin-line"></i>
                            Delete
                        </button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach
</div>
                    <button type="button" class="lw-btn lw-btn--primary lw-btn--small lw-add-travel" data-workspace-editor="travel-details-editor">+ Add Travel Segment</button>
                </div>
            </div>
            @unless($operationsMode)
                <div id="travel-details-editor" class="lw-edit-panel {{ old('workspace_section') === 'travel-details-editor' || session('workspace_section') === 'travel-details-editor' ? 'is-open' : '' }}">
                    <form method="POST" action="{{ route('admin.leads.update', $lead) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="workspace_section" value="travel-details-editor">
                        <input type="hidden" name="name" value="{{ $client->name }}">
                        <input type="hidden" name="email" value="{{ $client->email }}">
                        <input type="hidden" name="contact_number" value="{{ $contactNumber }}">
                        <input type="hidden" name="alternate_number" value="{{ $alternateNumber }}">
                        <input type="hidden" name="contact_country_code" value="{{ $contactCountryCode }}">
                        <input type="hidden" name="whatsapp_country_code" value="{{ $whatsappCountryCode }}">
                        <input type="hidden" name="company_name" value="{{ $client->company_name }}">
                        <input type="hidden" name="gst_number" value="{{ $client->gst_number }}">
                        <input type="hidden" name="country_id" value="{{ $client->country_id }}">
                        <input type="hidden" name="city" value="{{ $client->city_id }}">
                        <input type="hidden" name="address" value="{{ $client->address }}">
                        <input type="hidden" name="date_of_birth" value="{{ $client->date_of_birth ? \Illuminate\Support\Carbon::parse($client->date_of_birth)->format('Y-m-d') : '' }}">
                        <input type="hidden" name="representative_user_id" value="{{ $lead->representative_user_id }}">
                        <input type="hidden" name="requirement_description" value="{{ $lead->description }}">
                        @foreach($workspaceProductIds as $productId)<input type="hidden" name="product_ids[]" value="{{ $productId }}">@endforeach
                        @foreach($workspaceServiceIds as $serviceId)<input type="hidden" name="service_ids[]" value="{{ $serviceId }}">@endforeach
                        <div class="lw-grid-2">
                            <div class="lw-field"><label for="travel-editor-passengers">Passengers</label><input id="travel-editor-passengers" type="number" min="1" max="100" name="number_of_passengers" value="{{ old('number_of_passengers', $lead->number_of_passengers) }}" required></div>
                            <div class="lw-field"><label for="travel-editor-occasion">Occasion</label><input id="travel-editor-occasion" name="occasion" value="{{ old('occasion', $lead->occasion) }}"></div>
                        </div>
                        <div class="lw-trip-editor-list" id="travel-segment-editor-list" data-next-trip-index="{{ $workspaceTrips->count() }}">
                            @foreach($workspaceTrips as $tripIndex => $trip)
                                <fieldset class="lw-trip-editor">
                                    <legend>Travel segment {{ $loop->iteration }}</legend>
                                    <input type="hidden" name="trips[{{ $tripIndex }}][id]" value="{{ $trip['id'] }}">
                                    <div class="lw-grid-2">
                                        <div class="lw-field"><label for="trip-{{ $tripIndex }}-from-date">From date</label><input id="trip-{{ $tripIndex }}-from-date" type="datetime-local" name="trips[{{ $tripIndex }}][from_date]" value="{{ $trip['from_date'] }}" required></div>
                                        <div class="lw-field"><label for="trip-{{ $tripIndex }}-to-date">To date</label><input id="trip-{{ $tripIndex }}-to-date" type="datetime-local" name="trips[{{ $tripIndex }}][to_date]" value="{{ $trip['to_date'] }}" required></div>
                                        <div class="lw-field"><label for="trip-{{ $tripIndex }}-from-place">From</label><input id="trip-{{ $tripIndex }}-from-place" name="trips[{{ $tripIndex }}][from_place]" value="{{ $trip['from_place'] }}" required></div>
                                        <div class="lw-field"><label for="trip-{{ $tripIndex }}-to-place">To</label><input id="trip-{{ $tripIndex }}-to-place" name="trips[{{ $tripIndex }}][to_place]" value="{{ $trip['to_place'] }}" required></div>
                                    </div>
                                </fieldset>
                            @endforeach
                        </div>
                        <template id="travel-segment-template">
                            <fieldset class="lw-trip-editor">
                                <legend>Travel segment <span data-trip-number></span></legend>
                                <div class="lw-grid-2">
                                    <div class="lw-field"><label>From date</label><input type="datetime-local" name="trips[__INDEX__][from_date]" required></div>
                                    <div class="lw-field"><label>To date</label><input type="datetime-local" name="trips[__INDEX__][to_date]" required></div>
                                    <div class="lw-field"><label>From place</label><input name="trips[__INDEX__][from_place]" required></div>
                                    <div class="lw-field"><label>To place</label><input name="trips[__INDEX__][to_place]" required></div>
                                </div>
                                <div class="lw-edit-actions"><button type="button" class="lw-btn lw-btn--small" data-remove-travel-segment>Remove segment</button></div>
                            </fieldset>
                        </template>
                        @if (old('workspace_section') === 'travel-details-editor' || session('workspace_section') === 'travel-details-editor')
                            <div class="lw-save-feedback {{ $errors->any() ? 'lw-save-feedback--error' : 'lw-save-feedback--success' }}" role="status" aria-live="polite">
                                {{ $errors->any() ? $errors->first() : session('success') }}
                            </div>
                        @endif
                        <div class="lw-edit-actions">
                            <button type="submit" class="lw-btn lw-btn--primary">Save Travel Details</button>
                            <button type="button" class="lw-btn" data-close-workspace-editor="travel-details-editor">Cancel</button>
                        </div>
                    </form>
                </div>
            @endunless
        </div>
        <div class="xl:col-span-12 col-span-12 lead-workspace-followup">
            <div class="box lw-followup-card">
                <div class="box-header lw-section-head justify-between">
                    <div class="box-title">
                        Products, Services &amp; Requirement
                    </div>
                    @if(($isSalesUser ?? false) && ($hasApprovedPayment ?? false))
                        <span class="lw-field-help">Product and Service are read-only after payment approval.</span>
                    @else
                        <button type="button" class="lw-btn lw-btn--primary lw-btn--small" data-workspace-editor="services-details-editor">Edit Services</button>
                    @endif
                </div>
                <div class="lw-section-body lw-product-summary">
                    <div class="lw-summary-grid">
                        <div class="lw-info"><small>Products</small><strong>{{ $clientInfo['products'] ?? 'Not selected' }}</strong></div>
                        <div class="lw-info"><small>Services</small><strong>{{ $clientInfo['services'] ?? 'Not selected' }}</strong></div>
                    </div>
                    <div class="lw-info lw-requirement-summary"><small>Latest requirement / call note</small><strong>{{ $lead->description ?: 'No requirement recorded.' }}</strong></div>
                    @if(in_array(auth()->user()?->userType?->user_type, array_merge(\App\Models\UserType::SALES_ROLES, \App\Models\UserType::OPERATIONS_ROLES, [\App\Models\UserType::OWNER, \App\Models\UserType::SUPER_ADMIN]), true))
                        @php
                            $savedExtraQuote = json_decode($lead->extra_service_quote ?? 'null', true);
                            $extraQuoteSnapshot = \App\Models\LeadFollowup::latestPricingSnapshot((string) $lead->id);
                            if (($savedExtraQuote['snapshot_id'] ?? null) !== $extraQuoteSnapshot?->id) {
                                $savedExtraQuote = null;
                            }
                            $draftExtraSelection = $savedExtraQuote['draft_extra_service_ids'] ?? null;
                            if ($draftExtraSelection !== null) $savedExtraQuote = null;
                            $extraSelection = $draftExtraSelection ?? $savedExtraQuote['extra_service_ids'] ?? $selectedExtraServices ?? [];
                            $eligibleExtraIds = collect($lead->service_ids_array)->flatMap(fn ($id) => $serviceExtraServicesMap[$id] ?? [])->map(fn ($id) => (string) $id)->all();
                            $workspaceExtras = collect($allExtraServices)->filter(fn ($extra) => in_array((string) $extra->id, array_merge($eligibleExtraIds, $extraSelection), true));
                        @endphp
                        <section class="mt-4 pt-4 border-t border-defaultborder">
                            <h3 class="font-semibold" style="font-size: 18px;">Extra Services</h3>
                            <p class="lw-field-help">Manage additional services for this booking</p>
                           <div class="mt-3" style="width: 100%;">
                        <div class="lw-info">
                            <small>EXTRA SERVICES</small>

                            <ul class="mt-2 space-y-1"
                                style="list-style-type: disc; list-style-position: inside; padding-left: 0; margin-left: 0;">

                                @forelse($workspaceExtras->whereIn('id', $extraSelection) as $extra)
                                    <li class="font-semibold text-gray-800 dark:text-white">
                                        {{ $extra->extra_service }}
                                    </li>
                                @empty
                                    <li class="text-gray-500 dark:text-gray-400">
                                        Not selected
                                    </li>
                                @endforelse
                            </ul>
                        </div>
                    </div>
                            @if($savedExtraQuote)
                                <p>Current booking quote: ₹{{ number_format($savedExtraQuote['total_amount'], 2) }}</p>
                            @endif
                            <button type="button" class="lw-btn lw-btn--primary lw-btn--small" data-workspace-editor="workspace-extra-editor" aria-controls="workspace-extra-editor">{{ empty($extraSelection) ? '+ Add Extra Service' : 'Add/Edit Extra Services' }}</button>
                            <div id="workspace-extra-editor" class="lw-edit-panel">
                                <h4 id="workspace-extra-title" class="font-semibold" style="font-size: 18px;">Add/Edit Extra Services</h4>
                                <form id="workspace-extra-form" method="POST" action="{{ route('admin.leads.extra-services.update', $lead) }}">
                                    @csrf
                                    @method('PUT')
                                    @include('admin.pages.services.partials.extra-service-picker', ['extraServices' => $workspaceExtras, 'selectedExtraServiceIds' => $extraSelection])
                                    <output class="block mt-3" aria-live="polite" id="workspace-extra-preview"></output>
                                    <div class="lw-edit-actions">
                                        <button type="button" class="lw-btn" id="workspace-extra-cancel" data-close-workspace-editor="workspace-extra-editor">Cancel</button>
                                        <button type="submit" class="lw-btn lw-btn--primary">Save Changes</button>
                                    </div>
                                </form>
                            </div>
                            <script>
                                (() => {
                                    const form = document.getElementById('workspace-extra-form');
                                    const editor = document.getElementById('workspace-extra-editor');
                                    const output = document.getElementById('workspace-extra-preview');
                                    const save = form.querySelector('[type=submit]');
                                    const money = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR'});
                                    let revision = 0;
                                    const request = async (preview) => {
                                        const version = ++revision;
                                        const data = new FormData(form);
                                        if (!preview) {
                                            save.disabled = true;
                                            document.getElementById('workspace-extra-cancel').disabled = true;
                                            save.textContent = 'Saving…';
                                        }
                                        try {
                                            const response = await fetch(form.action, {
                                                method: 'PUT',
                                                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': data.get('_token')},
                                                body: JSON.stringify({selection_submitted: true, preview, quote_version: @json(hash('sha256', $lead->extra_service_quote ?? '')), extra_service_ids: data.getAll('extra_service_ids[]')})
                                            });
                                            const quote = await response.json();
                                            if (version !== revision) return;
                                            if (!response.ok) throw new Error(Object.values(quote.errors || {}).flat()[0] || quote.message || 'Unable to update Extra Services.');
                                            if (!preview) {
                                                window.location.reload();
                                                return;
                                            }
                                            output.textContent = 'Preview · Extra Services Total ' + money.format(quote.extra_services_total)
                                                + (quote.total_amount == null ? '' : ' · Revised Booking Quote ' + money.format(quote.total_amount)
                                                + ' · Revised Outstanding Balance ' + money.format(quote.outstanding_balance));
                                        } catch (error) {
                                            if (version === revision) output.textContent = error.message;
                                        } finally {
                                            if (!preview) {
                                                save.disabled = false;
                                                document.getElementById('workspace-extra-cancel').disabled = false;
                                                save.textContent = 'Save Changes';
                                            }
                                        }
                                    };
                                    document.querySelector('[data-workspace-editor=workspace-extra-editor]').addEventListener('click', () => { if (!save.disabled) request(true); });
                                    form.addEventListener('change', () => { if (editor.classList.contains('is-open') && !save.disabled) request(true); });
                                    form.addEventListener('submit', event => {
                                        event.preventDefault();
                                        if (!save.disabled) request(false);
                                    });
                                    document.getElementById('workspace-extra-cancel').addEventListener('click', () => {
                                        editor.classList.remove('is-open');
                                        ++revision;
                                        form.reset();
                                        output.textContent = '';
                                        form.querySelectorAll('[type=checkbox]').forEach(input => input.dispatchEvent(new Event('change')));
                                    });
                                })();
                            </script>
                        </section>
                    @endif
                </div>
                @php
                    // Compute approved paid amount across all followups for this lead
                    $followupIdsForPending = $followups->pluck('id')->toArray();
                    $approvedPaidSum = 0;
                    if (!empty($followupIdsForPending)) {
                        try {
                            $approvedPaidSum = \App\Models\PaymentAuditTrail::whereIn(
                                'lead_followup_id',
                                $followupIdsForPending,
                            )
                                ->where('payment_status', 1)
                                ->sum('paid_amount');
                        } catch (\Throwable $e) {
                            $approvedPaidSum = 0;
                        }
                    }
                    $lastTotalAmountForPending = (float) ($savedExtraQuote['total_amount'] ?? $lastFollowupTotalAmount ?? 0);
                    $pendingAmount = max(0, $lastTotalAmountForPending - $approvedPaidSum);
                @endphp

                    <div class="box-body">
                        <div class="grid grid-cols-12 gap-6">
                            <!-- Services Section -->
                            <div class="xl:col-span-6 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                                <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Products</label>
                                <p class="text-gray-800 dark:text-white">{{ $clientInfo['products'] ?? 'N/A' }}</p>
                            </div>
                            <div class="xl:col-span-6 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                                <label for="number_of_passengers" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Number OF Passengers</label>
                               <input type="hidden"
                                name="number_of_passengers"
                                id="number_of_passengers"
                                form="followup-form"
                                value="{{ old('number_of_passengers', $clientInfo['passengers'] === 'N/A' ? '' : $clientInfo['passengers']) }}"
                                {{ $operationsMode ? 'disabled' : '' }}>

                            <p class="text-gray-800 dark:text-white">
                                {{ $clientInfo['passengers'] ?? 'N/A' }}
                            </p>
                            </div>
                            <div class="xl:col-span-6 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                                <label for="occasion" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Occasion</label>
                                <input type="hidden"
                                name="occasion"
                                id="occasion"
                                form="followup-form"
                                value="{{ old('occasion', $clientInfo['occasion'] === 'N/A' ? '' : $clientInfo['occasion']) }}"
                                {{ $operationsMode ? 'disabled' : '' }}>

                            <p class="text-gray-800 dark:text-white">
                                {{ $clientInfo['occasion'] ?: 'N/A' }}
                            </p>
                            </div>
                            <div class="xl:col-span-6 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12" style="display: none;">
                                <label for="services"
                                    class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Services</label>
                                <select class="ti-form-select rounded-sm !py-2 !px-3" name="services[]" id="services" form="followup-form"
                                    multiple {{ $operationsMode ? 'disabled' : '' }}>
                                    @php
                                        $selectedServicesOld = old('services', $selectedServices ?? []);
                                        $selectedServicesOld = is_array($selectedServicesOld) ? $selectedServicesOld : [];
                                    @endphp
                                    @foreach ($services as $service)
                                        <option value="{{ $service->id }}"
                                            {{ in_array($service->id, $selectedServicesOld) ? 'selected' : '' }}>
                                            {{ $service->service }} (₹{{ number_format($service->service_amount, 2) }})
                                        </option>
                                    @endforeach

                                </select>
                                @error('services')
                                    <p class="text-danger mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                        </div>
                    </div>
            </div>
        </div>
        <div id="workspace-followup-form" class="xl:col-span-12 col-span-12 lead-workspace-add-followup">
            <div class="box lw-followup-card">
                <form id="followup-form" class="ti-custom-validation" method="POST"
                    action="{{ $followupFormAction }}"
                    enctype="multipart/form-data" novalidate>
                    @csrf
                    @if($operationsMode && $operationCase)
                        <input type="hidden" name="operation_case_id" value="{{ $operationCase->id }}">
                    @endif
                <div class="box-header lw-followup-head justify-between">
                    <div class="box-title">
                        Add Follow Up
                    </div>
                </div>
                <div class="box-body lw-followup-body">
                    <div class="lw-followup-options" aria-label="Follow-up note helpers">
                        @foreach(['Pricing Shared', 'Call Back Later', 'Interested', 'No Answer', 'Payment Follow-up'] as $quickNote)
                            <button type="button" class="lw-quick-option" data-followup-note="{{ $quickNote }}">{{ $quickNote }}</button>
                        @endforeach
                    </div>
                    {{-- The pricing form still needs the saved extra lines for explicit revisions. --}}
                    <div hidden>
                        <select name="extra_services[]" id="extra_services" multiple aria-hidden="true" tabindex="-1">
                            @foreach($allExtraServices as $extraService)
                                <option value="{{ $extraService->id }}"
                                    data-extra-service-name="{{ $extraService->extra_service }}"
                                    data-extra-service-amount="{{ $extraService->extra_service_amount }}"
                                    @if(in_array((string) $extraService->id, array_map('strval', (array) ($extraSelection ?? $selectedExtraServices ?? [])), true)) selected @endif>
                                    {{ $extraService->extra_service }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-12 gap-6">
                        <div class="xl:col-span-12 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label for="notes" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="3" required maxlength="1000" placeholder="What happened on this call? Add requirement, objection, price discussed and next action..."
                                title="Please enter letters and numbers only; at least one letter is required">{{ old('notes') }}</textarea>
                            @error('notes')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="xl:col-span-12 col-span-12">
                            <label class="inline-flex items-center gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    name="customer_not_picked_up"
                                    id="customer_not_picked_up"
                                    value="1"
                                    class="ti-form-checkbox"
                                    {{ old('customer_not_picked_up') ? 'checked' : '' }}
                                >
                                <span class="font-medium">Customer did not pick up / No answer</span>
                            </label>

                            <p class="text-xs text-gray-500 mt-1">
                                Use this only when you attempted to call the customer and the customer did not answer.
                            </p>
                        </div>
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            @if($operationsMode)
                                <input type="hidden" name="status" id="status" value="{{ optional($followups->first())->status ?? 1 }}">
                                <label for="operation_status" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Operations Status<span
                                        class="text-danger">*</span></label>
                                @php
                                    $operationStatusOptions =
                                        $operationCase?->type === \App\Models\OperationCase::TYPE_REVIEW
                                            ? [
                                                'pending' => 'Pending',
                                                'in_progress' => 'In Progress',
                                            ]
                                            : [
                                                'pending' => 'Pending',
                                                'in_progress' => 'In Progress',
                                                'completed' => 'Completed',
                                            ];
                                @endphp
                                <select class="ti-form-select rounded-sm form-control-sm" name="operation_status" id="operation_status"
                                    required>
                                    @foreach($operationStatusOptions as $value => $label)
                                        <option
                                            value="{{ $value }}"
                                            {{ old('operation_status', $operationCase?->status ?? 'in_progress') === $value ? 'selected' : '' }}
                                        >
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('operation_status')
                                    <p class="text-danger mt-1">{{ $message }}</p>
                                @enderror
                            @else
                                <label for="status" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Status<span
                                        class="text-danger">*</span></label>
                                @include('admin.pages.follow-ups.partials.status-select')
                                @error('status')
                                    <p class="text-danger mt-1">{{ $message }}</p>
                                @enderror
                            @endif
                        </div>

                        <!-- Service Breakdown Table - Shows when payment status selected -->
                        <div class="xl:col-span-12 col-span-12" id="service_breakdown_container" style="display: none;">
                            <div class="box !bg-gray-50 dark:!bg-gray-800 p-4">
                                <div class="flex justify-between items-center mb-3">
                                    <h6 class="text-[.9375rem] font-semibold mb-0">
                                        <i class="ri-list-check-2 text-primary"></i> Service & Discount Breakdown
                                    </h6>
                                    <button type="button" id="edit_total_btn" class="ti-btn ti-btn-warning">
                                        <i class="ri-edit-line"></i> Edit Total Customer Amount
                                    </button>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-bordered" id="service_breakdown_table">
                                        <thead class="bg-primary text-white">
                                            <tr>
                                                <th>Service / Extra Service</th>
                                                <th class="text-end">Original Customer Amount</th>
                                                <th class="text-end" style="width: 180px;">Discount Amount</th>
                                                <th class="text-end">Total Customer Amount</th>
                                                <th class="text-center">Remove</th>
                                            </tr>
                                        </thead>
                                        <tbody id="service_breakdown_body">
                                            <!-- Will be populated by JavaScript -->
                                        </tbody>
                                        <tfoot class="bg-light">
                                            <tr>
                                                <th>Total</th>
                                                <th class="text-end" id="total_original_amount">₹0.00</th>
                                                <th class="text-end" id="total_discount_amount">₹0.00</th>
                                                <th class="text-end">
                                                    <span id="total_final_amount_display">₹0.00</span>
                                                    <input type="number" step="0.01" min="0" required
                                                        class="form-control form-control-sm d-none"
                                                        id="total_final_amount_edit" style="display:none"
                                                        placeholder="Enter total">
                                                </th>
                                                <th class="text-center">
                                                    <button type="button" id="save_total_btn"
                                                        class="btn btn-sm btn-success d-none" style="display:none">
                                                        <i class="ri-save-line"></i>
                                                    </button>
                                                    <button type="button" id="cancel_total_btn"
                                                        class="btn btn-sm btn-secondary d-none" style="display:none">
                                                        <i class="ri-close-line"></i>
                                                    </button>
                                                </th>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                                <small class="text-muted">
                                    <i class="ri-information-line"></i>
                                    Enter discount for each service individually. Click "Edit Total Amount" to manually
                                    adjust the final total. Remove services by clicking the remove button.
                                </small>
                            </div>
                        </div>

                        <!-- Hidden fields to store calculated values -->
                        <input type="hidden" id="service_amount" name="service_amount" value="">
                        <input type="hidden" id="discount_amount" name="discount_amount" value="">
                        <input type="hidden" id="total_amount" name="total_amount" value="">
                        <input type="hidden" id="service_details" name="service_details" value="">
                        <input type="hidden"
                            id="pricing_action"
                            name="pricing_action"
                            value="preserve">
                        <!-- Payment Fields - Shown only for payment-related statuses -->
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12"
                            id="received_amount_field" style="display: none;">
                            <label for="received_amount" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Customer Installment
                                Amount<span class="text-danger">*</span></label>
                            <input type="number" step="0.01" class="form-control rounded-sm form-control-sm"
                                id="received_amount" name="received_amount" value="{{ old('received_amount') }}">
                            @error('received_amount')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12"
                            id="payment_method_field" style="display: none;">
                            <label for="payment_method" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Payment
                                Method<span class="text-danger">*</span></label>
                            <select class="ti-form-select rounded-sm form-control-sm" name="payment_method"
                                id="payment_method">
                                <option value="" {{ old('payment_method') === '' ? 'selected' : '' }}>Select Payment
                                    Method</option>
                                <option value="Cash" {{ old('payment_method') == 'Cash' ? 'selected' : '' }}>Cash
                                </option>
                                <option value="Bank Transfer"
                                    {{ old('payment_method') == 'Bank Transfer' ? 'selected' : '' }}>Bank Transfer</option>
                                <option value="Online Payment"
                                    {{ old('payment_method') == 'Online Payment' ? 'selected' : '' }}>Online Payment
                                </option>
                                <option value="UPI" {{ old('payment_method') == 'UPI' ? 'selected' : '' }}>UPI</option>
                                <option value="Credit Card"
                                    {{ old('payment_method') == 'Credit Card' ? 'selected' : '' }}>Credit Card</option>
                                <option value="Debit Card" {{ old('payment_method') == 'Debit Card' ? 'selected' : '' }}>
                                    Debit Card</option>
                                <option value="Cheque" {{ old('payment_method') == 'Cheque' ? 'selected' : '' }}>Cheque
                                </option>
                                <option value="Other" {{ old('payment_method') == 'Other' ? 'selected' : '' }}>Other
                                </option>
                                <option value="Net Banking"
                                    {{ old('payment_method') == 'Net Banking' ? 'selected' : '' }}>Net Banking</option>
                                <option value="Website" {{ old('payment_method') == 'Website' ? 'selected' : '' }}>Website
                                </option>
                                <option value="Acepoint Point Redeem"
                                    {{ old('payment_method') == 'Acepoint Point Redeem' ? 'selected' : '' }}>Acepoint Point
                                    Redeem</option>
                                <option value="Paid Directly to Vendor"
                                    {{ old('payment_method') == 'Paid Directly to Vendor' ? 'selected' : '' }}>Paid
                                    Directly to Vendor</option>
                                    <option value="TDS" {{ old('payment_method') === 'TDS' ? 'selected' : '' }}>
                                        TDS
                                    </option>
                            </select>
                            @error('payment_method')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <!-- Acepoint Points Section - Shown only when 'Acepoint Point Redeem' is selected -->
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12"
                            id="acepoint_points_field" style="display: none;">
                            <label for="redeem_points" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Points to
                                Redeem<span class="text-danger">*</span></label>
                            <input type="number" step="1" min="0"
                                class="form-control rounded-sm form-control-sm" id="redeem_points" name="redeem_points"
                                value="{{ old('redeem_points') }}" placeholder="Enter points to redeem">
                            <small class="text-muted" id="available_points_display" style="display: none;">
                                <i class="ri-information-line"></i> Available Points: <span
                                    id="available_points_value">0</span>
                            </small>
                            <small class="text-muted" id="points_loading" style="display: none;">
                                <i class="ri-loader-4-line"></i> Checking available points...
                            </small>
                            @error('redeem_points')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                            <p id="points_error" class="text-danger mt-1" style="display: none;"></p>
                        </div>

                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12"
                            id="paid_date_field" style="display: none;">
                            <label for="paid_date" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Paid Date<span
                                    class="text-danger">*</span></label>
                            <input type="date" class="ti-form-input rounded-sm form-control-sm" id="paid_date"
                                name="paid_date" value="{{ old('paid_date', now()->format('Y-m-d')) }}">
                            @error('paid_date')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <!-- Pending Amount (non-editable) - shown for payment statuses -->
                        <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12"
                            id="pending_amount_container" style="display: none;">
                            <label class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Pending Amount</label>
                            <input type="text" readonly id="pending_amount_display"
                                class="form-control rounded-sm form-control-sm cursor-not-allowed"
                                value="₹{{ number_format($pendingAmount, 2) }}" style="background-color: lightgray;">
                            <input type="hidden" id="pending_amount_value"
                                value="{{ number_format($pendingAmount, 2, '.', '') }}">
                        </div>

                        <div id="next_followup_field"
                            class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                            <label for="next_followup_date" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">
                                {{ $operationsMode ? 'Operations Next Follow Up' : 'Next Follow Up' }}
                            </label>
                            <input type="datetime-local" class="ti-form-input rounded-sm form-control-sm"
                                id="next_followup_date" name="{{ $operationsMode ? 'next_followup_at' : 'next_followup_date' }}"
                                value="{{ old($operationsMode ? 'next_followup_at' : 'next_followup_date', $operationsMode && $operationCase?->next_followup_at ? $operationCase->next_followup_at->format('Y-m-d\TH:i') : now()->format('Y-m-d\TH:i')) }}"
                                {{ $operationsMode ? '' : 'required' }}>

                            @error($operationsMode ? 'next_followup_at' : 'next_followup_date')
                                <p class="text-danger mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                        @unless($operationsMode)
                            <div class="xl:col-span-4 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
                                <label for="image" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Upload Receipt
                                </label>
                                <div>
                                    <input type="file" name="image" id="image" accept=".pdf,.jpg,.jpeg,.png"
                                        capture="environment"
                                        class="block w-full border border-gray-200 focus:shadow-sm dark:focus:shadow-white/10 rounded-sm text-sm focus:z-10 focus:outline-0 focus:border-gray-200 dark:focus:border-white/10 dark:border-white/10
                                                            file:border-0
                                                            file:bg-gray-200 file:me-4
                                                            file:py-2 file:px-4
                                                            dark:file:bg-black/20 dark:file:text-white/50">
                                    <small class="form-text text-muted" id="image-help">
                                        Only PDF, JPG, or PNG formats are allowed. File size must not exceed 2MB.
                                    </small>
                                    <div id="image-preview" class="mt-2"></div>
                                    <p id="image-error" class="text-danger mt-1"></p>
                                </div>
                                @error('image')
                                    <p class="text-danger mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                        @endunless
                    </div>
                </div>



                <div class="box-footer">
                    <div class="lw-followup-actions">
                        <button type="submit" class="ti-btn ti-btn-primary-full ti-custom-validate-btn">Save Follow-up</button>
                        <button type="reset" class="lw-btn" style="width: auto;">Clear</button>
                    </div>
                </div>
                </form>
            </div>
        </div>
        @unless($operationsMode)
            <div class="lead-workspace-services-editor">
                <div id="services-details-editor" class="lw-edit-panel {{ old('workspace_section') === 'services-details-editor' || session('workspace_section') === 'services-details-editor' ? 'is-open' : '' }}">
                    <form method="POST" action="{{ route('admin.leads.update', $lead) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="workspace_section" value="services-details-editor">
                        <input type="hidden" name="name" value="{{ $client->name }}">
                        <input type="hidden" name="email" value="{{ $client->email }}">
                        <input type="hidden" name="contact_number" value="{{ $contactNumber }}">
                        <input type="hidden" name="alternate_number" value="{{ $alternateNumber }}">
                        <input type="hidden" name="contact_country_code" value="{{ $contactCountryCode }}">
                        <input type="hidden" name="whatsapp_country_code" value="{{ $whatsappCountryCode }}">
                        <input type="hidden" name="company_name" value="{{ $client->company_name }}">
                        <input type="hidden" name="gst_number" value="{{ $client->gst_number }}">
                        <input type="hidden" name="country_id" value="{{ $client->country_id }}">
                        <input type="hidden" name="city" value="{{ $client->city_id }}">
                        <input type="hidden" name="address" value="{{ $client->address }}">
                        <input type="hidden" name="date_of_birth" value="{{ $client->date_of_birth ? \Illuminate\Support\Carbon::parse($client->date_of_birth)->format('Y-m-d') : '' }}">
                        <input type="hidden" name="representative_user_id" value="{{ $lead->representative_user_id }}">
                        <input type="hidden" name="number_of_passengers" value="{{ $lead->number_of_passengers }}">
                        <input type="hidden" name="occasion" value="{{ $lead->occasion }}">
                        @foreach($workspaceTrips as $tripIndex => $trip)
                            <input type="hidden" name="trips[{{ $tripIndex }}][id]" value="{{ $trip['id'] }}">
                            <input type="hidden" name="trips[{{ $tripIndex }}][from_date]" value="{{ str_replace('T', ' ', $trip['from_date']) }}">
                            <input type="hidden" name="trips[{{ $tripIndex }}][to_date]" value="{{ str_replace('T', ' ', $trip['to_date']) }}">
                            <input type="hidden" name="trips[{{ $tripIndex }}][from_place]" value="{{ $trip['from_place'] }}">
                            <input type="hidden" name="trips[{{ $tripIndex }}][to_place]" value="{{ $trip['to_place'] }}">
                        @endforeach
                        <div class="lw-grid-2">
                            <div class="lw-field">
                                <label for="services-editor-products">Products</label>
                                <input type="search" class="lw-select-search" data-filter-select="services-editor-products" placeholder="Search products">
                                @php $selectedWorkspaceProductId = old('product_ids.0', $workspaceProductIds[0] ?? null); @endphp
                                <select id="services-editor-products" name="product_ids[]" required>@foreach($workspaceProducts as $product)<option value="{{ $product->id }}" {{ (string) $product->id === (string) $selectedWorkspaceProductId ? 'selected' : '' }}>{{ $product->product }}</option>@endforeach</select>
                            </div>
                            <div class="lw-field">
                                <label for="services-editor-services">Services</label>
                                <input type="search" class="lw-select-search" data-filter-select="services-editor-services" placeholder="Search services">
                                @php $selectedWorkspaceServiceId = old('service_ids.0', $workspaceServiceIds[0] ?? null); @endphp
                                <select id="services-editor-services" name="service_ids[]" {{ $selectedWorkspaceProductId ? '' : 'disabled' }}><option value="">Select a service</option>@foreach($workspaceServices as $service)<option value="{{ $service->id }}" {{ (string) $service->id === (string) $selectedWorkspaceServiceId ? 'selected' : '' }}>{{ $service->service }}</option>@endforeach</select>
                            </div>
                        </div>
                        <div class="lw-field"><label for="services-editor-requirement">Requirement / call note</label><textarea id="services-editor-requirement" name="requirement_description" rows="3">{{ $lead->description }}</textarea></div>
                        <div class="lw-edit-actions">
                            <button type="submit" class="lw-btn lw-btn--primary">Save Services</button>
                            <button type="button" class="lw-btn" data-close-workspace-editor="services-details-editor">Cancel</button>
                        </div>
                        @if (old('workspace_section') === 'services-details-editor' || session('workspace_section') === 'services-details-editor')
                            <div class="lw-save-feedback {{ $errors->any() ? 'lw-save-feedback--error' : 'lw-save-feedback--success' }}" role="status" aria-live="polite">
                                {{ $errors->any() ? $errors->first() : session('success') }}
                            </div>
                        @endif
                    </form>
                </div>
            </div>
        @endunless
      <div class="lead-workspace-history">
    <div class="lw-card lw-section lead-workspace-history-summary">
        <div class="lw-section-head justify-between">
            <h2>Follow-up History</h2>
            <button type="button" class="lw-btn lw-btn--small" id="lead-history-toggle">Show More</button>
        </div>
        <div class="lw-section-body lw-history lw-history-scroll" id="lead-history-list">
            <div class="lw-history-timeline">
                @forelse($followups as $followup)
                    
                <article class="lw-history-item {{ $loop->iteration > 3 ? 'lw-history-item--extra' : '' }}">
                    <strong>
                        {{ trim(strip_tags((string) $followup->followup_note)) ?: 'Follow-up recorded' }}
                    </strong>

                  @php
                    $isFullPayment = (int) $followup->status
                        === \App\Models\LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED;

                    $isPartialPayment = (int) $followup->status
                        === \App\Models\LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED;
                @endphp

                @if($isFullPayment || $isPartialPayment)
                    <span class="lw-pill lw-history-payment-status {{ $isFullPayment ? 'lw-pill--green' : 'lw-pill--amber' }}">
                        {{ $followup->statusLabel() }}
                    </span>
                @endif
                     {{-- Existing payment approval/rejection records --}}
                        @php $reversalsAvailable ??= \App\Support\PaymentReversalPresenter::available(); @endphp
                        @php $canViewAuditAccounts ??= \App\Support\LeadDetailAccess::canViewAccountsActivity(auth()->user()); @endphp
                        @foreach(($followup->relationLoaded('paymentAuditHistory') ? $followup->paymentAuditHistory : ($followup->paymentAuditTrail ?? collect())) as $audit)
                            @php $auditReversal = \App\Support\PaymentReversalPresenter::details($audit, $reversalsAvailable); @endphp
                            <div class="lw-history-meta {{ $auditReversal['reversed'] ? 'is-reversed' : '' }}" @if($auditReversal['reversed']) data-reversed="1" style="opacity:.7" @endif>
                                @php
                                    $paymentReviewLabel = trim((string) $audit->statusLabel());
                                    $paymentReviewStatus = strtolower($paymentReviewLabel);

                                    $paymentReviewColor = match ($paymentReviewStatus) {
                                        'approved' => 'lw-pill--green',
                                        'rejected' => 'lw-pill--red',
                                        'pending', 'under review' => 'lw-pill--amber',
                                        default => 'lw-pill--blue',
                                    };
                                @endphp

                                <span>Payment Review:</span>
                                <span class="lw-pill lw-history-review-status {{ $paymentReviewColor }}">
                                    {{ $paymentReviewLabel }}
                                </span>
                                @if($auditReversal['reversed'])
                                    <span class="lw-pill {{ $auditReversal['deleted'] ? 'lw-pill--red' : 'lw-pill--amber' }}">{{ $auditReversal['deleted'] ? 'Deleted' : 'Reversed' }}</span>
                                    @if($canViewAuditAccounts)
                                        <span><s>&#8377;{{ number_format((float) $audit->paid_amount, 2) }}</s>
                                            {{ optional($audit->paid_date)->format('d M Y') }}{{ $audit->payment_reference ? ' · ref ' . $audit->payment_reference : '' }}
                                            · {{ $auditReversal['deleted'] ? 'deleted' : 'reversed' }} {{ optional($auditReversal['reversed_at'])->format('d M Y, H:i') }}
                                            {{ $auditReversal['reversed_by_name'] ? 'by ' . $auditReversal['reversed_by_name'] : '' }}{{ $auditReversal['reversed_by_role'] ? ' (' . $auditReversal['reversed_by_role'] . ')' : '' }}
                                            · Reason: {{ $auditReversal['reversal_reason'] }}</span>
                                    @endif
                                @endif
                            </div>
                        @endforeach

                    @if($followup->customer_not_picked_up)
                        <span class="lw-pill lw-pill--amber">No Answer</span>
                    @endif

                    <div class="lw-history-meta">
                        <span>
                            Recorded:
                            {{ optional($followup->created_at)->format('d M Y, H:i') ?? 'Not Set' }}
                        </span>
                        <span>
                            · {{ optional($followup->followedBy)->name ?? 'System' }}
                        </span>
                    </div>

                    <div class="lw-history-meta lw-history-next-date">
                    <i class="ri-calendar-event-line" aria-hidden="true"></i>
                    <span>Next Follow-up:</span>

                    <strong>
                        @if($followup->next_followup_date)
                            {{ \Illuminate\Support\Carbon::parse($followup->next_followup_date)->format('d M Y, h:i A') }}
                        @else
                            Not Set
                        @endif
                    </strong>
                </div>
                </article>
                @empty
                    <p class="text-sm text-gray-500 mb-0">No follow-up history found.</p>
                @endforelse
            </div>
        </div>
    </div>
    {{-- The duplicate legacy timeline is visually hidden by the workspace design.
         Keep its markup inert so it cannot repeat the expensive history rendering on every save. --}}
    @verbatim
    <details class="lead-workspace-history-legacy">
        <summary>View detailed follow-up history</summary>

    <div class="box custom-box lw-card lw-section">

        {{-- =========================================================
             ONE HEADER ONLY
             ========================================================= --}}
        <div class="box-header lw-section-head justify-between">

            <div class="box-title">
                Follow-up History
            </div>
        </div>


        <div class="box-body">

            {{-- =========================================================
                 CHAT ACCESS
                 ========================================================= --}}
            {{--
            |--------------------------------------------------------------------------
            | IMPORTANT
            |--------------------------------------------------------------------------
            |
            | If Chat is available:
            |
            |   Follow-up History = 50%
            |   Chat              = 50%
            |
            | If Chat is NOT available:
            |
            |   Follow-up History = 100%
            |
            | The History code exists only ONCE below.
            |
            --}}

            <div class="lw-history lw-history-scroll" id="lead-history-legacy-list">


                {{-- =====================================================
                     LEFT — EXISTING FOLLOW-UP HISTORY
                     ===================================================== --}}
                <div class="w-full">

                    <div class="tab-content">

                        <div
                            id="mon-1"
                            role="tabpanel"
                            aria-labelledby="mon-1"
                        >

                            <ul class="list-unstyled mb-0 upcoming-events-list lw-history-timeline">

                                @forelse($followups as $followup)

                                    <li class="lw-history-item {{ $loop->iteration > 3 ? 'lw-history-item--extra' : '' }}">

                                        @php

                                            /*
                                            |--------------------------------------------------------------------------
                                            | Latest Payment Audit
                                            |--------------------------------------------------------------------------
                                            */

                                            $latestAudit = null;


                                            if (
                                                isset($followup->paymentAuditTrail)
                                                &&
                                                $followup->paymentAuditTrail
                                                    instanceof \Illuminate\Support\Collection
                                            ) {

                                                $latestAudit =
                                                    $followup
                                                        ->paymentAuditTrail
                                                        ->sortByDesc('created_at')
                                                        ->first();

                                            } else {

                                                try {

                                                    $latestAudit =
                                                        $followup
                                                            ->paymentAuditTrail()
                                                            ->latest()
                                                            ->first();

                                                } catch (\Throwable $e) {

                                                    $latestAudit = null;
                                                }
                                            }


                                            /*
                                            |--------------------------------------------------------------------------
                                            | Check Rejected Audit
                                            |--------------------------------------------------------------------------
                                            */

                                            $hasRejectedAudit = false;


                                            if (
                                                isset($followup->paymentAuditTrail)
                                                &&
                                                $followup->paymentAuditTrail
                                                    instanceof \Illuminate\Support\Collection
                                            ) {

                                                $hasRejectedAudit =
                                                    $followup
                                                        ->paymentAuditTrail
                                                        ->contains(
                                                            function ($a) {

                                                                return isset(
                                                                    $a->payment_status
                                                                )
                                                                &&
                                                                $a->payment_status == 2;
                                                            }
                                                        );

                                            } else {

                                                try {

                                                    $hasRejectedAudit =
                                                        (bool)
                                                        $followup
                                                            ->paymentAuditTrail()
                                                            ->where(
                                                                'payment_status',
                                                                2
                                                            )
                                                            ->exists();

                                                } catch (\Throwable $e) {

                                                    $hasRejectedAudit = false;
                                                }
                                            }


                                            /*
                                            |--------------------------------------------------------------------------
                                            | Payment Audit Lock
                                            |--------------------------------------------------------------------------
                                            */

                                            $isLockedByAudit =
                                                (
                                                    $latestAudit
                                                    &&
                                                    in_array(
                                                        $latestAudit->payment_status,
                                                        [1, 2]
                                                    )
                                                )
                                                ||
                                                $hasRejectedAudit;

                                        @endphp


                                        <div class="grid grid-cols-12 gap-3">


                                            {{-- =============================
                                                 NOTE + CREATED DATE
                                                 ============================= --}}
                                            <div class="xl:col-span-12 col-span-12">

                                                <div
                                                    class="
                                                        md:flex
                                                        block
                                                        items-start
                                                        justify-between
                                                    "
                                                >

                                                    <p class="mb-0 text-[.875rem]">

                                                        Note :
                                                        {{ $followup->followup_note }}


                                                        @if ($followup->customer_not_picked_up)

                                                            <span
                                                                class="
                                                                    badge
                                                                    bg-warning/10
                                                                    text-warning
                                                                    ms-2
                                                                "
                                                            >
                                                                No Answer
                                                            </span>

                                                        @endif

                                                    </p>


                                                    <div>

                                                        <span
                                                            class="
                                                                text-[#8c9097]
                                                                dark:text-white/50
                                                            "
                                                        >

                                                            <i
                                                                class="
                                                                    ri-time-line
                                                                    align-middle
                                                                    me-1
                                                                    inline-block
                                                                "
                                                            ></i>

                                                            Created At:
                                                            {{
                                                                $followup
                                                                    ->created_at
                                                                    ->format(
                                                                        'Y-m-d H:i:s'
                                                                    )
                                                            }}


                                                            @if (
                                                                $followup->file
                                                                &&
                                                                $followup
                                                                    ->updated_at
                                                                    ->gt(
                                                                        $followup->created_at
                                                                    )
                                                            )

                                                                <br>

                                                                <i
                                                                    class="
                                                                        ri-time-line
                                                                        align-middle
                                                                        me-1
                                                                        inline-block
                                                                    "
                                                                ></i>

                                                                Updated At:

                                                                {{
                                                                    $followup
                                                                        ->updated_at
                                                                        ->format(
                                                                            'Y-m-d H:i:s'
                                                                        )
                                                                }}

                                                            @endif

                                                        </span>

                                                    </div>

                                                </div>

                                            </div>


                                            {{-- =============================
                                                 CREATED BY
                                                 ============================= --}}
                                            <div class="xl:col-span-12 col-span-12">

                                                <p
                                                    class="
                                                        mb-0
                                                        text-[#8c9097]
                                                        dark:text-white/50
                                                    "
                                                >

                                                    Created By:

                                                    {{
                                                        $followup
                                                            ->followedBy
                                                            ->name
                                                        ??
                                                        'System'
                                                    }}

                                                </p>

                                            </div>


                                            {{-- =============================
                                                 RECEIPT / FILE
                                                 ============================= --}}
                                            @if ($followup->file)

                                                <div class="xl:col-span-12 col-span-12">

                                                    <div class="grid grid-cols-12 gap-3">

                                                        <div class="xl:col-span-2 col-span-12">

                                                            <a
                                                                href="{{
                                                                    route(
                                                                        'admin.followups.file',
                                                                        [
                                                                            'filename' =>
                                                                                basename(
                                                                                    $followup->file
                                                                                )
                                                                        ]
                                                                    )
                                                                }}"
                                                                target="_blank"
                                                                class="me-2 text-primary"
                                                            >

                                                                <i class="ri-image-line"></i>

                                                                View Image

                                                            </a>

                                                        </div>


                                                        @php

                                                            /*
                                                            |--------------------------------------------------------------------------
                                                            | Re-check audit lock for image
                                                            |--------------------------------------------------------------------------
                                                            */

                                                            $latestAudit = null;


                                                            if (
                                                                isset(
                                                                    $followup
                                                                        ->paymentAuditTrail
                                                                )
                                                                &&
                                                                $followup
                                                                    ->paymentAuditTrail
                                                                    instanceof
                                                                    \Illuminate\Support\Collection
                                                            ) {

                                                                $latestAudit =
                                                                    $followup
                                                                        ->paymentAuditTrail
                                                                        ->sortByDesc(
                                                                            'created_at'
                                                                        )
                                                                        ->first();

                                                            } else {

                                                                $latestAudit =
                                                                    $followup
                                                                        ->paymentAuditTrail()
                                                                        ->latest()
                                                                        ->first();
                                                            }


                                                            $hasRejectedAudit = false;


                                                            if (
                                                                isset(
                                                                    $followup
                                                                        ->paymentAuditTrail
                                                                )
                                                                &&
                                                                $followup
                                                                    ->paymentAuditTrail
                                                                    instanceof
                                                                    \Illuminate\Support\Collection
                                                            ) {

                                                                $hasRejectedAudit =
                                                                    $followup
                                                                        ->paymentAuditTrail
                                                                        ->contains(
                                                                            function ($a) {

                                                                                return isset(
                                                                                    $a->payment_status
                                                                                )
                                                                                &&
                                                                                $a->payment_status == 2;
                                                                            }
                                                                        );

                                                            } else {

                                                                try {

                                                                    $hasRejectedAudit =
                                                                        (bool)
                                                                        $followup
                                                                            ->paymentAuditTrail()
                                                                            ->where(
                                                                                'payment_status',
                                                                                2
                                                                            )
                                                                            ->exists();

                                                                } catch (\Throwable $e) {

                                                                    $hasRejectedAudit = false;
                                                                }
                                                            }


                                                            $isLockedByAudit =
                                                                (
                                                                    $latestAudit
                                                                    &&
                                                                    in_array(
                                                                        $latestAudit
                                                                            ->payment_status,
                                                                        [1, 2]
                                                                    )
                                                                )
                                                                ||
                                                                $hasRejectedAudit;

                                                        @endphp


                                                        {{-- Edit Image --}}
                                                        @if (
                                                            !$isLockedByAudit
                                                            &&
                                                            !in_array(
                                                                $followup->status,
                                                                [8, 9]
                                                            )
                                                        )

                                                            <div class="xl:col-span-2 col-span-12">

                                                                <button
                                                                    type="button"
                                                                    class="
                                                                        text-sm
                                                                        text-warning
                                                                        edit-image-btn
                                                                    "
                                                                    data-followup-id="{{ $followup->id }}"
                                                                    data-current-image="{{ $followup->file }}"
                                                                >

                                                                    <i class="ri-edit-line"></i>

                                                                    Edit Image

                                                                </button>

                                                            </div>

                                                        @else

                                                            <div class="xl:col-span-4 col-span-12">

                                                                <span class="text-sm text-muted">

                                                                    <i class="ri-lock-2-line"></i>

                                                                    Image locked after
                                                                    approval/rejection

                                                                </span>

                                                            </div>

                                                        @endif


                                                        {{-- T-064: the "Delete Followup" button was removed. Its endpoint
                                                             (admin.followups.destroy) always returns 409 for every role;
                                                             a wrong approved payment is corrected with Void Payment on Payment Review. --}}

                                                    </div>

                                                </div>

                                            @endif


                                            {{-- =============================
                                                 PAYMENT VALUES
                                                 ============================= --}}
                                            @if (
                                                $followup->total_amount
                                                ||
                                                $followup->received_amount
                                                ||
                                                $followup->service_amount
                                                ||
                                                $followup->discount_amount
                                            )

                                                <div class="xl:col-span-12 col-span-12">

                                                    <div class="grid grid-cols-12 gap-3">


                                                        @if ($followup->service_amount)

                                                            <div
                                                                class="
                                                                    xxl:col-span-3
                                                                    xl:col-span-3
                                                                    col-span-12
                                                                "
                                                            >

                                                                <span class="text-info">

                                                                    Service Amount:

                                                                    ₹{{
                                                                        number_format(
                                                                            $followup->service_amount,
                                                                            2
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif


                                                        @if ($followup->discount_amount)

                                                            <div
                                                                class="
                                                                    xxl:col-span-3
                                                                    xl:col-span-3
                                                                    col-span-12
                                                                "
                                                            >

                                                                <span class="text-success">

                                                                    Discount:

                                                                    ₹{{
                                                                        number_format(
                                                                            $followup->discount_amount,
                                                                            2
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif


                                                        @if ($followup->total_amount)

                                                            <div
                                                                class="
                                                                    xxl:col-span-3
                                                                    xl:col-span-3
                                                                    col-span-12
                                                                "
                                                            >

                                                                <span class="text-primary">

                                                                    Total Amount:

                                                                    ₹{{
                                                                        number_format(
                                                                            $followup->total_amount,
                                                                            2
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif


                                                        @php

                                                            /*
                                                             * New status-only followups
                                                             * may store received_amount as 0.
                                                             */

                                                            $displayReceivedAmount =
                                                                (float)
                                                                (
                                                                    $followup
                                                                        ->received_amount
                                                                    ??
                                                                    0
                                                                );


                                                            if (
                                                                $loop->first
                                                                &&
                                                                $displayReceivedAmount <= 0
                                                                &&
                                                                (float)
                                                                (
                                                                    $approvedPaidSum
                                                                    ??
                                                                    0
                                                                ) > 0
                                                            ) {

                                                                $displayReceivedAmount =
                                                                    (float)
                                                                    $approvedPaidSum;
                                                            }

                                                        @endphp


                                                        @if ($displayReceivedAmount > 0)

                                                            <div
                                                                class="
                                                                    xxl:col-span-3
                                                                    xl:col-span-3
                                                                    col-span-12
                                                                "
                                                            >

                                                                <span class="text-success">

                                                                    Received:

                                                                    ₹{{
                                                                        number_format(
                                                                            $displayReceivedAmount,
                                                                            2
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif


                                                        {{-- Pending only for latest Follow-up --}}
                                                        @if ($loop->first)

                                                            <div
                                                                class="
                                                                    xxl:col-span-3
                                                                    xl:col-span-3
                                                                    col-span-12
                                                                "
                                                            >

                                                                <span class="text-danger">

                                                                    Pending:

                                                                    ₹{{
                                                                        number_format(
                                                                            $pendingAmount,
                                                                            2
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif

                                                    </div>

                                                </div>


                                                {{-- =============================
                                                     SERVICE BREAKDOWN
                                                     ============================= --}}
                                                @if ($followup->service_details)

                                                    @php

                                                        $serviceDetails =
                                                            is_string(
                                                                $followup
                                                                    ->service_details
                                                            )

                                                            ? json_decode(
                                                                $followup
                                                                    ->service_details,
                                                                true
                                                            )

                                                            : $followup
                                                                ->service_details;

                                                    @endphp


                                                    @if (
                                                        is_array($serviceDetails)
                                                        &&
                                                        count($serviceDetails) > 0
                                                    )

                                                        <div class="xl:col-span-12 col-span-12">

                                                            <small class="text-muted d-block mb-1">

                                                                <i class="ri-list-check text-primary"></i>

                                                                Service Breakdown:

                                                            </small>


                                                            <div class="ms-3">

                                                                @foreach (
                                                                    $serviceDetails
                                                                    as
                                                                    $detail
                                                                )

                                                                    <small class="d-block text-[.8rem]">

                                                                        •
                                                                        {{
                                                                            $detail['name']
                                                                            ??
                                                                            'N/A'
                                                                        }}:

                                                                        ₹{{
                                                                            number_format(
                                                                                $detail[
                                                                                    'original_amount'
                                                                                ]
                                                                                ??
                                                                                0,
                                                                                2
                                                                            )
                                                                        }}


                                                                        @if (
                                                                            isset(
                                                                                $detail[
                                                                                    'discount_amount'
                                                                                ]
                                                                            )
                                                                            &&
                                                                            $detail[
                                                                                'discount_amount'
                                                                            ] > 0
                                                                        )

                                                                            <span class="text-success">

                                                                                -

                                                                                ₹{{
                                                                                    number_format(
                                                                                        $detail[
                                                                                            'discount_amount'
                                                                                        ],
                                                                                        2
                                                                                    )
                                                                                }}

                                                                            </span>

                                                                        @endif


                                                                        =

                                                                        <strong>

                                                                            ₹{{
                                                                                number_format(
                                                                                    (
                                                                                        $detail[
                                                                                            'original_amount'
                                                                                        ]
                                                                                        ??
                                                                                        0
                                                                                    )
                                                                                    -
                                                                                    (
                                                                                        $detail[
                                                                                            'discount_amount'
                                                                                        ]
                                                                                        ??
                                                                                        0
                                                                                    ),
                                                                                    2
                                                                                )
                                                                            }}

                                                                        </strong>

                                                                    </small>

                                                                @endforeach

                                                            </div>

                                                        </div>

                                                    @endif

                                                @endif

                                            @endif


                                            {{-- =============================
                                                 PAYMENT METHOD / DATE
                                                 ============================= --}}
                                            @if (
                                                $followup->payment_method
                                                ||
                                                $followup->paid_date
                                            )

                                                <div class="xl:col-span-12 col-span-12">

                                                    <div class="grid grid-cols-12 gap-3">

                                                        @if ($followup->payment_method)

                                                            <div class="xl:col-span-3 col-span-12">

                                                                <span class="text-info">

                                                                    Payment Method:

                                                                    {{
                                                                        ucfirst(
                                                                            $followup
                                                                                ->payment_method
                                                                        )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif


                                                        @if ($followup->paid_date)

                                                            <div class="xl:col-span-3 col-span-12">

                                                                <span class="text-warning">

                                                                    Paid Date:

                                                                    {{
                                                                        $followup
                                                                            ->paid_date
                                                                            ->format(
                                                                                'd-m-Y'
                                                                            )
                                                                    }}

                                                                </span>

                                                            </div>

                                                        @endif

                                                    </div>

                                                </div>

                                            @endif


                                            {{-- =============================
                                                 FOLLOW-UP STATUS
                                                 ============================= --}}
                                            <div class="xl:col-span-12 col-span-12">

                                                <span
                                                    class="
                                                        badge
                                                        bg-primary/10
                                                        text-primary
                                                    "
                                                >

                                                    Status:


                                                    @if ($followup->status === 0)

                                                        Initiated

                                                    @elseif($followup->status === 1)

                                                        Active

                                                    @elseif($followup->status === 2)

                                                        Cancelled

                                                    @elseif($followup->status === 3)

                                                        {{ \App\Models\LeadFollowup::statusLabels()[\App\Models\LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED] }}

                                                    @elseif($followup->status === 4)

                                                        {{ \App\Models\LeadFollowup::statusLabels()[\App\Models\LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED] }}

                                                    @elseif($followup->status === 5)

                                                        {{ \App\Models\LeadFollowup::statusLabels()[\App\Models\LeadFollowup::STATUS_RIDE_COMPLETED] }}

                                                    @elseif($followup->status === 6)

                                                        Pending

                                                    @elseif($followup->status === 7)

                                                        Rescheduled

                                                    @elseif($followup->status === 8)

                                                        Approved

                                                    @elseif($followup->status === 9)

                                                        Rejected

                                                    @else

                                                        N/A

                                                    @endif

                                                </span>

                                            </div>

                                        </div>


                                        {{-- =================================================
                                             EDIT IMAGE MODAL
                                             ================================================= --}}
                                        @if (
                                            !$isLockedByAudit
                                            &&
                                            !in_array(
                                                $followup->status,
                                                [8, 9]
                                            )
                                        )

                                            <div
                                                id="edit-image-form-{{ $followup->id }}"
                                                class="
                                                    hidden
                                                    fixed
                                                    inset-0
                                                    z-50
                                                    flex
                                                    items-center
                                                    justify-center
                                                    bg-black
                                                    bg-opacity-40
                                                "
                                            >

                                                <div
                                                    class="
                                                        bg-white
                                                        dark:bg-black/90
                                                        rounded-lg
                                                        shadow-lg
                                                        p-6
                                                        w-full
                                                        max-w-md
                                                        relative
                                                    "
                                                >

                                                    <button
                                                        type="button"
                                                        class="
                                                            absolute
                                                            top-2
                                                            right-2
                                                            text-gray-400
                                                            hover:text-gray-700
                                                            dark:text-white/50
                                                            dark:hover:text-white/80
                                                            cancel-edit-image
                                                        "
                                                        data-followup-id="{{ $followup->id }}"
                                                        title="Close"
                                                    >

                                                        <i class="bi bi-x-lg text-xl"></i>

                                                    </button>


                                                    <h4
                                                        class="
                                                            text-lg
                                                            font-semibold
                                                            mb-4
                                                            text-center
                                                            text-theme
                                                        "
                                                    >
                                                        Edit Payment Image
                                                    </h4>


                                                    @if ($followup->file)

                                                        <div class="mb-4 text-center">

                                                            <img
                                                                src="{{
                                                                    route(
                                                                        'admin.followups.file',
                                                                        [
                                                                            'filename' =>
                                                                                basename(
                                                                                    $followup->file
                                                                                )
                                                                        ]
                                                                    )
                                                                }}"
                                                                alt="Current Image"
                                                                class="
                                                                    h-24
                                                                    w-auto
                                                                    rounded
                                                                    border
                                                                    mx-auto
                                                                    shadow
                                                                "
                                                            >

                                                            <div class="text-xs text-gray-500 mt-1">
                                                                Current Image
                                                            </div>

                                                        </div>

                                                    @endif


                                                    <form
                                                        class="update-image-form"
                                                        method="POST"
                                                        action="{{
                                                            route(
                                                                'admin.followups.update-image',
                                                                $followup->id
                                                            )
                                                        }}"
                                                        enctype="multipart/form-data"
                                                    >

                                                        @csrf
                                                        @method('PUT')


                                                        <div class="mb-4">

                                                            <label
                                                                class="
                                                                    block
                                                                    text-sm
                                                                    font-medium
                                                                    mb-2
                                                                    text-gray-700
                                                                    dark:text-white
                                                                "
                                                            >
                                                                Choose new image
                                                            </label>


                                                            <input
                                                                type="file"
                                                                name="image"
                                                                class="
                                                                    block
                                                                    w-full
                                                                    border
                                                                    border-gray-300
                                                                    focus:shadow-sm
                                                                    rounded
                                                                    text-sm
                                                                    file:border-0
                                                                    file:bg-gray-200
                                                                    file:py-2
                                                                    file:px-4
                                                                    dark:file:bg-black/20
                                                                    dark:file:text-white/50
                                                                "
                                                                required
                                                            >


                                                            <small class="form-text text-muted">

                                                                Allowed formats:
                                                                JPG, PNG, PDF.
                                                                Max size: 2MB

                                                            </small>

                                                        </div>


                                                        <div class="flex justify-end gap-4 mt-2">

                                                            <button
                                                                type="submit"
                                                                class="
                                                                    ti-btn
                                                                    ti-btn-primary-full
                                                                    ti-custom-validate-btn
                                                                "
                                                            >
                                                                Update
                                                            </button>


                                                            <button
                                                                type="button"
                                                                class="
                                                                    ti-btn
                                                                    ti-btn-secondary-full
                                                                    ti-custom-validate-btn
                                                                    cancel-edit-image
                                                                "
                                                                data-followup-id="{{ $followup->id }}"
                                                            >
                                                                Cancel
                                                            </button>

                                                        </div>

                                                    </form>

                                                </div>

                                            </div>

                                        @endif

                                    </li>


                                @empty

                                    <li class="lw-history-item">

                                        <div class="text-center text-gray-500 py-4">

                                            No follow-up history found

                                        </div>

                                    </li>

                                @endforelse

                            </ul>

                        </div>

                    </div>

                </div>

            </div>

        </div>

    </div>
    </details>
    @endverbatim
    </div>

</div>
    </div>


    <!-- Delete Followup Modal (moved here from shared partial) -->
    <div id="delete-followup-modal" class="hs-overlay hidden ti-modal">
        <div class="hs-overlay-open:mt-7 ti-modal-box mt-0 ease-out min-h-[calc(100%-3.5rem)] flex items-center">
            <div class="ti-modal-content w-full max-w-md mx-auto">
                <div class="ti-modal-body p-6 text-center">
                    <div class="mb-4">
                        <div class="w-16 h-16 mx-auto mb-4 bg-yellow-100 rounded-full flex items-center justify-center">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-8 h-8 text-yellow-600" fill="none"
                                viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 9v2m0 4h.01M6.938 20h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z" />
                            </svg>
                        </div>
                    </div>
                    <h3 class="text-lg font-semibold text-gray-800 mb-2">Confirm Delete</h3>
                    <p class="text-gray-600 mb-1">Are you sure you want to delete this followup (payment entry)? This will
                        remove the followup and create an audit record.</p>
                    <div class="text-start mt-3">
                        <label class="form-label">Reason (optional)</label>
                        <textarea id="delete-followup-reason" name="deletion_reason" class="form-control" rows="3"
                            placeholder="Mistaken upload / wrong lead etc (optional)"></textarea>
                    </div>
                </div>
                <div class="ti-modal-footer justify-center space-x-3">
                    <button type="button" class="ti-btn bg-gray-500 text-white"
                        onclick="closeDeleteFollowupModal()">Cancel</button>
                    <button type="button" class="ti-btn bg-danger text-white"
                        id="confirm-delete-followup-btn">Delete</button>
                </div>
            </div>
        </div>
    </div>


{{-- ==========================================================
     BOOKING EMAIL PREVIEW MODAL
     ========================================================== --}}
<div
    id="booking-email-preview-modal"
    class="hidden fixed inset-0 z-[9999] bg-black/50 overflow-y-auto"
>

    <div
        class="min-h-full flex items-center justify-center px-4 py-8"
    >

        <div
            class="bg-white
                   dark:bg-bodybg
                   rounded-lg
                   shadow-xl
                   max-h-[90vh]
               overflow-y-auto"
               style="border: 1px solid #dcdbdbe8;
                margin-top: 20px;
                margin-bottom: 20px;   
                width: 60vw;"
        >

            {{-- ==================================================
                 HEADER
                 ================================================== --}}
            <div
                class="sticky top-0 z-20
                       bg-white dark:bg-bodybg
                       p-5
                       border-b dark:border-white/10
                       flex justify-between items-center"
            >

                <div>

                    <h4 class="font-semibold text-lg">
                        Booking Email Preview
                    </h4>

                    <p class="text-xs text-gray-500 mt-1">
                        Review the complete email.
                        Only the Payment Breakdown can be edited.
                    </p>

                </div>


                <button
                    type="button"
                    id="close-booking-email-preview-modal"
                    class="text-xl"
                >
                    <i class="ri-close-line"></i>
                </button>

            </div>


            <div class="p-6">

                {{-- ==================================================
                     EMAIL META
                     ================================================== --}}
                <div
                    class="grid grid-cols-12 gap-4 mb-5"
                >

                    <div
                        class="md:col-span-6 col-span-12"
                    >

                        <label class="ti-form-label">
                            To
                        </label>

                        <input
                            type="text"
                            id="booking-email-preview-to"
                            class="ti-form-input"
                            readonly
                        >

                    </div>


                    <div
                        class="md:col-span-6 col-span-12"
                    >

                        <label class="ti-form-label">
                            Subject
                        </label>

                        <input
                            type="text"
                            id="booking-email-preview-subject"
                            class="ti-form-input"
                            readonly
                        >

                    </div>

                </div>


                {{-- ==================================================
                     EMAIL BEFORE PAYMENT
                     ================================================== --}}
                <div
                    id="booking-email-before-payment"
                    class="whitespace-pre-wrap
                           text-sm
                           leading-6
                           p-4
                           border
                           rounded
                           dark:border-white/10
                           bg-gray-50
                           dark:bg-black/20"
                ></div>

{{-- BOOKING EMAIL RIDE TIME + DURATION CONTROL (this email only, never saved) --}}
<div
    class="my-5 p-4 border rounded-lg
           dark:border-white/10"
>
    <div class="grid grid-cols-12 gap-4">

        {{-- Ride Time --}}
        <div class="md:col-span-6 col-span-12">

            <div class="flex items-center justify-between gap-2 mb-1">
                <label
                    for="booking-email-time"
                    class="font-semibold"
                >
                    Ride Time
                </label>

                <span class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        id="booking-email-time-tba"
                        class="form-check-input"
                    >

                    <label
                        for="booking-email-time-tba"
                        class="form-check-label cursor-pointer"
                    >
                        To Be Announced
                    </label>
                </span>
            </div>

            <input
                type="time"
                id="booking-email-time"
                class="form-control"
            >

            <div
                id="booking-voucher-time"
                class="text-xs text-gray-500 mt-1"
            >
                Voucher Time: -
            </div>

            <div
                id="booking-time-note"
                class="text-xs text-warning mt-1"
            ></div>
        </div>

        {{-- Duration --}}
        <div class="md:col-span-6 col-span-12">

            <div class="flex items-center justify-between gap-2 mb-1">
                <label
                    for="booking-email-duration"
                    class="font-semibold"
                >
                    Duration
                </label>

                <span class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        id="booking-email-duration-tba"
                        class="form-check-input"
                    >

                    <label
                        for="booking-email-duration-tba"
                        class="form-check-label cursor-pointer"
                    >
                        To Be Announced
                    </label>
                </span>
            </div>

            <input
                type="text"
                id="booking-email-duration"
                class="form-control"
                maxlength="50"
                placeholder="e.g. 30 Minutes"
            >

            <div
                id="booking-duration-source"
                class="text-xs text-gray-500 mt-1"
            >
                Duration: -
            </div>
        </div>

    </div>

    <div class="text-xs text-gray-500 mt-3">
        These two values only change this email. They are not saved to the lead or voucher.
    </div>
</div>
                {{-- ==================================================
                     EDITABLE PAYMENT BREAKDOWN
                     ================================================== --}}
                <div
                    class="my-5
                           p-5
                           border-2
                           border-primary/30
                           rounded-lg
                           bg-primary/5"
                >

                    <div class="mb-5">

                        <h5 class="font-semibold">
                            PAYMENT BREAKDOWN
                        </h5>

                        <p class="text-xs text-gray-500 mt-1">
                            These payment values are used only for this
                            email and are not saved in CRM.
                        </p>

                    </div>


                    {{-- ==============================================
                         TOTAL SERVICE COST
                         EDITABLE
                         ============================================== --}}
                    <div class="mb-5">

                        <label
                            for="booking-total-service-cost"
                            class="ti-form-label"
                        >
                            Total Service Cost
                        </label>

                        <input
                            type="text"
                            id="booking-total-service-cost"
                            class="ti-form-input"
                            placeholder="Enter total service cost"
                            autocomplete="off"
                        >

                        <small class="text-gray-500">
                            Prefilled from CRM/service price.
                            You may edit it before sending.
                        </small>

                    </div>


                    {{-- ==============================================
                         PAYMENT MODE
                         ============================================== --}}
                    <div class="mb-5">

                        <label class="ti-form-label">
                            Payment Option
                        </label>


                        <div class="flex gap-3 flex-wrap">

                            <button
                                type="button"
                                id="booking-payment-due-option"
                                class="ti-btn ti-btn-primary-full"
                                style="width:auto !important;"
                            >
                                Payment Due
                            </button>


                            <button
                                type="button"
                                id="booking-installment-option"
                                class="ti-btn ti-btn-outline-primary"
                                style="width:auto !important;"
                            >
                                Installment
                            </button>

                        </div>

                    </div>


                    {{-- ==============================================
                         PAYMENT DUE
                         ============================================== --}}
                    <div
                        id="booking-payment-due-fields"
                    >

                        <label
                            for="booking-advance-amount"
                            class="ti-form-label"
                        >
                            Advance Payment Due Now
                        </label>

                        <input
                            type="text"
                            id="booking-advance-amount"
                            class="ti-form-input"
                            placeholder="Enter payment due amount"
                            autocomplete="off"
                        >

                        <small class="text-gray-500">
                            Prefilled with the full Total Service Cost.
                            You may edit it before sending.
                        </small>

                    </div>


                    {{-- ==============================================
                         INSTALLMENTS
                         ============================================== --}}
                    <div
                        id="booking-installment-fields"
                        class="hidden"
                    >

                        <div
                            class="flex
                                   justify-between
                                   items-center
                                   gap-3
                                   mb-3"
                        >

                            <div class="font-semibold">
                                Installment Schedule
                            </div>

                        </div>


                        <div
                            id="booking-installments-container"
                            class="space-y-3"
                        ></div>


                        <div
                            class="mt-4 flex justify-end"
                        >

                            <button
                                type="button"
                                id="add-booking-installment"
                                class="ti-btn
                                       ti-btn-sm
                                       ti-btn-primary-full"
                                style="width:auto !important;"
                            >
                                <i class="ri-add-line me-1"></i>
                                Add Installment
                            </button>

                        </div>

                    </div>

                </div>


                {{-- ==================================================
                     EMAIL AFTER PAYMENT
                     ================================================== --}}
                <div
                    id="booking-email-after-payment"
                    class="whitespace-pre-wrap
                           text-sm
                           leading-6
                           p-4
                           border
                           rounded
                           dark:border-white/10
                           bg-gray-50
                           dark:bg-black/20"
                ></div>


                {{-- ==================================================
                     ERROR
                     ================================================== --}}
                <div
                    id="booking-email-modal-error"
                    class="hidden
                           mt-4
                           p-3
                           rounded
                           bg-danger/10
                           text-danger"
                ></div>

            </div>


            {{-- ==================================================
                 FOOTER
                 ================================================== --}}
            <div
                class="sticky bottom-0 z-20
                       bg-white dark:bg-bodybg
                       border-t dark:border-white/10
                       p-4
                       flex justify-end gap-3"
            >

                <button
                    type="button"
                    id="cancel-booking-email-preview"
                    class="ti-btn ti-btn-secondary-full"
                    style="width:auto !important;"
                >
                    Cancel
                </button>


                <button
                    type="button"
                    id="confirm-send-booking-email"
                    class="ti-btn ti-btn-primary-full"
                    style="width:auto !important;"
                >
                    <i class="ri-mail-send-line me-1"></i>
                    Send Booking Email
                </button>

            </div>

        </div>

    </div>
</div>
@include('admin.partials.modals.success-error-modals')
@endsection
@push('scripts')
    <script>
        const lastFollowupTotalAmount = @json($savedExtraQuote['total_amount'] ?? $lastFollowupTotalAmount);
        const lastFollowupServiceAmount = @json($savedExtraQuote['service_amount'] ?? $lastFollowupServiceAmount);
        const lastFollowupDiscountAmount = @json($savedExtraQuote['discount_amount'] ?? $lastFollowupDiscountAmount);
        const lastFollowupServiceDetails = @json($savedExtraQuote['service_details'] ?? $lastFollowupServiceDetails ?? []);
        const statusSelect = document.getElementById('status');
        const serviceBreakdownContainer = document.getElementById('service_breakdown_container');
        const serviceBreakdownBody = document.getElementById('service_breakdown_body');
        const serviceAmountInput = document.getElementById('service_amount');
        const discountAmountInput = document.getElementById('discount_amount');
        const totalAmountInput = document.getElementById('total_amount');
        const serviceDetailsInput = document.getElementById('service_details');
        const pricingActionInput = document.getElementById('pricing_action');
        const pricingEditable = @json(!$operationsMode);

        let pricingValueEdited = false;
        let pricingSelectionTouched = false;
        let pricingSelectionBaseline = null;

        function pricingSelectionKey() {
            return JSON.stringify(
                ['services', 'extra_services'].map(id => {
                    const select = document.getElementById(id);

                    if (!select) {
                        return [];
                    }

                    return Array.from(
                        select.selectedOptions,
                        option => String(option.value)
                    ).sort();
                })
            );
        }

        function markPricingRevised() {
            if (pricingEditable) {
                pricingValueEdited = true;
            }
        }

        function markPricingSelectionTouched() {
            if (pricingEditable) {
                pricingSelectionTouched = true;
            }
        }
        const totalFinalAmountDisplay = document.getElementById('total_final_amount_display');
        const totalFinalAmountEdit = document.getElementById('total_final_amount_edit');
        const editTotalBtn = document.getElementById('edit_total_btn');
        const saveTotalBtn = document.getElementById('save_total_btn');
        const cancelTotalBtn = document.getElementById('cancel_total_btn');
        const receivedAmountField = document.getElementById('received_amount_field');
        const receivedAmountInput = document.getElementById('received_amount');
        const paymentMethodField = document.getElementById('payment_method_field');
        const paymentMethodInput = document.getElementById('payment_method');
        const paidDateField = document.getElementById('paid_date_field');
        const paidDateInput = document.getElementById('paid_date');
        const pendingAmountContainer = document.getElementById('pending_amount_container');
        const pendingAmountDisplay = document.getElementById('pending_amount_display');
        const pendingAmountValueHidden = document.getElementById('pending_amount_value');

        // Service and extra service pricing data
        const servicePrices = @json($servicePrices);
        const serviceFeePercents = @json($serviceFeePercents ?? []);
        const extraServicePrices = @json($extraServicePrices);
        const servicesData = Object.values(@json($services));
        const extraServicesData = Object.values(@json($allExtraServices));
        const serviceExtraServicesMap = @json($serviceExtraServicesMap ?? []);
        // Approved paid sum and pending amount (server-side computed)
        const approvedPaidSum = @json($approvedPaidSum ?? 0);
        const initialPendingAmount = @json($pendingAmount ?? 0);
        // ids recorded on last followup (if any)
        let lastFollowupServiceIds = @json($lastFollowupServiceIds ?? []);
        const persistedExtraSelection = @json($draftExtraSelection ?? $savedExtraQuote['extra_service_ids'] ?? null);
        let lastFollowupExtraServiceIds = @json($lastFollowupExtraServiceIds ?? []);

        // Debug: Log the loaded service details
        console.log('Loaded lastFollowupServiceDetails:', lastFollowupServiceDetails);

        // // Debug log
        // console.log('Follow-up initialization:', {
        //     lastFollowupTotalAmount: lastFollowupTotalAmount,
        //     lastFollowupServiceIds: lastFollowupServiceIds,
        //     lastFollowupExtraServiceIds: lastFollowupExtraServiceIds,
        //     servicePrices: servicePrices,
        //     extraServicePrices: extraServicePrices
        // });

        // Track previous service & extra-service selections for comparison
        let previousServiceSelections = [];
        let previousExtraSelections = [];
        // Flag to indicate first load
        let isInitialLoad = true;
        // Flag to indicate user manually edited the total (prevents auto-overwrite)
        let isManualTotalEdited = false;
        // Store service breakdown data
        let serviceBreakdownData = {};
        // Rows whose Final Amount the user typed explicitly. Other rows follow
        // their Original Amount until the user edits Final (auto-fill).
        const userEditedFinalKeys = new Set();
        let originalExtraServiceOptions = null;
        // Existing follow-ups can contain selected extras that were saved before the
        // workspace selector was introduced.  Keep those rows through the first
        // selector sync so the payment breakdown still reflects the stored booking.
        let isInitialExtraServiceSync = true;

        function getSelectedValues(selectElement) {
            if (!selectElement) {
                return [];
            }

            return Array.from(selectElement.selectedOptions).map(opt => opt.value).filter(Boolean);
        }

        function getMappedExtraServiceIds(selectedServiceIds) {
            const mappedIds = [];

            selectedServiceIds.forEach(serviceId => {
                (serviceExtraServicesMap[serviceId] || []).forEach(extraServiceId => {
                    const normalizedId = String(extraServiceId);
                    if (!mappedIds.includes(normalizedId)) {
                        mappedIds.push(normalizedId);
                    }
                });
            });

            return mappedIds;
        }

        function getStoredExtraServiceIds() {
            if (Array.isArray(persistedExtraSelection)) return persistedExtraSelection.map(String);
            const ids = Array.isArray(lastFollowupExtraServiceIds)
                ? lastFollowupExtraServiceIds.map(String)
                : [];

            (lastFollowupServiceDetails || []).forEach(detail => {
                if (detail && detail.type === 'extra_service' && detail.id !== undefined && detail.id !== null) {
                    const id = String(detail.id);
                    if (!ids.includes(id)) {
                        ids.push(id);
                    }
                }
            });

            return ids;
        }

        function normalizeFeePercent(value) {
            const parsed = parseFloat(value || 0);
            if (Number.isNaN(parsed)) {
                return 0;
            }

            return Math.min(100, Math.max(0, parsed));
        }

        function calculateFeeAmount(amount, feePercent) {
            const grossAmount = Math.max(0, parseFloat(amount || 0) || 0);
            return parseFloat(((grossAmount * normalizeFeePercent(feePercent)) / 100).toFixed(2));
        }

        function calculateAmountAfterFees(amount, feePercent) {
            const grossAmount = Math.max(0, parseFloat(amount || 0) || 0);
            return parseFloat(Math.max(0, grossAmount - calculateFeeAmount(grossAmount, feePercent)).toFixed(2));
        }

        function getServiceFeePercent(serviceId) {
            return normalizeFeePercent(serviceFeePercents[String(serviceId)] ?? serviceFeePercents[serviceId] ?? 0);
        }

        function getExtraServiceParentServiceId(extraServiceId, selectedServiceIds) {
            const normalizedExtraId = String(extraServiceId);
            return selectedServiceIds.find(serviceId => {
                return (serviceExtraServicesMap[serviceId] || []).map(String).includes(normalizedExtraId);
            }) || '';
        }

        function resolveStoredOrCurrentFeePercent(prevDetail, fallbackPercent) {
            if (prevDetail && prevDetail.fees_percent !== undefined && prevDetail.fees_percent !== null) {
                return normalizeFeePercent(prevDetail.fees_percent);
            }
            if (prevDetail && prevDetail.gst_percent !== undefined && prevDetail.gst_percent !== null) {
                return normalizeFeePercent(prevDetail.gst_percent);
            }

            return normalizeFeePercent(fallbackPercent);
        }

        function captureOriginalExtraServiceOptions(extraServicesSelect) {
            if (originalExtraServiceOptions || !extraServicesSelect) {
                return;
            }

            originalExtraServiceOptions = Array.from(extraServicesSelect.options).map(option => ({
                value: option.value,
                text: option.text,
                name: option.dataset.extraServiceName || option.text,
                amount: option.dataset.extraServiceAmount || '',
            }));
        }

        function syncExtraServicesForSelectedServices(preserveSelected = true) {
            const servicesSelect = document.getElementById('services');
            const extraServicesSelect = document.getElementById('extra_services');

            if (!servicesSelect || !extraServicesSelect) {
                return;
            }

            captureOriginalExtraServiceOptions(extraServicesSelect);

            const selectedServiceIds = getSelectedValues(servicesSelect);
            const mappedExtraServiceIds = getMappedExtraServiceIds(selectedServiceIds);
            const currentSelectedExtraIds = getSelectedValues(extraServicesSelect);
            const hasServiceFilter = selectedServiceIds.length > 0;
            const storedExtraIds = isInitialExtraServiceSync ? getStoredExtraServiceIds() : [];
            const allowedIds = hasServiceFilter
                ? Array.from(new Set([...mappedExtraServiceIds.map(String), ...storedExtraIds]))
                : [];
            const selectedIds = preserveSelected
                ? Array.from(new Set([...currentSelectedExtraIds, ...storedExtraIds]))
                    .filter(id => allowedIds.includes(id))
                : [];

            extraServicesSelect.innerHTML = '';
            originalExtraServiceOptions.forEach(optionData => {
                const value = String(optionData.value);
                if (!allowedIds.includes(value)) {
                    return;
                }

                const option = new Option(optionData.text, optionData.value, false, selectedIds.includes(value));
                option.dataset.extraServiceName = optionData.name;
                option.dataset.extraServiceAmount = optionData.amount;
                extraServicesSelect.appendChild(option);
            });

            if (typeof $ !== 'undefined' && $.fn.select2) {
                $('#extra_services').trigger('change.select2');
            }

            isInitialExtraServiceSync = false;
        }

        // NEW: Build service breakdown table
        function buildServiceBreakdownTable() {
            const servicesSelect = document.getElementById('services');
            const extraServicesSelect = document.getElementById('extra_services');

            if (!servicesSelect) return;
            const selectedServices = Array.from(servicesSelect.selectedOptions).map(opt => opt.value);
            const selectedExtraServices = Array.from(extraServicesSelect?.selectedOptions ?? []).map(opt => opt.value);

            // Store current breakdown data before clearing (to preserve discounts during rebuild)
            const previousBreakdownData = {
                ...serviceBreakdownData
            };

            // Clear existing breakdown
            serviceBreakdownBody.innerHTML = '';
            serviceBreakdownData = {};

            // Add regular services
            selectedServices.forEach(serviceId => {
                const service = servicesData.find(s => s.id == serviceId);
                if (service) {
                    const rawServicePrice = servicePrices[serviceId];

                    const originalAmount =
                        rawServicePrice === null ||
                        rawServicePrice === undefined ||
                        rawServicePrice === ''
                            ? null
                            : Number(rawServicePrice);

                    // Check if we have previous values for this service (original amount or discount)
                    let previousDiscount = 0;
                    let previousOriginal = null;
                    let previousFeePercent = getServiceFeePercent(serviceId);

                    const currentKey = `service_${serviceId}`;
                    if (previousBreakdownData[currentKey]) {
                        previousDiscount = parseFloat(previousBreakdownData[currentKey].discount_amount || 0);
                        previousFeePercent = resolveStoredOrCurrentFeePercent(previousBreakdownData[currentKey],
                            previousFeePercent);
                        // allow previousBreakdown to override original amount (for editable zero-amount cases)
                        if (previousBreakdownData[currentKey].original_amount !== undefined &&
                            previousBreakdownData[currentKey].original_amount !== null) {
                            previousOriginal = parseFloat(previousBreakdownData[currentKey].original_amount) || 0;
                        }
                    } else if (lastFollowupServiceDetails && lastFollowupServiceDetails.length > 0) {
                        const prevDetail = lastFollowupServiceDetails.find(d => d.id == serviceId && d.type ===
                            'service');
                        if (prevDetail) {
                            previousDiscount = parseFloat(prevDetail.discount_amount || 0);
                            previousFeePercent = resolveStoredOrCurrentFeePercent(prevDetail, previousFeePercent);
                            if (prevDetail.original_amount !== undefined && prevDetail.original_amount !== null) {
                                previousOriginal = parseFloat(prevDetail.original_amount) || 0;
                            }
                        }
                    }

                    const serviceOriginalAmount = previousOriginal !== null ? previousOriginal : originalAmount;
                    const serviceFinalAmount = serviceOriginalAmount === null
                    ? null
                    : Math.max(0, serviceOriginalAmount - previousDiscount);
                    serviceBreakdownData[`service_${serviceId}`] = {
                        id: serviceId,
                        type: 'service',
                        name: service.service,
                        original_amount: serviceOriginalAmount,
                        discount_amount: previousDiscount,
                        fees_percent: previousFeePercent,
                        fees_amount: calculateFeeAmount(serviceFinalAmount, previousFeePercent),
                        amount_after_fees: calculateAmountAfterFees(serviceFinalAmount, previousFeePercent),
                        final_amount: serviceFinalAmount
                    };
                }
            });

            // Add extra services
            selectedExtraServices.forEach(extraServiceId => {
                // The selected <option> is the source of truth.  Select2 can retain a
                // selected option while its in-memory catalogue has been refreshed, so
                // use its data attributes as a safe fallback rather than dropping the
                // extra-service payment row.
                const selectedOption = Array.from(extraServicesSelect.options).find(option =>
                    String(option.value) === String(extraServiceId)
                );
                const extraService = extraServicesData.find(es => String(es.id) === String(extraServiceId)) ||
                    (selectedOption ? {
                        id: selectedOption.value,
                        extra_service: selectedOption.dataset.extraServiceName || selectedOption.textContent.trim(),
                    } : null);
                if (extraService) {
                    const rawExtraPrice =
                    extraServicePrices[extraServiceId] ??
                    selectedOption?.dataset.extraServiceAmount ??
                    null;

                const originalAmount =
                    rawExtraPrice === null ||
                    rawExtraPrice === undefined ||
                    rawExtraPrice === ''
                        ? null
                        : Number(rawExtraPrice);

                    // Check if we have previous values for this extra service
                    let previousDiscount = 0;
                    let previousOriginal = null;
                    let parentServiceId = getExtraServiceParentServiceId(extraServiceId, selectedServices);
                    let previousFeePercent = parentServiceId ? getServiceFeePercent(parentServiceId) : 0;
                    const currentKey = `extra_${extraServiceId}`;
                    if (previousBreakdownData[currentKey]) {
                        previousDiscount = parseFloat(previousBreakdownData[currentKey].discount_amount || 0);
                        parentServiceId = previousBreakdownData[currentKey].parent_service_id || parentServiceId;
                        previousFeePercent = resolveStoredOrCurrentFeePercent(previousBreakdownData[currentKey],
                            parentServiceId ? getServiceFeePercent(parentServiceId) : previousFeePercent);
                        if (previousBreakdownData[currentKey].original_amount !== undefined &&
                            previousBreakdownData[currentKey].original_amount !== null) {
                            previousOriginal = parseFloat(previousBreakdownData[currentKey].original_amount) || 0;
                        }
                    } else if (lastFollowupServiceDetails && lastFollowupServiceDetails.length > 0) {
                        const prevDetail = lastFollowupServiceDetails.find(d => d.id == extraServiceId && d.type ===
                            'extra_service');
                        if (prevDetail) {
                            previousDiscount = parseFloat(prevDetail.discount_amount || 0);
                            parentServiceId = prevDetail.parent_service_id || parentServiceId;
                            previousFeePercent = resolveStoredOrCurrentFeePercent(prevDetail,
                                parentServiceId ? getServiceFeePercent(parentServiceId) : previousFeePercent);
                            if (prevDetail.original_amount !== undefined && prevDetail.original_amount !== null) {
                                previousOriginal = parseFloat(prevDetail.original_amount) || 0;
                            }
                        }
                    }

                    const extraOriginalAmount = previousOriginal !== null ? previousOriginal : originalAmount;
                    const extraFinalAmount = extraOriginalAmount === null
                    ? null
                    : Math.max(0, extraOriginalAmount - previousDiscount);
                    serviceBreakdownData[`extra_${extraServiceId}`] = {
                        id: extraServiceId,
                        type: 'extra_service',
                        parent_service_id: parentServiceId,
                        name: extraService.extra_service,
                        original_amount: extraOriginalAmount,
                        discount_amount: previousDiscount,
                        fees_percent: previousFeePercent,
                        fees_amount: calculateFeeAmount(extraFinalAmount, previousFeePercent),
                        amount_after_fees: calculateAmountAfterFees(extraFinalAmount, previousFeePercent),
                        final_amount: extraFinalAmount
                    };
                }
            });

            // Render table rows
            Object.keys(serviceBreakdownData).forEach(key => {
                const item = serviceBreakdownData[key];
                const finalAmount = item.final_amount;

                const row = document.createElement('tr');
                row.setAttribute('data-key', key);

                // If original amount is zero, render an editable original amount input
                const originalCellHtml =
                (item.original_amount === null || item.original_amount === 0)
                    ? `<input
                        type="number"
                        step="0.01"
                        min="0"
                        required
                        class="form-control form-control-sm original-input text-end"
                        data-key="${key}"
                        value="${item.original_amount === null ? '' : item.original_amount.toFixed(2)}"
                        placeholder="Enter Original Amount">`
                    : `₹${item.original_amount.toFixed(2)}`;

                row.innerHTML = `
                    <td>${item.type === 'extra_service' ? 'Extra service · ' : ''}${item.name}</td>
                    <td class="text-end">${originalCellHtml}</td>
                        <td class="text-end discount-amount">₹${item.discount_amount.toFixed(2)}</td>
                        <td class="text-end">
                            <input type="number" step="0.01" min="0" required
                                class="form-control form-control-sm final-input text-end"
                                data-key="${key}"
                                value="${finalAmount === null ? '' : finalAmount.toFixed(2)}"
                                placeholder="Final">
                        </td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-danger remove-service-btn" 
                            data-key="${key}" data-type="${item.type}" data-id="${item.id}">
                            <i class="ri-delete-bin-line"></i>
                        </button>
                    </td>
                `;
                serviceBreakdownBody.appendChild(row);
            });

            // Update totals
            updateBreakdownTotals();

            // Add event listeners for final inputs (user edits final -> discount is auto-calculated)
            document.querySelectorAll('.final-input').forEach(input => {
                input.addEventListener('input', function(event) {
                if (event.isTrusted) {
                    markPricingRevised();
                }
                    // Any change to final should cancel manual override
                    isManualTotalEdited = false;
                    const key = this.getAttribute('data-key');
                    if (this.value.trim() === '') {
                        userEditedFinalKeys.delete(key);
                    } else {
                        userEditedFinalKeys.add(key);
                    }
                    let finalVal = this.value.trim() === ''
                    ? null
                    : Number(this.value);
                    const originalAmount = serviceBreakdownData[key].original_amount;

                    // Ensure final amount is not negative
                   if (finalVal !== null && finalVal < 0) {
                    this.setCustomValidity('Final Amount cannot be negative.');
                    serviceBreakdownData[key].final_amount = null;
                    updateBreakdownTotals();
                    return;
                }

                this.setCustomValidity('');

                    // Compute discount = original - final
                    if (
                        finalVal === null ||
                        originalAmount === null ||
                        !Number.isFinite(finalVal) ||
                        finalVal > originalAmount
                    ) {
                        serviceBreakdownData[key].final_amount = null;
                        serviceBreakdownData[key].discount_amount = 0;

                        updateBreakdownTotals();
                        return;
                    }

                    const discount = parseFloat(
                        (originalAmount - finalVal).toFixed(2)
                    );

                    serviceBreakdownData[key].final_amount = finalVal;
                    serviceBreakdownData[key].discount_amount = discount;

                    // Update discount cell text
                    const row = this.closest('tr');
                    const discountCell = row.querySelector('.discount-amount');
                    if (discountCell) discountCell.textContent = `₹${discount.toFixed(2)}`;

                    // Update totals
                    updateBreakdownTotals();
                });
            });

            // Add event listeners for original amount inputs (editable when original is 0)
            document.querySelectorAll('.original-input').forEach(input => {
                input.addEventListener('input', function(event) {
                    if (event.isTrusted) {
                        markPricingRevised();
                    }
                    // Changing original amount should cancel manual override
                    isManualTotalEdited = false;
                    const key = this.getAttribute('data-key');
                    let newOriginal = this.value.trim() === ''
                    ? null
                    : Number(this.value);

                    if (newOriginal !== null && newOriginal < 0) {
                    newOriginal = null;
                    this.value = '';
                    }

                    // Update the data model
                    if (serviceBreakdownData[key]) {
                        const item = serviceBreakdownData[key];
                        const priorOriginal = item.original_amount;
                        // Manually priced row (no master price): Sales must enter
                        // both amounts. A Final the user did not type (e.g. the 0
                        // derived from a 0 master price) is cleared, never derived
                        // from Original, so a stale 0 cannot become a silent discount.
                        const finalNeedsEntry = item.final_amount === null || (
                            !userEditedFinalKeys.has(key) &&
                            item.final_amount === priorOriginal
                        );

                    item.original_amount = newOriginal;

                    if (newOriginal === null || finalNeedsEntry) {
                        item.final_amount = null;
                        item.discount_amount = 0;
                    } else if (item.final_amount !== null) {
                        item.final_amount = Math.min(
                            item.final_amount,
                            newOriginal
                        );

                        item.discount_amount = parseFloat(
                            (newOriginal - item.final_amount).toFixed(2)
                        );
                    }

                    const row = this.closest('tr');
                    const finalInput = row.querySelector('.final-input');

                    if (finalInput) {
                        finalInput.value = item.final_amount === null
                            ? ''
                            : item.final_amount.toFixed(2);
                    }

                    const discountCell = row.querySelector('.discount-amount');

                    if (discountCell) {
                        discountCell.textContent =
                            `₹${item.discount_amount.toFixed(2)}`;
                    }

                    updateBreakdownTotals();
                    }
                });
            });

            // Add event listeners for remove buttons
            document.querySelectorAll('.remove-service-btn').forEach(btn => {
                btn.addEventListener('click', function(event) {
                    if (event.isTrusted) {
                        markPricingSelectionTouched();
                    }
                    // Removing a service should cancel manual override
                    isManualTotalEdited = false;
                    const key = this.getAttribute('data-key');
                    const type = this.getAttribute('data-type');
                    const id = this.getAttribute('data-id');

                    // Remove from breakdown data
                    delete serviceBreakdownData[key];

                    // Remove from dropdown selection
                    if (type === 'service') {
                        const servicesSelect = document.getElementById('services');
                        const option = servicesSelect.querySelector(`option[value="${id}"]`);
                        if (option) option.selected = false;
                        if (typeof $ !== 'undefined' && $.fn.select2) {
                            $('#services').trigger('change.select2');
                        }
                    } else if (type === 'extra_service') {
                        const extraServicesSelect = document.getElementById('extra_services');
                        const option = extraServicesSelect?.querySelector(`option[value="${id}"]`);
                        if (option) option.selected = false;
                        if (typeof $ !== 'undefined' && $.fn.select2) {
                            $('#extra_services').trigger('change.select2');
                        }
                    }

                    // Remove row from table
                    this.closest('tr').remove();

                    // Update totals
                    updateBreakdownTotals();
                });
            });
        }

        // Update breakdown totals and hidden fields
        // Update the pending amount display based on current total and approved payments
        function updatePendingDisplay() {
            try {
                if (!pendingAmountDisplay || !pendingAmountValueHidden) return;

                // Use current total if available, otherwise fallback to initial pending calc
                const enteredTotal = totalAmountInput.value.trim();

                // Without a complete total, show the server's Pending Amount as-is:
                // it already has approved receipts deducted.
                const approved = parseFloat(approvedPaidSum) || 0;
                let pending = enteredTotal === ''
                    ? Number(initialPendingAmount) || 0
                    : Number(enteredTotal) - approved;
                if (isNaN(pending) || pending < 0) pending = 0;

                // Update DOM
                pendingAmountDisplay.value = `₹${pending.toFixed(2)}`;
                pendingAmountValueHidden.value = pending.toFixed(2);
            } catch (e) {
                console.debug('Error updating pending display:', e);
            }
        }

        function updateBreakdownTotals() {
            let totalOriginal = 0;
            let totalDiscount = 0;
            let totalFinal = 0;
            let hasIncompletePricing = false;

            Object.values(serviceBreakdownData).forEach(item => {
                if (
                    item.original_amount === null ||
                    item.final_amount === null ||
                    !Number.isFinite(item.original_amount) ||
                    !Number.isFinite(item.final_amount) ||
                    item.original_amount < 0 ||
                    item.final_amount < 0 ||
                    item.final_amount > item.original_amount
                ) {
                    hasIncompletePricing = true;
                    return;
                }

                const finalAmount = item.final_amount;

                item.discount_amount = parseFloat(
                    (item.original_amount - finalAmount).toFixed(2)
                );

                totalOriginal += item.original_amount;
                totalDiscount += item.discount_amount;
                totalFinal += finalAmount;

                item.fees_percent = normalizeFeePercent(
                    item.fees_percent ?? item.gst_percent ?? 0
                );

                item.fees_amount = calculateFeeAmount(
                    finalAmount,
                    item.fees_percent
                );

                item.amount_after_fees = calculateAmountAfterFees(
                    finalAmount,
                    item.fees_percent
                );

                delete item.gst_percent;
                delete item.gst_amount;
                delete item.amount_after_gst;
            });

            // Update footer totals
            document.getElementById('total_original_amount').textContent = `₹${totalOriginal.toFixed(2)}`;
            document.getElementById('total_discount_amount').textContent = `₹${totalDiscount.toFixed(2)}`;

            // Respect manual override: if user saved a manual total, don't overwrite it
            if (isManualTotalEdited) {
                // Keep the manual total as-is and show it in the display
                const manual = parseFloat(totalAmountInput.value) || 0;
                totalFinalAmountDisplay.textContent = `₹${manual.toFixed(2)}`;
            } else {
                // Check if manual total input is visible (editing)
                if (totalFinalAmountEdit.classList.contains('d-none')) {
                    // Not in edit mode, show calculated total and update hidden total
                    totalFinalAmountDisplay.textContent = `₹${totalFinal.toFixed(2)}`;
                    totalAmountInput.value = totalFinal.toFixed(2);
                } else {
                    // In edit mode, keep the manual value in the hidden input
                    totalAmountInput.value = parseFloat(totalFinalAmountEdit.value || 0).toFixed(2);
                }
            }

            // Update hidden fields
            serviceAmountInput.value = hasIncompletePricing
            ? ''
            : totalOriginal.toFixed(2);

        discountAmountInput.value = hasIncompletePricing
            ? ''
            : totalDiscount.toFixed(2);

            // Save service details as JSON
            const detailsArray = Object.values(serviceBreakdownData);
            serviceDetailsInput.value = JSON.stringify(detailsArray);

            if (hasIncompletePricing) {
            totalAmountInput.value = '';
            totalFinalAmountDisplay.textContent = 'Complete pricing';
           }

            // Update pending display whenever totals change
            try {
                updatePendingDisplay();
            } catch (e) {
                /* ignore */
            }
        }

        // Function to handle service selection changes
        function handleServiceChange() {
            syncExtraServicesForSelectedServices(true);
            buildServiceBreakdownTable();
        }

        // Function to handle extra service selection changes
        function handleExtraServiceChange() {
            // A user change is authoritative; never re-add a legacy selected extra
            // after it has been removed from the current form.
            isInitialExtraServiceSync = false;
            buildServiceBreakdownTable();
        }

        document.addEventListener('DOMContentLoaded', function() {
            const servicesSelect = document.getElementById('services');
            const extraServicesSelect = document.getElementById('extra_services');

            // The follow-up form may be absent in read-only workspaces; the old extras picker
            // is intentionally absent from every ordinary follow-up form.
            if (!statusSelect || !servicesSelect) return;

            syncExtraServicesForSelectedServices(true);

            // Initialize previous service selections
            previousServiceSelections = Array.from(servicesSelect.selectedOptions).map(opt => opt.value);
            previousExtraSelections = Array.from(extraServicesSelect?.selectedOptions ?? []).map(opt => opt.value);

            // ALWAYS build table on initial load to show last service breakdown
            // Even if status is not payment-related, show the previous breakdown
            const initialStatus = statusSelect.value;

            // If the last follow-up had a manually edited total, initialize the form to show it
            if (lastFollowupTotalAmount !== null && lastFollowupTotalAmount !== undefined) {
                try {
                    totalAmountInput.value = parseFloat(lastFollowupTotalAmount).toFixed(2);
                    totalFinalAmountDisplay.textContent = `₹${parseFloat(lastFollowupTotalAmount).toFixed(2)}`;
                    // Mark manual override so updateBreakdownTotals will not overwrite it
                    isManualTotalEdited = true;
                } catch (e) {
                    console.debug('Error initializing manual total from last followup:', e);
                }
            }
            if (initialStatus === '3' || initialStatus === '4') {
                // Build table for payment status
                buildServiceBreakdownTable();
            } else if (lastFollowupServiceDetails && lastFollowupServiceDetails.length > 0) {
                // Build table from last followup data even for non-payment status
                // This ensures discounts are visible after approval
                buildServiceBreakdownTable();
                // But keep it hidden until payment status is selected
                serviceBreakdownContainer.style.display = 'none';
            }

            // After building the initial table, mark initial load as done
            setTimeout(() => {
                isInitialLoad = false;
            }, 500);

            // Edit Total Amount button
            if (editTotalBtn) {
                editTotalBtn.addEventListener('click', function() {
                    // Get current calculated total
                    const currentTotal = totalAmountInput.value || '0.00';

                    // Switch to edit mode (toggle both class and inline style to be robust)
                    try {
                        totalFinalAmountDisplay.classList.add('d-none');
                        totalFinalAmountDisplay.style.display = 'none';

                        totalFinalAmountEdit.classList.remove('d-none');
                        totalFinalAmountEdit.style.display = '';
                        totalFinalAmountEdit.value = currentTotal;
                        totalFinalAmountEdit.focus();

                        // Show save/cancel buttons
                        saveTotalBtn.classList.remove('d-none');
                        saveTotalBtn.style.display = '';
                        cancelTotalBtn.classList.remove('d-none');
                        cancelTotalBtn.style.display = '';

                        editTotalBtn.classList.add('d-none');
                        editTotalBtn.style.display = 'none';
                    } catch (e) {
                        console.debug('Error toggling edit total visibility:', e);
                    }
                });
            }


function reconcileManualBookingTotal(manualTotal) {
    const rows = Object.values(serviceBreakdownData);
    const toCents = value => Math.round(Number(value) * 100);

    if (
        rows.length === 0 ||
        !Number.isFinite(manualTotal) ||
        manualTotal < 0 ||
        rows.some(row =>
            row.original_amount === null ||
            row.final_amount === null ||
            !Number.isFinite(row.original_amount) ||
            !Number.isFinite(row.final_amount)
        )
    ) {
        alert('Complete Original and Final Amount for every service first.');
        return false;
    }

    const target = toCents(manualTotal);
    const current = rows.reduce(
        (sum, row) => sum + toCents(row.final_amount), 0
    );
    const maximum = rows.reduce(
        (sum, row) => sum + toCents(row.original_amount), 0
    );

    if (target > maximum) {
        alert(
            'Final Total cannot exceed Original Total. ' +
            'Update the service Original Amount first.'
        );
        return false;
    }

    let difference = target - current;

    // Work from the last selected row backward.
    for (let index = rows.length - 1;
         index >= 0 && difference !== 0;
         index--) {

        const row = rows[index];
        let finalCents = toCents(row.final_amount);
        const originalCents = toCents(row.original_amount);

        if (difference < 0) {
            const reduction = Math.min(finalCents, -difference);
            finalCents -= reduction;
            difference += reduction;
        } else {
            const increase = Math.min(
                originalCents - finalCents,
                difference
            );
            finalCents += increase;
            difference -= increase;
        }

        row.final_amount = finalCents / 100;
        row.discount_amount =
            (originalCents - finalCents) / 100;
    }

    if (difference !== 0) {
        alert('Unable to reconcile the selected booking total.');
        return false;
    }

                // Rebuild the visible rows and saved pricing JSON.
            buildServiceBreakdownTable();

            // Verify the actual final amounts, not only the hidden total field.
            const reconciledTotal = Object.values(serviceBreakdownData)
                .reduce((sum, row) => {
                    if (
                        row.final_amount === null ||
                        !Number.isFinite(row.final_amount)
                    ) {
                        return NaN;
                    }

                    return sum + toCents(row.final_amount);
                }, 0);

            if (!Number.isFinite(reconciledTotal) || reconciledTotal !== target) {
                alert('Service Final Amounts do not match the booking total.');
                return false;
            }

            return true;
            }

            // Save Total button
            if (saveTotalBtn) {
               saveTotalBtn.addEventListener('click', function() {
            const rawTotal = totalFinalAmountEdit.value.trim();

            if (rawTotal === '' || !Number.isFinite(Number(rawTotal))) {
                alert('Enter a valid total amount, including 0 if intentional.');
                totalFinalAmountEdit.focus();
                return;
            }

            const manualTotal = Number(rawTotal);

            if (manualTotal < 0) {
                alert('Total amount cannot be negative.');
                totalFinalAmountEdit.focus();
                return;
            }

            if (
                manualTotal === 0 &&
                !window.confirm(
                    'Confirm final agreed customer booking amount is ₹0?'
                )
            ) {
                return;
            }

            if (!reconcileManualBookingTotal(manualTotal)) {
            return;
            }

            markPricingRevised();

            // The edited total is now represented in individual rows.
            isManualTotalEdited = false;
            totalAmountInput.value = manualTotal.toFixed(2);
            totalFinalAmountDisplay.textContent =
                `₹${manualTotal.toFixed(2)}`;
                    // Recalculate pending based on manual total
                    try {
                        updatePendingDisplay();
                    } catch (e) {
                        /* ignore */
                    }

                    // Switch back to display mode (toggle class + inline style)
                    try {
                        totalFinalAmountEdit.classList.add('d-none');
                        totalFinalAmountEdit.style.display = 'none';

                        totalFinalAmountDisplay.classList.remove('d-none');
                        totalFinalAmountDisplay.style.display = '';

                        saveTotalBtn.classList.add('d-none');
                        saveTotalBtn.style.display = 'none';

                        cancelTotalBtn.classList.add('d-none');
                        cancelTotalBtn.style.display = 'none';

                        editTotalBtn.classList.remove('d-none');
                        editTotalBtn.style.display = '';
                    } catch (e) {
                        console.debug('Error toggling save total visibility:', e);
                    }

                    console.log('Manual total saved:', manualTotal);
                });
            }

            // Cancel Total button
            if (cancelTotalBtn) {
                cancelTotalBtn.addEventListener('click', function() {
                    // Cancel manual override and switch back to display mode without saving (toggle class + inline style)
                    try {
                        totalFinalAmountEdit.classList.add('d-none');
                        totalFinalAmountEdit.style.display = 'none';

                        totalFinalAmountDisplay.classList.remove('d-none');
                        totalFinalAmountDisplay.style.display = '';

                        saveTotalBtn.classList.add('d-none');
                        saveTotalBtn.style.display = 'none';

                        cancelTotalBtn.classList.add('d-none');
                        cancelTotalBtn.style.display = 'none';

                        editTotalBtn.classList.remove('d-none');
                        editTotalBtn.style.display = '';
                    } catch (e) {
                        console.debug('Error toggling cancel total visibility:', e);
                    }

                    // Clear manual override flag
                    isManualTotalEdited = false;

                    // Recalculate to restore auto-calculated total
                    updateBreakdownTotals();
                });
            }

            // Add validation for received amount
            receivedAmountInput.addEventListener('input', function() {
                // const total = parseFloat(totalAmountInput.value) || 0;
                // const received = parseFloat(this.value) || 0;

                // if (received > total) {
                //     this.setCustomValidity('Received amount cannot be greater than Total amount');
                //     this.reportValidity();
                // } else {
                //     this.setCustomValidity('');
                // }
                this.setCustomValidity('');
            });

            // Initialize select2 if available
            if (typeof $ !== 'undefined' && $.fn.select2) {
                $('#services').select2({
                    placeholder: "Select services",
                    allowClear: true,
                    width: '100%'
                });


                $('#services').on('change', function() {
                    isManualTotalEdited = false;
                    handleServiceChange();
                });
                $('#extra_services').on('change', function() {
                    isManualTotalEdited = false;
                    handleExtraServiceChange();
                });
            } else {
                servicesSelect.addEventListener('change', function() {
                    isManualTotalEdited = false;
                    handleServiceChange();
                });
                extraServicesSelect?.addEventListener('change', function() {
                    isManualTotalEdited = false;
                    handleExtraServiceChange();
                });
            }

            // Handle status change to show/hide payment fields
            queueMicrotask(() => {
                pricingSelectionBaseline = pricingSelectionKey();
            });

            const hasSavedPricingSnapshot =
                @json(isset($lead) && \App\Models\LeadFollowup::latestPricingSnapshot((string) $lead->id) !== null);

            pricingActionInput?.form?.addEventListener('submit', () => {
            if (
                statusSelect?.value === '5'
                && document.getElementById('ride_completion_fields')
            ) {
                pricingActionInput.value = 'preserve';
                return;
            }

            const selectionChanged = pricingSelectionTouched && pricingSelectionBaseline !== null
                && pricingSelectionKey() !== pricingSelectionBaseline;

                const selectedStatus = statusSelect?.value;
                const isPayment = selectedStatus === '3' || selectedStatus === '4';

                const firstPaymentWithoutPricing =
                    isPayment && !hasSavedPricingSnapshot;

                pricingActionInput.value = pricingEditable &&
                    (pricingValueEdited || selectionChanged || firstPaymentWithoutPricing)
                    ? 'revise'
                    : 'preserve';
            });

            for (const select of [servicesSelect, extraServicesSelect].filter(Boolean)) {
                select.addEventListener('change', event => {
                    if (event.isTrusted) markPricingSelectionTouched();
                });
                if (typeof $ !== 'undefined' && $.fn.select2) {
                    $(select).on('select2:select.pricing select2:unselect.pricing select2:clear.pricing',
                        markPricingSelectionTouched);
                }
            }

            function togglePaymentFields() {
                const selectedStatus = statusSelect.value;
                const showPaymentFields = selectedStatus === '3' || selectedStatus === '4';

                // Show/hide payment-related fields
                if (showPaymentFields) {
                    serviceBreakdownContainer.style.display = 'block';
                    receivedAmountField.style.display = 'block';
                    paymentMethodField.style.display = 'block';
                    paidDateField.style.display = 'block';
                    // Show pending amount container and initialize value
                    try {
                        if (pendingAmountContainer) pendingAmountContainer.style.display = 'block';
                        updatePendingDisplay();
                    } catch (e) {
                        console.debug('Error showing pending container:', e);
                    }

                    receivedAmountInput.required = true;
                    paymentMethodInput.required = true;
                    paidDateInput.required = true;

                    // Until pricing is revised the server keeps the stored booking total
                    // (pricing_action=preserve), so the total and Customer Balance shown
                    // must stay on that stored total instead of the rebuilt rows.
                    const pricingUnrevised = hasSavedPricingSnapshot && !pricingValueEdited
                        && !(pricingSelectionTouched && pricingSelectionBaseline !== null
                            && pricingSelectionKey() !== pricingSelectionBaseline);
                    const keepStoredTotal = pricingUnrevised
                        && lastFollowupTotalAmount !== null && lastFollowupTotalAmount !== undefined;
                    isManualTotalEdited = keepStoredTotal;

                    // ALWAYS rebuild the service breakdown table when switching to payment status
                    // This ensures discounts from last followup are loaded
                    buildServiceBreakdownTable();
                    if (keepStoredTotal) {
                        const storedTotal = parseFloat(lastFollowupTotalAmount) || 0;
                        totalAmountInput.value = storedTotal.toFixed(2);
                        totalFinalAmountDisplay.textContent = `₹${storedTotal.toFixed(2)}`;
                        updatePendingDisplay();
                    }
                } else {
                    serviceBreakdownContainer.style.display = 'none';
                    receivedAmountField.style.display = 'none';
                    paymentMethodField.style.display = 'none';
                    paidDateField.style.display = 'none';
                    // Hide pending amount container when not in payment status
                    try {
                        if (pendingAmountContainer) pendingAmountContainer.style.display = 'none';
                    } catch (e) {}

                    receivedAmountInput.required = false;
                    receivedAmountInput.value = '';
                    paymentMethodInput.required = false;
                    paymentMethodInput.value = '';
                    paidDateInput.required = false;
                    paidDateInput.value = '';
                }

               // Hide Next Follow Up for cancellation, full payment
                // and authorized ride completion.
                const nextFollowupContainer = document.getElementById('next_followup_field');
                const nextFollowupInput = document.getElementById('next_followup_date');

                const isRideCompletion =
                    selectedStatus === '5'
                    && !!document.getElementById('ride_completion_fields');

                const hideNextFollowup =
                    selectedStatus === '2'
                    || selectedStatus === '3'
                    || isRideCompletion;
                if (nextFollowupContainer) {
                    nextFollowupContainer.style.display = hideNextFollowup ? 'none' : 'block';
                    if (nextFollowupInput) {
                        nextFollowupInput.required = !hideNextFollowup;
                        if (hideNextFollowup) nextFollowupInput.value = '';
                    }
                }
            }

            // Initialize payment fields visibility
            togglePaymentFields();

            // Listen for status changes
            statusSelect.addEventListener('change', togglePaymentFields);

            // Handle payment method change for Acepoint
            const acepointPointsField = document.getElementById('acepoint_points_field');
            const redeemPointsInput = document.getElementById('redeem_points');
            const availablePointsDisplay = document.getElementById('available_points_display');
            const availablePointsValue = document.getElementById('available_points_value');
            const pointsLoading = document.getElementById('points_loading');
            const pointsError = document.getElementById('points_error');
            const imageInput = document.getElementById('image');

            let userAvailablePoints = 0;

            function toggleAcepointFields() {
                const selectedPaymentMethod = paymentMethodInput.value;
                const isAcepoint = selectedPaymentMethod === 'Acepoint Point Redeem';
                const isVendorPaid = selectedPaymentMethod === 'Paid Directly to Vendor';

                if (isAcepoint) {
                    // Show points field
                    acepointPointsField.style.display = 'block';
                    redeemPointsInput.required = true;

                    // Hide and make optional: receipt upload (for acepoint) and paid date
                    if (imageInput) {
                        imageInput.required = false;
                    }
                    paidDateInput.required = false;

                    // Fetch available points from Airpoints API
                    fetchUserAvailablePoints();

                    // Change received amount label
                    const receivedAmountLabel = document.querySelector('label[for="received_amount"]');
                    if (receivedAmountLabel) {
                        receivedAmountLabel.innerHTML = 'Points Value (₹)<span class="text-danger">*</span>';
                    }

                    // Make received amount read-only and visually disabled (keeps value submitted)
                    try {
                        receivedAmountInput.readOnly = true;
                        receivedAmountInput.classList.add('cursor-not-allowed');
                        // grey background for disabled look
                        receivedAmountInput.style.backgroundColor = '#f3f4f6';
                    } catch (e) {
                        /* ignore if element not present */
                    }
                } else {
                    // Hide points field
                    acepointPointsField.style.display = 'none';
                    redeemPointsInput.required = false;
                    redeemPointsInput.value = '';

                    // Show and make required: receipt upload and paid date (for payment statuses)
                    const s = statusSelect.value;
                    if (s === '3' || s === '4') {
                        // If Paid Directly to Vendor is selected, receipt is NOT mandatory
                        if (imageInput) {
                            imageInput.required = !isVendorPaid;
                        }
                        paidDateInput.required = true;
                    }

                    // Reset available points display
                    availablePointsDisplay.style.display = 'none';
                    pointsLoading.style.display = 'none';
                    pointsError.style.display = 'none';
                    userAvailablePoints = 0;

                    // Reset received amount label
                    const receivedAmountLabel = document.querySelector('label[for="received_amount"]');
                    if (receivedAmountLabel) {
                        receivedAmountLabel.innerHTML = 'Customer Installment Amount<span class="text-danger">*</span>';
                    }

                    // Restore received amount interactivity
                    try {
                        receivedAmountInput.readOnly = false;
                        receivedAmountInput.classList.remove('cursor-not-allowed');
                        receivedAmountInput.style.backgroundColor = '';
                    } catch (e) {
                        /* ignore */
                    }
                }
            }

            // Fetch user available points from Airpoints
            function fetchUserAvailablePoints() {
                pointsLoading.style.display = 'block';
                availablePointsDisplay.style.display = 'none';
                pointsError.style.display = 'none';

                fetch('{{ route('admin.airpoints.check-user-points') }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        },
                        body: JSON.stringify({
                            client_id: '{{ $client->id ?? '' }}'
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        pointsLoading.style.display = 'none';

                        if (data.success && data.points !== undefined) {
                            userAvailablePoints = parseInt(data.points) || 0;
                            availablePointsValue.textContent = userAvailablePoints;
                            availablePointsDisplay.style.display = 'block';
                        } else {
                            pointsError.textContent = data.message || 'Unable to fetch available points';
                            pointsError.style.display = 'block';
                        }
                    })
                    .catch(error => {
                        pointsLoading.style.display = 'none';
                        pointsError.textContent = 'Error fetching available points';
                        pointsError.style.display = 'block';
                        console.error('Error:', error);
                    });
            }

            // Validate points on input
            if (redeemPointsInput) {
                redeemPointsInput.addEventListener('input', function() {
                    const pointsToRedeem = parseInt(this.value) || 0;

                    if (pointsToRedeem <= 0) {
                        pointsError.textContent = 'Please enter a valid number of points';
                        pointsError.style.display = 'block';
                        this.setCustomValidity('Please enter a valid number of points');
                    } else if (userAvailablePoints > 0 && pointsToRedeem > userAvailablePoints) {
                        pointsError.textContent = `Insufficient points. Available: ${userAvailablePoints}`;
                        pointsError.style.display = 'block';
                        this.setCustomValidity(`Insufficient points. Available: ${userAvailablePoints}`);
                    } else {
                        pointsError.style.display = 'none';
                        this.setCustomValidity('');

                        // Auto-fill received amount based on points (assuming 1 point = 1 rupee)
                        receivedAmountInput.value = pointsToRedeem.toFixed(2);
                    }
                });
            }

            // Listen for payment method changes
            if (paymentMethodInput) {
                paymentMethodInput.addEventListener('change', function() {
                    toggleAcepointFields();
                    toggleImageRequiredOnStatus();
                });
            }

            // Initialize Acepoint fields on page load
            toggleAcepointFields();

            // Also toggle the file input 'required' attribute here so the image field
            // becomes mandatory only when status is 3 or 4.
            function toggleImageRequiredOnStatus() {
                const imageInputLocal = document.getElementById('image');
                if (!imageInputLocal) return;
                const s = statusSelect.value;
                const paymentMethod = paymentMethodInput.value;

                // Skip image requirement if Acepoint or Paid Directly to Vendor is selected
                if (paymentMethod === 'Acepoint Point Redeem' || paymentMethod === 'Paid Directly to Vendor') {
                    imageInputLocal.required = false;
                    return;
                }

                if (s === '3' || s === '4') {
                    imageInputLocal.required = true;
                    // optionally update helper text
                    const help = document.getElementById('image-help');
                    if (help && !help.textContent.includes('Required for payment statuses')) {
                        help.textContent = help.textContent + ' (Required for selected payment status)';
                    }
                } else {
                    imageInputLocal.required = false;
                    const help = document.getElementById('image-help');
                    if (help) {
                        help.textContent =
                            'Only PDF, JPG, or PNG formats are allowed. File size must not exceed 2MB.';
                    }
                }
            }

            // Ensure image required state is correct on init and whenever status changes
            toggleImageRequiredOnStatus();
            statusSelect.addEventListener('change', toggleImageRequiredOnStatus);

            // Image handling functions
            document.querySelectorAll('.edit-image-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const followupId = this.getAttribute('data-followup-id');
                    const form = document.getElementById(`edit-image-form-${followupId}`);
                    if (form) {
                        form.classList.remove('hidden');
                    }
                });
            });
            document.querySelectorAll('.cancel-edit-image').forEach(button => {
                button.addEventListener('click', function() {
                    const followupId = this.getAttribute('data-followup-id');
                    const form = document.getElementById(`edit-image-form-${followupId}`);
                    if (form) {
                        form.classList.add('hidden');
                    }
                });
            });

            const noAnswerCheckbox = document.getElementById('customer_not_picked_up');
            const notesInput = document.getElementById('notes');

           function syncNoAnswerUi() {
                if (!noAnswerCheckbox || !notesInput) return;

                const isRideCompletion =
                    statusSelect?.value === '5'
                    && !!document.getElementById('ride_completion_fields');

                if (isRideCompletion) {
                    noAnswerCheckbox.checked = false;
                    noAnswerCheckbox.disabled = true;

                    notesInput.required = true;
                    notesInput.placeholder =
                        'Enter ride completion or correction reason.';

                    return;
                }

            noAnswerCheckbox.disabled = false;

            if (noAnswerCheckbox.checked) {
                notesInput.required = false;

                if (!notesInput.value.trim()) {
                    notesInput.placeholder =
                        'Optional note, e.g. called customer; no answer.';
                }
            } else {
                notesInput.required = true;
                notesInput.placeholder = '';
            }
        }

        noAnswerCheckbox?.addEventListener('change', syncNoAnswerUi);

        statusSelect?.addEventListener('change', syncNoAnswerUi);

        syncNoAnswerUi();

        const completionForm = document.getElementById('followup-form');
        const completionSubmit = completionForm?.querySelector('button[type=submit]');
        let completionSubmitting = false;
        window.addEventListener('pageshow', () => {
            completionSubmitting = false;
            if (completionSubmit) completionSubmit.disabled = false;
        });

completionForm?.addEventListener('submit', function (event) {
    const isRideCompletion =
        statusSelect?.value === '5'
        && !!document.getElementById('ride_completion_fields');

    if (!isRideCompletion) return;
    if (completionSubmitting) {
        event.preventDefault();
        return;
    }

    if (!notesInput?.value.trim()) {
        event.preventDefault();

        alert('Please enter the ride completion or correction reason.');

        notesInput?.focus();
        return;
    }

    const completionRideSelect =
        document.getElementById('completion_ride_id');

    if (
        completionRideSelect
        && !completionRideSelect.disabled
        && !completionRideSelect.value
    ) {
        event.preventDefault();

        alert('Please select the travel segment.');

        completionRideSelect.focus();
        return;
    }

    if (pricingActionInput) {
        pricingActionInput.value = 'preserve';
    }
    completionSubmitting = true;
    if (completionSubmit) completionSubmit.disabled = true;
}, true);

            document.querySelectorAll('.update-image-form').forEach(form => {
                form.addEventListener('submit', function(e) {
                    e.preventDefault();

                    const formData = new FormData(this);
                    const url = this.action;
                    const followupId = this.closest('[id^="edit-image-form-"]').id.split('-')[3];

                    fetch(url, {
                            method: 'POST',
                            body: formData,
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector(
                                    'meta[name="csrf-token"]').content,
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                // Reload the page to show the updated image
                                window.location.reload();
                            } else {
                                alert('Error updating image: ' + (data.message ||
                                    'Unknown error'));
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            alert('An error occurred while updating the image');
                        });
                });
            });
        });
    </script>
    <script>
        // Delete followup modal JS (page-specific)
        let _deleteFollowupAction = null;

        function openDeleteFollowupModal(actionUrl) {
            console.log('[page] openDeleteFollowupModal action=', actionUrl);
            _deleteFollowupAction = actionUrl;
            try {
                document.getElementById('delete-followup-reason').value = '';
            } catch (e) {}
            var modalEl = document.getElementById('delete-followup-modal');
            if (!modalEl) {
                console.error('[page] delete modal not found');
                return;
            }

            try {
                console.log('[page] openDeleteFollowupModal start, modal classes:', modalEl.className, 'display:', modalEl
                    .style.display);
                if (window.HSOverlay && typeof window.HSOverlay.open === 'function') {
                    try {
                        var dfInst = null;
                        if (HSOverlay.getInstance) {
                            try {
                                dfInst = HSOverlay.getInstance('#delete-followup-modal');
                            } catch (e) {
                                dfInst = null;
                            }
                        }
                        // Try autoInit if available to register overlays created without a trigger
                        if (!dfInst && HSOverlay.autoInit) {
                            try {
                                HSOverlay.autoInit();
                                dfInst = HSOverlay.getInstance ? HSOverlay.getInstance('#delete-followup-modal') : null;
                            } catch (e) {
                                dfInst = null;
                            }
                        }
                        if (dfInst) {
                            HSOverlay.open('#delete-followup-modal');
                            return;
                        }
                        console.warn(
                            '[page] HSOverlay instance for #delete-followup-modal not found after autoInit — using DOM fallback'
                        );
                    } catch (e) {
                        console.error('[page] HSOverlay.open threw', e);
                    }
                }

                // DOM fallback (works even when Preline/HSOverlay isn't initialized)
                modalEl.classList.remove('hidden');
                modalEl.classList.add('open');
                try {
                    modalEl.style.display = 'block';
                    modalEl.setAttribute('aria-hidden', 'false');
                } catch (e) {}
                var inner = modalEl.querySelector('.ti-modal-content');
                if (inner) inner.classList.remove('hidden');

                // Create a simple backdrop so clicking outside the modal closes it
                try {
                    var backdropId = modalEl.id + '-backdrop';
                    var backdrop = document.getElementById(backdropId);
                    if (!backdrop) {
                        backdrop = document.createElement('div');
                        backdrop.id = backdropId;
                        // Minimal styling to match overlay behavior
                        backdrop.style.position = 'fixed';
                        backdrop.style.top = '0';
                        backdrop.style.left = '0';
                        backdrop.style.right = '0';
                        backdrop.style.bottom = '0';
                        backdrop.style.backgroundColor = 'rgba(0,0,0,0.5)';
                        backdrop.style.zIndex = '9998';
                        backdrop.style.backdropFilter = 'none';
                        backdrop.className = 'hs-overlay-backdrop';
                        backdrop.addEventListener('click', function(e) {
                            try {
                                closeDeleteFollowupModal();
                            } catch (ex) {
                                console.error('backdrop close error', ex);
                            }
                        });
                        document.body.appendChild(backdrop);
                        // make sure modal is above the backdrop
                        try {
                            modalEl.style.zIndex = '9999';
                        } catch (e) {}
                        console.log('[page] created manual backdrop for delete modal');
                    }
                } catch (e) {
                    console.error('[page] error creating backdrop', e);
                }
                console.log('[page] openDeleteFollowupModal completed, modal classes now:', modalEl.className, 'display:',
                    modalEl.style.display);
            } catch (e) {
                console.error('[page] error opening delete modal', e);
            }
        }

        function closeDeleteFollowupModal() {
            var modalEl = document.getElementById('delete-followup-modal');
            if (!modalEl) return;
            // Prefer using HSOverlay.close only when an HSOverlay instance exists for this modal.
            var usedHsOverlay = false;
            if (window.HSOverlay && typeof window.HSOverlay.close === 'function') {
                try {
                    var inst = null;
                    if (HSOverlay.getInstance) {
                        try {
                            inst = HSOverlay.getInstance('#delete-followup-modal');
                        } catch (e) {
                            inst = null;
                        }
                    }
                    if (inst) {
                        try {
                            HSOverlay.close('#delete-followup-modal');
                            usedHsOverlay = true;
                        } catch (e) {
                            console.error('[page] HSOverlay.close threw', e);
                        }
                    }
                } catch (e) {
                    console.error('[page] HSOverlay readiness check failed', e);
                }
            }

            // If HSOverlay wasn't used (no instance found), fall back to DOM hide so modal is definitely hidden
            if (!usedHsOverlay) {
                modalEl.classList.add('hidden');
                modalEl.classList.remove('open');
                try {
                    modalEl.style.display = 'none';
                    modalEl.setAttribute('aria-hidden', 'true');
                } catch (e) {}
                try {
                    var inner = modalEl.querySelector('.ti-modal-content');
                    if (inner) inner.classList.add('hidden');
                } catch (e) {}
            }
            console.log('[page] closeDeleteFollowupModal completed, usedHsOverlay=', usedHsOverlay, 'modal classes now:',
                modalEl.className, 'display:', modalEl.style.display);

            // Remove manual backdrop if present (created by DOM fallback)
            try {
                var backdrop = document.getElementById(modalEl.id + '-backdrop');
                if (backdrop) backdrop.remove();
                // reset modal z-index
                try {
                    modalEl.style.zIndex = '';
                } catch (e) {}
            } catch (e) {
                console.error('[page] error removing backdrop', e);
            }
        }

        // Bind handlers
        jQuery(function() {
            // Ensure HSOverlay instance exists for this page modal
            try {
                var _dfModal = document.getElementById('delete-followup-modal');
                if (_dfModal && typeof HSOverlay !== 'undefined') {
                    try {
                        // Do NOT call getInstance/new HSOverlay with a raw DOM element (some preline builds throw).
                        // Prefer checking by selector and rely on HSOverlay.open to initialize on demand.
                        var existing = null;
                        if (HSOverlay.getInstance) {
                            try {
                                existing = HSOverlay.getInstance('#delete-followup-modal');
                            } catch (e) {
                                existing = null;
                            }
                        }
                        if (!existing) {
                            console.log(
                                '[page] HSOverlay instance not found for delete-followup-modal (will rely on HSOverlay.open)'
                            );
                        } else {
                            console.log('[page] HSOverlay instance present for delete-followup-modal');
                        }
                    } catch (e) {
                        console.error('[page] error checking HSOverlay instance', e);
                    }
                }
            } catch (e) {
                console.error('[page] HSOverlay readiness check failed', e);
            }

            // Confirm delete button
            var confirmBtn = document.getElementById('confirm-delete-followup-btn');
            if (confirmBtn) {
                confirmBtn.addEventListener('click', function() {
                    if (!_deleteFollowupAction) {
                        showErrorModal('Action error', 'No delete action configured');
                        return;
                    }
                    var form = document.createElement('form');
                    form.method = 'POST';
                    form.action = _deleteFollowupAction;
                    var token = document.querySelector('meta[name="csrf-token"]');
                    if (token) {
                        var inp = document.createElement('input');
                        inp.type = 'hidden';
                        inp.name = '_token';
                        inp.value = token.getAttribute('content');
                        form.appendChild(inp);
                    }
                    var m = document.createElement('input');
                    m.type = 'hidden';
                    m.name = '_method';
                    m.value = 'DELETE';
                    form.appendChild(m);
                    var reasonVal = document.getElementById('delete-followup-reason').value || '';
                    var r = document.createElement('input');
                    r.type = 'hidden';
                    r.name = 'deletion_reason';
                    r.value = reasonVal;
                    form.appendChild(r);
                    document.body.appendChild(form);
                    form.submit();
                });
            }

            // Delegated handler for delete buttons within the followups list
            $(document).on('click', '.delete-followup-btn', function(e) {
                try {
                    var action = $(this).data('delete-url') || null;
                    if (!action) {
                        showErrorModal('Configuration error', 'Delete URL not found for this followup.');
                        return;
                    }
                    openDeleteFollowupModal(action);
                } catch (ex) {
                    console.error('Error in delegated delete-followup handler', ex);
                }
            });
        });
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const imageInput = document.getElementById('image');
            const preview = document.getElementById('image-preview');
            const errorEl = document.getElementById('image-error');
            const helpEl = document.getElementById('image-help');
            const form = imageInput?.form;
            const submitBtn = form ? form.querySelector('button[type="submit"]') : null;

            const MAX_KB = 2048; // 2MB
            const ALLOWED_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'application/pdf'];

            function clearPreview() {
                preview.innerHTML = '';
                errorEl.textContent = '';
                if (submitBtn) submitBtn.disabled = false;
            }

            function showError(msg) {
                errorEl.textContent = msg;
                if (submitBtn) submitBtn.disabled = true;
            }

            function showPreview(file) {
                preview.innerHTML = '';
                // Create a preview link that opens the file in a new tab instead of embedding inline
                const url = URL.createObjectURL(file);
                // create compact preview button (no filename displayed) and prevent wrapping
                const row = document.createElement('div');
                row.style.display = 'flex';
                row.style.alignItems = 'center';
                row.style.gap = '8px';
                row.style.flexWrap = 'nowrap';

                const btn = document.createElement('a');
                btn.href = url;
                btn.target = '_blank';
                btn.rel = 'noopener noreferrer';
                btn.className = 'ti-btn ti-btn-outline-primary';
                // Keep text short so it doesn't wrap on small screens
                btn.textContent = 'Preview';

                row.appendChild(btn);
                preview.appendChild(row);

                // Revoke URL when the preview link is clicked (best effort cleanup)
                btn.addEventListener('click', () => setTimeout(() => URL.revokeObjectURL(url), 1000));
            }

            if (imageInput) {
                imageInput.addEventListener('change', function() {
                    clearPreview();
                    const file = this.files && this.files[0];
                    if (!file) return;

                    // Validate size
                    if (file.size > MAX_KB * 1024) {
                        showError('File size must not exceed 2MB');
                        return;
                    }

                    // Validate mime
                    if (!ALLOWED_MIMES.includes(file.type)) {
                        // Some browsers (esp. Safari) may not set file.type for camera photos; also check extension
                        const name = file.name || '';
                        const ext = name.split('.').pop() ? name.split('.').pop().toLowerCase() : '';
                        const allowedExt = ['jpg', 'jpeg', 'png', 'pdf'];
                        if (!allowedExt.includes(ext)) {
                            showError('Only PDF, JPG, or PNG formats are allowed');
                            return;
                        }
                    }

                    // If passed validations
                    showPreview(file);
                });
            }

            // Prevent form submit when there's an image error
            if (form) {
                form.addEventListener('submit', function(e) {
                    if (errorEl && errorEl.textContent.trim() !== '') {
                        e.preventDefault();
                        alert(errorEl.textContent || 'Please fix the file upload before submitting');
                        return false;
                    }
                });
            }
        });

        // Registration Link Functionality
        document.getElementById('generate-registration-link-btn').addEventListener('click', function() {
            const leadId = this.getAttribute('data-lead-id');
            const btn = this;

            btn.disabled = true;
            btn.textContent = 'Generating...';

            fetch(`{{ route('admin.leads.generate-passenger-registration-link', ['lead' => ':lead']) }}`
                    .replace(':lead', leadId), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        }
                    })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Prefer short link when available
                        const displayLink = data.short_link || data.link || '';
                        document.getElementById('registration-link-input').value = displayLink;
                        document.getElementById('registration-link-container').style.display = 'block';
                        document.getElementById('copy-registration-link-btn').style.display = 'inline-block';

                        // Mark button as generated and disable it
                        btn.disabled = true;
                        btn.textContent = 'Link Generated';
                        btn.setAttribute('aria-disabled', 'true');

                        // Show success message
                        showFollowupToastMessage('Registration link generated successfully!');
                    } else {
                        // Re-enable on failure so user can retry
                        btn.disabled = false;
                        btn.textContent = 'Generate Registration Link';
                        alert('Error: ' + (data.message || 'Failed to generate registration link'));
                    }
                })
                .catch(error => {
                    // Re-enable on error
                    btn.disabled = false;
                    btn.textContent = 'Generate Registration Link';
                    console.error('Error:', error);
                    alert('Error generating registration link');
                });
        });

   /*
 * =============================================================
 * BOOKING EMAIL PREVIEW + TEMPORARY PAYMENT BREAKDOWN
 * =============================================================
 */

const bookingEmailButton =
    document.getElementById(
        'send-booking-confirmation-email-btn'
    );

const bookingEmailModal =
    document.getElementById(
        'booking-email-preview-modal'
    );

const bookingEmailTo =
    document.getElementById(
        'booking-email-preview-to'
    );

const bookingEmailSubject =
    document.getElementById(
        'booking-email-preview-subject'
    );

const bookingEmailBeforePayment =
    document.getElementById(
        'booking-email-before-payment'
    );

const bookingEmailAfterPayment =
    document.getElementById(
        'booking-email-after-payment'
    );

    const bookingEmailTimeTba =
    document.getElementById(
        'booking-email-time-tba'
    );

const bookingVoucherTime =
    document.getElementById(
        'booking-voucher-time'
    );

const bookingEmailTime =
    document.getElementById(
        'booking-email-time'
    );

const bookingTimeNote =
    document.getElementById(
        'booking-time-note'
    );

const bookingEmailDuration =
    document.getElementById(
        'booking-email-duration'
    );

const bookingEmailDurationTba =
    document.getElementById(
        'booking-email-duration-tba'
    );

const bookingDurationSource =
    document.getElementById(
        'booking-duration-source'
    );

const totalServiceCostInput =
    document.getElementById(
        'booking-total-service-cost'
    );

const advanceAmountInput =
    document.getElementById(
        'booking-advance-amount'
    );

const paymentDueButton =
    document.getElementById(
        'booking-payment-due-option'
    );

const installmentButton =
    document.getElementById(
        'booking-installment-option'
    );

const paymentDueFields =
    document.getElementById(
        'booking-payment-due-fields'
    );

const installmentFields =
    document.getElementById(
        'booking-installment-fields'
    );

const installmentsContainer =
    document.getElementById(
        'booking-installments-container'
    );

const modalError =
    document.getElementById(
        'booking-email-modal-error'
    );

const confirmSendButton =
    document.getElementById(
        'confirm-send-booking-email'
    );


let bookingPaymentMode =
    'payment_due';

let bookingTotalAmount =
    0;

let bookingCurrentLeadId =
    null;

let advanceAmountManuallyEdited =
    false;


const bookingEmailUrlTemplate =
    @json(
        route(
            'admin.leads.booking-confirmation-email.send',
            [
                'lead' => ':lead'
            ]
        )
    );


/*
 * =============================================================
 * URL
 * =============================================================
 */
function bookingEmailUrl(
    leadId
) {
    return bookingEmailUrlTemplate
        .replace(
            ':lead',
            leadId
        );
}


/*
 * =============================================================
 * MODAL
 * =============================================================
 */
function openBookingEmailModal()
{
    if (
        !bookingEmailModal
    ) {
        return;
    }

    bookingEmailModal
        .classList
        .remove(
            'hidden'
        );

    document.body.style.overflow =
        'hidden';
}


function closeBookingEmailModal()
{
    if (
        !bookingEmailModal
    ) {
        return;
    }

    bookingEmailModal
        .classList
        .add(
            'hidden'
        );

    document.body.style.overflow =
        '';
}


/*
 * =============================================================
 * ERROR
 * =============================================================
 */
function showBookingEmailError(
    message
) {
    if (
        !modalError
    ) {
        return;
    }

    modalError.textContent =
        message;

    modalError
        .classList
        .remove(
            'hidden'
        );
}


function clearBookingEmailError()
{
    if (
        !modalError
    ) {
        return;
    }

    modalError.textContent =
        '';

    modalError
        .classList
        .add(
            'hidden'
        );
}


/*
 * =============================================================
 * AMOUNT HELPERS
 * =============================================================
 */
function parseBookingAmount(
    value
) {
    if (
        value === null
        ||
        value === undefined
    ) {
        return 0;
    }


    const cleaned =
        String(
            value
        )
            .replace(
                /₹/g,
                ''
            )
            .replace(
                /,/g,
                ''
            )
            .trim();


    const amount =
        parseFloat(
            cleaned
        );


    return Number.isNaN(
        amount
    )
        ? 0
        : amount;
}


function currentBookingTotalAmount()
{
    return parseBookingAmount(
        totalServiceCostInput
            ?.value
    );
}


/*
 * =============================================================
 * DD/MM/YY DATE VALIDATION
 * =============================================================
 */
function isValidBookingDueDate(
    value
) {
    value =
        String(
            value
            || ''
        ).trim();


    if (
        !/^\d{2}\/\d{2}\/\d{2}$/
            .test(
                value
            )
    ) {
        return false;
    }


    const parts =
        value.split(
            '/'
        );


    const day =
        parseInt(
            parts[0],
            10
        );


    const month =
        parseInt(
            parts[1],
            10
        );


    const year =
        2000
        +
        parseInt(
            parts[2],
            10
        );


    const date =
        new Date(
            year,
            month - 1,
            day
        );


    return (
        date.getFullYear()
            === year

        &&

        date.getMonth()
            === month - 1

        &&

        date.getDate()
            === day
    );
}


/*
 * =============================================================
 * PAYMENT MODE
 * =============================================================
 */
function setBookingPaymentMode(
    mode
) {
    bookingPaymentMode =
        mode;


    if (
        mode ===
        'payment_due'
    ) {
        paymentDueFields
            ?.classList
            .remove(
                'hidden'
            );


        installmentFields
            ?.classList
            .add(
                'hidden'
            );


        paymentDueButton
            ?.classList
            .remove(
                'ti-btn-outline-primary'
            );


        paymentDueButton
            ?.classList
            .add(
                'ti-btn-primary-full'
            );


        installmentButton
            ?.classList
            .remove(
                'ti-btn-primary-full'
            );


        installmentButton
            ?.classList
            .add(
                'ti-btn-outline-primary'
            );


        /*
         * If Total Service Cost was changed while
         * Installment mode was selected, keep the
         * Payment Due amount in sync unless the
         * salesperson already edited Advance manually.
         */
        if (
            !advanceAmountManuallyEdited
            &&
            advanceAmountInput
        ) {
            const currentTotal =
                currentBookingTotalAmount();

            advanceAmountInput.value =
                currentTotal > 0
                    ? currentTotal.toFixed(2)
                    : '';
        }


        return;
    }


    paymentDueFields
        ?.classList
        .add(
            'hidden'
        );


    installmentFields
        ?.classList
        .remove(
            'hidden'
        );


    installmentButton
        ?.classList
        .remove(
            'ti-btn-outline-primary'
        );


    installmentButton
        ?.classList
        .add(
            'ti-btn-primary-full'
        );


    paymentDueButton
        ?.classList
        .remove(
            'ti-btn-primary-full'
        );


    paymentDueButton
        ?.classList
        .add(
            'ti-btn-outline-primary'
        );


    /*
     * Automatically add first row.
     */
    if (
        installmentsContainer
        &&
        installmentsContainer
            .children
            .length === 0
    ) {
        addBookingInstallment();
    }
}


/*
 * =============================================================
 * INSTALLMENT ROW
 * =============================================================
 */
function addBookingInstallment(
    date = '',
    amount = ''
) {
    if (
        !installmentsContainer
    ) {
        return;
    }


    const row =
        document.createElement(
            'div'
        );


    row.className =
        'booking-installment-row '
        + 'grid grid-cols-12 gap-3 '
        + 'items-end p-3 '
        + 'border rounded '
        + 'dark:border-white/10';


    row.innerHTML = `
        <div class="md:col-span-5 col-span-12">

            <label class="ti-form-label">
                Due Date
            </label>

            <input
                type="text"
                class="ti-form-input booking-installment-date"
                value="${date}"
                placeholder="dd/mm/yy"
                maxlength="8"
                autocomplete="off"
            >

        </div>


        <div class="md:col-span-5 col-span-12">

            <label class="ti-form-label">
                Amount
            </label>

            <input
                type="text"
                class="ti-form-input booking-installment-amount"
                value="${amount}"
                placeholder="Enter amount"
                autocomplete="off"
            >

        </div>


        <div class="md:col-span-2 col-span-12">

            <button
                type="button"
                class="
                    remove-booking-installment
                    ti-btn
                    ti-btn-danger-full
                "
                style="width:auto !important;"
            >
                <i class="ri-delete-bin-line"></i>
                Remove
            </button>

        </div>
    `;


    const removeButton =
        row.querySelector(
            '.remove-booking-installment'
        );


    removeButton
        ?.addEventListener(
            'click',
            function () {

                row.remove();


                /*
                 * Keep one row while
                 * Installment mode is selected.
                 */
                if (
                    bookingPaymentMode
                        === 'installment'

                    &&

                    installmentsContainer
                        .children
                        .length === 0
                ) {
                    addBookingInstallment();
                }

            }
        );


    installmentsContainer
        .appendChild(
            row
        );
}


/*
 * =============================================================
 * RESET INSTALLMENTS
 * =============================================================
 */
function resetBookingInstallments()
{
    if (
        !installmentsContainer
    ) {
        return;
    }

    installmentsContainer.innerHTML =
        '';
}


/*
 * =============================================================
 * COLLECT INSTALLMENTS
 * =============================================================
 */
function collectBookingInstallments()
{
    return Array
        .from(
            document
                .querySelectorAll(
                    '.booking-installment-row'
                )
        )
        .map(
            function (
                row
            ) {
                const dateInput =
                    row.querySelector(
                        '.booking-installment-date'
                    );


                const amountInput =
                    row.querySelector(
                        '.booking-installment-amount'
                    );


                return {
                    date:
                        String(
                            dateInput
                                ?.value
                            || ''
                        ).trim(),

                    amount:
                        parseBookingAmount(
                            amountInput
                                ?.value
                        ),
                };
            }
        );
}


/*
 * =============================================================
 * VALIDATE POPUP
 * =============================================================
 */
function validateBookingPayment()
{
    clearBookingEmailError();


    const totalAmount =
        currentBookingTotalAmount();


    if (
        !totalAmount
        ||
        totalAmount <= 0
    ) {
        showBookingEmailError(
            'Please enter a valid Total Service Cost.'
        );

        totalServiceCostInput
            ?.focus();

        return false;
    }


    /*
     * =========================================================
     * PAYMENT DUE
     * =========================================================
     */
    if (
        bookingPaymentMode
            === 'payment_due'
    ) {
        const advance =
            parseBookingAmount(
                advanceAmountInput
                    ?.value
            );


        if (
            !advance
            ||
            advance <= 0
        ) {
            showBookingEmailError(
                'Please enter a valid Advance Payment Due Now amount.'
            );

            advanceAmountInput
                ?.focus();

            return false;
        }


        if (
            advance
            > totalAmount
        ) {
            showBookingEmailError(
                'Advance Payment Due Now cannot exceed Total Service Cost.'
            );

            advanceAmountInput
                ?.focus();

            return false;
        }


        return true;
    }


    /*
     * =========================================================
     * INSTALLMENTS
     * =========================================================
     */
    const installments =
        collectBookingInstallments();


    if (
        installments.length === 0
    ) {
        showBookingEmailError(
            'Please add at least one installment.'
        );

        return false;
    }


    let totalInstallments =
        0;


    for (
        const installment
        of installments
    ) {
        if (
            !isValidBookingDueDate(
                installment.date
            )
        ) {
            showBookingEmailError(
                'Please enter every Due Date in dd/mm/yy format.'
            );

            return false;
        }


        if (
            !installment.amount
            ||
            installment.amount <= 0
        ) {
            showBookingEmailError(
                'Please enter a valid Amount for every installment.'
            );

            return false;
        }


        totalInstallments +=
            installment.amount;
    }


    if (
        totalInstallments
        > totalAmount
    ) {
        showBookingEmailError(
            'Total installment amount cannot exceed Total Service Cost.'
        );

        return false;
    }


    return true;
}


/*
 * =============================================================
 * KEEP ADVANCE IN SYNC WITH TOTAL
 *
 * Only until salesperson manually changes Advance.
 * =============================================================
 */
advanceAmountInput
    ?.addEventListener(
        'input',
        function () {

            advanceAmountManuallyEdited =
                true;

        }
    );


totalServiceCostInput
    ?.addEventListener(
        'input',
        function () {

            if (
                bookingPaymentMode
                    !== 'payment_due'
            ) {
                return;
            }


            if (
                advanceAmountManuallyEdited
            ) {
                return;
            }


            const total =
                currentBookingTotalAmount();


            advanceAmountInput.value =
                total > 0
                    ? total.toFixed(
                        2
                    )
                    : '';

        }
    );


/*
 * =============================================================
 * OPEN PREVIEW
 * =============================================================
 */
bookingEmailButton
    ?.addEventListener(
        'click',
        async function () {

            const button =
                this;


            const originalText =
                button.textContent;


            bookingCurrentLeadId =
                button.getAttribute(
                    'data-lead-id'
                );


            if (
                !bookingCurrentLeadId
            ) {
                alert(
                    'Lead ID is missing.'
                );

                return;
            }


            clearBookingEmailError();


            button.disabled =
                true;


            button.textContent =
                'Loading Preview...';


            try {
                const response =
                    await fetch(
                        bookingEmailUrl(
                            bookingCurrentLeadId
                        ),
                        {
                            method:
                                'POST',

                            headers: {
                                'Content-Type':
                                    'application/json',

                                'Accept':
                                    'application/json',

                                'X-CSRF-TOKEN':
                                    '{{ csrf_token() }}',

                                'X-Requested-With':
                                    'XMLHttpRequest'
                            },

                            credentials:
                                'same-origin',

                            body:
                                JSON.stringify({
                                    preview_only:
                                        true
                                })
                        }
                    );


                const data =
                    await response
                        .json();


                if (
                    !response.ok
                    ||
                    !data.success
                ) {
                    throw new Error(
                        data.message
                        ||
                        'Unable to prepare email preview.'
                    );
                }


                bookingTotalAmount =
                    parseBookingAmount(
                        data.total_amount
                    );


                bookingEmailTo.value =
                    data.customer_email
                    || '';


                bookingEmailSubject.value =
                    data.subject
                    || '';


                bookingEmailBeforePayment
                    .textContent =
                    data.body_before_payment
                    || '';


                bookingEmailAfterPayment
                    .textContent =
                    data.body_after_payment
                    || '';

                applyBookingTravelControls(
                    data
                );


                /*
                 * IMPORTANT:
                 *
                 * Text input receives numeric
                 * editable value, NOT ₹53,000.
                 */
                totalServiceCostInput.value =
                    bookingTotalAmount > 0
                        ? bookingTotalAmount
                            .toFixed(
                                2
                            )
                        : '';


                /*
                 * Payment Due defaults to
                 * full service cost.
                 */
                advanceAmountInput.value =
                    bookingTotalAmount > 0
                        ? bookingTotalAmount
                            .toFixed(
                                2
                            )
                        : '';


                advanceAmountManuallyEdited =
                    false;


                resetBookingInstallments();


                setBookingPaymentMode(
                    'payment_due'
                );


                openBookingEmailModal();

            } catch (
                error
            ) {
                console.error(
                    'Booking email preview error:',
                    error
                );


                alert(
                    error.message
                    ||
                    'Unable to prepare booking email preview.'
                );

            } finally {
                button.disabled =
                    false;


                button.textContent =
                    originalText;
            }

        }
    );


/*
 * =============================================================
 * PAYMENT MODE BUTTONS
 * =============================================================
 */
paymentDueButton
    ?.addEventListener(
        'click',
        function () {

            setBookingPaymentMode(
                'payment_due'
            );

        }
    );


installmentButton
    ?.addEventListener(
        'click',
        function () {

            setBookingPaymentMode(
                'installment'
            );

        }
    );


document
    .getElementById(
        'add-booking-installment'
    )
    ?.addEventListener(
        'click',
        function () {

            addBookingInstallment();

        }
    );

/*
 * =============================================================
 * RIDE TIME + DURATION (this email only, never saved)
 * =============================================================
 */
function bookingTravelOverrides() {
    return {
        email_time_tba:
            bookingEmailTimeTba
                ? bookingEmailTimeTba.checked
                : false,

        email_time:
            bookingEmailTime
                ? bookingEmailTime.value
                : '',

        email_duration_tba:
            bookingEmailDurationTba
                ? bookingEmailDurationTba.checked
                : false,

        email_duration:
            bookingEmailDuration
                ? bookingEmailDuration.value.trim()
                : ''
    };
}

function syncBookingTravelInputs() {
    if (bookingEmailTime && bookingEmailTimeTba) {
        bookingEmailTime.disabled =
            bookingEmailTimeTba.checked;
    }

    if (bookingEmailDuration && bookingEmailDurationTba) {
        bookingEmailDuration.disabled =
            bookingEmailDurationTba.checked;
    }
}

function applyBookingTravelControls(data) {
    if (bookingEmailTimeTba) {
        bookingEmailTimeTba.checked =
            Boolean(data.time_is_tba);
    }

    if (bookingEmailTime) {
        bookingEmailTime.value =
            data.email_time || '';
    }

    if (bookingVoucherTime) {
        bookingVoucherTime.textContent =
            data.voucher_time
                ? 'Voucher Time: ' + data.voucher_time
                : 'Voucher Time: Not set';
    }

    if (bookingTimeNote) {
        bookingTimeNote.textContent =
            data.time_note || '';
    }

    if (bookingEmailDurationTba) {
        bookingEmailDurationTba.checked =
            Boolean(data.duration_is_tba);
    }

    if (bookingEmailDuration) {
        bookingEmailDuration.value =
            data.duration || '';
    }

    if (bookingDurationSource) {
        bookingDurationSource.textContent =
            data.duration
                ? 'Suggested from ' + data.duration_source
                    + (data.duration_note ? '. ' + data.duration_note : '')
                : 'No duration found. Enter one or tick To Be Announced.';
    }

    syncBookingTravelInputs();
}

let bookingTravelRefreshTimer = null;
let bookingTravelRefreshSequence = 0;

function scheduleBookingTravelRefresh(delay) {
    clearTimeout(
        bookingTravelRefreshTimer
    );

    bookingTravelRefreshTimer =
        setTimeout(
            refreshBookingEmailPreview,
            delay || 0
        );
}

/*
 * Re-renders the email text with the sender's time / duration
 * choices. Only the subject and body change; the controls keep
 * whatever the sender typed.
 */
async function refreshBookingEmailPreview() {

    if (!bookingCurrentLeadId) {
        return;
    }

    const sequence =
        ++bookingTravelRefreshSequence;

    clearBookingEmailError();

    try {

        const response =
            await fetch(
                bookingEmailUrl(
                    bookingCurrentLeadId
                ),
                {
                    method: 'POST',

                    headers: {
                        'Content-Type':
                            'application/json',

                        'Accept':
                            'application/json',

                        'X-CSRF-TOKEN':
                            '{{ csrf_token() }}',

                        'X-Requested-With':
                            'XMLHttpRequest'
                    },

                    credentials:
                        'same-origin',

                    body:
                        JSON.stringify(
                            Object.assign(
                                { preview_only: true },
                                bookingTravelOverrides()
                            )
                        )
                }
            );

        const data =
            await response.json();

        if (
            !response.ok
            || !data.success
        ) {
            throw new Error(
                data.message
                || 'Unable to refresh email preview.'
            );
        }

        // A newer change has already been requested.
        if (
            sequence !== bookingTravelRefreshSequence
        ) {
            return;
        }

        bookingEmailSubject.value =
            data.subject || '';

        bookingEmailBeforePayment.textContent =
            data.body_before_payment || '';

        bookingEmailAfterPayment.textContent =
            data.body_after_payment || '';

    } catch (error) {

        console.error(
            'Booking email time preview error:',
            error
        );

        showBookingEmailError(
            error.message
            || 'Unable to refresh email preview.'
        );
    }
}

[bookingEmailTimeTba, bookingEmailDurationTba].forEach(
    function (checkbox) {
        checkbox?.addEventListener(
            'change',
            function () {
                syncBookingTravelInputs();
                scheduleBookingTravelRefresh(0);
            }
        );
    }
);

bookingEmailTime
    ?.addEventListener(
        'change',
        function () {
            scheduleBookingTravelRefresh(0);
        }
    );

bookingEmailDuration
    ?.addEventListener(
        'input',
        function () {
            scheduleBookingTravelRefresh(600);
        }
    );

/*
 * =============================================================
 * FINAL SEND
 * =============================================================
 */
confirmSendButton
    ?.addEventListener(
        'click',
        async function () {

            if (
                !validateBookingPayment()
            ) {
                return;
            }


            const button =
                this;


            const originalHtml =
                button.innerHTML;


            /*
             * IMPORTANT:
             *
             * total_amount is now included.
             *
             * It is only used to render this email.
             */
       const travelChoices =
    bookingTravelOverrides();

if (
    !travelChoices.email_time_tba
    && !travelChoices.email_time
) {
    showBookingEmailError(
        'Please enter a Ride Time or tick To Be Announced.'
    );

    return;
}

if (
    !travelChoices.email_duration_tba
    && !travelChoices.email_duration
) {
    showBookingEmailError(
        'Please enter a Duration or tick To Be Announced.'
    );

    return;
}

const payload = Object.assign(
    {
        payment_mode:
            bookingPaymentMode,

        total_amount:
            currentBookingTotalAmount()
    },
    travelChoices
);


            if (
                bookingPaymentMode
                    === 'payment_due'
            ) {
                payload.advance_amount =
                    parseBookingAmount(
                        advanceAmountInput
                            ?.value
                    );
            } else {
                payload.installments =
                    collectBookingInstallments();
            }


            button.disabled =
                true;


            button.innerHTML =
                '<i class="ri-loader-4-line animate-spin me-1"></i> Sending...';


            clearBookingEmailError();


            try {
                const response =
                    await fetch(
                        bookingEmailUrl(
                            bookingCurrentLeadId
                        ),
                        {
                            method:
                                'POST',

                            headers: {
                                'Content-Type':
                                    'application/json',

                                'Accept':
                                    'application/json',

                                'X-CSRF-TOKEN':
                                    '{{ csrf_token() }}',

                                'X-Requested-With':
                                    'XMLHttpRequest'
                            },

                            credentials:
                                'same-origin',

                            body:
                                JSON.stringify(
                                    payload
                                )
                        }
                    );


                const data =
                    await response
                        .json();


                if (
                    !response.ok
                    ||
                    !data.success
                ) {
                    let message =
                        data.message
                        ||
                        'Failed to send booking email.';


                    if (
                        data.errors
                    ) {
                        const firstError =
                            Object
                                .values(
                                    data.errors
                                )
                                .flat()
                                [0];


                        if (
                            firstError
                        ) {
                            message =
                                firstError;
                        }
                    }


                    throw new Error(
                        message
                    );
                }


                /*
                 * Existing registration-link
                 * behaviour remains.
                 */
                const displayLink =
                    data.short_link
                    ||
                    data.registration_link
                    ||
                    '';


                const registrationInput =
                    document
                        .getElementById(
                            'registration-link-input'
                        );


                const generateBtn =
                    document
                        .getElementById(
                            'generate-registration-link-btn'
                        );


                const registrationContainer =
                    document
                        .getElementById(
                            'registration-link-container'
                        );


                const copyButton =
                    document
                        .getElementById(
                            'copy-registration-link-btn'
                        );


                if (
                    displayLink
                    &&
                    registrationInput
                ) {
                    registrationInput.value =
                        displayLink;


                    if (
                        registrationContainer
                    ) {
                        registrationContainer
                            .style
                            .display =
                            'block';
                    }


                    if (
                        copyButton
                    ) {
                        copyButton
                            .style
                            .display =
                            'inline-block';
                    }
                }


                if (
                    generateBtn
                ) {
                    generateBtn.disabled =
                        true;


                    generateBtn.textContent =
                        'Link Generated';


                    generateBtn.setAttribute(
                        'aria-disabled',
                        'true'
                    );
                }


                closeBookingEmailModal();


                showSuccessMessage(
                    'send-booking-email',
                    data.message
                    ||
                    'Booking confirmation email sent successfully!'
                );

            } catch (
                error
            ) {
                console.error(
                    'Booking email send error:',
                    error
                );


                showBookingEmailError(
                    error.message
                    ||
                    'Error sending booking email.'
                );

            } finally {
                button.disabled =
                    false;


                button.innerHTML =
                    originalHtml;
            }

        }
    );


/*
 * =============================================================
 * CLOSE BUTTONS
 * =============================================================
 */
document
    .getElementById(
        'close-booking-email-preview-modal'
    )
    ?.addEventListener(
        'click',
        closeBookingEmailModal
    );


document
    .getElementById(
        'cancel-booking-email-preview'
    )
    ?.addEventListener(
        'click',
        closeBookingEmailModal
    );


/*
 * Close if actual dark backdrop is clicked.
 */
bookingEmailModal
    ?.addEventListener(
        'click',
        function (
            event
        ) {

            if (
                event.target
                    === bookingEmailModal
            ) {
                closeBookingEmailModal();
            }

        }
    );


/*
 * Escape closes popup.
 */
document
    .addEventListener(
        'keydown',
        function (
            event
        ) {

            if (
                event.key
                    !== 'Escape'
            ) {
                return;
            }


            if (
                bookingEmailModal
                &&
                !bookingEmailModal
                    .classList
                    .contains(
                        'hidden'
                    )
            ) {
                closeBookingEmailModal();
            }

        }
    );

        // Copy registration link functionality
        document.getElementById('copy-registration-link-btn').addEventListener('click', function() {
            const link = document.getElementById('registration-link-input').value;
            if (link) {
                copyToClipboard(link);
            }
        });

        // Load existing registration link on page load
        document.addEventListener('DOMContentLoaded', function() {
            const genBtn = document.getElementById('generate-registration-link-btn');
            const leadId = genBtn.getAttribute('data-lead-id');

            fetch(`{{ route('admin.leads.get-passenger-registration-link', ['lead' => ':lead']) }}`.replace(
                    ':lead', leadId))
                .then(response => response.json())
                .then(data => {
                    if (data.success && (data.link || data.short_link)) {
                        const displayLink = data.short_link || data.link;
                        document.getElementById('registration-link-input').value = displayLink;
                        document.getElementById('registration-link-container').style.display = 'block';
                        document.getElementById('copy-registration-link-btn').style.display = 'inline-block';

                        // Disable generate button because a link already exists
                        genBtn.disabled = true;
                        genBtn.textContent = 'Link Generated';
                        genBtn.setAttribute('aria-disabled', 'true');
                    }
                })
                .catch(error => {
                    console.log('No existing registration link found');
                });
        });

        // Copy to clipboard function
        function copyToClipboard(text) {
            if (!text) {
                text = document.getElementById('registration-link-input').value;
            }

            if (navigator.clipboard) {
                navigator.clipboard.writeText(text).then(function() {
                    showFollowupToastMessage('Registration link copied to clipboard!');
                }, function(err) {
                    console.error('Could not copy text: ', err);
                    fallbackCopyTextToClipboard(text);
                });
            } else {
                fallbackCopyTextToClipboard(text);
            }
        }

        function fallbackCopyTextToClipboard(text) {
            const textArea = document.createElement("textarea");
            textArea.value = text;
            textArea.style.top = "0";
            textArea.style.left = "0";
            textArea.style.position = "fixed";

            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();

            try {
                const successful = document.execCommand('copy');
                if (successful) {
                    showFollowupToastMessage('Registration link copied to clipboard!');
                } else {
                    console.error('Fallback: Oops, unable to copy');
                }
            } catch (err) {
                console.error('Fallback: Oops, unable to copy', err);
            }

            document.body.removeChild(textArea);
        }

        function showFollowupToastMessage(message) {
            document
                .querySelectorAll('.booking-success-toast')
                .forEach(function(existingToast) {
                    existingToast.remove();
                });

            const toastDiv = document.createElement('div');
            toastDiv.className = 'booking-success-toast fixed top-5 right-5 z-[10000] max-w-sm rounded-sm border border-emerald-200 bg-white px-4 py-3 text-sm text-emerald-800 shadow-lg';
            toastDiv.setAttribute('role', 'status');
            toastDiv.setAttribute('aria-live', 'polite');

            const content = document.createElement('div');
            content.className = 'flex items-start gap-3';

            const icon = document.createElement('i');
            icon.className = 'ri-checkbox-circle-line text-lg text-emerald-600';
            icon.setAttribute('aria-hidden', 'true');

            const text = document.createElement('div');
            text.className = 'min-w-0 flex-1';
            text.textContent = message;

            const closeButton = document.createElement('button');
            closeButton.type = 'button';
            closeButton.className = 'ms-2 text-lg leading-none text-emerald-700 hover:text-emerald-900';
            closeButton.setAttribute('aria-label', 'Close');
            closeButton.textContent = 'x';
            closeButton.addEventListener('click', function() {
                toastDiv.remove();
            });

            content.appendChild(icon);
            content.appendChild(text);
            content.appendChild(closeButton);
            toastDiv.appendChild(content);
            document.body.appendChild(toastDiv);

            setTimeout(function() {
                if (toastDiv && toastDiv.parentNode) {
                    toastDiv.parentNode.removeChild(toastDiv);
                }
            }, 3000);
        }
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const history = document.getElementById('lead-history-list');
            const historyToggle = document.getElementById('lead-history-toggle');

            if (history && historyToggle) {
                historyToggle.addEventListener('click', function () {
                    const expanded = history.classList.toggle('is-expanded');
                    historyToggle.textContent = expanded ? 'Show Less' : 'Show More';
                });
            }

            document.querySelectorAll('[data-workspace-editor]').forEach(function (trigger) {
                trigger.addEventListener('click', function () {
                    const editor = document.getElementById(trigger.dataset.workspaceEditor);
                    if (editor) {
                        editor.classList.add('is-open');
                        editor.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                });
            });

            const travelEditorList = document.getElementById('travel-segment-editor-list');
            const travelSegmentTemplate = document.getElementById('travel-segment-template');
            document.querySelectorAll('.lw-add-travel').forEach(function (trigger) {
                trigger.addEventListener('click', function () {
                    if (!travelEditorList || !travelSegmentTemplate) return;

                    const index = Number(travelEditorList.dataset.nextTripIndex || travelEditorList.children.length);
                    const fragment = travelSegmentTemplate.content.cloneNode(true);
                    const segment = fragment.querySelector('.lw-trip-editor');
                    segment.querySelectorAll('[name]').forEach(function (field) {
                        field.name = field.name.replace('__INDEX__', index);
                    });
                    segment.querySelector('[data-trip-number]').textContent = index + 1;
                    travelEditorList.appendChild(fragment);
                    travelEditorList.dataset.nextTripIndex = String(index + 1);
                    travelEditorList.lastElementChild.querySelector('input')?.focus();
                });
            });

            travelEditorList?.addEventListener('click', function (event) {
                const removeButton = event.target.closest('[data-remove-travel-segment]');
                if (removeButton) removeButton.closest('.lw-trip-editor')?.remove();
            });

            document.querySelectorAll('[data-close-workspace-editor]').forEach(function (trigger) {
                trigger.addEventListener('click', function () {
                    document.getElementById(trigger.dataset.closeWorkspaceEditor)?.classList.remove('is-open');
                });
            });

            // document.querySelector('[data-workspace-cancel-lead]')?.addEventListener('click', function () {
            //     const status = document.getElementById('status');
            //     if (!status || !window.confirm('Mark this lead as cancelled? Add a note, then save the follow-up to confirm.')) return;

            //     status.value = '2';
            //     document.getElementById('followup-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            //     window.setTimeout(function () { document.getElementById('notes')?.focus({ preventScroll: true }); }, 350);
            // });

            document.querySelectorAll('[data-followup-note]').forEach(function (chip) {
                chip.addEventListener('click', function () {
                    const notes = document.getElementById('notes');
                    if (!notes) return;

                    const note = chip.dataset.followupNote;
                    notes.value = notes.value.trim() ? notes.value.trim() + '\n' + note : note;
                    notes.focus();
                    chip.classList.add('is-active');
                });
            });

            const addFollowup = document.querySelector('[data-focus-followup]');
            if (addFollowup) {
                addFollowup.addEventListener('click', function (event) {
                    event.preventDefault();
                    document.getElementById('workspace-followup-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    window.setTimeout(function () {
                        document.getElementById('notes')?.focus({ preventScroll: true });
                    }, 400);
                });
            }

            document.querySelectorAll('[data-filter-select]').forEach(function (searchInput) {
                const select = document.getElementById(searchInput.dataset.filterSelect);
                if (!select) return;

                searchInput.addEventListener('input', function () {
                    const query = searchInput.value.trim().toLowerCase();
                    Array.from(select.options).forEach(function (option) {
                        option.hidden = query !== '' && !option.textContent.toLowerCase().includes(query);
                    });
                });
            });

            const productEditor = document.getElementById('services-editor-products');
            const serviceEditor = document.getElementById('services-editor-services');
            const existingServices = document.getElementById('services');
            const existingExtraServices = document.getElementById('extra_services');
            const workspaceExtraServicePickers = Array.from(document.querySelectorAll('[data-extra-services-proxy]'));
            const serviceProductMap = @json($workspaceServiceProductMap);
            const hasSelect2 = typeof $ !== 'undefined' && $.fn.select2;
            const initialiseSearchableSelect = function (select, placeholder) {
                if (!hasSelect2 || !select) return;
                const $select = $(select);
                if ($select.hasClass('select2-hidden-accessible')) {
                    $select.select2('destroy');
                }
                $select.select2({ placeholder: placeholder, allowClear: true, width: '100%' });
            };

            const refreshExtraServicePickers = function () {
                if (!existingExtraServices) return;
                const selectedValues = new Set(Array.from(existingExtraServices.selectedOptions).map(function (option) { return option.value; }));

                workspaceExtraServicePickers.forEach(function (picker) {
                    picker.innerHTML = existingExtraServices.innerHTML;
                    Array.from(picker.options).forEach(function (option) {
                        option.selected = selectedValues.has(option.value);
                    });
                    if (hasSelect2 && $(picker).hasClass('select2-hidden-accessible')) {
                        $(picker).trigger('change.select2');
                    }
                });
            };

            if (existingExtraServices && workspaceExtraServicePickers.length) {
                refreshExtraServicePickers();
                workspaceExtraServicePickers.forEach(function (picker) {
                    const applySelection = function () {
                        markPricingSelectionTouched();
                        const selectedValues = new Set(Array.from(picker.selectedOptions).map(function (option) { return option.value; }));
                        Array.from(existingExtraServices.options).forEach(function (option) {
                            option.selected = selectedValues.has(option.value);
                        });
                        existingExtraServices.dispatchEvent(new Event('change', { bubbles: true }));
                    };
                    picker.addEventListener('change', event => {
                        if (event.isTrusted) applySelection();
                    });
                    if (hasSelect2) {
                        $(picker).on('select2:select.pricing select2:unselect.pricing select2:clear.pricing',
                            applySelection);
                    }
                });
                new MutationObserver(refreshExtraServicePickers).observe(existingExtraServices, { childList: true, subtree: true, attributes: true });
            }

            if (productEditor && serviceEditor) {
                const allServiceOptions = Array.from(serviceEditor.options).filter(function (option) { return option.value !== ''; });
                const syncServiceWithExistingFollowup = function (isInitialSync) {
                    if (!existingServices) return;
                    const selectedServiceId = serviceEditor.value;
                    const storedServiceIds = Array.from(existingServices.selectedOptions).map(function (option) { return option.value; });
                    // On page load the editor only mirrors the stored booking. When it shows no
                    // service, or the same one, keep the stored selection and pricing: a change
                    // event here would rebuild the breakdown and reset the booking total.
                    if (isInitialSync && (!selectedServiceId
                        || (storedServiceIds.length === 1 && storedServiceIds[0] === selectedServiceId))) {
                        window.setTimeout(refreshExtraServicePickers, 0);
                        return;
                    }
                    Array.from(existingServices.options).forEach(function (option) {
                        option.selected = option.value === selectedServiceId;
                    });
                    existingServices.dispatchEvent(new Event('change', { bubbles: true }));
                    window.setTimeout(refreshExtraServicePickers, 0);
                };
                const filterServicesForProduct = function () {
                    const productId = productEditor.value;
                    const selectedServiceId = serviceEditor.value;

                    // Select2 keeps its own rendered choice. Destroy it before replacing
                    // options, otherwise an old service can remain visible after a product
                    // change even though it is no longer a valid mapped service.
                    if (hasSelect2 && $(serviceEditor).hasClass('select2-hidden-accessible')) {
                        $(serviceEditor).select2('destroy');
                    }

                    serviceEditor.innerHTML = '<option value="">Select a service</option>';
                    allServiceOptions
                        .filter(function (option) {
                            return productId && (serviceProductMap[String(option.value)] || []).includes(String(productId));
                        })
                        .forEach(function (option) {
                            serviceEditor.appendChild(option.cloneNode(true));
                        });

                    serviceEditor.disabled = !productId;
                    if (selectedServiceId && Array.from(serviceEditor.options).some(function (option) { return option.value === selectedServiceId; })) {
                        serviceEditor.value = selectedServiceId;
                    }

                    initialiseSearchableSelect(serviceEditor, 'Search and select a service');
                };

                filterServicesForProduct();
                // The workspace displays the lead's current service.  Make the
                // submitted follow-up selector match it immediately, so the original
                // Add Follow-up extra-service picker filters against the same service.
                syncServiceWithExistingFollowup(true);
                const handleProductEditorChange = function () {
                    markPricingSelectionTouched();
                    filterServicesForProduct();
                    syncServiceWithExistingFollowup();
                };
                const handleServiceEditorChange = function () {
                    markPricingSelectionTouched();
                    syncServiceWithExistingFollowup();
                };
                productEditor.addEventListener('change', event => {
                    if (event.isTrusted) handleProductEditorChange();
                });
                serviceEditor.addEventListener('change', event => {
                    if (event.isTrusted) handleServiceEditorChange();
                });
                initialiseSearchableSelect(productEditor, 'Search and select a product');

                // Select2 events are bound explicitly as well as the native change event.
                // This makes the dependent list refresh immediately for mouse, keyboard,
                // clear-icon, and search-result selections.
                if (hasSelect2) {
                    $(productEditor).on('select2:select.workspace-product select2:clear.workspace-product', handleProductEditorChange);
                    $(serviceEditor).on('select2:select.workspace-service select2:clear.workspace-service', handleServiceEditorChange);
                }
            }

            workspaceExtraServicePickers.forEach(function (picker) {
                initialiseSearchableSelect(picker, 'Search and select extra services');
            });

            if (hasSelect2) {
                document.querySelectorAll('.lw-select-search').forEach(function (searchInput) {
                    searchInput.hidden = true;
                });
            }
        });
    </script>
@endpush
