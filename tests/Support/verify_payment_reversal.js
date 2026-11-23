const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/admin/account/payment-review/payment-review.blade.php'), 'utf8');
const start = blade.indexOf('let reversingInstallment = false;');
const end = blade.indexOf('function updatePaymentHistory(', start);
assert.ok(start >= 0 && end > start);
const source = blade.slice(start, end);

function harness(reason, confirmed = true) {
    let handler, finish, failure;
    const requests = [], alerts = [], confirmations = [];
    let reloads = 0;
    const $ = () => ({on: (_event, selector, callback) => {
        assert.equal(selector, '.reverse-installment'); handler = callback;
    }});
    $.ajax = options => {
        requests.push(options);
        return new Promise((resolve, reject) => { finish = resolve; failure = reject; });
    };
    vm.runInNewContext(source, {$, document: {querySelector: () => ({content: 'synthetic-csrf'})},
        crypto: {randomUUID: () => '00000000-0000-4000-8000-000000000001'},
        window: {prompt: () => reason, confirm: message => { confirmations.push(message); return confirmed; },
            alert: message => alerts.push(message), location: {reload: () => reloads++}}});
    return {button: {dataset: {auditId: 'synthetic-audit-id', originalAmount: '3000'}, disabled: false},
        click(button) { return handler.call(button); }, requests, alerts, confirmations,
        finish() { finish(); }, failure() { failure({responseJSON: {message: 'Already reversed'}}); },
        get reloads() { return reloads; }};
}

(async () => {
    for (const [reason, confirmed] of [[null, true], ['short', true], ['Valid correction reason', false]]) {
        const h = harness(reason, confirmed); await h.click(h.button);
        assert.equal(h.requests.length, 0); assert.equal(h.button.disabled, false);
    }
    const h = harness('  Wrong approval of installment 2  ');
    const first = h.click(h.button); await h.click(h.button);
    assert.equal(h.requests.length, 1); assert.equal(h.button.disabled, true);
    assert.equal(h.requests[0].url, '/admin/payments/synthetic-audit-id/reverse');
    assert.equal(h.requests[0].method, 'POST');
    assert.equal(h.requests[0].data.reason, 'Wrong approval of installment 2');
    assert.equal(h.requests[0].data._token, 'synthetic-csrf');
    assert.equal(Object.hasOwn(h.requests[0].data, 'amount'), false);
    assert.ok(h.confirmations[0].includes('3000.00'));
    h.finish(); await first; assert.equal(h.reloads, 1);
    const rejected = harness('Retry a rejected correction'); const pending = rejected.click(rejected.button);
    rejected.failure(); await pending;
    assert.equal(rejected.button.disabled, false); assert.equal(rejected.reloads, 0);
    assert.equal(rejected.alerts.at(-1), 'Already reversed');
    console.log('PASS: cancel, reason validation, confirmation, exact audit ID, CSRF, no client amount, duplicate-submit guard, success reload, error recovery. Component QA only; not browser acceptance.');
})().catch(error => {console.error(error); process.exitCode = 1;});
