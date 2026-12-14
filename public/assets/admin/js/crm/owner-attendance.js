/* T-057: Owner Dashboard attendance detail dialog. Loads JSON on demand; never reloads the dashboard. */
(function () {
    'use strict';

    var opener = document.getElementById('owner-attendance-open');
    var dialog = document.getElementById('owner-attendance-dialog');
    if (!opener || !dialog || typeof dialog.showModal !== 'function') return;

    var url = dialog.getAttribute('data-url');
    var q = function (sel) { return dialog.querySelector(sel); };
    var el = {
        periodLabel: q('[data-att-period-label]'),
        tabs: dialog.querySelectorAll('[data-att-tab]'),
        nav: q('[data-att-nav]'),
        navLabel: q('[data-att-nav-label]'),
        prev: q('[data-att-prev]'),
        next: q('[data-att-next]'),
        custom: q('[data-att-custom]'),
        department: q('[data-att-department]'),
        employee: q('[data-att-employee]'),
        panel: q('#owner-attendance-panel'),
        message: q('[data-att-message]'),
        summary: q('[data-att-summary]'),
        donut: q('[data-att-donut]'),
        pct: q('[data-att-pct]'),
        chips: q('[data-att-chips]'),
        tableWrap: q('[data-att-table-wrap]'),
        rows: q('[data-att-rows]'),
        totals: q('[data-att-totals]'),
        pager: q('[data-att-pager]'),
        pagePrev: q('[data-att-page-prev]'),
        pageNext: q('[data-att-page-next]'),
        pageLabel: q('[data-att-page-label]'),
        latest: q('[data-att-latest]'),
        importInfo: q('[data-att-import]'),
        completeness: q('[data-att-completeness]'),
        close: q('[data-att-close]')
    };

    var state = { period: 'monthly', page: 1 };
    var last = null;
    var seq = 0;
    var controller = null;
    var loadedOnce = false;
    var employeeOptions = [];

    var fmt = function (n) { return Number(n || 0).toLocaleString('en-IN'); };
    var pctText = function (p) { return p === null || p === undefined ? '—' : (Math.round(p * 10) / 10) + '%'; };
    var dateText = function (iso) {
        if (!iso) return 'None';
        var parts = iso.split('-');
        var d = new Date(Date.UTC(+parts[0], +parts[1] - 1, +parts[2]));
        return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC' });
    };

    function setTab(period) {
        state.period = period;
        state.page = 1;
        delete state.week; delete state.month; delete state.year;
        el.tabs.forEach(function (tab) {
            tab.setAttribute('aria-selected', tab.getAttribute('data-att-tab') === period ? 'true' : 'false');
        });
        el.custom.hidden = period !== 'custom';
        el.nav.hidden = period === 'yesterday' || period === 'custom';
        if (period === 'custom') {
            el.periodLabel.textContent = 'Choose From and To dates, then Apply.';
            if (state.from && state.to) { load(); } else { hideData(); showMessage('Choose From and To dates, then Apply.', 'info'); }
            return;
        }
        load();
    }

    function params() {
        var p = new URLSearchParams();
        p.set('period', state.period);
        var keys = state.period === 'custom' ? ['from', 'to'] : ['week', 'month', 'year'];
        keys.forEach(function (k) { if (state[k]) p.set(k, state[k]); });
        if (el.department.value) p.set('department', el.department.value);
        if (el.employee.value) p.set('employee', el.employee.value);
        if (state.page > 1) p.set('page', String(state.page));
        return p;
    }

    function showMessage(text, tone) {
        el.message.hidden = !text;
        el.message.textContent = text || '';
        el.message.className = 'ow-attd-msg' + (tone ? ' is-' + tone : '');
    }

    function load() {
        if (controller) controller.abort();
        controller = typeof AbortController === 'function' ? new AbortController() : null;
        var mine = ++seq;
        el.panel.setAttribute('aria-busy', 'true');
        showMessage('Loading attendance…', 'info');

        fetch(url + '?' + params().toString(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller ? controller.signal : undefined
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (body) {
                return { status: response.status, body: body };
            });
        }).then(function (res) {
            if (mine !== seq) return;
            el.panel.setAttribute('aria-busy', 'false');
            if (res.status === 422 && res.body && res.body.errors) {
                var first = Object.keys(res.body.errors)[0];
                hideData();
                showMessage(res.body.errors[first][0], 'warn');
                return;
            }
            if (!res.body || !res.body.period) {
                hideData();
                showMessage(res.status === 401 || res.status === 419 ? 'Your session has expired. Please sign in again.'
                    : res.status === 403 ? 'You do not have access to attendance details.'
                        : 'Attendance data could not be loaded. Please try again.', 'error');
                return;
            }
            render(res.body);
        }).catch(function (error) {
            if (error && error.name === 'AbortError') return;
            if (mine !== seq) return;
            el.panel.setAttribute('aria-busy', 'false');
            hideData();
            showMessage('Attendance data could not be loaded. Please check your connection and try again.', 'error');
        });
    }

    function hideData() {
        el.summary.hidden = true;
        el.tableWrap.hidden = true;
        el.pager.hidden = true;
    }

    function render(data) {
        last = data;
        loadedOnce = true;
        el.periodLabel.textContent = data.period.label + (data.period.to !== data.period.calendar_to ? ' (through ' + dateText(data.period.to) + ')' : '');
        el.navLabel.textContent = data.period.label;
        el.prev.disabled = !data.period.prev;
        el.next.disabled = !data.period.next;
        renderFilters(data.filters || {});

        el.latest.textContent = 'Latest available attendance: ' + dateText(data.latest_available_date) + '.';
        el.importInfo.textContent = data.last_import
            ? 'Last completed import: ' + data.last_import.confirmed_at + (data.last_import.from ? ' (covering ' + dateText(data.last_import.from) + ' – ' + dateText(data.last_import.to) + ')' : '') + '.'
            : 'No completed import metadata available.';

        var tone = { error: 'error', partial: 'warn', awaiting_import: 'info', no_data: 'info' }[data.state];
        showMessage(data.message || (data.state === 'no_data' ? 'No attendance data for this period.' : ''), tone);

        var c = data.completeness;
        el.completeness.textContent = c && c.message && c.message !== data.message ? c.message : '';

        var s = data.summary;
        if (data.state === 'error' || !s) { hideData(); return; }

        renderSummary(s);
        renderTable(data.employees);
    }

    function renderSummary(s) {
        el.summary.hidden = false;
        var chart = Math.max(1, s.present + s.absent + s.leave + s.half_day);
        var stops = [], cursor = 0;
        [['present', 'var(--ow-green)'], ['absent', 'var(--ow-red)'], ['leave', 'var(--ow-amber)'], ['half_day', 'var(--ow-violet)']].forEach(function (pair) {
            var share = Math.round(s[pair[0]] / chart * 10000) / 100;
            if (share > 0) { stops.push(pair[1] + ' ' + cursor + '% ' + (cursor + share) + '%'); cursor += share; }
        });
        el.donut.style.background = 'conic-gradient(' + (stops.length ? stops.join(', ') : 'var(--ow-slate-soft) 0 100%') + ')';
        el.donut.setAttribute('aria-label', 'Attendance ' + pctText(s.percentage) + ': ' + s.present + ' present, ' + s.absent + ' absent, ' + s.leave + ' leave');
        el.pct.textContent = pctText(s.percentage);

        el.chips.textContent = '';
        [
            ['ok', 'Present', s.present], ['bad', 'Absent', s.absent], ['lv', 'Leave', s.leave],
            ['hd', 'Half-days', s.half_day], ['off', 'Weekly offs', s.weekly_off], ['off', 'Holidays', s.holiday],
            ['off', 'Worked on off day', s.off_day_worked], ['off', 'Unclassified', s.other], ['off', 'No record (not absent)', s.not_received],
            ['tot', 'Recorded employee-days', s.recorded], ['tot', 'Employees', s.employees]
        ].forEach(function (c) {
            if ((c[1] === 'Unclassified' || c[1] === 'Worked on off day' || c[1] === 'No record (not absent)') && !c[2]) return;
            var chip = document.createElement('div');
            chip.className = 'ow-attd-chip ' + c[0];
            var b = document.createElement('b'); b.textContent = fmt(c[2]); b.setAttribute('data-tnum', '');
            var span = document.createElement('span'); span.textContent = c[1];
            chip.appendChild(b); chip.appendChild(span);
            el.chips.appendChild(chip);
        });
    }

    function cell(row, text, cls, label) {
        var td = document.createElement('td');
        td.textContent = text;
        if (cls) td.className = cls;
        if (label) td.setAttribute('data-label', label);
        row.appendChild(td);
        return td;
    }

    var COLUMNS = [
        ['present', 'Present'], ['absent', 'Absent'], ['leave', 'Leave'], ['weekly_off', 'Weekly off'],
        ['holiday', 'Holidays'], ['half_day', 'Half-days'], ['off_day_worked', 'Off-day worked'], ['not_received', 'No record']
    ];

    function renderTable(page) {
        el.rows.textContent = '';
        el.totals.textContent = '';
        if (!page || !page.rows || !page.rows.length) {
            el.tableWrap.hidden = true;
            el.pager.hidden = true;
            return;
        }
        el.tableWrap.hidden = false;
        page.rows.forEach(function (r) {
            var tr = document.createElement('tr');
            var th = document.createElement('th'); th.scope = 'row'; th.textContent = r.name; th.setAttribute('data-label', 'Employee');
            tr.appendChild(th);
            cell(tr, r.department, '', 'Department');
            COLUMNS.forEach(function (c) { cell(tr, fmt(r[c[0]]), 'num', c[1]); });
            cell(tr, pctText(r.percentage), 'num', 'Attendance %');
            cell(tr, fmt(r.recorded), 'num', 'Recorded days');
            el.rows.appendChild(tr);
        });

        if (page.totals) {
            var t = page.totals;
            var tr = document.createElement('tr');
            var th = document.createElement('th'); th.scope = 'row'; th.textContent = 'Total (' + fmt(t.employees) + ' employees)'; th.setAttribute('data-label', 'Total');
            tr.appendChild(th);
            cell(tr, '', '', 'Department');
            COLUMNS.forEach(function (c) { cell(tr, fmt(t[c[0]]), 'num', c[1]); });
            cell(tr, pctText(t.percentage), 'num', 'Attendance %');
            cell(tr, fmt(t.recorded), 'num', 'Recorded days');
            el.totals.appendChild(tr);
        }

        el.pager.hidden = page.last_page <= 1;
        el.pageLabel.textContent = 'Page ' + page.page + ' of ' + page.last_page + ' · ' + fmt(page.total) + ' employees';
        el.pagePrev.disabled = page.page <= 1;
        el.pageNext.disabled = page.page >= page.last_page;
        state.page = page.page;
    }

    function renderFilters(filters) {
        var departments = filters.departments || [];
        var currentDept = el.department.value;
        el.department.length = 1;
        departments.forEach(function (d) {
            var o = new Option(d.label, d.key);
            el.department.add(o);
        });
        el.department.value = departments.some(function (d) { return d.key === currentDept; }) ? currentDept : '';
        employeeOptions = filters.employees || [];
        renderEmployees();
    }

    function renderEmployees() {
        var current = el.employee.value;
        var dept = el.department.value;
        el.employee.length = 1;
        employeeOptions.filter(function (e) { return !dept || e.department === dept; }).forEach(function (e) {
            el.employee.add(new Option(e.name, e.id));
        });
        el.employee.value = Array.prototype.some.call(el.employee.options, function (o) { return o.value === current; }) ? current : '';
    }

    opener.addEventListener('click', function () {
        dialog.showModal();
        if (!loadedOnce) setTab('monthly');
    });
    el.close.addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', function () { opener.focus(); });

    el.tabs.forEach(function (tab) {
        tab.addEventListener('click', function () { setTab(tab.getAttribute('data-att-tab')); });
        tab.addEventListener('keydown', function (event) {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
            var list = Array.prototype.slice.call(el.tabs);
            var i = list.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : -1);
            var target = list[(i + list.length) % list.length];
            target.focus();
            target.click();
        });
    });

    function step(direction) {
        if (!last || !last.period) return;
        var value = direction < 0 ? last.period.prev : last.period.next;
        if (!value) return;
        var key = { weekly: 'week', monthly: 'month', yearly: 'year' }[state.period];
        if (!key) return;
        state[key] = value;
        state.page = 1;
        load();
    }
    el.prev.addEventListener('click', function () { step(-1); });
    el.next.addEventListener('click', function () { step(1); });

    el.custom.addEventListener('submit', function (event) {
        event.preventDefault();
        var from = el.custom.from.value, to = el.custom.to.value;
        if (!from || !to) { showMessage('Choose both From and To dates.', 'warn'); return; }
        if (from > to) { showMessage('To date must be on or after From date.', 'warn'); return; }
        state.from = from; state.to = to; state.page = 1;
        load();
    });

    el.department.addEventListener('change', function () { renderEmployees(); state.page = 1; load(); });
    el.employee.addEventListener('change', function () { state.page = 1; load(); });
    el.pagePrev.addEventListener('click', function () { if (state.page > 1) { state.page--; load(); } });
    el.pageNext.addEventListener('click', function () { state.page++; load(); });
})();
