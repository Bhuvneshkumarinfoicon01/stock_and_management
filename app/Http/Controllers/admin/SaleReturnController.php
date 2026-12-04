<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\admin\Concerns\NormalizesPurchaseLines;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Order;
use App\Models\ProductStoreMarkup;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Stock;
use App\Models\Store;
use App\Services\AccountingService;
use App\Services\DatatablePaginationService;
use App\Services\InventoryValuationService;
use App\Services\ProductUnitCostService;
use App\Services\StoreSequentialNumberService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleReturnController extends Controller
{
    use NormalizesPurchaseLines;

    public function index(Request $request): View
    {
        $perPage = app(DatatablePaginationService::class)->defaultLength();
        $returns = SaleReturn::query()
            ->with(['customer', 'store', 'order'])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return view('admin.sales.sale-returns-index', compact('returns'));
    }

    public function create(): View
    {
        $customers = Customer::query()->where('status', 1)->orderBy('customer_name')->get();
        $stores = Store::query()->orderBy('name')->get();
        $orders = Order::query()
            ->where(function ($query) {
                $query->whereNull('invoice_status')->orWhere('invoice_status', '!=', 'Draft');
            })
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 3);
            })
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'store_id', 'customer_id', 'customer_name', 'invoice_number']);
        $selectedStoreId = auth()->user()->selected_store_id ?? null;

        return view('admin.sales.sale-returns-create', compact('customers', 'stores', 'orders', 'selectedStoreId'));
    }

    public function returnableOrderItems(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => 'required|integer',
            'store_id' => 'required|integer',
        ]);

        if (
            (int) $order->customer_id !== (int) $validated['customer_id']
            || (int) $order->store_id !== (int) $validated['store_id']
            || ($order->invoice_status ?? null) === 'Draft'
            || (int) $order->status === 3
        ) {
            return response()->json([
                'message' => 'Select a completed sales invoice matching the selected customer and store.',
            ], 422);
        }

        return response()->json([
            'order' => [
                'id' => $order->id,
                'customer_id' => $order->customer_id,
                'store_id' => $order->store_id,
                'tax_exempt' => (bool) $order->tax_exempt,
            ],
            'items' => $this->returnableItemsForOrder($order),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(array_merge([
            'customer_id' => 'required|exists:customers,id',
            'store_id' => 'required|exists:stores,id',
            'order_id' => 'nullable|exists:orders,id',
            'order_item_id' => 'sometimes|array',
            'order_item_id.*' => 'nullable|integer|exists:order_items,id',
            'return_date' => 'required|date',
            'settlement_method' => 'required|in:cash_refund,customer_balance',
            'tax_exempt' => 'nullable|boolean',
            'reason' => 'nullable|string|max:2000',
        ], $this->invoiceStyleLineValidationRules()));

        $manualLines = empty($validated['order_id'])
            ? $this->linesFromInvoiceStyleArrays($request)
            : [];
        if (empty($validated['order_id']) && $manualLines === []) {
            return back()->withErrors(['lines' => 'Add at least one product.'])->withInput();
        }

        foreach ($manualLines as $line) {
            if (! $line['product_id']) {
                throw ValidationException::withMessages([
                    'lines' => 'Select an inventory product for every sale return line.',
                ]);
            }
        }

        DB::transaction(function () use ($validated, $manualLines, $request) {
            $storeId = (int) $validated['store_id'];
            $customerId = (int) $validated['customer_id'];
            $order = null;
            if (! empty($validated['order_id'])) {
                $order = Order::query()->lockForUpdate()->findOrFail((int) $validated['order_id']);
                if ((int) $order->store_id !== $storeId || (int) $order->customer_id !== $customerId) {
                    throw ValidationException::withMessages([
                        'order_id' => 'The selected sales invoice must belong to this customer and store.',
                    ]);
                }
                if (($order->invoice_status ?? null) === 'Draft' || (int) $order->status === 3) {
                    throw ValidationException::withMessages([
                        'order_id' => 'Draft invoices and estimates cannot be returned.',
                    ]);
                }
            }

            $lines = $order
                ? $this->resolveOrderReturnLines($request, $order)
                : $manualLines;
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'Add at least one product.']);
            }
            $taxExempt = $order ? (bool) $order->tax_exempt : $request->boolean('tax_exempt');

            $quantities = [];
            foreach ($lines as $line) {
                $productId = (string) $line['product_id'];
                $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $line['qty'];
            }
            ksort($quantities, SORT_STRING);

            $stocks = [];
            foreach ($quantities as $productId => $qty) {
                $stock = Stock::query()
                    ->where('store_id', $storeId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
                if (! $stock) {
                    throw ValidationException::withMessages([
                        'lines' => "Product {$productId} is not available in the selected store.",
                    ]);
                }
                $stocks[$productId] = $stock;
            }

            $returnDate = Carbon::parse($validated['return_date']);
            $valuation = app(InventoryValuationService::class);
            $soldQuantities = [];
            $orderUnitCosts = [];
            $previouslyReturned = [];
            if ($order) {
                $orderItems = $order->orderItems()->orderBy('id')->get(['product_id', 'qty']);
                foreach ($orderItems as $item) {
                    $productId = (string) $item->product_id;
                    $soldQuantities[$productId] = ($soldQuantities[$productId] ?? 0) + (int) $item->qty;
                }

                $previouslyReturned = SaleReturnItem::query()
                    ->join('sale_returns as sr', 'sale_return_items.sale_return_id', '=', 'sr.id')
                    ->where('sr.order_id', $order->id)
                    ->where('sr.status', 'completed')
                    ->selectRaw('sale_return_items.product_id, SUM(sale_return_items.qty) as returned_qty')
                    ->groupBy('sale_return_items.product_id')
                    ->pluck('returned_qty', 'product_id')
                    ->all();

                foreach ($soldQuantities as $productId => $soldQty) {
                    if ($soldQty <= 0) {
                        continue;
                    }
                    $orderUnitCosts[$productId] = $valuation->costOfIssue(
                        $storeId,
                        $productId,
                        (float) $soldQty,
                        $order->created_at ? Carbon::parse($order->created_at) : $returnDate,
                        (int) $order->id,
                    ) / $soldQty;
                }

                foreach ($quantities as $productId => $qty) {
                    $remainingQty = (int) ($soldQuantities[$productId] ?? 0)
                        - (int) ($previouslyReturned[$productId] ?? 0);
                    if ($remainingQty < $qty) {
                        throw ValidationException::withMessages([
                            'lines' => "Cannot return {$qty} units of {$productId}; only {$remainingQty} units remain returnable on this invoice.",
                        ]);
                    }
                }
            }

            $costedQuantity = [];
            $stockCostTotals = [];
            foreach ($lines as &$line) {
                $productId = (string) $line['product_id'];
                $qty = (float) $line['qty'];
                $alreadyCosted = (float) ($costedQuantity[$productId] ?? 0);
                $cost = isset($orderUnitCosts[$productId])
                    ? $qty * $orderUnitCosts[$productId]
                    : $valuation->costOfIssue(
                        $storeId,
                        $productId,
                        $qty,
                        $returnDate->copy()->endOfDay(),
                        null,
                        $alreadyCosted,
                    );
                $stock = $stocks[$productId];
                if ($cost <= 0) {
                    $fallbackUnitCost = (float) ($stock->average_cost ?: $stock->last_purchase_price ?: $stock->cost ?: 0);
                    $cost = round($qty * $fallbackUnitCost, 2);
                }
                $line['unit_cost'] = round($cost / $qty, 2);
                if ($line['unit_cost'] <= 0) {
                    throw ValidationException::withMessages([
                        'lines' => "A valuation cost is not available for {$line['product_name']}.",
                    ]);
                }
                $line['line_total'] = round($qty * (float) $line['unit_price'], 2);
                $costedQuantity[$productId] = $alreadyCosted + $qty;
                $stockCostTotals[$productId] = ($stockCostTotals[$productId] ?? 0)
                    + round($qty * $line['unit_cost'], 2);
            }
            unset($line);

            [$subtotal, $taxAmount, $totalAmount] = $this->totalsFromPerLineTax($lines);
            if ($totalAmount <= 0) {
                throw ValidationException::withMessages([
                    'lines' => 'The sale return total must be greater than zero.',
                ]);
            }
            $returnNumber = app(StoreSequentialNumberService::class)->issueNextForStore(
                $storeId,
                'sale_return_prefix',
                'next_sale_return_number',
                'SR',
                'sale_returns',
                'return_number',
            ) ?? ('SR-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)));

            $saleReturn = SaleReturn::query()->create([
                'customer_id' => $customerId,
                'store_id' => $storeId,
                'order_id' => $order?->id,
                'return_number' => $returnNumber,
                'return_date' => $validated['return_date'],
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'tax_exempt' => $taxExempt,
                'total_amount' => $totalAmount,
                'settlement_method' => $validated['settlement_method'],
                'status' => 'completed',
                'reason' => $validated['reason'] ?? null,
            ]);

            foreach ($lines as $line) {
                $saleReturn->items()->create($line);
            }

            foreach ($quantities as $productId => $qty) {
                $stock = $stocks[$productId];
                $oldQty = (int) $stock->quantity;
                $oldUnitCost = (float) ($stock->average_cost ?: $stock->last_purchase_price ?: $stock->cost ?: 0);
                $newQty = $oldQty + $qty;
                $newAverageCost = $newQty > 0
                    ? round((($oldQty * $oldUnitCost) + (float) $stockCostTotals[$productId]) / $newQty, 2)
                    : 0;

                $stock->update([
                    'quantity' => $newQty,
                    'total_stock' => $newQty,
                    'average_cost' => $newAverageCost,
                ]);
                app(ProductUnitCostService::class)->syncStock($stock->fresh());
                ProductStoreMarkup::refreshSellingPrice($stock->fresh() ?? $stock);
            }

            app(AccountingService::class)->postSaleReturn($saleReturn->load('items'));

            if ($saleReturn->settlement_method === 'customer_balance') {
                $balanceQuery = CustomerLedgerEntry::query()
                    ->where('customer_id', $customerId)
                    ->when(
                        $saleReturn->order_id,
                        fn ($query) => $query->where('order_id', $saleReturn->order_id),
                        fn ($query) => $query->whereNull('order_id'),
                    );
                $balance = (float) ($balanceQuery->latest('id')->value('balance_after') ?? 0);
                CustomerLedgerEntry::query()->create([
                    'customer_id' => $customerId,
                    'order_id' => $saleReturn->order_id,
                    'entry_type' => 'adjustment',
                    'entry_date' => $returnDate,
                    'description' => 'Sale return '.$saleReturn->return_number,
                    'debit' => 0,
                    'credit' => $totalAmount,
                    'balance_after' => round($balance - $totalAmount, 2),
                    'meta' => ['sale_return_id' => $saleReturn->id],
                ]);
            }
        });

        return redirect()->route('admin.sale-returns.index')->with('success', 'Sale return recorded.');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function returnableItemsForOrder(Order $order): array
    {
        $orderItems = $order->orderItems()->orderBy('id')->get();
        if ($orderItems->isEmpty()) {
            return [];
        }

        $trackedReturns = SaleReturnItem::query()
            ->join('sale_returns as sr', 'sale_return_items.sale_return_id', '=', 'sr.id')
            ->where('sr.order_id', $order->id)
            ->where('sr.status', 'completed')
            ->whereNotNull('sale_return_items.order_item_id')
            ->selectRaw('sale_return_items.order_item_id, SUM(sale_return_items.qty) as returned_qty')
            ->groupBy('sale_return_items.order_item_id')
            ->pluck('returned_qty', 'sale_return_items.order_item_id');
        $legacyReturns = SaleReturnItem::query()
            ->join('sale_returns as sr', 'sale_return_items.sale_return_id', '=', 'sr.id')
            ->where('sr.order_id', $order->id)
            ->where('sr.status', 'completed')
            ->whereNull('sale_return_items.order_item_id')
            ->selectRaw('sale_return_items.product_id, SUM(sale_return_items.qty) as returned_qty')
            ->groupBy('sale_return_items.product_id')
            ->pluck('returned_qty', 'sale_return_items.product_id')
            ->map(fn ($qty) => (int) $qty)
            ->all();
        $stockByProduct = Stock::query()
            ->with('category')
            ->where('store_id', $order->store_id)
            ->whereIn('product_id', $orderItems->pluck('product_id')->unique())
            ->get()
            ->keyBy('product_id');

        $items = [];
        foreach ($orderItems as $orderItem) {
            $productId = (string) $orderItem->product_id;
            $legacyQty = max(0, (int) ($legacyReturns[$productId] ?? 0));
            $trackedQty = min((int) $orderItem->qty, (int) ($trackedReturns[$orderItem->id] ?? 0));
            $legacyAllocation = min((int) $orderItem->qty - $trackedQty, $legacyQty);
            $legacyReturns[$productId] = $legacyQty - $legacyAllocation;
            $maxQty = max(0, (int) $orderItem->qty - $trackedQty - $legacyAllocation);
            if ($maxQty === 0) {
                continue;
            }

            $stock = $stockByProduct->get($productId);
            $isTaxable = ! (bool) $order->tax_exempt && (bool) ($orderItem->is_taxable ?? $stock?->is_taxable ?? true);
            $items[] = [
                'order_item_id' => (int) $orderItem->id,
                'product_id' => $productId,
                'product_name' => $orderItem->product_name,
                'sku' => $orderItem->sku ?: ($stock?->sku ?? ''),
                'category' => $stock?->category?->name ?? '',
                'category_id' => $stock?->category_id,
                'unit_price' => (float) ($orderItem->price ?? 0),
                'qty' => $maxQty,
                'max_qty' => $maxQty,
                'is_taxable' => $isTaxable,
                'tax_rate' => $isTaxable ? (float) ($orderItem->tax_rate ?? $stock?->tax_rate ?? 0) : 0,
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveOrderReturnLines(Request $request, Order $order): array
    {
        $productIds = $request->input('product_id', []);
        $quantities = $request->input('qty', []);
        $orderItemIds = $request->input('order_item_id', []);
        if (
            ! is_array($productIds)
            || ! is_array($quantities)
            || ! is_array($orderItemIds)
            || $productIds === []
            || count($productIds) !== count($quantities)
            || count($productIds) !== count($orderItemIds)
        ) {
            throw ValidationException::withMessages([
                'lines' => 'Select invoice products and enter a return quantity for each.',
            ]);
        }

        $orderItemIds = array_map('strval', $orderItemIds);
        if (in_array('', $orderItemIds, true) || count($orderItemIds) !== count(array_unique($orderItemIds))) {
            throw ValidationException::withMessages([
                'order_item_id' => 'Each invoice line can only be returned once per sale return.',
            ]);
        }

        $returnableItems = collect($this->returnableItemsForOrder($order))->keyBy('order_item_id');
        $lines = [];
        foreach ($orderItemIds as $index => $orderItemId) {
            $productId = (string) ($productIds[$index] ?? '');
            $item = $returnableItems->get((int) $orderItemId);
            if (! $item || (string) $item['product_id'] !== $productId) {
                throw ValidationException::withMessages([
                    "product_id.{$index}" => 'This product is not eligible for return on the selected invoice.',
                ]);
            }

            $qty = (int) $quantities[$index];
            if ($qty < 1 || $qty > (int) $item['max_qty']) {
                throw ValidationException::withMessages([
                    "qty.{$index}" => "Return quantity must be between 1 and {$item['max_qty']} for {$item['product_name']}.",
                ]);
            }

            $unitPrice = round((float) $item['unit_price'], 2);
            $lineTotal = round($qty * $unitPrice, 2);
            $isTaxable = (bool) $item['is_taxable'];
            $taxRate = $isTaxable ? (float) $item['tax_rate'] : 0.0;
            $lines[] = [
                'order_item_id' => (int) $orderItemId,
                'product_id' => $productId,
                'product_name' => (string) $item['product_name'],
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'is_taxable' => $isTaxable,
                'tax_rate' => $taxRate,
                'tax_amount' => $isTaxable ? round($lineTotal * $taxRate / 100, 2) : 0.0,
            ];
        }

        return $lines;
    }
}
