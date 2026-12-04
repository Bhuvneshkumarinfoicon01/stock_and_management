<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\SupplierStatementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SupplierStatementController extends Controller
{
    public function index(Request $request, SupplierStatementService $statementService): View
    {
        $validated = $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]);

        $startDate = Carbon::parse($validated['start_date'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $endDate = Carbon::parse($validated['end_date'] ?? now()->toDateString())->endOfDay();
        if ($endDate->lt($startDate)) {
            throw ValidationException::withMessages([
                'end_date' => 'The end date must be on or after the start date.',
            ]);
        }

        $suppliers = Supplier::query()
            ->orderBy('company_name')
            ->get(['id', 'company_name', 'code', 'email', 'phone']);
        $supplier = isset($validated['supplier_id'])
            ? $suppliers->firstWhere('id', (int) $validated['supplier_id'])
            : null;
        $statement = $supplier
            ? $statementService->build($supplier, $startDate, $endDate)
            : null;

        return view('admin.suppliers.statement', [
            'suppliers' => $suppliers,
            'supplier' => $supplier,
            'supplierId' => $validated['supplier_id'] ?? '',
            'startDate' => $startDate->toDateString(),
            'endDate' => $endDate->toDateString(),
            'statement' => $statement,
        ]);
    }
}
