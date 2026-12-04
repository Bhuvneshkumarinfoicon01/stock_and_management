@php
    $orderSelectId = $orderSelectId ?? 'sale_return_order_id';
    $customerSelectId = $customerSelectId ?? 'sale_return_customer_id';
    $storeSelectId = $storeSelectId ?? 'sale_return_store_id';
    $pickerPrefix = $pickerPrefix ?? 'sale_return';
    $formId = $formId ?? 'sale-return-form';
@endphp
<script>
(function ($) {
    const pickerPrefix = @json($pickerPrefix);
    const $order = $('#' + @json($orderSelectId));
    const $customer = $('#' + @json($customerSelectId));
    const $store = $('#' + @json($storeSelectId));
    const $search = $('#' + pickerPrefix + '_product_search');
    const $list = $('#' + pickerPrefix + '_product_list');
    const $tbody = $('#' + pickerPrefix + '_product_tbody');
    const $taxExempt = $('#' + pickerPrefix + '_tax_exempt');
    const orderItemsUrlTemplate = @json(route('admin.sale-returns.order-items', ['order' => '__ORDER__']));
    const productsUrl = @json(route('admin.get-products-invoice'));
    const oldProductIds = @json(old('product_id', []));
    const oldOrderItemIds = @json(old('order_item_id', []));
    const oldQuantities = @json(old('qty', []));
    const oldProductNames = @json(old('product_name', []));
    const oldSkus = @json(old('sku', []));
    const oldCategories = @json(old('category', []));
    const oldCategoryIds = @json(old('category_id', []));
    const oldPrices = @json(old('price', []));
    const oldLineTaxable = @json(old('line_is_taxable', []));
    const oldLineTaxRates = @json(old('line_tax_rate', []));

    let orderItems = [];

    function recalculateTotals() {
        if (window.InvoicePerLineTax) {
            window.InvoicePerLineTax.calculateTotals({
                tbodySelector: '#' + pickerPrefix + '_product_tbody',
            });
        }
    }

    function clearRows() {
        $tbody.empty();
        $list.empty().hide();
        recalculateTotals();
    }

    function showRequestError(xhr, fallback) {
        const message = (xhr.responseJSON || {}).message || fallback;
        Swal.fire({ icon: 'error', title: 'Error', text: message });
    }

    function addOption(item, isInvoiceItem) {
        const $option = $('<li class="list-group-item ' + pickerPrefix + '-product-item" style="cursor:pointer;"></li>');
        $option.attr('data-id', item.product_id);
        $option.attr('data-name', item.product_name);
        $option.attr('data-sku', item.sku || '');
        $option.attr('data-category', item.category || item.category_name || '');
        $option.attr('data-category_id', item.category_id || '');
        $option.attr('data-price', item.unit_price != null ? item.unit_price : (item.price || 0));
        $option.attr('data-is_taxable', item.is_taxable ? 1 : 0);
        $option.attr('data-tax_rate', item.tax_rate != null ? item.tax_rate : 0);
        if (isInvoiceItem) {
            $option.attr('data-invoice-item-id', item.order_item_id);
            $option.attr('data-max-qty', item.max_qty);
        }
        $option.text(
            (item.product_name || '')
            + ' - SKU: ' + (item.sku || '')
            + (isInvoiceItem ? ' - Max return: ' + item.max_qty : ' - Qty: ' + (item.total_quantity ?? 0))
            + ' - Unit price: ' + Number(item.unit_price != null ? item.unit_price : (item.price || 0)).toFixed(2)
        );
        $list.append($option);
    }

    function showProducts(products, isInvoiceItems) {
        $list.empty();
        if (!products.length) {
            $list.append($('<li class="list-group-item">').text(isInvoiceItems ? 'No returnable products on this invoice' : 'No products found'));
            $list.show();
            return;
        }

        products.forEach(function (item) {
            addOption(item, isInvoiceItems);
        });
        $list.show();
    }

    function filterOrderItems(query) {
        const needle = String(query || '').trim().toLowerCase();
        showProducts(orderItems.filter(function (item) {
            return !needle
                || String(item.product_name || '').toLowerCase().includes(needle)
                || String(item.sku || '').toLowerCase().includes(needle);
        }), true);
    }

    function fetchStoreProducts(query) {
        if (!$store.val()) {
            $list.empty().hide();
            return;
        }

        $.ajax({
            url: productsUrl,
            method: 'GET',
            data: { store_id: $store.val(), query: query || '' },
        }).done(function (products) {
            showProducts(products || [], false);
        }).fail(function (xhr) {
            showRequestError(xhr, 'Failed to load products.');
        });
    }

    function restoreManualRows() {
        if (typeof window[pickerPrefix + 'AddProductRow'] !== 'function') return;

        oldProductIds.forEach(function (productId, index) {
            if (!productId) return;
            const isTaxable = oldLineTaxable[index] == null ? true : oldLineTaxable[index] != '0';
            window[pickerPrefix + 'AddProductRow'](
                productId,
                oldProductNames[index] || '',
                oldSkus[index] || '',
                oldCategories[index] || '',
                oldCategoryIds[index] || '',
                oldPrices[index] || 0,
                oldQuantities[index] || 1,
                true,
                isTaxable,
                oldLineTaxRates[index] || 0,
                null,
                null
            );
        });
        recalculateTotals();
    }

    function restoreInvoiceRows() {
        if (typeof window[pickerPrefix + 'AddProductRow'] !== 'function') return;

        oldProductIds.forEach(function (productId, index) {
            const orderItemId = oldOrderItemIds[index];
            const item = orderItemId
                ? orderItems.find(function (entry) {
                    return String(entry.order_item_id) === String(orderItemId);
                })
                : orderItems.find(function (entry) {
                    return String(entry.product_id) === String(productId);
                });
            if (!item || String(item.product_id) !== String(productId)) return;

            window[pickerPrefix + 'AddProductRow'](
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
                item.order_item_id
            );
        });
        lockInvoiceRows();
        recalculateTotals();
    }

    function lockInvoiceRows() {
        $tbody.find('tr').each(function () {
            const $row = $(this);
            $row.find('input[name="price[]"]').prop('readonly', true);
            $row.find('.line-taxable-cb').prop('disabled', true);
            $row.find('input[name="line_tax_rate[]"]').prop('readonly', true);
        });
    }

    function loadOrderItems(orderId, restoreRows) {
        orderItems = [];
        clearRows();
        if (!orderId) {
            $taxExempt.prop('disabled', false);
            $search.prop('disabled', !$store.val()).attr('placeholder', 'Search Product by Name or SKU');
            if (restoreRows) restoreManualRows();
            return;
        }

        $search.prop('disabled', true).attr('placeholder', 'Loading invoice products...');
        $.ajax({
            url: orderItemsUrlTemplate.replace('__ORDER__', orderId),
            method: 'GET',
            data: { customer_id: $customer.val(), store_id: $store.val() },
        }).done(function (response) {
            const order = response.order || {};
            if (order.customer_id) $customer.val(String(order.customer_id));
            if (order.store_id) $store.val(String(order.store_id));
            $taxExempt.prop('checked', !!order.tax_exempt).prop('disabled', true);
            orderItems = response.items || [];
            $search.prop('disabled', false).attr('placeholder', 'Search products on selected invoice');
            if (restoreRows) restoreInvoiceRows();
            if (!orderItems.length) {
                Swal.fire({
                    icon: 'info',
                    title: 'No returnable products',
                    text: 'This invoice has no remaining products available to return.',
                });
            }
        }).fail(function (xhr) {
            $order.val('');
            $taxExempt.prop('disabled', false).prop('checked', false);
            $search.prop('disabled', !$store.val()).attr('placeholder', 'Search Product by Name or SKU');
            showRequestError(xhr, 'Could not load products from this invoice.');
        });
    }

    function clearInvoiceIfContextChanged() {
        const $option = $order.find(':selected');
        if (
            $order.val()
            && (String($option.data('customer')) !== String($customer.val())
                || String($option.data('store')) !== String($store.val()))
        ) {
            $order.val('');
            loadOrderItems('', false);
        }
    }

    $order.on('change', function () {
        const $option = $(this).find(':selected');
        if ($option.val()) {
            $customer.val(String($option.data('customer')));
            $store.val(String($option.data('store'))).trigger('change');
        }
        loadOrderItems($(this).val(), false);
    });

    $customer.add($store).on('change', clearInvoiceIfContextChanged);
    $(document).on('click', '.' + pickerPrefix + '-product-item', function () {
        if ($order.val()) {
            window.setTimeout(lockInvoiceRows, 0);
        }
    });
    $search.on('focus keyup', function () {
        if ($order.val()) {
            filterOrderItems($(this).val());
        } else {
            fetchStoreProducts($(this).val());
        }
    });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('#' + pickerPrefix + '_product_search, #' + pickerPrefix + '_product_list').length) {
            $list.hide();
        }
    });

    if ($order.val()) {
        const $option = $order.find(':selected');
        $customer.val(String($option.data('customer')));
        $store.val(String($option.data('store')));
        loadOrderItems($order.val(), true);
    } else {
        $search.prop('disabled', !$store.val());
        restoreManualRows();
    }
})(jQuery);
</script>
