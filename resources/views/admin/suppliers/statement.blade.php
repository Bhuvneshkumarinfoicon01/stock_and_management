@extends('layouts.app_admin')

@section('title') Supplier Statement @endsection

@section('content')
<div class="page-wrapper">
    <div class="content">
        <div class="page-header d-flex justify-content-between align-items-center flex-wrap">
            <div class="page-title">
                <h4>Supplier Statement</h4>
                <h6>Account activity and aged payables for a selected supplier and period.</h6>
            </div>
            @if($statement)
                @include('admin.partials.report-print-button')
            @endif
        </div>

        @if($errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <div class="card mb-3 statement-filter no-print">
            <div class="card-body">
                <form method="get" action="{{ route('admin.supplier-statement') }}" class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label for="supplier_id" class="form-label">Supplier</label>
                        <select name="supplier_id" id="supplier_id" class="form-select" required>
                            <option value="">Choose supplier</option>
                            @foreach($suppliers as $option)
                                <option value="{{ $option->id }}" @selected((string) $supplierId === (string) $option->id)>
                                    {{ $option->code ? $option->code . ' - ' : '' }}{{ $option->company_name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="start_date" class="form-label">From</label>
                        <input type="date" name="start_date" id="start_date" class="form-control" value="{{ $startDate }}" required>
                    </div>
                    <div class="col-md-3">
                        <label for="end_date" class="form-label">To</label>
                        <input type="date" name="end_date" id="end_date" class="form-control" value="{{ $endDate }}" required>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">View statement</button>
                    </div>
                </form>
            </div>
        </div>

        @if($supplier && $statement)
            <div class="card statement-report">
                <div class="card-body">
                    <div class="d-flex justify-content-between flex-wrap mb-4 statement-heading">
                        <div>
                            <h4 class="mb-1">{{ $supplier->company_name }}</h4>
                            @if($supplier->code)<div>Code: {{ $supplier->code }}</div>@endif
                            @if($supplier->email)<div>{{ $supplier->email }}</div>@endif
                            @if($supplier->phone)<div>{{ $supplier->phone }}</div>@endif
                        </div>
                        <div class="text-md-end">
                            <strong>Supplier Statement</strong>
                            <div>{{ \Carbon\Carbon::parse($startDate)->format('d M Y') }} - {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }}</div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered table-striped statement-transactions">
                            <thead class="table-light">
                                <tr>
                                    <th>Date</th>
                                    <th>Transaction</th>
                                    <th>Reference</th>
                                    <th>Description</th>
                                    <th class="text-end">Debit</th>
                                    <th class="text-end">Credit</th>
                                    <th class="text-end">Balance</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($statement['transactions'] as $transaction)
                                    <tr @class(['table-secondary fw-semibold' => $transaction['type'] === 'Balance b/f'])>
                                        <td>{{ $transaction['date']->format('d M Y') }}</td>
                                        <td>{{ $transaction['type'] }}</td>
                                        <td>{{ $transaction['reference'] ?: '—' }}</td>
                                        <td>{{ $transaction['description'] ?: '—' }}</td>
                                        <td class="text-end">{{ $transaction['debit'] ? number_format($transaction['debit'], 2) : '—' }}</td>
                                        <td class="text-end">{{ $transaction['credit'] ? number_format($transaction['credit'], 2) : '—' }}</td>
                                        <td class="text-end">{{ number_format($transaction['balance'], 2) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7" class="text-center text-muted">No account activity in this period.</td></tr>
                                @endforelse
                            </tbody>
                            <tfoot>
                                <tr class="fw-bold">
                                    <td colspan="6" class="text-end">Closing balance</td>
                                    <td class="text-end">{{ number_format($statement['closing_balance'], 2) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <h5 class="mt-4 mb-3">Aging as of {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }}</h5>
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0 statement-aging">
                            <thead class="table-light">
                                <tr>
                                    <th>Current<br><small>Not yet due</small></th>
                                    <th>1-30 days<br>past due</th>
                                    <th>31-60 days<br>past due</th>
                                    <th>61-90 days<br>past due</th>
                                    <th>Over 90 days<br>past due</th>
                                    <th>Total Due</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="fw-semibold">
                                    <td class="text-end">{{ number_format($statement['aging']['current'], 2) }}</td>
                                    <td class="text-end">{{ number_format($statement['aging']['days_1_30'], 2) }}</td>
                                    <td class="text-end">{{ number_format($statement['aging']['days_31_60'], 2) }}</td>
                                    <td class="text-end">{{ number_format($statement['aging']['days_61_90'], 2) }}</td>
                                    <td class="text-end">{{ number_format($statement['aging']['over_90'], 2) }}</td>
                                    <td class="text-end">{{ number_format($statement['aging']['total_due'], 2) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@section('style')
<style>
    @media print {
        .statement-filter,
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

        .statement-report,
        .statement-report .card-body {
            border: 0 !important;
            box-shadow: none !important;
            padding: 0 !important;
        }

        .statement-transactions,
        .statement-aging {
            font-size: 10pt;
        }

        .table-responsive {
            overflow: visible !important;
        }
    }
</style>
@endsection
