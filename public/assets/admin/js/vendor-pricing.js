(function ($) {
    'use strict';

    const states = {
        add: {
            service_amounts: {},
            extra_service_amounts: {}
        },
        edit: {
            service_amounts: {},
            extra_service_amounts: {}
        }
    };

    const groups = [
        {
            select: 'service_ids',
            field: 'service_amounts',
            label: 'Service'
        },
        {
            select: 'extra_service_ids',
            field: 'extra_service_amounts',
            label: 'Extra Service'
        }
    ];

    function formatAmount(amount) {
        return Number(amount).toLocaleString('en-IN', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function updateTotal(prefix) {
        let total = 0;

        $('#' + prefix + '_pricing_rows')
            .find('.vendor-cost-input')
            .each(function () {
                const amount = Number(this.value);

                if (Number.isFinite(amount) && amount >= 0) {
                    total += amount;
                }
            });

        $('#' + prefix + '_pricing_total')
            .text('₹' + formatAmount(total));
    }

    function render(prefix) {
        const tbody = $('#' + prefix + '_pricing_rows');

        if (!tbody.length) {
            return;
        }

        tbody.empty();

        let rowCount = 0;

        groups.forEach(function (group) {
            const select = $('#' + prefix + '_' + group.select);
            const selectedIds = select.val() || [];
            const amounts = states[prefix][group.field];

            // Remove amounts belonging to deselected items.
            Object.keys(amounts).forEach(function (id) {
                if (!selectedIds.includes(id)) {
                    delete amounts[id];
                }
            });

            select.find('option:selected').each(function () {
                const option = $(this);
                const id = String(this.value);

                const name = option.attr('data-name')
                    || option.text().trim();

                const preset = option.attr('data-amount');

                const currentAmount =
                    amounts[id] === null ||
                    amounts[id] === undefined
                        ? ''
                        : String(amounts[id]);

                const row = $('<tr>');

                $('<td>')
                    .attr('data-label', 'Name')
                    .text(name)
                    .appendTo(row);

                $('<td>')
                    .attr('data-label', 'Type')
                    .text(group.label)
                    .appendTo(row);

                const presetSelect = $('<select>')
                    .attr('aria-label', 'Preset amount for ' + name);

                presetSelect.append(
                    $('<option>', {
                        value: '',
                        text: 'Select preset'
                    })
                );

                if (
                    preset !== undefined &&
                    preset !== '' &&
                    /^[0-9]{1,13}(?:\.[0-9]{1,2})?$/.test(preset)
                ) {
                    presetSelect.append(
                        $('<option>', {
                            value: preset,
                            text: '₹' + formatAmount(preset)
                        })
                    );
                }

                $('<td>')
                    .attr('data-label', 'Preset Amount')
                    .append(presetSelect)
                    .appendTo(row);

                const input = $('<input>', {
                    type: 'number',
                    min: '0',
                    max: '9999999999999.99',
                    step: '0.01',
                    placeholder: 'Enter amount',
                    name: group.field + '[' + id + ']',
                    class: 'vendor-cost-input',
                    'aria-label': 'Vendor amount for ' + name
                }).val(currentAmount);

                input.on('input.vendorPricing', function () {
                    amounts[id] = this.value;
                    updateTotal(prefix);
                });

                presetSelect.on('change.vendorPricing', function () {
                    if (this.value !== '') {
                        input.val(this.value).trigger('input');
                    }
                });

                $('<td>')
                    .attr('data-label', 'Vendor Amount')
                    .append(input)
                    .appendTo(row);

                const removeButton = $('<button>', {
                    type: 'button',
                    class: 'vendor-pricing-remove',
                    text: 'Remove',
                    'aria-label': 'Remove ' + name
                });

                removeButton.on('click.vendorPricing', function () {
                    delete amounts[id];

                    const remaining = (select.val() || [])
                        .filter(function (value) {
                            return value !== id;
                        });

                    // Keep existing Select2 and product handlers active.
                    select.val(remaining).trigger('change');
                });

                $('<td>')
                    .attr('data-label', 'Action')
                    .append(removeButton)
                    .appendTo(row);

                tbody.append(row);
                rowCount++;
            });
        });

        $('#' + prefix + '_pricing_empty')
            .toggle(rowCount === 0);

        updateTotal(prefix);
    }

    function load(prefix, serviceAmounts, extraServiceAmounts) {
        states[prefix] = {
            service_amounts: Object.assign({}, serviceAmounts || {}),
            extra_service_amounts: Object.assign({}, extraServiceAmounts || {})
        };

        render(prefix);
    }

    function clear(prefix) {
        states[prefix] = {
            service_amounts: {},
            extra_service_amounts: {}
        };

        $('#' + prefix + '_pricing_rows').empty();
        $('#' + prefix + '_pricing_empty').show();
        updateTotal(prefix);
    }

    window.VendorPricing = {
        load: load,
        refresh: render,
        clear: clear
    };

    $(function () {
        $(document)
            .off('change.vendorPricing')
            .on(
                'change.vendorPricing',
                '#add_service_ids, #add_extra_service_ids, ' +
                '#edit_service_ids, #edit_extra_service_ids',
                function () {
                    const prefix = this.id.startsWith('add_')
                        ? 'add'
                        : 'edit';

                    render(prefix);
                }
            );
    });

})(jQuery);
