@extends('layouts.app_admin')
@section('title') Purchase invoices @endsection
@section('content')
<div class="page-wrapper">
    <div class="content">
        <div class="page-header d-flex justify-content-between flex-wrap">
            <div class="page-title"><h4>Supplier purchase invoices</h4></div>
            <div class="d-flex gap-2">
                @include('admin.partials.report-print-button')
                <a href="{{ route('admin.supplier-purchase-invoices.create') }}" class="btn btn-primary no-print">New invoice</a>
            </div>
        </div>
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())
            <div class="alert alert-danger no-print">
                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif
        <div class="print-only mb-2">
            Invoice date range: {{ $dateFrom ?: 'Any date' }} to {{ $dateTo ?: 'Any date' }}
        </div>
        <div class="card mb-3 no-print">
            <div class="card-body">
                <form method="get" action="{{ route('admin.supplier-purchase-invoices.index') }}" class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label for="purchase-invoice-date-from" class="form-label">Starting date</label>
                        <input type="date" name="date_from" id="purchase-invoice-date-from" class="form-control" value="{{ $dateFrom }}">
                    </div>
                    <div class="col-md-3">
                        <label for="purchase-invoice-date-to" class="form-label">Ending date</label>
                        <input type="date" name="date_to" id="purchase-invoice-date-to" class="form-control" value="{{ $dateTo }}">
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary">Apply dates</button>
                        <a href="{{ route('admin.supplier-purchase-invoices.index') }}" class="btn btn-outline-secondary">Clear</a>
                    </div>
                </form>
            </div>
        </div>
        <div class="card"><div class="card-body table-responsive">
            @include('admin.purchases.partials.list-pagination', ['paginator' => $invoices, 'showLinks' => false, 'showSummary' => false, 'containerClass' => 'mb-3 no-print'])
            <table class="table table-striped">
                <thead><tr>{{--<th>Internal #</th>--}}<th>Invoice #</th><th>Date</th><th>Supplier</th><th>Total</th><th>Due</th><th>Status</th><th class="print-hide-column">Actions</th></tr></thead>
                <tbody>
                    @forelse($invoices as $inv)
                        <tr>
                            {{--<td>{{ $inv->internal_invoice_number ?: '—' }}</td>--}}
                            <td>
                                <a href="{{ route('admin.supplier-purchase-invoices.show', $inv) }}">
                                    {{ $inv->invoice_number ?: ($inv->internal_invoice_number ?: '—') }}
                                </a>
                            </td>
                            <td>{{ format_date($inv->invoice_date) }}</td>
                            <td>{{ $inv->supplier->company_name ?? '—' }}</td>
                            <td>{{ number_format((float)$inv->total, 2) }}</td>
                            <td>{{ number_format((float)$inv->due_amount, 2) }}</td>
                            <td>{{ $inv->status }}</td>
                            <td class="print-hide-column">
                                <a href="{{ route('admin.supplier-purchase-invoices.show', $inv) }}" class="btn btn-sm btn-outline-primary">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No purchase invoices.</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr class="fw-bold">
                        <td colspan="3" class="text-end">Column totals</td>
                        <td>{{ number_format($totals['total'], 2) }}</td>
                        <td>{{ number_format($totals['due'], 2) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
            @include('admin.purchases.partials.list-pagination', ['paginator' => $invoices, 'showPerPage' => false])
        </div></div>
    </div>
</div>
@endsection
