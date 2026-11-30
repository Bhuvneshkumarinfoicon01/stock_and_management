<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnItem extends Model
{
    protected $fillable = [
        'purchase_return_id', 'supplier_purchase_invoice_item_id', 'product_id', 'product_name', 'qty', 'unit_price', 'line_total',
        'is_taxable', 'tax_rate', 'tax_amount',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'is_taxable' => 'boolean',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
        ];
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function supplierPurchaseInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(SupplierPurchaseInvoiceItem::class);
    }
}
