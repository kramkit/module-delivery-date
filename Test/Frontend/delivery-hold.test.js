'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const web = resolve(__dirname, '../../view/frontend/web');
const holdId = 'KramKit_DeliveryDate/js/model/delivery-hold';

function observable(value) {
    const listeners = [];
    function current(...args) {
        if (args.length && value !== args[0]) {
            value = args[0];
            listeners.forEach(listener => listener(value));
        }

        return value;
    }
    current.subscribe = listener => listeners.push(listener);
    return current;
}

function load(file, dependencies, globals = {}) {
    let result;
    runInNewContext(readFileSync(resolve(web, 'js', file), 'utf8'), {
        ...globals,
        define(ids, factory) {
            result = factory(...ids.map(id => {
                assert.ok(Object.hasOwn(dependencies, id), 'Missing AMD dependency ' + id);
                return dependencies[id];
            }));
        }
    }, { filename: file });
    return result;
}

function fixture(config = {}, loadDelay = 0) {
    const timers = new Map();
    const dispatch = new Map();
    let now = 100_000;
    let nextId = 0;
    const window = {
        checkoutConfig: { kramkitDeliveryDate: { enabled: true, holdMinutes: 5, ...config } },
        performance: {
            getEntriesByType: type => type === 'navigation' ? [{ responseStart: 100 }] : [],
            now: () => 100 + loadDelay
        },
        setTimeout(callback, delay) {
            nextId += 1;
            timers.set(nextId, { callback, at: now + delay });
            return nextId;
        },
        clearTimeout: id => timers.delete(id),
        addEventListener: (name, callback) => dispatch.set(name, callback)
    };
    const document = { addEventListener: window.addEventListener };
    const hold = load('model/delivery-hold.js', { ko: { observable } }, { window, document, Date: { now: () => now } });

    return {
        hold,
        timers,
        dispatch,
        advance(milliseconds, run = true) {
            now += milliseconds;
            if (run) {
                for (const timer of [...timers.values()]) {
                    if (timer.at <= now) {
                        timer.callback();
                    }
                }
            }
        },
        mixAction(action) {
            return load('mixin/set-shipping-information.js', { [holdId]: hold })(action);
        }
    };
}

function request() {
    const handlers = [];
    return {
        done(callback) {
            handlers.push(callback);
            return this;
        },
        succeed(response) {
            handlers.forEach(callback => callback(response));
        }
    };
}

function paymentDetails(seconds) {
    return { extension_attributes: { kramkit_delivery_hold_seconds: seconds } };
}

test('starts only on a successful native shipping save and preserves its deferred', () => {
    const { hold, mixAction, advance } = fixture();
    const shippingRequest = request();
    const context = {};
    const action = mixAction(function (arg) {
        assert.equal(this, context);
        assert.equal(arg, 'shipping');
        return shippingRequest;
    });

    assert.equal(action.call(context, 'shipping'), shippingRequest);
    assert.equal(hold.remaining(), null);
    shippingRequest.succeed(paymentDetails(91));
    assert.equal(hold.remaining(), 91);
    advance(1500);
    assert.equal(hold.remaining(), 90);
    advance(2500);
    assert.equal(hold.remaining(), 87);
});

test('restores the server duration after reload and accounts for time before checkout scripts initialize', () => {
    const { hold, advance, dispatch, timers } = fixture({ holdSeconds: 37 }, 2500);

    assert.equal(hold.remaining(), 35);
    advance(500);
    assert.equal(hold.remaining(), 34);
    advance(25_000, false);
    dispatch.get('visibilitychange')();
    assert.equal(hold.remaining(), 9);
    advance(10_000, false);
    dispatch.get('pageshow')();
    assert.equal(hold.remaining(), 0);
    assert.equal(timers.size, 0);
    dispatch.get('visibilitychange')();
    assert.equal(hold.remaining(), 0);

    assert.equal(fixture({ holdSeconds: 2 }, 2500).hold.remaining(), 0);
    assert.equal(fixture({ holdSeconds: 0 }).hold.remaining(), null);
});

test('clears stale holds for missing and invalid responses and ignores disabled checkout configuration', () => {
    for (const response of [{}, null, paymentDetails(0), paymentDetails(-2), paymentDetails('60'), paymentDetails(0.5)]) {
        const { hold, timers, mixAction } = fixture({ holdSeconds: 60 });
        const shippingRequest = request();

        assert.equal(hold.remaining(), 60);
        mixAction(() => shippingRequest)();
        shippingRequest.succeed(response);
        assert.equal(hold.remaining(), null);
        assert.equal(timers.size, 0);
    }

    for (const config of [{ enabled: false }, { holdMinutes: 0 }]) {
        const { hold, mixAction, timers, dispatch } = fixture({ holdSeconds: 60, ...config });
        const original = () => request();

        assert.equal(mixAction(original), original);
        assert.equal(hold.remaining(), null);
        assert.equal(timers.size, 0);
        assert.equal(dispatch.size, 0);
    }
});

test('discards earlier saves and clears the hold when the shopper returns to shipping', () => {
    const { hold, mixAction, timers } = fixture({ holdSeconds: 63 });
    const mixin = load('mixin/shipping.js', { [holdId]: hold, 'KramKit_DeliveryDate/js/model/delivery-date': {} });
    const shipping = mixin({ extend: spec => spec });
    const requests = [request(), request(), request()];
    const action = mixAction(() => requests.shift());
    shipping._super = () => {};
    shipping.visible = observable(false);
    shipping.initialize();
    assert.equal(hold.remaining(), 63);

    const older = action();
    const newer = action();
    newer.succeed(paymentDetails(52));
    older.succeed(paymentDetails(80));
    assert.equal(hold.remaining(), 52);
    const pending = action();
    shipping.visible(true);
    pending.succeed(paymentDetails(42));
    assert.equal(hold.remaining(), null);
    assert.equal(timers.size, 0);
});

test('formats a localized quiet timer and offers a native return to shipping on expiry', () => {
    const { hold, advance } = fixture({ holdSeconds: 62 });
    const calls = [];
    const heading = {
        id: 'kramkit-delivery-picker-heading',
        setAttribute: (name, value) => calls.push([name, value]),
        focus: () => calls.push('focus')
    };
    const document = { documentElement: { lang: 'fr-FR' }, getElementById: () => heading };
    const $t = value => value === '%1 min %2 sec' ? '%1 min %2 s' : value;
    const formatter = load('format-delivery.js', { 'mage/translate': $t }, { document });
    const view = load('view/delivery-hold.js', {
        [holdId]: hold,
        'KramKit_DeliveryDate/js/format-delivery': formatter,
        'Magento_Checkout/js/model/step-navigator': { navigateTo: (...args) => calls.push(args) },
        'mage/translate': $t,
        ko: { pureComputed: read => read },
        uiComponent: { extend: spec => spec }
    }, { document });
    view._super = () => {};
    view.initialize();

    assert.equal(view.timerText(), '01:02');
    assert.equal(view.timerLabel(), '01 min 02 s');
    assert.equal(view.expiryMessage(), '');
    advance(62_001);
    assert.match(view.expiryMessage(), /recheck your delivery window/);
    view.returnToShipping();
    assert.deepEqual(calls, [['shipping', heading.id], ['tabindex', '-1'], 'focus']);

    const template = readFileSync(resolve(web, 'template/delivery-hold.html'), 'utf8');
    assert.match(template, /role="timer" aria-live="off"/);
    assert.match(template, /role="status"[^>]*text: expiryMessage/);
    assert.match(template, /<button type="button"/);
});
