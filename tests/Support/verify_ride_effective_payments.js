const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../resources/views/admin/account/rides/ride-status.blade.php'), 'utf8');
const start = source.indexOf('const totalAmount =', source.indexOf('function populateRideDetails(data)'));
const end = source.indexOf('// Update client information', start);
const amountsStart = source.indexOf("$('#total-amount').text(", end);
const amountsEnd = source.indexOf('// Update view receipt button', amountsStart);
assert.ok(start > 0 && end > start && amountsStart > end && amountsEnd > amountsStart);
const scenarios = [
    ['no payment', 28000, 0], ['one partial', 28000, 5000], ['multiple approved', 28000, 14000],
    ['pending submission', 28000, 0], ['rejected attempt', 28000, 0], ['fully paid', 28000, 28000],
    ['reversed installment', 28000, 11000], ['explicit zero', 0, 11000], ['overpaid', 28000, 31000],
    ['unrelated lead', 19000, 6000], ['cancelled', 28000, 11000], ['completed', 28000, 11000],
    ['multiple segments', 28000, 11000],
];
let assertions = 0;
for (const [name, booking, cash] of scenarios) {
    const displayed = {};
    const $ = selector => ({text(value) { displayed[selector] = value; return this; }, css() { return this; }, attr() { return this; }});
    // History deliberately carries a latest single installment and a stale submitted amount.
    // Neither is a source for the current approved-cash summary.
    const data = {total_amount: booking, received_amount: cash,
        payment_history: [{amount: 14000, audit_trail: {payment_status: 1, paid_amount: 4000}}]};
    vm.runInNewContext(source.slice(start, end) + source.slice(amountsStart, amountsEnd), {data, $});
    const number = selector => Number(displayed[selector].replace(/[^0-9.-]/g, ''));
    assert.equal(number('#total-amount'), booking, name + ': booking');
    assert.equal(number('#paid-amount'), cash, name + ': effective receipts');
    assert.equal(number('#balance-amount'), Math.max(0, booking - cash), name + ': pending');
    assertions += 3;
}
console.log(`PASS: ${scenarios.length} actual Ride Status JavaScript scenarios, ${assertions} assertions; component coverage, not browser acceptance.`);
