// Standalone: node tests/Browser/PaymentReviewGuards.standalone.cjs
// Executes the REAL Payment Review guard, loader, reversal-draft and receipt
// code extracted from payment-review.blade.php against a tiny jQuery/DOM/overlay
// stub (no network, no database, no browser). Covers: Booking A -> B switching,
// out-of-order and failed loads, stale approve/reject confirmations, reversal
// draft retry/cancel/success, and receipt parent-dialog restore.
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const view = fs.readFileSync(path.resolve(__dirname, '../../resources/views/admin/account/payment-review/payment-review.blade.php'), 'utf8');

function slice(start, end) {
    const a = view.indexOf(start), b = view.indexOf(end, a + start.length);
    if (a < 0 || b < 0) throw Error('marker not found: ' + (a < 0 ? start : end));
    return view.slice(a, b);
}

// The active marker must exist outside HTML comments.
const markup = view.replace(/<!--[\s\S]*?-->/g, '').replace(/\{\{--[\s\S]*?--\}\}/g, '');
assert.match(markup, /<input type="hidden" id="payment-followup-id"/, 'active #payment-followup-id exists outside comments');
assert.doesNotMatch(markup, /id="approve-payment-btn"/, 'bulk approve form stays commented out');

function makeEnv({ markerExists = true } = {}) {
    const state = { values: {}, ajax: [], errors: [], handlers: {}, rendered: { approve: [], reject: [] }, timers: [], confirmCallback: null,
        prompts: [], promptAnswers: [], confirmAnswers: [], alerts: [], overlayOpens: [] };
    const elements = {};
    function el(id) {
        return elements[id] ??= { id, hidden: false, classList: { _s: new Set(), contains(c) { return this._s.has(c); }, add(c) { this._s.add(c); }, remove(c) { this._s.delete(c); } },
            listeners: {}, addEventListener(t, f) { (this.listeners[t] ??= []).push(f); }, removeEventListener(t, f) { this.listeners[t] = (this.listeners[t] || []).filter(x => x !== f); },
            querySelectorAll() { return []; }, contains(node) { return node && node.inHistory === true; } };
    }
    function chain(sel) {
        const proxy = new Proxy(function () {}, {
            get(_, prop) {
                if (prop === 'val') return (...a) => {
                    if (sel === '#payment-followup-id' && !markerExists) return a.length ? proxy : undefined;
                    if (a.length) { state.values[sel] = String(a[0]); return proxy; }
                    return state.values[sel];
                };
                if (prop === 'data') return key => sel && typeof sel === 'object' ? sel[key] : undefined;
                if (prop === 'filter') return fn => {
                    const kind = /approve-individual/.test(sel) ? 'approve' : /reject-individual/.test(sel) ? 'reject' : null;
                    const ids = kind ? state.rendered[kind] : [];
                    return { length: ids.filter(id => fn.call({ 'payment-id': id })).length };
                };
                if (prop === 'length') return 0;
                if (prop === 'empty' && sel === '#payment-history-container') return () => { state.rendered = { approve: [], reject: [] }; return proxy; };
                if (prop === Symbol.toPrimitive) return () => '';
                return (...a) => proxy;
            },
        });
        return proxy;
    }
    const $ = sel => chain(sel);
    $.ajax = opts => { const req = { opts }; state.ajax.push(req); return new Promise((res, rej) => { req.resolve = res; req.reject = rej; }); };
    const document = { getElementById: el, querySelector: () => ({ content: 'csrf' }) };
    const onRegistry = (evt, sel, fn) => { state.handlers[sel] = fn; };
    const sandboxValues = {
        $, document,
        window: { HSOverlay: { open(node) { state.overlayOpens.push(node.id); node.classList.remove('hidden');
            if (node.id === 'receipt-viewer-modal') el('view-payment-review').classList.add('hidden'); }, close() {} },
            prompt: (msg, def) => { state.prompts.push(def); return state.promptAnswers.shift(); },
            confirm: () => state.confirmAnswers.shift(), alert: m => state.alerts.push(m), location: { reload() { state.reloaded = true; } } },
        crypto: { randomUUID: (() => { let n = 0; return () => 'ref-' + (++n); })() },
        setTimeout: fn => state.timers.push(fn),
        MutationObserver: class { constructor(cb) { this.cb = cb; } observe() {} disconnect() {} },
        showErrorModal: (title, msg) => state.errors.push(title),
        showConfirmationModal: (t, m, cb) => { state.confirmCallback = cb; },
        showSuccessMessage: () => {}, prAjaxError: xhr => ({ title: 'Error ' + (xhr && xhr.status), message: 'failed' }),
        followupReceiptUrl: f => '/admin/followups/file/' + encodeURIComponent(f),
        canSelectPastDate: true, today: '2026-11-30',
    };
    const sandbox = new Proxy(sandboxValues, {
        has(t, k) { return k in t || !(k in globalThis); },
        get(t, k) {
            if (k in t) return t[k];
            if (k === Symbol.unscopables) return undefined;
            return (...a) => chain(null); // unknown helpers (updatePaymentHistory, ...) are no-ops
        },
    });
    // $(document).on registrations inside extracted code use onRegistry.
    sandboxValues.$ = new Proxy($, { apply(target, thisArg, args) {
        if (args[0] === document) return { on: onRegistry };
        return target(...args);
    }, get(t, k) { return t[k]; } });
    const code = [
        slice('let prDetailsRequestVersion = 0;', "// Fills the dialog's status pill"),
        slice('let reversingInstallment = false;', 'function updatePaymentHistory('),
        slice('function viewReceipt(fileName, paymentId) {', '// Payment details toggle'),
        slice('// Handle individual payment approve', '// Set current date as default when user clicks'),
        'return { loadPaymentDetails, prCanActOnFollowup, viewReceipt, get version() { return prDetailsRequestVersion; }, get ready() { return prReviewReady; } };',
    ].join('\n');
    const api = new Function('sandbox', 'with (sandbox) { return (function () {\n' + code + '\n})(); }')(sandbox);
    return { api, state, el };
}

const followup = id => ({ followup: { id, status: 3, lead_id: 'L-' + id }, client: {}, representative: null, rides: [], services: [], extraServices: [], paymentHistory: [], latestAudit: null });
function load(env, id) { env.api.loadPaymentDetails(id); return env.state.ajax[env.state.ajax.length - 1]; }
function succeed(env, req, id, payments = []) { req.opts.success(followup(id)); env.state.rendered = { approve: [...payments], reject: [...payments] }; }

// 1. Before the fix (marker commented out) every action is refused.
{
    const env = makeEnv({ markerExists: false });
    succeed(env, load(env, 'A'), 'A', ['pA']);
    assert.equal(env.api.prCanActOnFollowup('A'), false, 'regression reproduced: missing marker blocks all actions');
}
// 2. Normal load enables only that booking.
const env = makeEnv();
const reqA = load(env, 'A');
assert.equal(env.api.prCanActOnFollowup('A'), false, 'not actionable while loading');
succeed(env, reqA, 'A', ['pA']);
assert.equal(env.api.prCanActOnFollowup('A'), true);
// 3. Opening B immediately invalidates A; a late A response cannot restore it.
const reqB = load(env, 'B');
assert.equal(env.api.prCanActOnFollowup('A'), false, 'A invalid as soon as B opens');
reqA.opts.success(followup('A'));
assert.equal(env.api.prCanActOnFollowup('A'), false, 'out-of-order A ignored');
assert.equal(env.api.prCanActOnFollowup('B'), false, 'B not ready yet');
// 4. Failed B leaves nothing actionable.
reqB.opts.error({ status: 500 });
assert.equal(env.api.prCanActOnFollowup('A'), false);
assert.equal(env.api.prCanActOnFollowup('B'), false);
assert.equal(env.state.values['#payment-followup-id'], '', 'marker cleared');
// 5. Mismatched response id is refused.
const reqC = load(env, 'C');
reqC.opts.success(followup('X'));
assert.equal(env.api.prCanActOnFollowup('C'), false);
assert.equal(env.api.prCanActOnFollowup('X'), false);

// 6. Stale approve / reject confirmations cannot run after switching.
for (const [selector, kind] of [['.approve-individual-payment-btn', 'approve'], ['.reject-individual-payment-btn', 'reject']]) {
    const e = makeEnv();
    succeed(e, load(e, 'A'), 'A', ['pA']);
    const handler = e.state.handlers[selector];
    for (const id of ['pA', 'pB']) {
        e.state.values[`.payment-method-select[data-payment-id="${id}"]`] = 'UPI';
        e.state.values[`.received-date-input[data-payment-id="${id}"]`] = '2026-11-30';
    }
    handler.call({ 'payment-id': 'pA' });
    const confirmForA = e.state.confirmCallback;
    assert.ok(confirmForA, kind + ': confirmation opened for A');
    succeed(e, load(e, 'B'), 'B', ['pB']);                    // switch to B
    const before = e.state.ajax.length;
    confirmForA();
    assert.equal(e.state.ajax.length, before, kind + ': stale confirmation sends nothing');
    assert.equal(e.state.errors.at(-1), 'Booking Changed');
    // Valid confirmation on the current booking sends exactly one request.
    handler.call({ 'payment-id': 'pB' });
    e.state.confirmCallback();
    assert.equal(e.state.ajax.length, before + 1, kind + ': current booking action sent');
    assert.match(e.state.ajax.at(-1).opts.url, new RegExp('/payment-history/pB/' + kind + '$'));
    // Not ready (failed load) -> refused before confirmation.
    load(e, 'C').opts.error({ status: 0 });
    e.state.confirmCallback = null;
    handler.call({ 'payment-id': 'pB' });
    assert.equal(e.state.confirmCallback, null, kind + ': no confirmation when no booking is loaded');
}

// 7. Reversal drafts: retry keeps reason + reference, scoped per booking/installment.
(async () => {
    const e = makeEnv();
    succeed(e, load(e, 'A'), 'A');
    const reverse = e.state.handlers['.reverse-installment'];
    const button = { dataset: { auditId: 'audit-1', originalAmount: '100' }, inHistory: true, disabled: false };
    // Fail with each status: draft kept and pre-filled with the same reference.
    let firstRef = null;
    for (const status of [422, 403, 409, 500, 0]) {
        e.state.promptAnswers.push('Wrong approval on the receipt');
        e.state.confirmAnswers.push(true);
        const p = reverse.call(button);
        const req = e.state.ajax.at(-1);
        firstRef ??= req.opts.data.reference;
        assert.equal(req.opts.data.reference, firstRef, 'same reference on retry (' + status + ')');
        req.reject({ status });
        await p;
    }
    assert.equal(e.state.prompts.slice(1).every(d => d === 'Wrong approval on the receipt'), true, 'retry pre-fills the reason');
    // Another installment / booking never inherits it.
    e.state.promptAnswers.push(null);
    await reverse.call({ dataset: { auditId: 'audit-2', originalAmount: '50' }, inHistory: true });
    assert.equal(e.state.prompts.at(-1), '', 'other installment starts empty');
    succeed(e, load(e, 'B'), 'B');
    e.state.promptAnswers.push(null);
    await reverse.call(button);
    assert.equal(e.state.prompts.at(-1), '', 'other booking starts empty');
    // Back on A: still drafted; explicit cancel clears it.
    succeed(e, load(e, 'A'), 'A');
    e.state.promptAnswers.push(null);
    await reverse.call(button);
    assert.equal(e.state.prompts.at(-1), 'Wrong approval on the receipt');
    e.state.promptAnswers.push(null);
    await reverse.call(button);
    assert.equal(e.state.prompts.at(-1), '', 'cancel cleared the draft');
    // Too short keeps the typed text; success clears; confirm-cancel clears.
    e.state.promptAnswers.push('short');
    await reverse.call(button);
    assert.equal(e.state.ajax.filter(r => r.opts.data && r.opts.data.reason === 'short').length, 0, 'short reason never sent');
    e.state.promptAnswers.push('Correct reason after review');
    e.state.confirmAnswers.push(true);
    const ok = reverse.call(button);
    e.state.ajax.at(-1).resolve({ success: true });
    await ok;
    assert.equal(e.state.reloaded, true);
    e.state.promptAnswers.push(null);
    await reverse.call(button);
    assert.equal(e.state.prompts.at(-1), '', 'success cleared the draft');
    assert.equal('x'.repeat(2001).length > 2000, true);
    e.state.promptAnswers.push('x'.repeat(2001));
    const sent = e.state.ajax.length;
    await reverse.call(button);
    assert.equal(e.state.ajax.length, sent, 'over 2000 characters never sent');
    // Not loaded -> refused.
    load(e, 'Z').opts.error({ status: 500 });
    await reverse.call(button);
    assert.match(e.state.alerts.at(-1), /Reload the booking/);

    // 8. Receipt: parent restored once only when it was open before.
    const r = makeEnv();
    const parent = r.el('view-payment-review'), receipt = r.el('receipt-viewer-modal');
    r.api.viewReceipt('receipt "<img onerror>.png', 'p1');
    assert.equal(parent.classList.contains('hidden'), true, 'opening the receipt hid the parent (overlay behaviour)');
    receipt.classList.add('hidden');
    (receipt.listeners['hs.overlay.closed'] || []).forEach(f => f());
    r.state.timers.splice(0).forEach(f => f());
    r.state.timers.splice(0).forEach(f => f());
    assert.equal(r.state.overlayOpens.filter(id => id === 'view-payment-review').length, 1, 'parent reopened exactly once');
    // Several close signals do not reopen twice.
    parent.classList.add('hidden');
    (receipt.listeners['hs.overlay.closed'] || []).forEach(f => f());
    r.state.timers.splice(0).forEach(f => f());
    assert.equal(r.state.overlayOpens.filter(id => id === 'view-payment-review').length, 1, 'one-shot restore');
    // Parent closed before -> never reopened; listeners not duplicated.
    const q = makeEnv();
    q.el('view-payment-review').classList.add('hidden');
    q.api.viewReceipt('a.pdf', 'p'); q.api.viewReceipt('b.pdf', 'p');
    assert.equal((q.el('receipt-viewer-modal').listeners['hs.overlay.closed'] || []).length, 1, 'no duplicate listeners');
    q.el('receipt-viewer-modal').classList.add('hidden');
    q.el('receipt-viewer-modal').listeners['hs.overlay.closed'][0]();
    q.state.timers.splice(0).forEach(f => f());
    assert.equal(q.state.overlayOpens.filter(id => id === 'view-payment-review').length, 0, 'not reopened when it was closed');
    // Receipt code never interpolates names into markup.
    const receiptCode = slice('function viewReceipt(fileName, paymentId) {', '// Payment details toggle');
    assert.doesNotMatch(receiptCode, /innerHTML|\.html\(|onerror=|\$\{fileName\}|\$\{fileUrl\}/, 'receipt uses DOM construction only');

    console.log('PaymentReviewGuards: all checks passed');
})().catch(error => { console.error(error); process.exit(1); });
