<?php

namespace App\Services;

use App\Models\JournalLine;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierPurchaseInvoice;
use Carbon\Carbon;

class SupplierStatementService
{
    /**
     * @return array{
     *     transactions: array<int, array<string, mixed>>,
     *     has_opening_activity: bool,
     *     opening_balance: float,
     *     closing_balance: float,
     *     aging: array<string, float>,
     *     store_ids: array<int, int>
     * }
     */
    public function build(Supplier $supplier, Carbon $startDate, Carbon $endDate): array
    {
        $transactions = [];

        $paymentsByInvoice = SupplierPayment::query()
            ->where('supplier_id', $supplier->id)
            ->selectRaw('supplier_purchase_invoice_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('supplier_purchase_invoice_id')
            ->pluck('total_paid', 'supplier_purchase_invoice_id');

        $invoices = SupplierPurchaseInvoice::query()
            ->where('supplier_id', $supplier->id)
            ->where(function ($query) {
                $query->whereNull('invoice_status')
                    ->orWhereNotIn('invoice_status', ['Draft', 'Cancelled']);
            })
            ->whereDate('invoice_date', '<=', $endDate->toDateString())
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get([
                'id',
                'supplier_id',
                'internal_invoice_number',
                'invoice_number',
                'invoice_date',
                'store_id',
                'due_date',
                'total',
                'paid_amount',
            ]);

        foreach ($invoices as $invoice) {
            $date = Carbon::parse($invoice->invoice_date);
            $transactions[] = [
                'date' => $date,
                'type' => 'Purchase invoice',
                'reference' => $invoice->internal_invoice_number
                    ?: ($invoice->invoice_number ?: ('PINV/' . $invoice->id)),
                'description' => 'Supplier purchase invoice',
                'debit' => (float) $invoice->total,
                'credit' => 0.0,
                'invoice_id' => (int) $invoice->id,
                'due_date' => $invoice->due_date ?: $date->toDateString(),
                'source_type' => 'invoice',
                'store_id' => $invoice->store_id ? (int) $invoice->store_id : null,
                'sort_priority' => 10,
                'sort_id' => (int) $invoice->id,
            ];

            $initialPayment = round(
                max(0, (float) $invoice->paid_amount - (float) ($paymentsByInvoice[$invoice->id] ?? 0)),
                2,
            );
            if ($initialPayment > 0) {
                $transactions[] = [
                    'date' => $date,
                    'type' => 'Payment',
                    'reference' => 'PAY/' . $invoice->id . '/INITIAL',
                    'description' => 'Payment recorded with purchase invoice',
                    'debit' => 0.0,
                    'credit' => $initialPayment,
                    'invoice_id' => (int) $invoice->id,
                    'due_date' => null,
                    'source_type' => 'payment',
                    'store_id' => $invoice->store_id ? (int) $invoice->store_id : null,
                    'sort_priority' => 20,
                    'sort_id' => (int) $invoice->id,
                ];
            }
        }

        $payments = SupplierPayment::query()
            ->with('purchaseInvoice:id,store_id')
            ->where('supplier_id', $supplier->id)
            ->where(function ($query) use ($endDate) {
                $query->whereDate('payment_date', '<=', $endDate->toDateString())
                    ->orWhere(function ($query) use ($endDate) {
                        $query->whereNull('payment_date')
                            ->whereDate('created_at', '<=', $endDate->toDateString());
                    });
            })
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        foreach ($payments as $payment) {
            $date = $payment->payment_date
                ? Carbon::parse($payment->payment_date)
                : Carbon::parse($payment->created_at);
            $transactions[] = [
                'date' => $date,
                'type' => 'Payment',
                'reference' => $payment->reference_no ?: ('PAY/' . $payment->id),
                'description' => $payment->payment_method
                    ? 'Payment made — ' . $payment->payment_method
                    : 'Payment made',
                'debit' => 0.0,
                'credit' => (float) $payment->amount,
                'invoice_id' => $payment->supplier_purchase_invoice_id
                    ? (int) $payment->supplier_purchase_invoice_id
                    : null,
                'due_date' => null,
                'source_type' => 'payment',
                'store_id' => $payment->purchaseInvoice?->store_id
                    ? (int) $payment->purchaseInvoice->store_id
                    : null,
                'sort_priority' => 20,
                'sort_id' => (int) $payment->id,
            ];
        }

        $returns = PurchaseReturn::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', 'completed')
            ->whereDate('return_date', '<=', $endDate->toDateString())
            ->orderBy('return_date')
            ->orderBy('id')
            ->get([
                'id',
                'supplier_purchase_invoice_id',
                'return_number',
                'return_date',
                'store_id',
                'total_amount',
                'reason',
            ]);

        foreach ($returns as $purchaseReturn) {
            $isInvoiceCredit = $purchaseReturn->supplier_purchase_invoice_id !== null;
            $transactions[] = [
                'date' => Carbon::parse($purchaseReturn->return_date),
                'type' => 'Purchase return',
                'reference' => $purchaseReturn->return_number ?: ('PR/' . $purchaseReturn->id),
                'description' => $isInvoiceCredit
                    ? ($purchaseReturn->reason ?: 'Credit to supplier account')
                    : 'Cash refund of ' . number_format((float) $purchaseReturn->total_amount, 2) . ' (not applied to account balance)',
                'debit' => 0.0,
                'credit' => $isInvoiceCredit ? (float) $purchaseReturn->total_amount : 0.0,
                'invoice_id' => $isInvoiceCredit ? (int) $purchaseReturn->supplier_purchase_invoice_id : null,
                'due_date' => null,
                'source_type' => $isInvoiceCredit ? 'return' : 'cash_refund',
                'store_id' => $purchaseReturn->store_id ? (int) $purchaseReturn->store_id : null,
                'sort_priority' => 30,
                'sort_id' => (int) $purchaseReturn->id,
            ];
        }

        $journalLines = JournalLine::query()
            ->with('journalEntry')
            ->where('supplier_id', $supplier->id)
            ->whereHas('journalEntry', function ($query) use ($endDate) {
                $query->where('status', 'posted')
                    ->whereNull('source_type')
                    ->whereDate('entry_date', '<=', $endDate->toDateString());
            })
            ->whereHas('glAccount', function ($query) {
                $query->where('code', config('accounting.accounts.accounts_payable', '2000'))
                    ->orWhere('name', 'like', 'Accounts Payable%');
            })
            ->get();

        foreach ($journalLines as $line) {
            $entry = $line->journalEntry;
            $transactions[] = [
                'date' => Carbon::parse($entry->entry_date),
                'type' => 'Journal',
                'reference' => $entry->reference ?: ('JE/' . $entry->id),
                'description' => $line->line_description ?: ($entry->description ?: 'Manual journal'),
                'debit' => (float) $line->credit,
                'credit' => (float) $line->debit,
                'invoice_id' => null,
                'due_date' => null,
                'source_type' => 'journal',
                'store_id' => $entry->store_id ? (int) $entry->store_id : null,
                'sort_priority' => 40,
                'sort_id' => (int) $line->id,
            ];
        }

        usort($transactions, fn (array $a, array $b) => [
            $a['date']->toDateString(),
            $a['sort_priority'],
            $a['sort_id'],
        ] <=> [
            $b['date']->toDateString(),
            $b['sort_priority'],
            $b['sort_id'],
        ]);

        $openingEvents = array_filter(
            $transactions,
            fn (array $transaction) => $transaction['date']->lt($startDate),
        );
        $openingBalance = round(array_sum(array_map(
            fn (array $transaction) => $transaction['debit'] - $transaction['credit'],
            $openingEvents,
        )), 2);

        $statementRows = [];
        $runningBalance = $openingBalance;
        if ($openingEvents !== []) {
            $statementRows[] = [
                'date' => $startDate,
                'type' => 'Balance b/f',
                'reference' => '',
                'description' => 'Balance brought forward',
                'debit' => 0.0,
                'credit' => 0.0,
                'balance' => $runningBalance,
            ];
        }

        foreach ($transactions as $transaction) {
            if ($transaction['date']->lt($startDate)) {
                continue;
            }

            $runningBalance = round($runningBalance + $transaction['debit'] - $transaction['credit'], 2);
            $statementRows[] = [
                'date' => $transaction['date'],
                'type' => $transaction['type'],
                'reference' => $transaction['reference'],
                'description' => $transaction['description'],
                'debit' => $transaction['debit'],
                'credit' => $transaction['credit'],
                'balance' => $runningBalance,
            ];
        }

        return [
            'transactions' => $statementRows,
            'has_opening_activity' => $openingEvents !== [],
            'opening_balance' => $openingBalance,
            'closing_balance' => $runningBalance,
            'aging' => $this->agePayables($transactions, $endDate),
            'store_ids' => array_values(array_unique(array_filter(array_column($transactions, 'store_id')))),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $transactions
     * @return array<string, float>
     */
    private function agePayables(array $transactions, Carbon $asOfDate): array
    {
        $openItems = [];
        $unallocatedCredit = 0.0;

        foreach ($transactions as $transaction) {
            if ($transaction['debit'] > 0) {
                $key = $transaction['source_type'] === 'invoice'
                    ? 'invoice:' . $transaction['invoice_id']
                    : 'journal:' . $transaction['sort_id'];
                $openItems[$key] = [
                    'due_date' => $transaction['due_date'] ?: $transaction['date']->toDateString(),
                    'sort_date' => $transaction['date']->toDateString(),
                    'remaining' => round((float) $transaction['debit'], 2),
                ];
                $this->applyUnallocatedCredit($openItems, $unallocatedCredit);
            }

            if ($transaction['credit'] <= 0) {
                continue;
            }

            $credit = round((float) $transaction['credit'], 2);
            if (
                in_array($transaction['source_type'], ['payment', 'return'], true)
                && $transaction['invoice_id'] !== null
            ) {
                $key = 'invoice:' . $transaction['invoice_id'];
                if (isset($openItems[$key])) {
                    $applied = min($openItems[$key]['remaining'], $credit);
                    $openItems[$key]['remaining'] = round($openItems[$key]['remaining'] - $applied, 2);
                    $credit = round($credit - $applied, 2);
                }
            }

            $unallocatedCredit += $credit;
            $this->applyUnallocatedCredit($openItems, $unallocatedCredit);
        }

        $aging = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'over_90' => 0.0,
            'total_due' => 0.0,
        ];
        foreach ($openItems as $item) {
            $balance = max(0.0, round((float) $item['remaining'], 2));
            if ($balance === 0.0) {
                continue;
            }

            $dueDate = Carbon::parse($item['due_date'])->startOfDay();
            if ($dueDate->greaterThanOrEqualTo($asOfDate->copy()->startOfDay())) {
                $bucket = 'current';
            } else {
                $daysPastDue = (int) $dueDate->diffInDays($asOfDate->copy()->startOfDay());
                $bucket = match (true) {
                    $daysPastDue <= 30 => 'days_1_30',
                    $daysPastDue <= 60 => 'days_31_60',
                    $daysPastDue <= 90 => 'days_61_90',
                    default => 'over_90',
                };
            }

            $aging[$bucket] = round($aging[$bucket] + $balance, 2);
        }
        $aging['total_due'] = round(array_sum(array_slice($aging, 0, 5, true)), 2);

        return $aging;
    }

    /**
     * @param  array<string, array{due_date: string, sort_date: string, remaining: float}>  $openItems
     */
    private function applyUnallocatedCredit(array &$openItems, float &$credit): void
    {
        if ($credit <= 0) {
            return;
        }

        $keys = array_keys($openItems);
        usort($keys, fn (string $a, string $b) => [
            $openItems[$a]['due_date'],
            $openItems[$a]['sort_date'],
            $a,
        ] <=> [
            $openItems[$b]['due_date'],
            $openItems[$b]['sort_date'],
            $b,
        ]);

        foreach ($keys as $key) {
            if ($credit <= 0) {
                break;
            }

            $applied = min($openItems[$key]['remaining'], $credit);
            $openItems[$key]['remaining'] = round($openItems[$key]['remaining'] - $applied, 2);
            $credit = round($credit - $applied, 2);
        }
    }
}
