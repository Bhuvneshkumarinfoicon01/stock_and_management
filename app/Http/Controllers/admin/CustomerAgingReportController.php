<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\CustomerAgingReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerAgingReportController extends Controller
{
    public function index(Request $request, CustomerAgingReportService $reportService): View
    {
        $validated = $request->validate([
            'end_date' => 'nullable|date',
        ]);
        $endDate = Carbon::parse($validated['end_date'] ?? now()->toDateString())->startOfDay();

        return view('admin.sales.customer-aging-report', [
            'endDate' => $endDate->toDateString(),
            ...$reportService->build($endDate),
        ]);
    }
}
