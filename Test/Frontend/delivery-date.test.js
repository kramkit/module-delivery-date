'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const scripts = resolve(__dirname, '../../view/frontend/web/js');
const method = { carrier_code: 'example_carrier', method_code: 'standard' };
const methodCode = 'example_carrier_standard';
const otherMethod = { carrier_code: 'other', method_code: 'express' };
const otherCode = 'other_express';
const date = '2027-01-12';
const nextDate = '2027-01-13';
const morning = '09:00-12:00';
const afternoon = '12:00-16:00';
const translation = value => value;
const modelId = 'KramKit_DeliveryDate/js/model/delivery-date';
const formatterId = 'KramKit_DeliveryDate/js/format-delivery';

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

const ko = {
    observable,
    observableArray: observable,
    pureComputed(read, context) {
        if (typeof read === 'function') {
            return read.bind(context);
        }

        return (...args) => args.length ? read.write.apply(read.owner, args) : read.read.call(read.owner);
    }
};

function loadAmd(file, dependencies, browser = {}) {
    let module;
    runInNewContext(readFileSync(resolve(scripts, file), 'utf8'), {
        ...browser,
        define: (ids, factory) => {
            module = factory(...ids.map(id => {
                assert.ok(Object.hasOwn(dependencies, id), 'Missing AMD dependency ' + id);
                return dependencies[id];
            }));
        }
    }, { filename: file });
    return module;
}

function createModel(config = {}, initialMethod = null) {
    const requests = [];
    const timers = new Map();
    const shippingMethod = observable(initialMethod);
    const shippingAddress = observable(null);
    const jquery = {
        mage: { cookies: { get: name => name === 'form_key' ? 'checkout-key' : null } },
        ajax: options => {
            const request = {
                options,
                done(callback) {
                    this.succeed = callback;
                    return this;
                },
                fail(callback) {
                    this.failWith = responseJSON => callback({ responseJSON });
                    return this;
                },
                abort() {
                    this.aborted = true;
                    this.failWith();
                }
            };
            requests.push(request);
            return request;
        }
    };
    const window = {
        checkoutConfig: { kramkitDeliveryDate: { enabled: true, ...config } },
        setTimeout(callback, delay) {
            const id = Symbol();
            assert.equal(delay, 250);
            timers.set(id, callback);
            return id;
        },
        clearTimeout: id => timers.delete(id)
    };
    const model = loadAmd('model/delivery-date.js', {
        jquery,
        ko,
        'Magento_Checkout/js/model/quote': { shippingMethod, shippingAddress },
        'mage/translate': translation,
        'mage/url': { build: route => '/en/' + route },
        'mage/cookies': undefined
    }, { window });
    return { model, shippingMethod, shippingAddress, requests, timers, runTimers() {
        for (const [id, callback] of timers) {
            timers.delete(id);
            callback();
        }
    }};
}

function createView(model, file = 'view/delivery-date.js', lang = 'en-GB', focus = []) {
    const document = {
        documentElement: { lang },
        getElementById: id => ({ focus: () => focus.push(id) })
    };
    const formatter = loadAmd('format-delivery.js', { 'mage/translate': translation }, { document });
    const component = loadAmd(file, {
        uiComponent: { extend: spec => spec },
        ko,
        'mage/translate': translation,
        [modelId]: model,
        [formatterId]: formatter
    }, { document });
    component._super = () => {};
    return component.initialize();
}

function day(value = date, ids = [morning], reason = '') {
    return { date: value, reason, slots: ids.map(id => ({ id })) };
}

function calendar(length, first = date) {
    return Array.from({ length }, (_, index) => {
        const value = new Date(first + 'T00:00:00Z');
        value.setUTCDate(value.getUTCDate() + index);
        return day(value.toISOString().slice(0, 10), [afternoon, morning]);
    });
}

function availability(days = [day()], settings = {}) {
    return { enabled: true, required: false, allowNote: true, timezone: 'Europe/Paris', days, ...settings };
}

function savedSelection(overrides = {}) {
    return { method: methodCode, date, slot: morning, note: 'Sonner à la porte', ...overrides };
}

function selection(model, methodKey = methodCode) {
    return { ...model.getSelection(methodKey) };
}

const empty = { date: '', slot: '', note: '' };

test('skips disabled and ineligible methods and posts with the full method and form key', () => {
    const disabled = createModel({ enabled: false }, method);
    assert.equal(disabled.requests.length, 0);
    assert.equal(disabled.model.visible(), false);
    assert.deepEqual(selection(disabled.model), empty);
    disabled.shippingMethod(otherMethod);
    disabled.shippingAddress({ countryId: 'CA', postcode: 'A1B 2C3' });
    disabled.model.refresh();
    assert.equal(disabled.timers.size, 0);
    assert.equal(disabled.requests.length, 0);

    const { model, requests, shippingMethod } = createModel({ methods: [methodCode] }, otherMethod);
    assert.equal(requests.length, 0);
    assert.equal(model.validate(), true);
    shippingMethod(method);
    assert.equal(model.visible(), true);
    assert.equal(requests[0].options.url, '/en/kramkitdelivery/availability/index');
    assert.equal(requests[0].options.type, 'POST');
    assert.deepEqual({ ...requests[0].options.data }, { method: methodCode, form_key: 'checkout-key', country: '', postcode: '' });
    shippingMethod({ ...method });
    assert.equal(requests.length, 1);
    shippingMethod(otherMethod);
    assert.equal(requests[0].aborted, true);
    requests[0].succeed(availability());
    assert.equal(model.visible(), false);
    assert.deepEqual(selection(model), empty);
});

test('required availability starts blank and waits for an explicit date and window', () => {
    const { model, requests } = createModel({ required: true }, method);
    assert.equal(model.state(), 'loading');
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'refresh');
    requests[0].succeed(availability([day(nextDate), day(date, [afternoon, morning])], { required: true }));
    assert.equal(model.validationMessage(), '');
    assert.equal(model.earliestDay().date, date);
    assert.equal(model.earliestDay().slots[0].id, morning);
    assert.deepEqual(selection(model), empty);
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'date');
    model.date(date);
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'slot');
    model.slot(afternoon);
    model.note('Entrée côté jardin 🌿');
    assert.equal(model.validate(), true);
    assert.deepEqual(selection(model), { date, slot: afternoon, note: 'Entrée côté jardin 🌿' });
    assert.deepEqual(selection(model, otherCode), empty);
    model.note('é'.repeat(251));
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'note');
    model.note('é'.repeat(250));
    assert.equal(model.validate(), true);
    model.note('Side < door');
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'note');
    model.note('Side door\nCall on arrival');
    assert.equal(model.validate(), true);
    model.date(nextDate);
    assert.equal(model.slot(), '');
    assert.equal(model.validate(), false);
});

test('optional checkout can use or clear a date-only selection', () => {
    const { model, requests } = createModel({}, method);
    assert.equal(model.validate(), true);
    requests[0].succeed(availability([day(date, [''])]));
    assert.equal(model.date(), '');
    assert.deepEqual(selection(model), empty);
    model.date(date);
    model.note('Front door');
    assert.equal(model.validate(), true);
    assert.deepEqual(selection(model), { date, slot: '', note: 'Front door' });
    model.date('');
    assert.equal(model.validate(), true);
    assert.deepEqual(selection(model), empty);
});

test('ignores competing successes and errors across method changes and refreshes', () => {
    const { model, requests, shippingMethod } = createModel({}, method);
    shippingMethod(otherMethod);
    shippingMethod(method);
    model.refresh();
    assert.deepEqual(requests.map(request => !!request.aborted), [true, true, true, false]);
    requests[0].succeed(availability());
    requests[1].failWith({ message: 'Previous method failed' });
    requests[2].succeed(availability());
    assert.equal(model.state(), 'loading');
    requests[3].succeed(availability([day(nextDate)]));
    assert.equal(model.state(), 'ready');
    assert.equal(model.earliestDay().date, nextDate);
    model.date(nextDate);
    model.slot(morning);
    shippingMethod(otherMethod);
    assert.deepEqual(selection(model), empty);
    requests[4].succeed(availability([day(nextDate)]));
    assert.deepEqual(selection(model, otherCode), empty);
});

test('only a current valid saved date and window are restored after reloading', () => {
    const valid = createModel({ selection: savedSelection() }, method);
    assert.equal(valid.model.validate(), false, 'wait for a saved preference before continuing');
    assert.deepEqual(selection(valid.model), empty);
    valid.requests[0].succeed(availability());
    assert.deepEqual(selection(valid.model), { date, slot: morning, note: 'Sonner à la porte' });

    const stale = createModel({ selection: savedSelection() }, method);
    stale.requests[0].succeed(availability([day(date, [afternoon])]));
    assert.equal(stale.model.date(), '');
    assert.equal(stale.model.selectionChanged(), true);
    assert.deepEqual(selection(stale.model), empty);

    const differentMethod = createModel({ selection: savedSelection() }, otherMethod);
    differentMethod.requests[0].succeed(availability());
    assert.deepEqual(selection(differentMethod.model, otherCode), empty);
    differentMethod.shippingMethod(method);
    differentMethod.requests[1].succeed(availability([day(date, [morning])], { allowNote: false }));
    assert.deepEqual(selection(differentMethod.model), { date, slot: morning, note: '' });
});

test('refresh rechecks a changed delivery choice and keeps an available date if only its window changed', () => {
    const { model, requests } = createModel({}, method);
    requests[0].succeed(availability());
    model.date(date);
    model.slot(morning);
    model.note('Leave at the side entrance');
    model.refresh();
    assert.deepEqual(selection(model), empty);
    model.refresh();
    requests[1].failWith();
    requests[2].succeed(availability());
    assert.deepEqual(selection(model), { date, slot: morning, note: 'Leave at the side entrance' });

    model.refresh();
    requests[3].succeed(availability([day(date, [afternoon])]));
    assert.equal(model.date(), date);
    assert.equal(model.slot(), '');
    assert.equal(model.selectionChanged(), true);
    assert.deepEqual(selection(model), empty);
    assert.equal(model.validate(), false);
    model.slot(afternoon);
    assert.deepEqual(selection(model), { date, slot: afternoon, note: 'Leave at the side entrance' });

    model.refresh();
    requests[4].succeed(availability([day(date, [], 'full')]));
    assert.equal(model.date(), '');
    assert.equal(model.selectionChanged(), true);
    assert.deepEqual(selection(model), empty);
});

test('empty, failed, and disabled responses respect the shipping policy', () => {
    const { model, requests } = createModel({ required: true }, method);
    requests[0].succeed(availability([], { required: true }));
    assert.equal(model.state(), 'ready');
    assert.equal(model.validate(), false);
    assert.equal(model.invalidField(), 'refresh');

    model.refresh();
    requests[1].succeed({ error: true, message: 'Delivery availability is temporarily unavailable.' });
    assert.equal(model.state(), 'error');
    assert.match(model.availabilityError(), /temporarily unavailable/);
    assert.equal(model.validate(), false);

    model.refresh();
    requests[2].succeed(availability());
    assert.equal(model.required(), false);
    assert.equal(model.validate(), true);
    model.refresh();
    requests[3].failWith();
    assert.equal(model.state(), 'error');
    assert.equal(model.validate(), true);
    assert.deepEqual(selection(model), empty);

    model.refresh();
    requests[4].succeed({ enabled: false, days: [] });
    assert.equal(model.visible(), false);
    assert.equal(model.validate(), true);
});

test('day cards show localized weekdays, dates and shopper-facing unavailable reasons', () => {
    const { model, requests } = createModel({}, method);
    const view = createView(model, 'view/delivery-date.js', 'fr_FR');
    assert.match(view.statusText(), /Checking delivery dates/);
    requests[0].succeed(availability([
        day('2027-01-10', [], 'elapsed'),
        day('2027-01-11', [], 'closed'),
        day(date, [], 'cutoff'),
        day('2027-01-14', [], 'mass'),
        day('2027-01-15', [], 'handling'),
        day('2027-01-16', [], 'capacity_review'),
        day(nextDate, [afternoon, morning])
    ]));
    const options = view.currentWeek().options;
    assert.equal(options[3].date, nextDate);
    assert.match(options[3].weekday, /^mer/);
    assert.match(options[3].shortDate, /13 janv/);
    assert.match(options[3].label, /13 janv\. 2027, Available/);
    assert.equal(options[3].available, true);
    assert.equal(view.dateAttributes(options[3])['aria-disabled'], null);
    assert.deepEqual(Array.from(options.filter(option => !option.available), option => option.status), [
        'Delivery windows have already started',
        'Closed',
        'Booking cutoff passed',
        'No space for this order’s weight',
        'No capacity for this order’s handling needs',
        'Delivery capacity needs confirmation'
    ]);
    assert.match(view.earliestText(), /13 janv\. 2027, 09:00 to 12:00/);
    assert.match(view.getTimezoneText(), /Europe\/Paris/);
    assert.equal(view.dateAttributes(options[0])['aria-disabled'], 'true');
    assert.equal(view.dateAttributes(options[0]).tabindex, -1);
    assert.equal(view.dateAttributes(options[3]).tabindex, 0);
    view.chooseDate(options[0]);
    assert.equal(model.date(), '');
    assert.equal(view.windowOptions().length, 0);
    view.chooseDate(options[3]);
    assert.equal(model.slot(), '');
    assert.match(view.getWindowHeading(), /13 janv\. 2027/);
    assert.equal(view.dateAttributes(options[3])['aria-pressed'], 'true');
    assert.deepEqual(Array.from(view.windowOptions(), option => option.id), [morning, afternoon]);
});

test('week browsing handles the full horizon and leaves the selected appointment intact', () => {
    const days = calendar(90, '2026-12-29');
    const savedDate = days[40].date;
    const { model, requests } = createModel({ selection: savedSelection({ date: savedDate }) }, method);
    const view = createView(model);

    requests[0].succeed(availability(days));
    assert.equal(view.weeks().length, 13);
    assert.equal(view.weeks()[0].options.length, 7);
    assert.match(view.weeks()[0].label, /2026.*2027/);
    assert.equal(view.weeks()[12].options.length, 6);
    assert.equal(view.weekIndex(), 5);
    assert.equal(view.tabStopDate(), savedDate);
    view.laterWeek();
    assert.equal(view.weekIndex(), 6);
    view.earlierWeek();
    assert.equal(view.weekIndex(), 5);
    view.weekIndex(12);
    assert.equal(view.weekIndex(), 12);
    assert.equal(view.currentWeek().options[5].date, days[89].date);
    view.laterWeek();
    assert.equal(view.weekIndex(), 12);
    view.weekIndex(-1);
    view.weekIndex(13);
    assert.equal(view.weekIndex(), 12);
    assert.equal(model.date(), savedDate);
    assert.equal(model.slot(), morning);
    assert.match(view.selectionText(), /You selected .*09:00 to 12:00/);

    model.refresh();
    assert.equal(view.currentWeek(), undefined);
    requests[1].succeed(availability([day(nextDate)]));
    assert.equal(view.weekIndex(), 0);
    assert.equal(view.currentWeek().options.length, 1);
    assert.match(view.currentWeek().label, /^13 Jan 2027$/);
    assert.match(view.statusText(), /previous delivery choice/);
});

test('the explicit earliest shortcut can cross weeks and commits a timed or date-only choice', () => {
    const focus = [];
    const { model, requests } = createModel({}, method);
    const view = createView(model, 'view/delivery-date.js', 'en-GB', focus);
    const days = calendar(16);
    for (let index = 0; index < 9; index++) {
        days[index] = day(days[index].date, [], 'full');
    }

    requests[0].succeed(availability(days));
    assert.equal(view.weekIndex(), 0);
    assert.equal(view.earliestAttributes().id, 'kramkit-delivery-date');
    assert.deepEqual(selection(model), empty);
    view.chooseEarliest();
    assert.equal(view.weekIndex(), 1);
    assert.equal(view.tabStopDate(), days[9].date);
    assert.equal(view.earliestAttributes().id, null);
    assert.deepEqual(selection(model), { date: days[9].date, slot: morning, note: '' });

    view.chooseWindow(view.windowOptions()[1]);
    assert.deepEqual(selection(model), { date: days[9].date, slot: afternoon, note: '' });
    assert.equal(view.windowAttributes(view.windowOptions()[1])['aria-pressed'], 'true');
    model.note('Front door');
    view.clearDate();
    assert.deepEqual(selection(model), empty);
    assert.equal(model.note(), '');
    assert.equal(view.weekIndex(), 1);
    assert.deepEqual(focus, ['kramkit-delivery-date']);

    model.refresh();
    requests[1].succeed(availability([day(date, [''])]));
    view.chooseEarliest();
    assert.deepEqual(selection(model), { date, slot: '', note: '' });
    assert.equal(view.windowOptions().length, 0);
});

test('roving day navigation inspects unavailable dates without committing them', () => {
    const { model, requests } = createModel({}, method);
    const view = createView(model);
    requests[0].succeed(availability([day(date), day(nextDate, [], 'closed'), day('2027-01-14')]));
    const options = view.currentWeek().options;
    let focused = options[0];
    let direction = 'ltr';
    const rail = {
        ownerDocument: { defaultView: { getComputedStyle: () => ({ direction }) } },
        querySelectorAll: () => options.map(option => ({
            focus() {
                focused = option;
                view.rememberDateFocus(option);
            }
        }))
    };
    const key = (key, modifiers = {}) => view.moveDateFocus(focused, {
        key, currentTarget: { parentElement: rail }, ...modifiers
    });

    assert.equal(view.tabStopDate(), date);
    assert.equal(key('ArrowRight'), false);
    assert.equal(focused.date, nextDate);
    assert.equal(view.dateAttributes(focused).tabindex, 0);
    assert.equal(view.dateAttributes(focused)['aria-disabled'], 'true');
    assert.equal(key('Enter'), true);
    view.chooseDate(focused);
    assert.equal(model.date(), '');
    assert.equal(key('End'), false);
    assert.equal(focused.date, '2027-01-14');
    assert.equal(key('Home'), false);
    assert.equal(focused.date, date);
    direction = 'rtl';
    assert.equal(key('ArrowLeft'), false);
    assert.equal(focused.date, nextDate);
    assert.equal(key('ArrowLeft', { altKey: true }), true);
    assert.equal(focused.date, nextDate);
});

test('stale day and time actions cannot replace the current choice', () => {
    const { model, requests } = createModel({}, method);
    const view = createView(model);
    requests[0].succeed(availability([day(date), day(nextDate)]));
    const [first, second] = view.currentWeek().options;
    view.chooseDate(first);
    const oldWindow = view.windowOptions()[0];
    view.chooseDate(second);
    view.chooseWindow(oldWindow);
    assert.equal(model.date(), nextDate);
    assert.equal(model.slot(), '');

    view.refreshAvailability();
    view.refreshAvailability();
    view.chooseDate(first);
    view.chooseEarliest();
    assert.equal(requests.length, 2);
    assert.equal(model.date(), '');
    requests[1].succeed(availability([day(nextDate), day(date, [morning])]));
    view.chooseDate(first);
    view.chooseWindow(oldWindow);
    assert.equal(model.date(), nextDate);
    assert.equal(model.slot(), '');
    view.chooseWindow(view.windowOptions()[0]);
    assert.deepEqual(selection(model), { date: nextDate, slot: morning, note: '' });
    view.chooseDate(view.currentWeek().options[0]);
    view.chooseWindow(oldWindow);
    assert.equal(model.date(), date);
    assert.equal(model.slot(), '');
});

test('validation identifies the visible date, time and note controls and protects a required choice', () => {
    const { model, requests } = createModel({ required: true }, method);
    const view = createView(model);
    const days = calendar(8);
    requests[0].succeed(availability(days, { required: true }));
    assert.equal(model.validate(), false);
    const choice = view.currentWeek().options[0];
    const attrs = view.dateAttributes(choice);
    assert.equal(attrs.id, 'kramkit-delivery-date');
    assert.equal(attrs['aria-describedby'], 'kramkit-delivery-error');
    assert.equal(attrs['aria-invalid'], 'true');
    view.chooseDate(choice);
    assert.equal(model.validate(), false);
    const window = view.windowOptions()[0];
    assert.equal(view.windowAttributes(window).id, 'kramkit-delivery-slot');
    assert.equal(view.windowAttributes(window)['aria-describedby'], 'kramkit-delivery-timezone kramkit-delivery-error');
    view.chooseWindow(window);
    view.clearDate();
    assert.equal(model.date(), choice.date);
    model.note('Side < door');
    assert.equal(model.validate(), false);
    const noteAttrs = view.validationAttributes('note', true);
    assert.equal(noteAttrs.id, 'kramkit-delivery-note');
    assert.equal(noteAttrs['aria-describedby'], 'kramkit-delivery-note-limit kramkit-delivery-error');
});

test('the payment summary shows only a complete current date or window and updates with shipping changes', () => {
    const { model, requests, shippingMethod } = createModel({}, method);
    const summary = createView(model, 'view/delivery-summary.js', 'fr-FR');
    const days = [day(date, [morning, afternoon]), day(nextDate, [''])];

    assert.equal(summary.summaryText(), '');
    requests[0].succeed(availability(days));
    assert.equal(summary.summaryText(), '');
    model.date(date);
    assert.equal(summary.summaryText(), '');
    model.slot(morning);
    model.note('Sonner à la porte');
    assert.match(summary.summaryText(), /12 janv\. 2027, 09:00 to 12:00 \(Europe\/Paris\)$/);
    assert.ok(!summary.summaryText().includes('Sonner à la porte'));
    model.slot(afternoon);
    assert.match(summary.summaryText(), /12:00 to 16:00/);

    model.date(nextDate);
    assert.match(summary.summaryText(), /13 janv\. 2027 \(Europe\/Paris\)$/);
    model.refresh();
    assert.equal(summary.summaryText(), '');
    requests[1].succeed(availability(days));
    assert.match(summary.summaryText(), /13 janv\. 2027 \(Europe\/Paris\)$/);
    model.date('');
    assert.equal(summary.summaryText(), '');

    model.date(nextDate);
    shippingMethod(otherMethod);
    assert.equal(summary.summaryText(), '');
    requests[2].succeed(availability(days));
    assert.equal(summary.summaryText(), '');
});

test('Magento shipping validation preserves native validation and focuses the delivery field', () => {
    const { model, requests } = createModel({ required: true }, method);
    requests[0].succeed(availability([day()], { required: true }));
    const focused = [];
    const mixin = loadAmd('mixin/shipping.js', {
        [modelId]: model,
        'KramKit_DeliveryDate/js/model/delivery-hold': { enabled: false }
    }, {
        document: { getElementById: id => ({ focus: () => focused.push(id) }) }
    });
    const shipping = mixin({ extend: spec => spec });
    shipping._super = () => false;
    assert.equal(shipping.validateShippingInformation(), false);
    assert.deepEqual(focused, []);
    shipping._super = () => true;
    assert.equal(shipping.validateShippingInformation(), false);
    assert.deepEqual(focused, ['kramkit-delivery-date']);
    model.date(date);
    model.slot(morning);
    assert.equal(shipping.validateShippingInformation(), true);
});

test('the payload mixin preserves other attributes and sends strings to select or clear preferences', () => {
    const { model, requests } = createModel({}, method);
    requests[0].succeed(availability());
    model.date(date);
    model.slot(morning);
    model.note('Call on arrival');

    const mixin = loadAmd('mixin/payload-extender.js', { [modelId]: model });
    const extendPayload = mixin(payload => {
        payload.addressInformation.extension_attributes = { other_extension: 'value' };
        return payload;
    });
    const payload = {
        addressInformation: {
            shipping_carrier_code: method.carrier_code,
            shipping_method_code: method.method_code
        }
    };
    assert.equal(extendPayload(payload), payload);
    assert.deepEqual(payload.addressInformation.extension_attributes, {
        other_extension: 'value',
        kramkit_delivery_date: date,
        kramkit_delivery_slot: morning,
        kramkit_delivery_note: 'Call on arrival'
    });
    payload.addressInformation.shipping_carrier_code = otherMethod.carrier_code;
    payload.addressInformation.shipping_method_code = otherMethod.method_code;
    extendPayload(payload);
    assert.deepEqual(payload.addressInformation.extension_attributes, {
        other_extension: 'value',
        kramkit_delivery_date: '',
        kramkit_delivery_slot: '',
        kramkit_delivery_note: ''
    });
});

test('disabled checkout leaves native payload handling unchanged and omits the delivery summary', () => {
    const { model, requests } = createModel({ enabled: false }, method);
    const summary = createView(model, 'view/delivery-summary.js');
    const mixin = loadAmd('mixin/payload-extender.js', { [modelId]: model });
    const nativeExtender = payload => {
        payload.addressInformation.extension_attributes = {};
        return payload;
    };
    const payload = { addressInformation: {} };
    const nativeShipping = { extend: () => assert.fail('Native shipping should remain unchanged') };
    const shippingMixin = loadAmd('mixin/shipping.js', {
        [modelId]: model,
        'KramKit_DeliveryDate/js/model/delivery-hold': { enabled: false }
    });

    assert.equal(mixin(nativeExtender), nativeExtender);
    assert.equal(shippingMixin(nativeShipping), nativeShipping);
    assert.deepEqual(mixin(nativeExtender)(payload), { addressInformation: { extension_attributes: {} } });
    assert.equal(model.validate(), true);
    assert.equal(requests.length, 0);
    assert.equal(summary.summaryText(), '');
});

test('rapid route edits debounce the latest address and preserve a choice only when still available', () => {
    const { model, requests, shippingAddress, timers, runTimers } = createModel({}, method);
    requests[0].succeed(availability());
    model.date(date);
    model.slot(morning);

    shippingAddress({ countryId: 'CA', postcode: 'A1B' });
    const firstTimer = [...timers.keys()][0];
    shippingAddress({ countryId: 'CA', postcode: 'A1B', street: ['Unit 2'] });
    assert.deepEqual([...timers.keys()], [firstTimer]);
    assert.equal(model.state(), 'loading');
    assert.equal(model.validate(), false);
    assert.deepEqual(selection(model), empty);

    shippingAddress({ countryId: 'CA', postcode: 'A1B 2C3' });
    assert.equal(timers.has(firstTimer), false);
    assert.equal(timers.size, 1);
    assert.equal(requests.length, 1);
    runTimers();
    assert.equal(requests[1].options.data.country, 'CA');
    assert.equal(requests[1].options.data.postcode, 'A1B 2C3');
    requests[1].succeed(availability());
    assert.deepEqual(selection(model), { date, slot: morning, note: '' });

    shippingAddress({ countryId: 'US', postcode: '78701' });
    runTimers();
    requests[2].succeed(availability([day(nextDate)]));
    assert.equal(model.earliestDay().date, nextDate);
    assert.equal(model.selectionChanged(), true);
    assert.deepEqual(selection(model), empty);
});

test('changed addresses abort stale requests and an immediate refresh replaces the queued check', () => {
    const { model, requests, shippingAddress, timers, runTimers } = createModel({ selection: savedSelection() }, method);
    shippingAddress({ countryId: 'CA', postcode: 'A1B 2C3' });
    assert.equal(requests[0].aborted, true);
    requests[0].succeed(availability([day(nextDate)]));
    assert.equal(model.state(), 'loading');
    assert.equal(model.earliestDay(), undefined);
    assert.equal(model.validate(), false);

    model.refresh();
    assert.equal(timers.size, 0);
    assert.equal(requests[1].options.data.postcode, 'A1B 2C3');
    requests[1].failWith();
    assert.equal(model.state(), 'error');
    model.refresh();
    requests[2].succeed(availability());
    runTimers();
    assert.equal(requests.length, 3);
    assert.deepEqual(selection(model), { date, slot: morning, note: savedSelection().note });
});

test('selecting a different method cancels the address debounce and checks the new method immediately', () => {
    const { model, requests, shippingMethod, shippingAddress, timers, runTimers } = createModel({}, method);
    shippingAddress({ countryId: 'CA', postcode: 'A1B 2C3' });
    assert.equal(timers.size, 1);

    shippingMethod(otherMethod);
    assert.equal(requests[1].options.data.method, otherCode);
    assert.equal(requests[1].options.data.postcode, 'A1B 2C3');
    assert.equal(timers.size, 0);
    runTimers();
    assert.equal(requests.length, 2);
    requests[1].succeed(availability());
    assert.equal(model.state(), 'ready');
});
