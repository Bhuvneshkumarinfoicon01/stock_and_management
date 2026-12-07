@extends('layouts.app_admin')

@section('title') Customer Aging Report @endsection

@section('content')
<div class="page-wrapper">
    <div class="content">
        <div class="page-header d-flex justify-content-between align-items-center flex-wrap">
            <div class="page-title">
                <h4>Customer Aging Report</h4>
                <h6>Outstanding customer balances aged as of the selected date.</h6>
            </div>
            @include('admin.partials.report-print-button')
        </div>

        @if($errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <div class="card mb-3 no-print">
            <div class="card-body">
                <form method="get" action="{{ route('admin.customer-aging-report') }}" class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label for="end_date" class="form-label">Aging as of</label>
                        <input type="date" name="end_date" id="end_date" class="form-control" value="{{ $endDate }}" required>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">View report</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between flex-wrap mb-3 aging-heading">
                    <h5 class="mb-1">Customer Aging Summary</h5>
                    <div>As of {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }}</div>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped customer-aging-table">
                        <thead class="table-light">
                            <tr>
                                <th>Customer Name</th>
                                <th>Store</th>
                                <th class="text-end">Current<br><small>Not yet due</small></th>
                                <th class="text-end">1-30 days<br>past due</th>
                                <th class="text-end">31-60 days<br>past due</th>
                                <th class="text-end">61-90 days<br>past due</th>
                                <th class="text-end">Over 90 days<br>past due</th>
                                <th class="text-end">Total Due</th>
                                <th class="no-print">Statement</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rows as $row)
                                <tr>
                                    <td>{{ $row['customer']->customer_name }}</td>
                                    <td>{{ $row['store'] }}</td>
                                    <td class="text-end">{{ number_format($row['aging']['current'], 2) }}</td>
                                    <td class="text-end">{{ number_format($row['aging']['days_1_30'], 2) }}</td>
                                    <td class="text-end">{{ number_format($row['aging']['days_31_60'], 2) }}</td>
                                    <td class="text-end">{{ number_format($row['aging']['days_61_90'], 2) }}</td>
                                    <td class="text-end">{{ number_format($row['aging']['over_90'], 2) }}</td>
                                    <td class="text-end fw-semibold">{{ number_format($row['aging']['total_due'], 2) }}</td>
                                    <td class="no-print">
                                        <a class="btn btn-sm btn-outline-primary"
                                           href="{{ route('admin.customer-statement', [
                                               'customer_id' => $row['customer']->id,
                                               'start_date' => \Carbon\Carbon::parse($endDate)->startOfMonth()->toDateString(),
                                               'end_date' => $endDate,
                                           ]) }}">
                                            View statement
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="text-center text-muted">No customers found.</td></tr>
                            @endforelse
                        </tbody>
                        @if($rows !== [])
                            <tfoot>
                                <tr class="fw-bold table-secondary">
                                    <td colspan="2">Combined total</td>
                                    <td class="text-end">{{ number_format($totals['current'], 2) }}</td>
                                    <td class="text-end">{{ number_format($totals['days_1_30'], 2) }}</td>
                                    <td class="text-end">{{ number_format($totals['days_31_60'], 2) }}</td>
                                    <td class="text-end">{{ number_format($totals['days_61_90'], 2) }}</td>
                                    <td class="text-end">{{ number_format($totals['over_90'], 2) }}</td>
                                    <td class="text-end">{{ number_format($totals['total_due'], 2) }}</td>
                                    <td class="no-print"></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('style')
<style>
    @media print {
        .no-print,
        .page-header,
        .header,
        #sidebar,
        #collapsed-sidebar,
        #global-loader,
        .footer,
        .sidebar-overlay {
            display: none !important;
        }

        .page-wrapper {
            margin: 0 !important;
            padding: 0 !important;
        }

        .customer-aging-table {
            font-size: 9pt;
        }

        .table-responsive {
            overflow: visible !important;
        }
    }
</style>
@endsection
