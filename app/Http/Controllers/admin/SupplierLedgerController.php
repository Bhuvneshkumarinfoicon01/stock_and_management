<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\JournalLine;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierPurchaseInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class SupplierLedgerController extends Controller
{
    public function index(Request $request): View
    {
        $suppliers = Supplier::query()->where('status', 1)->orderBy('company_name')->get();
        $supplierId = $request->integer('supplier_id');
        $transactions = new Collection();
        $supplier = null;

        if ($supplierId) {
            $supplier = Supplier::find($supplierId);
            if ($supplier) {
                $invoices = SupplierPurchaseInvoice::query()
                    ->where('supplier_id', $supplier->id)
                    ->orderBy('invoice_date')
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($inv) => [
                        'date' => $inv->invoice_date,
                        'type' => 'Purchase invoice',
                        'reference' => $inv->internal_invoice_number ?: ($inv->invoice_number ?: ('PINV/' . $inv->id)),
                        'debit' => (float) $inv->total,
                        'credit' => 0.0,
                        'sort_key' => 'I-' . $inv->id,
                    ]);

                $payments = SupplierPayment::query()
                    ->where('supplier_id', $supplier->id)
                    ->orderBy('payment_date')
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($p) => [
                        'date' => $p->payment_date,
                        'type' => 'Payment',
                        'reference' => $p->reference_no ?: ('PAY-' . $p->id),
                        'debit' => 0.0,
                        'credit' => (float) $p->amount,
                        'sort_key' => 'P-' . $p->id,
                    ]);

                $journalLines = JournalLine::query()
                    ->with('journalEntry')
                    ->where('supplier_id', $supplier->id)
                    ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted'))
                    ->whereHas('glAccount', function ($query) {
                        $query->where('code', config('accounting.accounts.accounts_payable', '2000'))
                            ->orWhere('name', 'like', 'Accounts Payable%');
                    })
                    ->get()
                    ->map(fn ($line) => [
                        'date' => $line->journalEntry->entry_date,
                        'type' => 'Journal',
                        'reference' => $line->journalEntry->reference ?: ('JE/' . $line->journalEntry->id),
                        'debit' => (float) $line->credit,
                        'credit' => (float) $line->debit,
                        'sort_key' => 'J-' . $line->id,
                    ]);

                $transactions = $invoices->concat($payments)->concat($journalLines)->sortBy(function ($row) {
                    return $row['date']->format('Y-m-d') . $row['sort_key'];
                })->values();

                $balance = 0.0;
                $transactions = $transactions->map(function ($row) use (&$balance) {
                    $balance += $row['debit'] - $row['credit'];
                    $row['balance'] = round($balance, 2);

                    return $row;
                });
            }
        }

        return view('admin.suppliers.ledger', compact('suppliers', 'supplier', 'transactions', 'supplierId'));
    }
}
