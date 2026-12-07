@push('style')
<style>
    .print-only {
        display: none !important;
    }

    @media print {
        @page {
            margin: 12mm;
        }

        #global-loader,
        .header,
        #sidebar,
        #collapsed-sidebar,
        .footer,
        .sidebar-overlay,
        .no-print,
        .table-top,
        .table-top-head,
        .page-btn,
        .dataTables_length,
        .dataTables_filter,
        .dataTables_info,
        .dataTables_paginate,
        .datatable-page-length-toolbar,
        .pagination {
            display: none !important;
        }

        body,
        .main-wrapper,
        .page-wrapper {
            background: #fff !important;
            margin: 0 !important;
            padding: 0 !important;
        }

        .page-wrapper .content {
            padding: 0 !important;
        }

        .card {
            border: 0 !important;
            box-shadow: none !important;
            margin-bottom: 12px !important;
        }

        .card-body {
            padding: 0 !important;
        }

        .table-responsive,
        .table-scroll-wrapper,
        .datatable-scroll-container {
            max-height: none !important;
            overflow: visible !important;
        }

        table {
            width: 100% !important;
            border-collapse: collapse !important;
        }

        thead {
            display: table-header-group;
        }

        tr {
            page-break-inside: avoid;
        }

        th,
        td {
            color: #000 !important;
            background: #fff !important;
        }

        .print-hide-column {
            display: none !important;
        }

        .print-only {
            display: block !important;
        }
    }
</style>
@endpush

<div class="report-export-toolbar d-inline-flex flex-wrap gap-2 no-print {{ $toolbarClass ?? '' }}" @if(filled($toolbarId ?? null)) id="{{ $toolbarId }}" @endif>
    <button type="button" class="btn btn-outline-primary" data-report-export="xlsx">
        <i data-feather="file-text" class="feather-14 me-1"></i>Excel
    </button>
    <button type="button" class="btn btn-outline-primary" data-report-export="pdf" title="Open the print dialog to save as PDF">
        <i data-feather="file" class="feather-14 me-1"></i>PDF
    </button>
    <button type="button" class="btn btn-outline-primary" data-report-export="print">
        <i data-feather="printer" class="feather-14 me-1"></i>Print
    </button>
</div>
