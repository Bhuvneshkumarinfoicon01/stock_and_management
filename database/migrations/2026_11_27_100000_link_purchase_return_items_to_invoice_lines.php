<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->foreignId('supplier_purchase_invoice_item_id')
                ->nullable()
                ->after('purchase_return_id')
                ->constrained('supplier_purchase_invoice_items')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->dropForeign(['supplier_purchase_invoice_item_id']);
            $table->dropColumn('supplier_purchase_invoice_item_id');
        });
    }
};
