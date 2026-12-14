/* Automation & Queue Health: detail dialog. Renders JSON with textContent only. */
(function () {
    'use strict';

    var root = document.querySelector('[data-automation-health]');
    if (!root) return;

    var dialog = root.querySelector('[data-ah-dialog]');
    var body = root.querySelector('[data-ah-dialog-body]');
    if (!dialog || !body) return;

    function humanize(key) {
        return String(key).replace(/_/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); });
    }

    function render(data) {
        body.textContent = '';
        var list = document.createElement('dl');
        Object.keys(data).forEach(function (key) {
            var value = data[key];
            if (Array.isArray(value) && key === 'attempts') return;
            var dt = document.createElement('dt');
            dt.textContent = humanize(key);
            var dd = document.createElement('dd');
            if (value === null || value === undefined || value === '') {
                dd.textContent = '—';
            } else if (typeof value === 'object') {
                dd.textContent = JSON.stringify(value);
            } else {
                dd.textContent = String(value);
            }
            list.appendChild(dt);
            list.appendChild(dd);
        });
        body.appendChild(list);

        if (Array.isArray(data.attempts) && data.attempts.length) {
            var heading = document.createElement('h3');
            heading.className = 'ah-sub';
            heading.textContent = 'Attempt history';
            body.appendChild(heading);
            var table = document.createElement('table');
            table.className = 'ah-table';
            var head = table.createTHead().insertRow();
            ['Cycle', 'Attempt', 'Status', 'Business', 'Started', 'Error'].forEach(function (h) {
                var th = document.createElement('th');
                th.textContent = h;
                head.appendChild(th);
            });
            var tbody = table.createTBody();
            data.attempts.forEach(function (a) {
                var row = tbody.insertRow();
                [a.cycle + (a.manual_retry ? ' (manual)' : ''), a.attempt, a.status, a.business_status || '—', a.started_at || '—', a.error_type || '—']
                    .forEach(function (v) { row.insertCell().textContent = String(v); });
            });
            var wrap = document.createElement('div');
            wrap.className = 'k-tblwrap';
            wrap.appendChild(table);
            body.appendChild(wrap);
        }
    }

    root.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-ah-detail]');
        if (trigger) {
            event.preventDefault();
            body.textContent = 'Loading…';
            if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
            fetch(trigger.getAttribute('data-ah-detail'), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                })
                .then(render)
                .catch(function () { body.textContent = 'Details could not be loaded. Refresh the page and try again.'; });
            return;
        }

        if (event.target.closest('[data-ah-close]')) {
            if (typeof dialog.close === 'function') dialog.close(); else dialog.removeAttribute('open');
        }
    });
})();
