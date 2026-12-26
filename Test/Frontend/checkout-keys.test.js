'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

test('closed review selector does not invoke Edit on Enter and native menu input is preserved', () => {
    let keydown;
    const checkout = { addEventListener: (name, cb) => {
        assert.equal(name, 'keydown');
        keydown = cb;
    } };
    runInNewContext(readFileSync(resolve(__dirname, '../../view/frontend/web/js/checkout-keys.js'), 'utf8'), {
        document: { getElementById: name => name === 'checkout' ? checkout : null },
        window: { CSS: { supports: () => true } }
    });
    function prevented(key, picker = true, open = false, isComposing = false) {
        let blocked = false;
        const target = { matches: css => css === ':open' ? open : picker && css === 'select[name="kramkit_delivery[choice]"]' };
        keydown({ target, key, isComposing, preventDefault: () => { blocked = true; } });
        return blocked;
    }
    assert.equal(prevented('Enter'), true);
    assert.equal(prevented('Enter', true, true), false);
    assert.equal(prevented('Enter', true, false, true), false);
    assert.equal(prevented('Enter', false), false);
    assert.equal(prevented('Tab'), false);
    assert.equal(prevented('ArrowDown'), false);
});
