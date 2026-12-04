<?php

namespace App\Services;

use App\Models\Store;
use App\Models\Supplier;
use Carbon\Carbon;

class SupplierAgingReportService
{
    public function __construct(private readonly SupplierStatementService $statementService)
    {
    }

    /**
     * @return array{
     *     rows: array<int, array{supplier: Supplier, store: string, aging: array<string, float>}>,
     *     totals: array<string, float>
     * }
     */
    public function build(Carbon $asOfDate): array
    {
        $suppliers = Supplier::query()->orderBy('company_name')->get();
        $statements = [];
        $storeIds = [];

        foreach ($suppliers as $supplier) {
            $statement = $this->statementService->build(
                $supplier,
                $asOfDate->copy()->startOfDay(),
                $asOfDate->copy()->endOfDay(),
            );
            $statements[$supplier->id] = $statement;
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

        foreach ($suppliers as $supplier) {
            $statement = $statements[$supplier->id];
            $supplierStores = array_values(array_filter(
                array_map(
                    fn (int $storeId) => $storeNames->get($storeId),
                    $statement['store_ids'],
                ),
            ));

            $rows[] = [
                'supplier' => $supplier,
                'store' => match (count($supplierStores)) {
                    0 => '—',
                    1 => $supplierStores[0],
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
