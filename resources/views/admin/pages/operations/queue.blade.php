@extends('admin.layouts.header')

@section('content')
    @php
        $filters = $filters ?? [];
        $operationUsers = $operationUsers ?? collect();
        $caseStatuses = $caseStatuses ?? [];
        $tableId = 'operations-queue-table';
        $queueLabel = ucfirst(str_replace('_', ' ', $type));
    @endphp

    <!-- Page Header -->
    <div class="block justify-between page-header md:flex">
        <div>
            <h3
                class="!text-defaulttextcolor dark:!text-defaulttextcolor/70 dark:text-white dark:hover:text-white text-[1.125rem] font-semibold">
                {{ $queueLabel }} Queue
            </h3>
            <p class="text-[0.75rem] text-gray-500 mt-1">
                Completing this queue item only closes the Operations case.
            </p>
        </div>
    </div>

    @if (session('success'))
        <div class="alert alert-success mb-4">{{ session('success') }}</div>
    @endif

    @if (session('error'))
        <div class="alert alert-danger mb-4">{{ session('error') }}</div>
    @endif

    @include('admin.pages.operations.partials.lead-filters', [
        'filterAction' => route('admin.operations.queue', $type),
        'dateLabel' => 'Opened',
    ])

  
<div class="{{ $type === 'cancelled' ? 'cancelled-queue-clean' : '' }}">
    @include('admin.pages.operations.partials.case-table', [
        'mode' => 'queue',
        'listTitle' => $queueLabel . ' List',
        'emptyMessage' => 'No pending records.',
    ])
</div>

    @include('admin.pages.operations.partials.complete-modal')
    @include('admin.pages.operations.partials.lead-table-assets')



<style>
/* ==========================================
   CANCELLED QUEUE - RESPONSIVE TABLE
   Scoped to Cancelled Queue only
========================================== */

/* Common */
.cancelled-queue-clean table.lead-datatable td:last-child .ti-btn {
    display: flex !important;
    align-items: center;
    justify-content: center;
    width: 100% !important;
    min-width: 0 !important;
    height: 40px;
    margin: 0 !important;
    padding: 0 8px;
    box-sizing: border-box;
    font-size: 12px;
    line-height: 1.2;
    white-space: nowrap !important;
    overflow-wrap: normal !important;
    text-align: center;
}

.cancelled-queue-clean .lead-service-preview {
    width: auto;
    max-width: 100%;
    white-space: normal;
    overflow-wrap: anywhere;
}

/* Desktop */
@media (min-width: 1024px) {
    .cancelled-queue-clean .table-responsive,
    .cancelled-queue-clean .dataTables_wrapper {
        width: 100%;
        max-width: 100%;
        overflow-x: visible;
    }

    .cancelled-queue-clean table.lead-datatable {
        width: 100% !important;
        table-layout: fixed;
        border-collapse: collapse;
        white-space: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable th,
    .cancelled-queue-clean table.lead-datatable td {
        white-space: normal !important;
        overflow-wrap: anywhere;
        vertical-align: middle;
        padding: 10px 8px;
        font-size: 12px;
    }

    .cancelled-queue-clean table.lead-datatable th:first-child {
        width: 5%;
    }

    .cancelled-queue-clean table.lead-datatable th:last-child {
        width: 23%;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child {
        overflow-wrap: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2,
    .cancelled-queue-clean table.lead-datatable td:last-child > form {
        display: inline-flex !important;
        width: calc(50% - 5px);
        min-width: 0;
        margin: 0 !important;
        vertical-align: middle;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2 {
        margin-right: 6px !important;
    }
}

/* Tablet: readable table with horizontal scroll */
@media (min-width: 768px) and (max-width: 1023.98px) {
    .cancelled-queue-clean .table-responsive,
    .cancelled-queue-clean .dataTables_wrapper {
        width: 100%;
        max-width: 100%;
        overflow-x: auto !important;
    }

    .cancelled-queue-clean table.lead-datatable {
        width: 1050px !important;
        min-width: 1050px;
        table-layout: fixed;
    }

    .cancelled-queue-clean table.lead-datatable th,
    .cancelled-queue-clean table.lead-datatable td {
        padding: 10px 8px;
        font-size: 12px;
        white-space: normal !important;
        overflow-wrap: anywhere;
    }

    .cancelled-queue-clean table.lead-datatable th:last-child {
        width: 260px;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child {
        overflow-wrap: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2,
    .cancelled-queue-clean table.lead-datatable td:last-child > form {
        display: inline-flex !important;
        width: calc(50% - 5px);
        margin: 0 !important;
        vertical-align: middle;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2 {
        margin-right: 6px !important;
    }
}

/* Mobile: existing CRM card layout */
@media (max-width: 767.98px) {
    .cancelled-queue-clean .table-responsive,
    .cancelled-queue-clean .dataTables_wrapper {
        width: 100%;
        max-width: 100%;
        overflow-x: visible !important;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px !important;
        align-items: stretch;
        width: 100% !important;
        min-width: 0 !important;
        box-sizing: border-box;
        text-align: left !important;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child::before {
        content: "Action";
        grid-column: 1 / -1;
        display: block;
        max-width: none;
        margin: 0;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child > div.mb-2,
    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child > form {
        display: flex !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: none !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child .ti-btn {
        width: 100% !important;
        min-width: 0 !important;
        height: 40px;
        font-size: 11px;
        white-space: nowrap !important;
        overflow-wrap: normal !important;
    }
}
</style>


<!-- <style>
@media (min-width: 768px) {
    .cancelled-queue-clean .table-responsive,
    .cancelled-queue-clean .dataTables_wrapper {
        width: 100%;
        overflow-x: visible;
    }

    .cancelled-queue-clean table.lead-datatable {
        width: 100% !important;
        table-layout: fixed;
        border-collapse: collapse;
        white-space: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable th,
    .cancelled-queue-clean table.lead-datatable td {
        white-space: normal !important;
        overflow-wrap: anywhere;
        word-break: normal;
        vertical-align: middle;
        padding: 10px 8px;
        font-size: 12px;
    }

    .cancelled-queue-clean .lead-service-preview {
        width: auto;
        max-width: 100%;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .cancelled-queue-clean table.lead-datatable th:first-child {
        width: 5%;
    }

    /* .cancelled-queue-clean table.lead-datatable th:last-child {
        width: 12%;
    } */
}


/* Cancelled Queue: action column layout */
@media (min-width: 768px) {
    .cancelled-queue-clean table.lead-datatable th:last-child {
        width: 19%;
        min-width: 190px;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child {
        white-space: normal !important;
        overflow-wrap: normal !important;
        word-break: normal !important;
        min-width: 190px;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child .ti-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: auto;
        max-width: 100%;
        min-width: max-content;
        white-space: nowrap !important;
        overflow-wrap: normal !important;
        word-break: keep-all !important;
        margin: 3px 4px 3px 0;
        vertical-align: middle;
    }
}


/* Cancelled Queue: equal-size action buttons */
@media (min-width: 768px) {
    .cancelled-queue-clean table.lead-datatable th:last-child,
    .cancelled-queue-clean table.lead-datatable td:last-child {
        width: 22%;
        min-width: 260px;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child {
        white-space: nowrap !important;
        overflow-wrap: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2,
    .cancelled-queue-clean table.lead-datatable td:last-child > form {
        display: inline-flex !important;
        width: calc(50% - 5px);
        margin: 0 !important;
        vertical-align: middle;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child > div.mb-2 {
        margin-right: 6px !important;
    }

    .cancelled-queue-clean table.lead-datatable td:last-child .ti-btn {
        display: inline-flex !important;
        align-items: center;
        justify-content: center;
        width: 100% !important;
        min-width: 0 !important;
        height: 38px;
        margin: 0 !important;
        padding: 0 8px;
        white-space: nowrap !important;
        font-size: 12px;
        line-height: 1.2;
        box-sizing: border-box;
    }
}


/* Cancelled Queue only */

/* Desktop: readable table and equal action buttons */
@media (min-width: 1024px) {
    .cancelled-queue-clean table.lead-datatable {
        width: 100% !important;
        table-layout: fixed;
        white-space: normal !important;
    }

    .cancelled-queue-clean table.lead-datatable th,
    .cancelled-queue-clean table.lead-datatable td {
        white-space: normal !important;
        overflow-wrap: anywhere;
        vertical-align: middle;
        padding: 10px 8px;
    }

    .cancelled-queue-clean table.lead-datatable th:last-child {
        width: 23%;
    }
}

/* Action controls: both equal size */
.cancelled-queue-clean table.lead-datatable td:last-child .ti-btn {
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    width: 100% !important;
    height: 38px;
    min-width: 0 !important;
    margin: 0 !important;
    padding: 0 6px;
    font-size: 12px;
    line-height: 1.2;
    white-space: nowrap !important;
    overflow-wrap: normal !important;
    box-sizing: border-box;
}

/* Tablet: prevent the 9-column table from crushing */
@media (min-width: 768px) and (max-width: 1023.98px) {
    .cancelled-queue-clean .table-responsive,
    .cancelled-queue-clean .dataTables_wrapper {
        overflow-x: auto !important;
        max-width: 100%;
    }

    .cancelled-queue-clean table.lead-datatable {
        width: 100% !important;
        min-width: 1050px;
        table-layout: auto;
    }
}

/* Mobile: use the CRM's existing labelled-card layout */
@media (max-width: 767.98px) {
    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px !important;
        align-items: stretch;
        text-align: left !important;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child::before {
        content: "Action";
        grid-column: 1 / -1;
        max-width: none;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child > div.mb-2,
    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child > form {
        display: flex !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: none !important;
        margin: 0 !important;
    }

    .cancelled-queue-clean table.crm-m-cards > tbody > tr > td:last-child .ti-btn {
        width: 100% !important;
        min-width: 0 !important;
        height: 40px;
        font-size: 11px;
        white-space: nowrap !important;
    }
}


</style> -->

@endsection
