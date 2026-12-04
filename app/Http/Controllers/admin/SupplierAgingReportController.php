<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\SupplierAgingReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierAgingReportController extends Controller
{
    public function index(Request $request, SupplierAgingReportService $reportService): View
    {
        $validated = $request->validate([
            'end_date' => 'nullable|date',
        ]);
        $endDate = Carbon::parse($validated['end_date'] ?? now()->toDateString())->startOfDay();

        return view('admin.suppliers.aging-report', [
            'endDate' => $endDate->toDateString(),
            ...$reportService->build($endDate),
        ]);
    }
}
