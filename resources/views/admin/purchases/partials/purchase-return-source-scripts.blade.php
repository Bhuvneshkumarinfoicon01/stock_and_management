@php
    $supplierSelectId = $supplierSelectId ?? 'pr_supplier_id';
    $storeSelectId = $storeSelectId ?? 'purchase_store_id';
    $invoiceSelectId = $invoiceSelectId ?? 'pr_invoice_id';
    $pickerPrefix = $pickerPrefix ?? 'pr';
@endphp
<script>
(function ($) {
    const $supplier = $('#' + @json($supplierSelectId));
    const $store = $('#' + @json($storeSelectId));
    const $invoice = $('#' + @json($invoiceSelectId));
    const $search = $('#' + @json($pickerPrefix . '_product_search'));
    const $list = $('#' + @json($pickerPrefix . '_product_list'));
    const $tbody = $('#' + @json($pickerPrefix . '_product_tbody'));
    const $taxExempt = $('#' + @json($pickerPrefix . '_tax_exempt'));
    const storesUrl = @json(route('admin.purchase-returns.stores'));
    const invoicesUrl = @json(route('admin.purchase-returns.invoices'));
    const invoiceItemsUrlTemplate = @json(route('admin.purchase-returns.invoice-items', ['invoice' => '__INVOICE__']));
    const productsUrl = @json(route('admin.get-products-invoice'));
    const initialSupplierId = @json($initialSupplierId ?? '');
    const initialStoreId = @json($initialStoreId ?? '');
    const initialInvoiceId = @json($initialInvoiceId ?? '');
    const oldProductIds = @json(old('product_id', []));
    const oldQuantities = @json(old('qty', []));
    const oldProductNames = @json(old('product_name', []));
    const oldSkus = @json(old('sku', []));
    const oldCategories = @json(old('category', []));
    const oldCategoryIds = @json(old('category_id', []));
    const oldPrices = @json(old('price', []));
    const oldLineTaxable = @json(old('line_is_taxable', []));
    const oldLineTaxRates = @json(old('line_tax_rate', []));
    const oldInvoiceItemIds = @json(old('supplier_purchase_invoice_item_id', []));

    let suppressChanges = false;
    let invoiceProducts = [];
    let preferredStoreId = initialSupplierId ? '' : initialStoreId;

    $store.prop('disabled', true);
    $invoice.prop('disabled', true);
    $search.prop('disabled', true);

    function clearRows() {
        $tbody.empty();
        $list.empty().hide();
        $search.val('');
        if (window.InvoicePerLineTax) {
            window.InvoicePerLineTax.calculateTotals({ tbodySelector: '#' + @json($pickerPrefix . '_product_tbody') });
        }
    }

    function setSelectOptions($select, placeholder, options, selectedId) {
        $select.empty().append($('<option>', { value: '', text: placeholder }));
        (options || []).forEach(function (option) {
            $select.append($('<option>', { value: String(option.id), text: option.name || option.label }));
        });
        if (selectedId && $select.find('option[value="' + String(selectedId) + '"]').length) {
            $select.val(String(selectedId));
        }
    }

    function resetTaxExempt(isLocked, value) {
        $taxExempt.prop('checked', !!value).prop('disabled', !!isLocked);
    }

    function loadStores(supplierId, selectedStoreId) {
        setSelectOptions($store, supplierId ? 'Choose store' : 'Choose supplier first', [], null);
        setSelectOptions($invoice, 'Choose supplier and store first', [], null);
        $store.prop('disabled', true);
        $invoice.prop('disabled', true);
        clearRows();
        invoiceProducts = [];

        if (!supplierId) {
            return $.Deferred().resolve().promise();
        }

        return $.ajax({
            url: storesUrl,
            method: 'GET',
            data: { supplier_id: supplierId },
        }).done(function (stores) {
            setSelectOptions($store, 'Choose store', stores, selectedStoreId);
            $store.prop('disabled', !stores || stores.length === 0);
        }).fail(function (xhr) {
            showRequestError(xhr, 'Could not load stores for this supplier.');
        });
    }

    function loadInvoices(supplierId, storeId, selectedInvoiceId) {
        setSelectOptions($invoice, 'Choose related invoice', [], null);
        $invoice.prop('disabled', true);
        invoiceProducts = [];
        clearRows();
        resetTaxExempt(false, false);

        if (!supplierId || !storeId) {
            setSelectOptions($invoice, 'Choose supplier and store first', [], null);
            return $.Deferred().resolve().promise();
        }

        return $.ajax({
            url: invoicesUrl,
            method: 'GET',
            data: { supplier_id: supplierId, store_id: storeId },
        }).done(function (invoices) {
            setSelectOptions($invoice, 'Optional — choose related invoice', (invoices || []).map(function (item) {
                return { id: item.id, label: item.label };
            }), selectedInvoiceId);
            $invoice.prop('disabled', !invoices || invoices.length === 0);
        }).fail(function (xhr) {
            showRequestError(xhr, 'Could not load invoices for this supplier and store.');
        });
    }

    function renderProductOptions(products) {
        $list.empty();
        if (!products.length) {
            $list.append($('<li class="list-group-item">').text('No eligible products found'));
            $list.show();
            return;
        }

        products.forEach(function (product) {
            const $item = $('<li class="list-group-item pr-product-item" style="cursor:pointer;"></li>');
            $item.attr('data-id', product.product_id);
            $item.attr('data-invoice-item-id', product.invoice_item_id || '');
            $item.attr('data-name', product.product_name);
            $item.attr('data-sku', product.sku || '');
            $item.attr('data-category', product.category || product.category_name || '');
            $item.attr('data-category_id', product.category_id || '');
            $item.attr('data-cost', product.unit_price != null ? product.unit_price : product.cost);
            $item.attr('data-is_taxable', product.is_taxable ? 1 : 0);
            $item.attr('data-tax_rate', product.tax_rate != null ? product.tax_rate : 0);
            if (product.max_qty != null && Number(product.max_qty) > 0) {
                $item.attr('data-max-qty', product.max_qty);
            } else if (product.total_quantity != null && Number(product.total_quantity) > 0) {
                $item.attr('data-max-qty', product.total_quantity);
            }

            const quantityText = product.max_qty != null
                ? 'Max return: ' + product.max_qty
                : 'Available: ' + (product.total_quantity ?? 0);
            $item.text(
                (product.product_name || '')
                + (product.invoice_item_id != null ? ' - Invoice line #' + product.invoice_item_id : '')
                + ' - SKU: ' + (product.sku || '')
                + ' - ' + quantityText
                + ' - Unit price: ' + Number(product.unit_price != null ? product.unit_price : product.cost || 0).toFixed(2)
            );
            $list.append($item);
        });
        $list.show();
    }

    function filterInvoiceProducts(query) {
        const needle = String(query || '').trim().toLowerCase();
        const filtered = invoiceProducts.filter(function (product) {
            return !needle
                || String(product.product_name || '').toLowerCase().includes(needle)
                || String(product.sku || '').toLowerCase().includes(needle);
        });
        renderProductOptions(filtered);
    }

    function fetchStoreProducts(query) {
        const storeId = $store.val();
        if (!storeId) {
            $list.empty().hide();
            return;
        }

        $.ajax({
            url: productsUrl,
            method: 'GET',
            data: { store_id: storeId, query: query || '' },
        }).done(function (products) {
            renderProductOptions(products || []);
        }).fail(function (xhr) {
            showRequestError(xhr, 'Failed to load products.');
        });
    }

    function showRequestError(xhr, fallback) {
        const message = (xhr.responseJSON || {}).message || fallback;
        Swal.fire({ icon: 'error', title: 'Error', text: message });
    }

    function restoreOldRows() {
        if (!oldProductIds.length || typeof window.prAddProductRow !== 'function') {
            return;
        }

        oldProductIds.forEach(function (productId, index) {
            const invoiceItemId = oldInvoiceItemIds[index];
            const item = invoiceItemId
                ? invoiceProducts.find(function (product) {
                    return String(product.invoice_item_id) === String(invoiceItemId);
                })
                : invoiceProducts.find(function (product) {
                    return String(product.product_id) === String(productId);
                });
            if (!item || String(item.product_id) !== String(productId)) {
                return;
            }

            window.prAddProductRow(
                item.product_id,
                item.product_name,
                item.sku || '',
                item.category || '',
                item.category_id || '',
                item.unit_price,
                oldQuantities[index] || 1,
                true,
                item.is_taxable,
                item.tax_rate,
                item.max_qty,
                item.invoice_item_id
            );
        });
    }

    function restoreOldManualRows() {
        if (!oldProductIds.length || typeof window.prAddProductRow !== 'function') {
            return;
        }

        oldProductIds.forEach(function (productId, index) {
            if (!productId) return;
            const taxable = oldLineTaxable[index] == null ? true : oldLineTaxable[index] != '0';
            window.prAddProductRow(
                productId,
                oldProductNames[index] || '',
                oldSkus[index] || '',
                oldCategories[index] || '',
                oldCategoryIds[index] || '',
                oldPrices[index] || 0,
                oldQuantities[index] || 1,
                true,
                taxable,
                oldLineTaxRates[index] || 0,
                null,
                null
            );
        });
    }

    function loadInvoiceItems(invoiceId, restoreRows) {
        invoiceProducts = [];
        clearRows();
        resetTaxExempt(false, false);
        if (!invoiceId) {
            $search.prop('disabled', !$store.val()).attr('placeholder', 'Search Product by Name or SKU');
            return;
        }

        $search.prop('disabled', true).attr('placeholder', 'Loading invoice products...');
        $.ajax({
            url: invoiceItemsUrlTemplate.replace('__INVOICE__', invoiceId),
            method: 'GET',
            data: { supplier_id: $supplier.val(), store_id: $store.val() },
        }).done(function (response) {
            const invoice = response.purchase_invoice || {};
            suppressChanges = true;
            if (invoice.supplier_id) $supplier.val(String(invoice.supplier_id));
            if (invoice.store_id) $store.val(String(invoice.store_id));
            suppressChanges = false;

            invoiceProducts = response.items || [];
            resetTaxExempt(true, invoice.tax_exempt);
            $search.prop('disabled', false).attr('placeholder', 'Search products on selected invoice');
            if (restoreRows) {
                restoreOldRows();
            }
            if (!invoiceProducts.length) {
                Swal.fire({
                    icon: 'info',
                    title: 'No returnable products',
                    text: 'This invoice has no remaining products available to return from the selected store.',
                });
            }
        }).fail(function (xhr) {
            $invoice.val('');
            $search.prop('disabled', ! $store.val()).attr('placeholder', 'Search Product by Name or SKU');
            showRequestError(xhr, 'Could not load products from this invoice.');
        });
    }

    $supplier.on('change', function () {
        if (suppressChanges) return;
        const supplierId = $(this).val();
        const selectedStoreId = preferredStoreId;
        preferredStoreId = '';
        resetTaxExempt(false, false);
        $search.prop('disabled', true);
        loadStores(supplierId, selectedStoreId).done(function () {
            $search.prop('disabled', !$store.val());
            if ($store.val()) {
                loadInvoices(supplierId, $store.val(), null);
            }
        });
    });

    $store.on('change', function () {
        if (suppressChanges) return;
        resetTaxExempt(false, false);
        $search.prop('disabled', ! $(this).val());
        loadInvoices($supplier.val(), $(this).val(), null);
    });

    $invoice.on('change', function () {
        if (suppressChanges) return;
        loadInvoiceItems($(this).val(), false);
    });

    $search.on('focus keyup', function () {
        const query = $(this).val();
        if ($invoice.val()) {
            filterInvoiceProducts(query);
        } else {
            fetchStoreProducts(query);
        }
    });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('#' + @json($pickerPrefix . '_product_search') + ', #' + @json($pickerPrefix . '_product_list')).length) {
            $list.hide();
        }
    });

    if (initialSupplierId) {
        $supplier.val(String(initialSupplierId));
        loadStores(initialSupplierId, initialStoreId).done(function () {
            if (!initialStoreId || !$store.val()) {
                if (!initialInvoiceId) restoreOldManualRows();
                return;
            }
            loadInvoices(initialSupplierId, initialStoreId, initialInvoiceId).done(function () {
                $search.prop('disabled', false);
                if (initialInvoiceId) {
                    if ($invoice.val()) {
                        loadInvoiceItems(initialInvoiceId, true);
                    }
                } else {
                    restoreOldManualRows();
                }
            });
        });
    } else {
        $search.prop('disabled', true);
        restoreOldManualRows();
    }
})(jQuery);
</script>
