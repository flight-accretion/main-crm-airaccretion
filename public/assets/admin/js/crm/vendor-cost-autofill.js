/*
 * Vendor purchase-cost auto-fill.
 *
 * Vendor Master amounts are defaults for a NEW vendor selection only. The page
 * supplies window.CRM_VENDOR_PRICING = { services: {itemId: {vendorId: "0.00"}},
 * extra_services: {...} } built by App\Services\VendorPricingService::matrix().
 *
 * Rules:
 * - Fill only when the user picks a vendor (or adds a vendor-only extra item).
 *   Nothing runs on page load, so saved lead-specific amounts are never replaced.
 * - Configured zero fills "0.00". Unconfigured leaves the amount as it is,
 *   except that an untouched value this script filled for a previous vendor is
 *   put back to what was there before.
 * - The filled amount stays editable; whatever is saved belongs to this lead.
 */
(function ($, window, document) {
    'use strict';

    if (!$ || window.VendorCostAutofill) {
        return;
    }

    var NS = '.vendorCostAutofill';
    var FILLED = 'data-vendor-cost-autofilled';
    var VALUE = 'data-vendor-cost-value';
    var BEFORE = 'data-vendor-cost-before';
    var HINT = 'Auto-filled from Vendor Master. You can change it for this booking.';

    function matrix() {
        var data = window.CRM_VENDOR_PRICING;
        return data && typeof data === 'object' ? data : {};
    }

    function lookup(type, itemId, vendorId) {
        if (!itemId || !vendorId) {
            return null;
        }

        var group = matrix()[type === 'service' ? 'services' : 'extra_services'] || {};
        var byVendor = group[String(itemId)];

        if (!byVendor || !Object.prototype.hasOwnProperty.call(byVendor, String(vendorId))) {
            return null;
        }

        var amount = byVendor[String(vendorId)];

        return amount === null || amount === undefined || amount === '' ? null : String(amount);
    }

    function notify(input) {
        // Native events reach both jQuery and addEventListener totals handlers.
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function clearMarkers(input) {
        input.removeAttribute(FILLED);
        input.removeAttribute(VALUE);
        input.removeAttribute(BEFORE);
        if (input.getAttribute('title') === HINT) {
            input.removeAttribute('title');
        }
    }

    /**
     * Apply a looked-up amount (or null) to one amount input.
     */
    function apply(input, amount) {
        if (!input) {
            return;
        }

        var current = input.value;
        var untouchedFill = input.getAttribute(FILLED) === '1'
            && current === input.getAttribute(VALUE);

        if (amount !== null) {
            if (!untouchedFill) {
                // Remember the manual / previous value to restore if a later
                // vendor has no configured amount.
                input.setAttribute(BEFORE, current);
            }

            input.value = amount;
            input.setAttribute(FILLED, '1');
            input.setAttribute(VALUE, amount);
            input.setAttribute('title', HINT);

            if (current !== amount) {
                notify(input);
            }

            return;
        }

        if (untouchedFill) {
            input.value = input.getAttribute(BEFORE) || '';
            clearMarkers(input);
            notify(input);
            return;
        }

        clearMarkers(input);
    }

    /* Service / customer extra-service rows: one vendor per row. */
    function onRowVendorChange() {
        var isExtra = $(this).hasClass('extra-vendor-select');
        var $row = $(this).closest('tr');
        var itemId = $row.find(isExtra ? '.extra-service-select' : '.service-select').val();
        var amountInput = $row.find(isExtra ? '.extra-vendor-amount' : '.vendor-amount').get(0);

        if (!amountInput || !itemId) {
            return;
        }

        apply(amountInput, lookup(isExtra ? 'extra_service' : 'service', itemId, $(this).val()));
    }

    /* Vendor-only extra services: one vendor for a group of items. */
    function selectedVendorExtraItems(group) {
        return $(group).find('.vendor-extra-item').filter(function () {
            return $(this).find('.vendor-extra-checkbox').is(':checked');
        });
    }

    function onGroupVendorChange() {
        var group = $(this).closest('.vendor-extra-group');
        var vendorId = $(this).val();

        selectedVendorExtraItems(group).each(function () {
            var input = $(this).find('.vendor-extra-amount').get(0);
            apply(input, lookup('extra_service', $(this).attr('data-extra-id'), vendorId));
        });
    }

    /**
     * Called when an item is newly added to a vendor-only group. Fills only an
     * empty amount, so a typed amount is never replaced.
     */
    function fillVendorExtraItem(group, item) {
        if (!group || !item) {
            return;
        }

        var input = $(item).find('.vendor-extra-amount').get(0);
        var vendorId = $(group).find('.vendor-extra-vendor-select').val();

        if (!input || String(input.value).trim() !== '') {
            return;
        }

        var amount = lookup('extra_service', $(item).attr('data-extra-id'), vendorId);

        if (amount !== null) {
            apply(input, amount);
        }
    }

    /* A typed amount is the user's own; stop treating it as an auto-fill. */
    function onManualEdit(event) {
        var input = event.target;
        if (event.isTrigger || !event.originalEvent || !event.originalEvent.isTrusted) {
            return;
        }
        if (input.getAttribute(FILLED) === '1' && input.value !== input.getAttribute(VALUE)) {
            clearMarkers(input);
        }
    }

    $(document)
        .off(NS)
        .on('change' + NS, '.vendor-select, .extra-vendor-select', onRowVendorChange)
        .on('change' + NS, '.vendor-extra-vendor-select', onGroupVendorChange)
        .on('input' + NS, '.vendor-amount, .extra-vendor-amount, .vendor-extra-amount', onManualEdit);

    window.VendorCostAutofill = {
        lookup: lookup,
        apply: apply,
        fillVendorExtraItem: fillVendorExtraItem
    };
})(window.jQuery, window, document);
