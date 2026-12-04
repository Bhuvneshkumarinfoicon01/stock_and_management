<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Store;
use Carbon\Carbon;

class CustomerAgingReportService
{
    public function __construct(private readonly CustomerStatementService $statementService)
    {
    }

    /**
     * @return array{
     *     rows: array<int, array{customer: Customer, store: string, aging: array<string, float>}>,
     *     totals: array<string, float>
     * }
     */
    public function build(Carbon $asOfDate): array
    {
        $customers = Customer::query()->orderBy('customer_name')->get();
        $statements = [];
        $storeIds = [];

        foreach ($customers as $customer) {
            $statement = $this->statementService->build(
                $customer,
                $asOfDate->copy()->startOfDay(),
                $asOfDate->copy()->endOfDay(),
            );
            $statements[$customer->id] = $statement;
            $storeIds = array_merge($storeIds, $statement['store_ids']);
        }

        $storeNames = Store::query()
            ->whereIn('id', array_values(array_unique($storeIds)) ?: [0])
            ->pluck('name', 'id');

        $totals = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'over_90' => 0.0,
            'total_due' => 0.0,
        ];
        $rows = [];

        foreach ($customers as $customer) {
            $statement = $statements[$customer->id];
            $customerStores = array_values(array_filter(
                array_map(
                    fn (int $storeId) => $storeNames->get($storeId),
                    $statement['store_ids'],
                ),
            ));

            $rows[] = [
                'customer' => $customer,
                'store' => match (count($customerStores)) {
                    0 => '—',
                    1 => $customerStores[0],
                    default => 'Multiple stores',
                },
                'aging' => $statement['aging'],
            ];

            foreach ($totals as $key => $total) {
                $totals[$key] = round($total + $statement['aging'][$key], 2);
            }
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
        ];
    }
}
