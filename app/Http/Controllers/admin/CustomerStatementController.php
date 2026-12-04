<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerStatementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerStatementController extends Controller
{
    public function index(Request $request, CustomerStatementService $statementService): View
    {
        $validated = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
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

        $customers = Customer::query()
            ->orderBy('customer_name')
            ->get(['id', 'customer_name', 'email']);
        $customer = isset($validated['customer_id'])
            ? $customers->firstWhere('id', (int) $validated['customer_id'])
            : null;
        $statement = $customer
            ? $statementService->build($customer, $startDate, $endDate)
            : null;

        return view('admin.sales.customer-statement', [
            'customers' => $customers,
            'customer' => $customer,
            'customerId' => $validated['customer_id'] ?? '',
            'startDate' => $startDate->toDateString(),
            'endDate' => $endDate->toDateString(),
            'statement' => $statement,
        ]);
    }
}
