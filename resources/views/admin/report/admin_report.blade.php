@extends('admin.layouts.header')
@section('content')
@php
    $currentUserType =
        auth()->user()?->authorizationRole();

    $canRequestLeads =
        in_array(
            $currentUserType,
            \App\Models\UserType::SALES_ROLES,
            true
        );

    $pendingTransfersByLead =
        $pendingTransfersByLead ?? collect();

    $salesTransferUsers =
        $salesTransferUsers ?? collect();
@endphp
<!-- Page Header -->
<div class="block justify-between page-header md:flex">
  <div>
    <h3
      class="!text-defaulttextcolor dark:!text-defaulttextcolor/70 dark:text-white dark:hover:text-white text-[1.125rem] font-semibold">
      Report</h3>
  </div>
  <ol class="flex items-center whitespace-nowrap min-w-0">
    <li
      class="text-[0.813rem] text-defaulttextcolor font-semibold hover:text-primary dark:text-[#8c9097] dark:text-white/50 "
      aria-current="page">Report
    </li>
  </ol>
    @if($canRequestLeads)
    <div class="flex flex-wrap gap-2">
        <button
            type="submit"
            form="bulk-lead-request-form"
            class="ti-btn ti-btn-primary ti-btn-sm"
            onclick="return prepareBulkLeadRequestSubmit();"
        >
            Request Selected Leads
        </button>

        <button
            type="button"
            class="ti-btn ti-btn-info-full ti-btn-sm"
            id="open-lead-transfer-offer-modal"
        >
            Transfer Selected Leads
        </button>
    </div>
@endif
</div>
<!-- Page Header Close -->

<div class="grid grid-cols-12 gap-6">
  <div class="col-span-12">
    <div class="box">
      <div class="box-header">
        <div class="box-title">
          Search Filters
        </div>
        <button type="button" class="ti-btn ti-btn-sm ti-btn-outline-primary" id="toggle-filters">
          <i class="ti ti-chevron-up" id="filter-icon"></i>
        </button>
      </div>
      <div class="box-body" id="filter-section">
        <form class="ti-custom-validation view-client-filters" method="GET" action="{{ route('admin.report') }}"
          id="filter-form" novalidate>
          <div class="grid grid-cols-12 sm:gap-6 flex items-center">
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="from-date" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">From Service Date</label>
              <input type="date" name="from_date" class="ti-form-input rounded-sm form-control-sm" id="from-date"
                value="{{ request('from_date') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="to-date" class="ti-form-label  dark:text-defaulttextcolor/70 mb-0">To Service Date</label>
              <input type="date" name="to_date" class="ti-form-input rounded-sm form-control-sm" id="to-date"
                value="{{ request('to_date') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="from-date" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">From Created Date</label>
              <input type="date" name="from_create_date" class="ti-form-input rounded-sm form-control-sm"
                id="from-create-date" value="{{ request('from_create_date') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="to-date" class="ti-form-label  dark:text-defaulttextcolor/70 mb-0">To Created Date</label>
              <input type="date" name="to_create_date" class="ti-form-input rounded-sm form-control-sm"
                id="to-create-date" value="{{ request('to_create_date') }}">
            </div>

            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-placeholder"
                class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Representative</label>
              <select name="representative_user_id" class="js-example-basic-single w-full form-control-sm">
                <option value="">Select Representative</option>
                @if(isset($staff))
                @foreach ($staff as $user)
                <option value="{{ $user->id }}" {{ request('representative_user_id')==$user->id ? 'selected' : '' }}>
                  {{ $user->name }}</option>
                @endforeach
                @endif
              </select>
            </div>

            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-placeholder" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Products</label>
              <select name="product_id" class="js-example-basic-single w-full form-control-sm">
                <option value="">Select Product</option>
                @if(isset($products))
                @foreach ($products as $product)
                <option value="{{ $product->id }}" {{ request('product_id')==$product->id ? 'selected' : '' }}>
                  {{ $product->product }}</option>
                @endforeach
                @endif
              </select>
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-placeholder" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Status</label>
              <select name="status" class="ti-form-select rounded-sm form-control-sm">
                <option value="">Select Status</option>
                @foreach ($statusArray as $key=>$statusOption)
                <option value="{{ $key }}" {{ request('status')==$key && request('status') !='' ? 'selected' : '' }}>
                  {{ $statusOption }}
                  @endforeach
              </select>
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-label" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Name</label>
              <input type="text" name="name" class="ti-form-input rounded-sm form-control-sm" id="input"
                value="{{ request('name') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-label" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Email</label>
              <input type="text" name="email" class="ti-form-input rounded-sm form-control-sm" id="input-label"
                value="{{ request('email') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <label for="input-placeholder" class="ti-form-label dark:text-defaulttextcolor/70 mb-0">Phone</label>
              <input type="text" name="phone" class="ti-form-input rounded-sm form-control-sm" id="input-placeholder"
                value="{{ request('phone') }}">
            </div>
            <div class="xl:col-span-2 lg:col-span-6 md:col-span-6 sm:col-span-12 col-span-12">
              <div class="flex gap-2">
                <button type="submit" class="ti-btn bg-theme ti-btn-primary-full !py-1 !px-2">Apply Filters
                </button>
                <button type="button" class="ti-btn ti-btn-outline-secondary !py-1 !px-2" onclick="clearFilters()">
                  <i class="ri-refresh-line"></i>
                </button>
              </div>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<div class="grid grid-cols-12 gap-6">
  <div class="xl:col-span-12 col-span-12">
    <form
    method="POST"
    action="{{ route('admin.leads.transfer.bulk') }}"
    id="bulk-lead-request-form"
>
    @csrf
    <div class="box custom-box">
      <div class="box-header flex justify-between items-center">
        <div class="box-title">Report</div>
        @if(empty($hidePaymentColumns))
        <div class="export-buttons flex gap-2 mb-3">
          <button type="button" class="ti-btn ti-btn-success-full ti-btn-sm export-excel-btn" title="Export to Excel">
            <i class="ri-file-excel-line"></i>
          </button>
          <button type="button" class="ti-btn ti-btn-info-full ti-btn-sm export-csv-btn" title="Export to CSV">
            <i class="ri-file-text-line"></i>
          </button>
        </div>
        @endif
      </div>
      <div class="box-body">
        @php
        $hasFilters = (
        request()->filled('from_date') || request()->filled('to_date') ||
        request()->filled('from_create_date') || request()->filled('to_create_date') ||
        request()->filled('representative_user_id') || request()->filled('product_id') ||
        (request()->has('status') && request('status') !== '') ||
        request()->filled('name') || request()->filled('email') || request()->filled('phone') ||
        request()->filled('service_name')
        );
        @endphp

        @if (!$hasFilters)
        <div class="alert alert-info text-center">
          <i class="ri-information-line me-2"></i>
          Please apply at least one filter to view the report.
        </div>
        @elseif(isset($payments) && count($payments) > 0)
        <div class="table-responsive">
          <table class="table display responsive nowrap table-datatable" width="100%">
            <thead class="bg-primary text-white">
              <tr class="border-b border-defaultborder">
                @if($canRequestLeads)
                  <th>
                      Select
                  </th>
                @endif
                <th data-priority="1">S.No</th>
                <th data-priority="2">Name</th>
                <th data-priority="3">Email</th>
                <th data-priority="5">Phone</th>
                <th data-priority="6">Assigned</th>
                <th data-priority="7">Next Follow Up</th>
                <th data-priority="8">Created Date</th>
                <th data-priority="9">Service Date</th>
                @if(empty($hidePaymentColumns))
                <th data-priority="10">Status</th>
                 @endif
                <th data-priority="11">Products</th>
                <th data-priority="12">Last Update</th>
                @if(empty($hidePaymentColumns))
                <th data-priority="13">Pending Amount</th>
                <th data-priority="14">Total Customer Amount</th>
                @endif
                <th class="text-center" style="min-width: 150px;">
                  Action
              </th>
              </tr>
            </thead>
            <tbody>
              @foreach ($payments as $key => $payment)
              @php
              $enquiry = App\Models\Lead::with(['client', 'representative', 'rideSegments'])->find($payment->lead_id);
              $leadOwnerId = $payment->representative_user_id ?? optional($enquiry)->representative_user_id;
              $pendingTransfer = $pendingTransfersByLead->get($payment->lead_id);
              $isOwnLead = (string) $leadOwnerId === (string) auth()->id();
              $isUnassigned = empty($leadOwnerId);
              $firstSegment = ($enquiry && $enquiry->rideSegments->count() > 0)
                  ? $enquiry->rideSegments->first()
                  : null;
              $lastSegment = ($enquiry && $enquiry->rideSegments->count() > 0)
                  ? $enquiry->rideSegments->last()
                  : null;
              $serviceDateOrder = ($firstSegment && $firstSegment->from_date)
                  ? \Carbon\Carbon::parse($firstSegment->from_date)->format('Y-m-d H:i:s')
                  : '0000-00-00 00:00:00';
              $canRequestThisLead =
                  $canRequestLeads
                  &&
                  !$isOwnLead
                  &&
                  !$isUnassigned
                  &&
                  !$pendingTransfer;

              $canOfferThisLead =
                  $canRequestLeads
                  &&
                  $isOwnLead
                  &&
                  !$isUnassigned
                  &&
                  !$pendingTransfer;

              $canSelectThisLead =
                  $canRequestThisLead
                  ||
                  $canOfferThisLead;

              $leadSelectionMode =
                  $canOfferThisLead
                      ? 'offer'
                      : (
                          $canRequestThisLead
                              ? 'request'
                              : ''
                      );
              @endphp
              <tr class="border-b border-defaultborder">
                 @if($canRequestLeads)
                <td>
                    <input
                        type="checkbox"
                        name="lead_ids[]"
                        value="{{ $payment->lead_id }}"
                        class="form-check-input lead-request-checkbox"
                        data-transfer-mode="{{ $leadSelectionMode }}"
                        {{ $canSelectThisLead ? '' : 'disabled' }}
                    >
                </td>
            @endif
                <td class="text-center">{{ $key + 1 }}</td>
                <td>{{ $payment->first_name }}</td>
                <td>{{ $payment->email }}</td>
                <td class="text-center">{{ $payment->phone_number }}</td>
                <td>
                  @if ($enquiry && $enquiry->representative)
                  {{ $enquiry->representative->name }}
                  @else
                  N/A
                  @endif
                </td>
                <td class="text-center"
                  data-order="{{ $payment->next_followup_date ? $payment->next_followup_date->format('Y-m-d H:i:s') : '0000-00-00 00:00:00' }}">
                  @if ($payment->next_followup_date)
                  {{ $payment->next_followup_date->format('d-m-Y H:i') }}
                  @else
                  N/A
                  @endif
                </td>
                <td class="text-center"
                  data-order="{{ $enquiry && $enquiry->created_at ? $enquiry->created_at->format('Y-m-d H:i:s') : '0000-00-00 00:00:00' }}">
                  {{ $enquiry && $enquiry->created_at ? date('d-m-Y', strtotime($enquiry->created_at)) : 'N/A' }}</td>
                <td data-order="{{ $serviceDateOrder }}">
                  @if ($firstSegment && $lastSegment)
                  From: {{ $firstSegment->from_date ? date('d-m-Y', strtotime($firstSegment->from_date)) : 'N/A' }} To:
                  {{ $lastSegment->to_date ? date('d-m-Y', strtotime($lastSegment->to_date)) : 'N/A' }}
                  @else
                  N/A
                  @endif
                </td>
                 @if(empty($hidePaymentColumns))
                <td class="text-center">
                  @php $status = $payment->status ?? null; @endphp
                  @if ($status === 0)
                  <span class="badge bg-secondary/10 text-secondary">Initiated</span>
                  @elseif($status === 1)
                  <span class="badge bg-success/10 text-success">Active</span>
                  @elseif($status === 2)
                  <span class="badge bg-danger/10 text-danger">Cancelled</span>
                  @elseif($status === 3)
                  <span class="badge bg-primary/10 text-primary">Full Payment Received</span>
                  @elseif($status === 4)
                  <span class="badge bg-warning/10 text-warning">Partial Payment Received</span>
                  @elseif($status === 5)
                  <span class="badge bg-info/10 text-info">Ride Completed</span>
                  @elseif($status === 6)
                  <span class="badge bg-default/10 text-default">Pending</span>
                  @elseif($status === 7)
                  <span class="badge bg-light/10 text-light">Rescheduled</span>
                  @elseif($status === 8)
                  <span class="badge bg-warning/10 text-warning">Approved</span>
                  @elseif($status === 9)
                  <span class="badge bg-danger/10 text-danger">Rejected</span>
                  @else
                  <span class="badge bg-default/10 text-default">N/A</span>
                  @endif
                </td>
                 @endif
                <td>
                  @php $productNames = $enquiry->product_names ?? []; @endphp
                  @if (!empty($productNames) && is_array($productNames))
                  {{ implode(', ', $productNames) }}
                  @else
                  N/A
                  @endif
                </td>
                <td
                  data-order="{{ $enquiry && $enquiry->updated_at ? $enquiry->updated_at->format('Y-m-d H:i:s') : '0000-00-00 00:00:00' }}">
                  {{ $enquiry && $enquiry->updated_at ? $enquiry->updated_at->format('d-m-Y H:i:s') : 'N/A' }}
                </td>
                @php
                $received = (float) $payment->received_amount;
                $total = (float) $payment->total_amount;
                @endphp
                @if(empty($hidePaymentColumns))
               <td>{{ number_format($payment->customer_pending_amount, 2) }}</td>
                <td>{{ isset($total) ? number_format($total,2) : 0}}</td>
                @endif
                 <td class="text-center whitespace-nowrap" style="min-width: 150px;">

                @if(!$canRequestLeads)

                    <span class="text-muted">
                        -
                    </span>

                @elseif($isOwnLead)

                    <div class="inline-flex items-center justify-center gap-2">

                        <span class="badge bg-success/10 text-success" style="width: auto;">
                            Your Lead
                        </span>

                        @if(!$pendingTransfer)
                            <button
                                type="button"
                                class="ti-btn ti-btn-sm ti-btn-info-full inline-flex items-center justify-center gap-1 whitespace-nowrap !px-3 !py-1.5 !text-white open-lead-transfer-offer-btn"
                                data-lead-id="{{ $payment->lead_id }}"
                                style="width: auto;"
                            >
                                <i class="ri-share-forward-line"></i>
                                Transfer
                            </button>
                        @endif

                    </div>

                @elseif($isUnassigned)

                    <span class="badge bg-default/10 text-default">
                        Unassigned
                    </span>

                @elseif($pendingTransfer)

                    @if(
                        (string) $pendingTransfer->requested_by
                        ===
                        (string) auth()->id()
                    )

                        <span class="badge bg-warning/10 text-warning">
                            Requested
                        </span>

                    @else

                        <span class="badge bg-warning/10 text-warning">
                            Transfer Pending
                        </span>

                    @endif

                @else

                    <button
                        type="submit"
                        formaction="{{ route(
                            'admin.leads.transfer.store',
                            $payment->lead_id
                        ) }}"
                        formmethod="POST"
                        class="ti-btn ti-btn-sm ti-btn-primary-full inline-flex items-center justify-center gap-1 whitespace-nowrap !px-3 !py-1.5 !text-white"
                        style="min-width: 112px; background-color: #3158b8;"
                        onclick="return confirm(
                            'Request this lead for yourself?'
                        );"
                    >
                        <i class="ri-send-plane-line"></i>
                        Request Lead
                    </button>

                @endif

            </td>
              </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @else
        <div class="alert alert-warning text-center">
          <i class="ri-error-warning-line me-2"></i>
          No records found matching your criteria.
        </div>
        @endif
      </div>
    </div>
</form>
  </div>
</div>

@if($canRequestLeads)
<div
  id="lead-transfer-offer-modal"
  class="hs-overlay hidden ti-modal"
  tabindex="-1"
>
  <div class="hs-overlay-open:mt-7 ti-modal-box mt-0 ease-out">
    <div class="ti-modal-content">
      <div class="ti-modal-header">
        <h6 class="modal-title">
          Transfer Leads
        </h6>
        <button
          type="button"
          class="hs-dropdown-toggle !text-[1rem] !font-semibold !text-defaulttextcolor"
          data-hs-overlay="#lead-transfer-offer-modal"
        >
          <span class="sr-only">Close</span>
          <i class="ri-close-line"></i>
        </button>
      </div>

      <form
        method="POST"
        action="{{ route('admin.leads.transfer.offer-bulk') }}"
        id="lead-transfer-offer-form"
      >
        @csrf

        <div class="ti-modal-body">
          <div class="mb-4">
            <label for="lead-transfer-to-user" class="ti-form-label">
              Transfer To
            </label>
            <select
              name="representative_user_id"
              id="lead-transfer-to-user"
              class="form-control"
              required
            >
              <option value="">Select Sales User</option>
              @foreach($salesTransferUsers as $salesTransferUser)
                <option value="{{ $salesTransferUser->id }}">
                  {{ $salesTransferUser->name }}
                  @if($salesTransferUser->userType)
                    ({{ $salesTransferUser->userType->user_type }})
                  @endif
                </option>
              @endforeach
            </select>
          </div>

          <div class="mb-4">
            <label for="lead-transfer-reason" class="ti-form-label">
              Remark / Reason
            </label>
            <textarea
              name="reason"
              id="lead-transfer-reason"
              class="form-control"
              rows="4"
              maxlength="1000"
              placeholder="Enter transfer reason"
            ></textarea>
          </div>

          <div
            id="lead-transfer-offer-selected-count"
            class="text-sm text-defaulttextcolor dark:text-white/70"
          >
            0 lead(s) selected.
          </div>

          <div id="lead-transfer-offer-inputs"></div>
        </div>

        <div class="ti-modal-footer">
          <button
            type="button"
            class="ti-btn ti-btn-light"
            data-hs-overlay="#lead-transfer-offer-modal"
          >
            Cancel
          </button>

          <button
            type="submit"
            class="ti-btn ti-btn-primary"
          >
            <i class="ri-share-forward-line me-1"></i>
            Send Transfer Request
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
@endif

@endsection
@push('scripts')
<script>
  (function() {
    function getCheckedLeadBoxes(mode) {
      return Array.from(document.querySelectorAll('.lead-request-checkbox:checked'))
        .filter(function(checkbox) {
          return !checkbox.disabled && checkbox.dataset.transferMode === mode;
        });
    }

    function setLeadTransferOfferInputs(leadIds) {
      const holder = document.getElementById('lead-transfer-offer-inputs');
      const countLabel = document.getElementById('lead-transfer-offer-selected-count');

      if (!holder) {
        return;
      }

      holder.innerHTML = '';

      leadIds.forEach(function(leadId) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'lead_ids[]';
        input.value = leadId;
        holder.appendChild(input);
      });

      if (countLabel) {
        countLabel.textContent = leadIds.length + ' lead(s) selected.';
      }
    }

    function openLeadTransferOfferModal(leadIds) {
      if (!leadIds.length) {
        alert('Please select your own leads for transfer.');
        return;
      }

      setLeadTransferOfferInputs(leadIds);

      const modal = document.querySelector('#lead-transfer-offer-modal');

      if (
        window.HSOverlay
        &&
        typeof HSOverlay.open === 'function'
      ) {
        HSOverlay.open(modal);
      } else if (modal) {
        modal.classList.remove('hidden');
      }
    }

    window.prepareBulkLeadRequestSubmit = function() {
      const allChecked = Array.from(
        document.querySelectorAll('.lead-request-checkbox:checked')
      );
      const requestBoxes = getCheckedLeadBoxes('request');
      const offerBoxes = allChecked.filter(function(checkbox) {
        return checkbox.dataset.transferMode !== 'request';
      });

      if (!requestBoxes.length) {
        alert('Please select leads assigned to another sales user.');
        return false;
      }

      offerBoxes.forEach(function(checkbox) {
        checkbox.disabled = true;
      });

      const confirmed = confirm('Request all selected leads?');

      if (!confirmed) {
        offerBoxes.forEach(function(checkbox) {
          checkbox.disabled = false;
        });
      }

      return confirmed;
    };

    document.addEventListener('DOMContentLoaded', function() {
      const bulkTransferButton =
        document.getElementById('open-lead-transfer-offer-modal');

      if (bulkTransferButton) {
        bulkTransferButton.addEventListener('click', function() {
          const leadIds = getCheckedLeadBoxes('offer')
            .map(function(checkbox) {
              return checkbox.value;
            });

          openLeadTransferOfferModal(leadIds);
        });
      }

      document.querySelectorAll('.open-lead-transfer-offer-btn')
        .forEach(function(button) {
          button.addEventListener('click', function() {
            openLeadTransferOfferModal([
              button.dataset.leadId
            ]);
          });
        });

      const offerForm =
        document.getElementById('lead-transfer-offer-form');

      if (offerForm) {
        offerForm.addEventListener('submit', function(event) {
          const leadInputs = offerForm.querySelectorAll(
            'input[name="lead_ids[]"]'
          );

          if (!leadInputs.length) {
            event.preventDefault();
            alert('Please select your own leads for transfer.');
          }
        });
      }
    });
  })();
</script>
<script>
  $(document).ready(function() {
            let currentLeadId = null;
 
            function showToast(type, message) {
                const toast = document.createElement('div');
                toast.className = `fixed top-4 right-4 z-50 px-4 py-2 rounded-md text-white ${
                type === 'success' ? 'bg-green-500' : 'bg-red-500'
            }`;
                toast.textContent = message;
                document.body.appendChild(toast);
                setTimeout(() => toast.remove(), 3000);
            }
        });
</script>
<script>
  $(document).ready(function() {
  
            function showToast(type, message) {
                const toast = document.createElement('div');
                toast.className = `fixed top-4 right-4 z-50 px-4 py-2 rounded-md text-white ${
                type === 'success' ? 'bg-green-500' : 'bg-red-500'
            }`;
                toast.textContent = message;
                document.body.appendChild(toast);
                setTimeout(() => toast.remove(), 3000);
            }
        });
</script>

<script>
  $(document).ready(function() {
            // Initialize DataTable (use existing initialization from header/custom.js if present)
            var leadsTable = $('.table-datatable').DataTable();

      // Ensure Buttons are available for this DataTable instance. Some pages initialize
      // DataTables without buttons (global init in header/custom.js). To make the
      // external export buttons (.export-*-btn) work we create invisible Buttons
      // for this instance if they don't already exist.
      try {
        var needButtons = false;

        if (typeof leadsTable.buttons !== 'function') {
          needButtons = true;
        } else {
          // buttons() exists — check if any are registered
          try {
            if (leadsTable.buttons().count() === 0) needButtons = true;
          } catch (err) {
            needButtons = true;
          }
        }

        if (needButtons) {
          new $.fn.dataTable.Buttons(leadsTable, {
            buttons: [
              { extend: 'excel', title: 'Report Export - ' + new Date().toLocaleDateString() },
              { extend: 'csv', title: 'Report Export - ' + new Date().toLocaleDateString() },
              { extend: 'pdf', orientation: 'landscape', pageSize: 'A4', title: 'Report Export - ' + new Date().toLocaleDateString() },
              { extend: 'print', title: 'Report Export - ' + new Date().toLocaleDateString() }
            ]
          });

          // Append the buttons container to a hidden element so it exists in DOM
          // (required for .button(...).trigger() to work) but doesn't show UI.
          var hiddenContainer = $('<div style="display:none;" />').appendTo('body');
          leadsTable.buttons().container().appendTo(hiddenContainer);
        }
      } catch (e) {
        // If anything goes wrong, at least log to console (no breaking the page)
        console.error('DataTable buttons init error:', e);
      }

            // Custom export button handlers - connect your buttons to DataTable export functions
            $('.export-excel-btn').on('click', function() {
              // trigger the excel button (named by Buttons extension)
              try { leadsTable.button('.buttons-excel').trigger(); } catch (e) { console.error(e); }
            });

            $('.export-csv-btn').on('click', function() {
              try { leadsTable.button('.buttons-csv').trigger(); } catch (e) { console.error(e); }
            });

            $('.export-pdf-btn').on('click', function() {
              try { leadsTable.button('.buttons-pdf').trigger(); } catch (e) { console.error(e); }
            });

            $('.export-print-btn').on('click', function() {
              try { leadsTable.button('.buttons-print').trigger(); } catch (e) { console.error(e); }
            });
        });
</script>
<script>
  window.addEventListener('DOMContentLoaded', () => {
            const containers = document.querySelectorAll('.followup-history');

            containers.forEach(container => {
                if (container.scrollHeight > 150) {
                    container.style.height = '150px';
                    container.style.overflowY = 'auto';
                } else {
                    container.style.height = 'auto';
                    container.style.overflowY = 'visible';
                }
            });
        });

        function clearFilters() {
            $('#filter-form')[0].reset();
            window.location.href = {!! json_encode(route('admin.report')) !!};
        }

        // Toggle filters
        $(document).ready(function() {
            const filterSection = $('#filter-section');
            const icon = $('#filter-icon');

             
            icon.removeClass('ti-chevron-up').addClass('ti-chevron-down');

            $('#toggle-filters').on('click', function() {
                if (filterSection.is(':visible')) {
                    filterSection.slideUp();
                    icon.removeClass('ti-chevron-up').addClass('ti-chevron-down');
                } else {
                    filterSection.slideDown();
                    icon.removeClass('ti-chevron-down').addClass('ti-chevron-up');
                }
            });
        });
</script>

@endpush
