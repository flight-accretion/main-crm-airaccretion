// Vendor refund forms for a cancelled booking that has no ride record.
(function () {
    'use strict';

    const root = document.getElementById('no-ride-refund');
    if (!root) return;

    let saving = false;

    function showError(card, message) {
        const alert = card.querySelector('[data-vendor-alert]');
        alert.hidden = false;
        alert.classList.add('is-error');
        alert.textContent = message;
    }

    function setEditing(card, editing) {
        const form = card.querySelector('[data-vendor-stage="cancellation"]');
        if (!editing) form.reset();
        form.querySelectorAll('[name="cancellation_amount"], [name="refund_reason"]').forEach(field => { field.readOnly = !editing; });
        card.querySelector('[data-vendor-edit]').hidden = editing;
        card.querySelector('[data-vendor-cancel-edit]').hidden = !editing;
        form.querySelector('[type="submit"]').hidden = !editing;
        const receipt = card.querySelector('[data-receipt-fields]');
        receipt.disabled = editing || receipt.dataset.blocked === '1';
    }

    root.addEventListener('click', event => {
        const card = event.target.closest('[data-vendor-refund]');
        if (!card || saving) return;
        if (event.target.closest('[data-vendor-edit]')) setEditing(card, true);
        if (event.target.closest('[data-vendor-cancel-edit]')) setEditing(card, false);
    });

    root.addEventListener('submit', async event => {
        const form = event.target.closest('[data-vendor-stage]');
        if (!form) return;
        event.preventDefault();
        if (saving) return;

        const card = form.closest('[data-vendor-refund]');
        const assessment = card.querySelector('[data-vendor-stage="cancellation"]');
        const button = form.querySelector('[type="submit"]');
        const data = new FormData(form);
        data.set('stage', form.dataset.vendorStage);
        data.set('lead_vendor_payment_id', card.dataset.vendorRefund);
        if (form.dataset.vendorStage === 'refund') {
            data.set('cancellation_amount', assessment.elements.cancellation_amount.value);
            data.set('refund_reason', assessment.elements.refund_reason.value);
        } else {
            data.set('refund_amount', '0');
        }

        saving = true;
        button.disabled = true;
        try {
            const response = await fetch(root.dataset.vendorUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: data
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok || !body.success) {
                throw new Error((body.errors && Object.values(body.errors).flat()[0]) || body.message || 'Request failed (' + response.status + ')');
            }
            window.location.reload();
        } catch (error) {
            saving = false;
            button.disabled = false;
            showError(card, error.message);
        }
    });
})();
