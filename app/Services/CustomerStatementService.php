<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\JournalLine;
use App\Models\Order;
use App\Models\SaleReturn;
use Carbon\Carbon;

class CustomerStatementService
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
    public function build(Customer $customer, Carbon $startDate, Carbon $endDate): array
    {
        $transactions = [];

        $paymentsByOrder = CustomerPayment::query()
            ->where('customer_id', $customer->id)
            ->selectRaw('order_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('order_id')
            ->pluck('total_paid', 'order_id');

        $orders = Order::query()
            ->where('customer_id', $customer->id)
            ->where(function ($query) {
                $query->whereNull('invoice_status')
                    ->orWhereNotIn('invoice_status', ['Draft', 'Cancelled']);
            })
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 3);
            })
            ->whereDate('created_at', '<=', $endDate->toDateString())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get([
                'id',
                'invoice_number',
                'customer_id',
                'store_id',
                'created_at',
                'due_date',
                'total_price',
                'paid_amount',
                'payment_method',
            ]);

        foreach ($orders as $order) {
            $date = Carbon::parse($order->created_at);
            $reference = $order->invoice_number ?: ('INV/' . $order->id);
            $transactions[] = [
                'date' => $date,
                'type' => 'Invoice',
                'reference' => $reference,
                'description' => 'Sales invoice',
                'debit' => (float) $order->total_price,
                'credit' => 0.0,
                'order_id' => (int) $order->id,
                'due_date' => $order->due_date ?: $date->toDateString(),
                'source_type' => 'invoice',
                'store_id' => $order->store_id ? (int) $order->store_id : null,
                'sort_priority' => 10,
                'sort_id' => (int) $order->id,
            ];

            $initialPayment = round(
                max(0, (float) $order->paid_amount - (float) ($paymentsByOrder[$order->id] ?? 0)),
                2,
            );
            if ($initialPayment > 0) {
                $transactions[] = [
                    'date' => $date,
                    'type' => 'Payment',
                    'reference' => 'RCPT/' . $order->id . '/INITIAL',
                    'description' => 'Payment received at sale' . ($order->payment_method ? ' — ' . $order->payment_method : ''),
                    'debit' => 0.0,
                    'credit' => $initialPayment,
                    'order_id' => (int) $order->id,
                    'due_date' => null,
                    'source_type' => 'payment',
                    'store_id' => $order->store_id ? (int) $order->store_id : null,
                    'sort_priority' => 20,
                    'sort_id' => (int) $order->id,
                ];
            }
        }

        $payments = CustomerPayment::query()
            ->with('order:id,store_id')
            ->where('customer_id', $customer->id)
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
                    ? 'Payment received — ' . $payment->payment_method
                    : 'Payment received',
                'debit' => 0.0,
                'credit' => (float) $payment->amount,
                'order_id' => $payment->order_id ? (int) $payment->order_id : null,
                'due_date' => null,
                'source_type' => 'payment',
                'store_id' => $payment->order?->store_id ? (int) $payment->order->store_id : null,
                'sort_priority' => 20,
                'sort_id' => (int) $payment->id,
            ];
        }

        $returns = SaleReturn::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->whereDate('return_date', '<=', $endDate->toDateString())
            ->orderBy('return_date')
            ->orderBy('id')
            ->get([
                'id',
                'order_id',
                'store_id',
                'return_number',
                'return_date',
                'total_amount',
                'settlement_method',
                'reason',
            ]);

        foreach ($returns as $saleReturn) {
            $isAccountCredit = $saleReturn->settlement_method === 'customer_balance';
            $transactions[] = [
                'date' => Carbon::parse($saleReturn->return_date),
                'type' => 'Sale return',
                'reference' => $saleReturn->return_number ?: ('SR/' . $saleReturn->id),
                'description' => $isAccountCredit
                    ? ($saleReturn->reason ?: 'Credit to customer account')
                    : 'Cash refund of ' . number_format((float) $saleReturn->total_amount, 2) . ' (not applied to account balance)',
                'debit' => 0.0,
                'credit' => $isAccountCredit ? (float) $saleReturn->total_amount : 0.0,
                'order_id' => $isAccountCredit && $saleReturn->order_id ? (int) $saleReturn->order_id : null,
                'due_date' => null,
                'source_type' => $isAccountCredit ? 'return' : 'cash_refund',
                'store_id' => $saleReturn->store_id ? (int) $saleReturn->store_id : null,
                'sort_priority' => 30,
                'sort_id' => (int) $saleReturn->id,
            ];
        }

        $journalLines = JournalLine::query()
            ->with('journalEntry')
            ->where('customer_id', $customer->id)
            ->whereHas('journalEntry', function ($query) use ($endDate) {
                $query->where('status', 'posted')
                    ->whereNull('source_type')
                    ->whereDate('entry_date', '<=', $endDate->toDateString());
            })
            ->whereHas('glAccount', function ($query) {
                $query->where('code', config('accounting.accounts.accounts_receivable', '1100'))
                    ->orWhere('name', 'like', 'Accounts Receivable%');
            })
            ->get();

        foreach ($journalLines as $line) {
            $entry = $line->journalEntry;
            $transactions[] = [
                'date' => Carbon::parse($entry->entry_date),
                'type' => 'Journal',
                'reference' => $entry->reference ?: ('JE/' . $entry->id),
                'description' => $line->line_description ?: ($entry->description ?: 'Manual journal'),
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'order_id' => null,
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
            'aging' => $this->ageReceivables($transactions, $endDate),
            'store_ids' => array_values(array_unique(array_filter(array_column($transactions, 'store_id')))),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $transactions
     * @return array<string, float>
     */
    private function ageReceivables(array $transactions, Carbon $asOfDate): array
    {
        $openItems = [];
        $unallocatedCredit = 0.0;

        foreach ($transactions as $transaction) {
            if ($transaction['debit'] > 0) {
                $key = $transaction['source_type'] === 'invoice'
                    ? 'order:' . $transaction['order_id']
                    : 'journal:' . $transaction['sort_id'];
                $openItems[$key] = [
                    'order_id' => $transaction['source_type'] === 'invoice' ? $transaction['order_id'] : null,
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
                && $transaction['order_id'] !== null
            ) {
                $key = 'order:' . $transaction['order_id'];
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
     * Apply on-account credits against the oldest open receivable first.
     *
     * @param  array<string, array{order_id: int|null, due_date: string, sort_date: string, remaining: float}>  $openItems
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
