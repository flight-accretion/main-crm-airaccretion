<div class="vendor-pricing-section"
     id="{{ $prefix }}_pricing_section">

    <div class="vendor-pricing-heading">
        <h6>Vendor Purchase Amount</h6>
        <small>
            Configure the purchase amount for each selected item.
        </small>
    </div>

    <div class="vendor-pricing-table-wrap">
        <table class="vendor-pricing-table">
            <thead>
                <tr>
                    <th>Service / Extra Service</th>
                    <th>Type</th>
                    <th>Preset Amount (₹)</th>
                    <th>Vendor Amount (₹)</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody id="{{ $prefix }}_pricing_rows">
            </tbody>
        </table>

        <div id="{{ $prefix }}_pricing_empty"
             class="vendor-pricing-empty">
            Select services or extra services to configure
            vendor purchase amounts.
        </div>
    </div>

    <div class="vendor-pricing-footer">
        <span>Total Configured Vendor Cost</span>
        <strong id="{{ $prefix }}_pricing_total">
            ₹0.00
        </strong>
    </div>

    <small class="vendor-pricing-note">
        Blank means not configured. Zero is a valid amount.
    </small>

    {{-- Session errors come from the Add form's full-page submit. The Edit
         form submits by AJAX and shows its own errors, so it must not repeat these. --}}
    @foreach ($prefix === 'add' ? $errors->getMessages() : [] as $field => $messages)
        @if (
            $field === 'service_amounts' ||
            $field === 'extra_service_amounts' ||
            strpos($field, 'service_amounts.') === 0 ||
            strpos($field, 'extra_service_amounts.') === 0
        )
            @foreach ($messages as $message)
                <div class="text-red-500 text-xs">
                    {{ $message }}
                </div>
            @endforeach
        @endif
    @endforeach

</div>
