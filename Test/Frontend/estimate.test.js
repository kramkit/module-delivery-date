'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/estimate.js'), 'utf8');

function widget(fields = [['scope', 'product'], ['product', '47'], ['qty', '1']]) {
    const listeners = new Map();
    const status = {textContent: ''};
    const note = {hidden: true};
    const time = {};
    const date = {hidden: true, querySelector: () => time};
    const button = {disabled: false};
    const attributes = new Map();
    const form = {
        action: '/kramkitdelivery/estimate/index',
        fields,
        querySelector: () => button,
        setAttribute: (key, value) => attributes.set(key, value),
        removeAttribute: (key) => attributes.delete(key),
        addEventListener(event, listener) {
            assert.equal(listeners.has(event), false);
            listeners.set(event, listener);
        }
    };
    const nodes = new Map([
        ['form', form], ['[data-estimate-status]', status], ['[data-estimate-note]', note], ['[data-estimate-date]', date]
    ]);
    const root = {
        isConnected: true,
        hidden: true,
        matches: selector => selector === '[data-kk-delivery-estimate]' || selector ===
            `[data-kk-delivery-estimate="${fields[0][1]}"]`,
        querySelector: (selector) => nodes.get(selector),
        dataset: {
            checking: 'Checking', noDates: 'No dates', unavailable: 'Unavailable', error: 'Error', reload: 'Reload'
        }
    };

    return {root, form, status, note, time, date, button, attributes, emit(event) {
        let prevented = false;
        const result = listeners.get(event)({preventDefault() { prevented = true; }});
        if (event === 'submit') {
            assert.equal(prevented, true);
        }
        return result;
    }};
}

function page(initial, {cookie, hyva} = {}) {
    const requests = [];
    const listeners = new Map();
    let cartContent = initial?.root;

    runInNewContext(source, {
        AbortController,
        URLSearchParams,
        FormData: class {
            constructor(form) { return form.fields; }
        },
        document: {
            currentScript: {previousElementSibling: null},
            cookie: cookie || '',
            querySelector: selector => selector === '[data-kk-delivery-estimate]' ? initial?.root : undefined,
            getElementById(id) {
                assert.equal(id, 'maincontent');

                return {querySelector: selector => cartContent?.matches(selector) ? cartContent : null};
            }
        },
        window: {
            hyva,
            addEventListener(event, listener) {
                assert.equal(listeners.has(event), false);
                listeners.set(event, listener);
            },
            fetch(url, options) {
                return new Promise((resolve) => requests.push({
                    url, options, complete: (data, ok = true) => resolve({ok, json: async () => data})
                }));
            }
        }
    });

    return {requests, listeners, insert(root) {
        cartContent = root;
        listeners.get('reload-customer-section-data')();
    }};
}

test('a deferred or repeated script locates its widget without attaching a second submit handler', () => {
    const estimate = widget();
    page(estimate);
    page(estimate);
    assert.equal(estimate.root.hidden, false);
});

test('Luma submits the chosen quantity and one form key, and stale responses cannot replace the new estimate', async () => {
    const estimate = widget();
    const {requests, listeners} = page(estimate, {cookie: 'foo=abc; form_key=LumaKey19; bar=abc'});
    assert.equal(estimate.root.hidden, false);
    assert.equal(listeners.size, 0);

    const first = estimate.emit('submit');
    assert.equal(requests[0].options.body.get('qty'), '1');
    assert.deepEqual(requests[0].options.body.getAll('form_key'), ['LumaKey19']);
    assert.equal(estimate.button.disabled, true);

    estimate.form.fields[2][1] = '3';
    estimate.emit('input');
    assert.equal(requests[0].options.signal.aborted, true);
    assert.equal(estimate.button.disabled, false);
    const latest = estimate.emit('submit');
    assert.equal(requests[1].options.body.get('qty'), '3');

    requests[0].complete({enabled: true, date: '2028-01-02', label: 'January 2'});
    await first;
    assert.equal(estimate.button.disabled, true);
    assert.equal(estimate.date.hidden, true);

    requests[1].complete({enabled: true, date: '2028-01-03', label: 'January 3', destinationIncomplete: true});
    await latest;
    assert.equal(estimate.status.textContent, '');
    assert.equal(estimate.date.hidden, false);
    assert.equal(estimate.note.hidden, false);
    assert.equal(estimate.button.disabled, false);
    assert.equal(estimate.time.dateTime, '2028-01-03');
    assert.equal(estimate.time.textContent, 'January 3');
});

test('Hyvä uses its form key and activates the estimate after cart content replacement', async () => {
    const original = widget([['scope', 'cart']]);
    const {requests, insert} = page(original, {cookie: 'form_key=old', hyva: {getFormKey: () => 'HyvaKey'}});
    const stale = original.emit('submit');
    original.root.isConnected = false;

    const updated = widget([['scope', 'cart']]);
    insert(updated.root);
    insert(updated.root);
    assert.equal(updated.root.hidden, false);

    const latest = updated.emit('submit');
    assert.equal(requests[1].url, '/kramkitdelivery/estimate/index');
    assert.deepEqual(Array.from(requests[1].options.body), [['scope', 'cart'], ['form_key', 'HyvaKey']]);
    requests[0].complete({enabled: true, date: '2028-01-02'});
    requests[1].complete({message: 'Review your cart'}, false);
    await Promise.all([stale, latest]);

    assert.equal(original.date.hidden, true);
    assert.equal(updated.status.textContent, 'Review your cart');
});

test('a missing Magento form key does not send an invalid estimate request', async () => {
    const estimate = widget();
    const {requests} = page(estimate);

    await estimate.emit('submit');

    assert.equal(requests.length, 0);
    assert.equal(estimate.status.textContent, 'Reload');
});

test('there is no cart listener for product or absent widgets or for Luma carts', () => {
    const hyva = {getFormKey: () => 'HyvaKey'};
    const product = widget();
    const cart = widget([['scope', 'cart']]);
    assert.equal(page(product, {hyva}).listeners.size, 0);
    assert.equal(page(cart).listeners.size, 0);
    const absent = page(null, {hyva});
    assert.equal(absent.listeners.size, 0);
    assert.equal(absent.requests.length, 0);
});
