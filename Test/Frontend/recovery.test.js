'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

let initialize;
runInNewContext(
    readFileSync(resolve(__dirname, '../../view/adminhtml/web/js/recovery.js'), 'utf8'),
    { define: (_dependencies, factory) => { initialize = factory(); } }
);

function input(properties = {}) {
    const handlers = {};

    return {
        checked: false,
        addEventListener(type, handler) { handlers[type] = handler; },
        change() { handlers.change(); },
        ...properties
    };
}

function planner(orderCount) {
    const selectAll = input();
    const orders = Array.from({ length: orderCount }, () => input());
    const count = { dataset: { limit: '25', summary: 'Selected %1 of %2 allowed' }, hidden: true };
    const selection = { hidden: true, querySelector: () => selectAll };
    const preview = {};
    const from = input({ min: '2026-12-27', value: '2026-12-27' });
    const through = input();
    const elements = {
        '[data-role="selection-all"]': selection,
        '[data-role="selection-count"]': count,
        '[data-role="selection-heading"]': {},
        '[data-role="preview-plan"]': preview,
        'input[name="from"]': from,
        'input[name="through"]': through
    };

    initialize({}, {
        querySelector: (selector) => elements[selector],
        querySelectorAll: () => orders
    });

    return { selectAll, orders, count, preview, from, through };
}

test('selection keeps existing choices, caps the batch, and allows a new selection after clearing', () => {
    const { selectAll, orders, count, preview } = planner(30);

    assert.equal(preview.disabled, true);
    orders[29].checked = true;
    orders[29].change();
    assert.equal(selectAll.indeterminate, true);
    assert.equal(count.textContent, 'Selected 1 of 25 allowed');

    selectAll.checked = true;
    selectAll.change();
    assert.equal(orders.filter((order) => order.checked).length, 25);
    assert.equal(orders[29].checked, true);
    assert.equal(orders[24].disabled, true);
    assert.equal(selectAll.indeterminate, false);
    assert.equal(preview.disabled, false);
    assert.equal(count.textContent, 'Selected 25 of 25 allowed');

    orders[29].checked = false;
    orders[29].change();
    assert.equal(orders[24].disabled, false);
    assert.equal(selectAll.indeterminate, true);

    selectAll.checked = true;
    selectAll.change();
    selectAll.checked = false;
    selectAll.change();
    assert.equal(orders.some((order) => order.checked || order.disabled), false);
    assert.equal(preview.disabled, true);
    assert.equal(count.textContent, 'Selected 0 of 25 allowed');
});

test('the end-date minimum follows the start date and a small table selects all orders', () => {
    const { selectAll, orders, count, from, through } = planner(2);

    assert.equal(through.min, '2026-12-27');
    from.value = '2027-01-02';
    from.change();
    assert.equal(through.min, '2027-01-02');
    from.value = '';
    from.change();
    assert.equal(through.min, '2026-12-27');

    selectAll.checked = true;
    selectAll.change();
    assert.equal(orders.every((order) => order.checked), true);
    assert.equal(count.textContent, 'Selected 2 of 2 allowed');
});
