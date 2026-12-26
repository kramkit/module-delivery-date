'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/adminhtml/web/js/calendar-preview.js'), 'utf8');
const template = readFileSync(resolve(__dirname, '../../view/adminhtml/templates/config/preview.phtml'), 'utf8');
const general = 'kramkit_deliverydate_general_';
const operations = 'kramkit_deliverydate_operations_';

function element(properties = {}) {
    const listeners = new Map();
    const classes = new Set();

    return {
        id: '',
        value: '',
        hidden: true,
        children: [],
        attributes: new Map(),
        classList: {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            contains: (name) => classes.has(name)
        },
        addEventListener(event, handler) { listeners.set(event, handler); },
        emit(event, details = {}) { listeners.get(event)({target: this, ...details}); },
        appendChild(child) { this.children.push(child); },
        replaceChildren() { this.children.length = 0; },
        setAttribute(name, value) { this.attributes.set(name, value); },
        removeAttribute(name) { this.attributes.delete(name); },
        ...properties
    };
}

function preview(fields = {}) {
    const roles = [
        'service-panel', 'service', 'service-details', 'service-summary', 'service-group', 'service-method',
        'service-skus', 'service-country', 'service-postcode',
        'toolbar', 'store', 'refresh', 'fleet-draft', 'sample', 'sample-weight', 'sample-minutes',
        'sample-weight-label', 'effective-minutes', 'status', 'results', 'summary', 'owner', 'overrides',
        'dates', 'impact', 'impact-summary', 'impact-dates', 'load-warnings', 'load-warning-list'
    ];
    const nodes = Object.fromEntries(roles.map((role) => [role, element()]));
    const form = element({elements: {namedItem: (name) => name === 'form_key' ? {value: 'preview-key'} : null}});
    const requests = [];
    const timers = new Map();
    let timerId = 0;
    let visible = true;
    const root = {
        ownerDocument: {
            createElement: (tag) => element({tag}),
            getElementById: (id) => fields[id]
        },
        closest: () => form,
        querySelector: (selector) => nodes[selector.match(/\[data-role="([^"]+)"\]/)[1]],
        dataset: {previewUrl: '/admin/delivery/preview'},
        getClientRects: () => visible ? [{}] : []
    };
    const jquery = {
        ajax(options) {
            let done, always;

            const request = {
                options,
                done(handler) { done = handler; return this; },
                always(handler) { always = handler; return this; },
                respond(values = {}) {
                    done({
                        days: [], enabled: true, now: '08:30', timezone: 'UTC', owner: null,
                        overrides: [], impact: [], load_unit: null, sample_minutes: null, load_warnings: [],
                        ...values
                    });
                    always();
                },
                reject(responseJSON, reason = 'error', status = 422) {
                    options.error({responseJSON, status}, reason);
                    always();
                },
                abort() { this.aborted = true; this.reject(undefined, 'abort', 0); }
            };

            requests.push(request);
            return request;
        }
    };

    nodes.store.value = '5';
    runInNewContext(source, {
        define: (_dependencies, factory) => factory(jquery, (phrase) => phrase)({}, root),
        window: {
            setTimeout(callback, delay) {
                timers.set(++timerId, {callback, delay});
                return timerId;
            },
            clearTimeout: (id) => timers.delete(id)
        }
    });

    return {
        nodes, form, requests,
        get timerCount() { return timers.size; },
        setVisible(value) { visible = value; },
        start() { nodes.refresh.emit('click'); return this.flush(); },
        flush(delay = 0) {
            assert.equal(timers.size, 1);
            const [id, timer] = timers.entries().next().value;
            assert.equal(timer.delay, delay);
            timers.delete(id);
            timer.callback();
            return requests.at(-1);
        }
    };
}

function plain(value) {
    return JSON.parse(JSON.stringify(value));
}

test('opening configuration and editing rules stay idle until the merchant starts a visible preview', () => {
    const limit = element({id: general + 'day_limit', value: '20'});
    const widget = preview({[limit.id]: limit});

    assert.equal(widget.requests.length, 0);
    assert.equal(widget.timerCount, 0);
    assert.equal(widget.nodes['service-panel'].hidden, true);
    widget.form.emit('input', {target: limit});
    assert.equal(widget.timerCount, 0);
    widget.setVisible(false);
    widget.nodes.refresh.emit('click');
    assert.equal(widget.timerCount, 0);
    widget.setVisible(true);
    const request = widget.start();
    assert.equal(request.options.data.fields.day_limit.value, '20');
    assert.equal(widget.nodes.refresh.textContent, 'Refresh preview');
    assert.equal(widget.nodes['service-panel'].hidden, false);
    assert.match(template, /aria-describedby="kk-delivery-preview-help" aria-controls="kk-delivery-preview-results"/);
    assert.match(template, /Preview schedule/);
});

test('only relevant edits refresh, duplicate events share work, and manual refresh reloads current bookings', () => {
    const limit = element({id: general + 'day_limit', value: '20'});
    const widget = preview({[limit.id]: limit});
    const first = widget.start();

    widget.nodes.refresh.emit('click');
    assert.equal(widget.timerCount, 0);
    assert.equal(first.aborted, undefined);
    first.respond();
    widget.form.emit('change', {target: element({id: general + 'unrelated'})});
    widget.form.emit('input', {target: widget.nodes['service-skus']});
    widget.form.emit('change', {target: limit});
    assert.equal(widget.timerCount, 0);

    limit.value = '21';
    widget.form.emit('input', {target: limit});
    widget.form.emit('change', {target: limit});
    assert.equal(widget.timerCount, 1);
    const changed = widget.flush(400);
    widget.form.emit('change', {target: limit});
    assert.equal(changed.aborted, undefined);
    assert.equal(widget.timerCount, 0);
    changed.respond();

    widget.nodes.refresh.emit('click');
    widget.flush().respond();
    assert.equal(widget.requests.length, 3);
});

test('changed drafts cancel requests and late success, errors and cleanup cannot replace the latest state', () => {
    const limit = element({id: general + 'day_limit', value: '20'});
    const widget = preview({[limit.id]: limit});
    const old = widget.start();

    limit.value = '21';
    widget.form.emit('input', {target: limit});
    assert.equal(old.aborted, true);
    const latest = widget.flush(400);
    old.respond({now: 'old'});
    old.reject({message: 'Old error'});
    assert.equal(widget.nodes.results.attributes.get('aria-busy'), 'true');
    assert.equal(widget.nodes.results.hidden, true);
    assert.doesNotMatch(widget.nodes.status.textContent, /Old error/);
    latest.respond({now: 'latest'});
    assert.match(widget.nodes.summary.textContent, /latest/);
    assert.equal(widget.nodes.results.attributes.has('aria-busy'), false);
});

test('rapid edits use the final draft, store changes refresh, and fleet edits retain their save notice', () => {
    const limit = element({id: general + 'day_limit', value: '20'});
    const fleet = element({id: operations + 'fleet', value: '1'});
    const widget = preview({[limit.id]: limit, [fleet.id]: fleet});
    widget.start().respond();

    limit.value = '21';
    widget.form.emit('input', {target: limit});
    limit.value = '22';
    widget.form.emit('input', {target: limit});
    assert.equal(widget.timerCount, 1);
    const changed = widget.flush(400);
    assert.equal(changed.options.data.fields.day_limit.value, '22');
    changed.respond();
    fleet.value = '2';
    widget.form.emit('change', {target: fleet});
    assert.equal(widget.nodes['fleet-draft'].hidden, false);
    assert.equal(widget.timerCount, 0);
    fleet.value = '1';
    widget.form.emit('change', {target: fleet});
    assert.equal(widget.nodes['fleet-draft'].hidden, true);
    widget.nodes.store.value = '6';
    widget.nodes.store.emit('change');
    assert.equal(widget.flush().options.data.preview_store, '6');
});

test('an in-flight response arriving in a hidden section remains hidden until a fresh retry', () => {
    const widget = preview();
    const request = widget.start();

    widget.setVisible(false);
    request.respond();
    assert.equal(widget.nodes.results.hidden, true);
    assert.equal(widget.nodes.results.attributes.has('aria-busy'), false);
    widget.setVisible(true);
    widget.nodes.refresh.emit('click');
    widget.flush().respond();
    assert.equal(widget.nodes.results.hidden, false);
    assert.equal(widget.requests.length, 2);
});

test('hidden sections do not post queued edits and can resume with a fresh manual preview', () => {
    const limit = element({id: general + 'day_limit', value: '20'});
    const widget = preview({[limit.id]: limit});
    widget.start().respond();
    limit.value = '21';
    widget.form.emit('input', {target: limit});
    widget.setVisible(false);
    widget.flush(400);
    assert.equal(widget.requests.length, 1);
    assert.equal(widget.nodes.results.hidden, true);
    assert.match(widget.nodes.status.textContent, /Refresh preview/);
    limit.value = '22';
    widget.form.emit('input', {target: limit});
    assert.equal(widget.timerCount, 0);
    widget.setVisible(true);
    widget.nodes.refresh.emit('click');
    const latest = widget.flush();
    assert.equal(latest.options.data.fields.day_limit.value, '22');
    latest.reject({message: 'Try again'});
    widget.nodes.refresh.emit('click');
    widget.flush().respond();
    assert.equal(widget.nodes.results.hidden, false);
    assert.equal(widget.nodes.status.classList.contains('kk-delivery-preview__status--error'), false);
});

test('preview posts unsaved overrides and inherited load fields together and reacts to load changes', () => {
    const load = element({id: operations + 'load_limits', value: 'day|45|60'});
    const handling = element({id: operations + 'handling_times', value: '*|10', disabled: true});
    const inherit = element({id: handling.id + '_inherit', checked: true});
    const widget = preview({
        [general + 'day_limit']: element({value: '50'}),
        [load.id]: load,
        [handling.id]: handling,
        [inherit.id]: inherit
    });
    const first = widget.start();

    assert.equal(typeof first.options.error, 'function');
    assert.deepEqual(plain(first.options.data), {
        form_key: 'preview-key',
        preview_store: '5',
        fields: {
            day_limit: {value: '50'},
            load_limits: {value: 'day|45|60'},
            handling_times: {inherit: '1'}
        },
        sample: {weight: '', minutes: ''}
    });
    first.respond({overrides: ['load_limits', 'handling_times']});
    assert.match(widget.nodes.overrides.textContent, /Vehicle and service limits, Handling minutes/);
    assert.equal(widget.nodes.sample.hidden, true);

    inherit.checked = false;
    handling.disabled = false;
    widget.form.emit('change', {target: inherit});
    assert.deepEqual(plain(widget.flush(400).options.data.fields.handling_times), {value: '*|10'});
});

test('sample inputs stay editable after a validation failure and Enter only refreshes the preview', () => {
    const widget = preview();
    const {nodes, form} = widget;
    const weight = nodes['sample-weight'];
    const minutes = nodes['sample-minutes'];
    widget.start().respond({load_unit: 'lb', sample_minutes: 10});
    assert.equal(nodes.sample.hidden, false);
    assert.equal(nodes['sample-weight-label'].textContent, 'Total sample weight (lb)');
    assert.equal(nodes['effective-minutes'].textContent, 'The sample uses 10 handling minutes.');

    weight.value = '<invalid>';
    form.emit('input', {target: weight});
    const invalid = widget.flush(400);
    invalid.reject({message: 'Review the sample weight <invalid>.'});
    assert.equal(nodes.status.textContent, 'Review the sample weight <invalid>.');
    assert.equal(nodes.status.classList.contains('kk-delivery-preview__status--error'), true);
    assert.equal(nodes.results.hidden, true);
    assert.equal(nodes.sample.hidden, false);

    let prevented = false;
    let stopped = false;
    weight.value = '30.5';
    minutes.value = '0';
    nodes.sample.emit('keydown', {
        key: 'Enter',
        target: minutes,
        preventDefault() { prevented = true; },
        stopPropagation() { stopped = true; }
    });
    assert.equal(prevented, true);
    assert.equal(stopped, true);
    const corrected = widget.flush();
    assert.deepEqual(plain(corrected.options.data.sample), {weight: '30.5', minutes: '0'});
    corrected.respond({load_unit: 'kg', sample_minutes: 0});
    assert.equal(nodes.results.hidden, false);
    assert.equal(nodes['sample-weight-label'].textContent, 'Total sample weight (kg)');
    assert.equal(nodes['effective-minutes'].textContent, 'The sample uses 0 handling minutes.');

    nodes.refresh.emit('click');
    widget.flush().respond();
    assert.equal(nodes.sample.hidden, true);
    assert.equal(nodes['effective-minutes'].textContent, '');
});

test('workload warnings appear separately and remain visible without count-based impact', () => {
    const widget = preview();
    const {nodes} = widget;
    const reasons = ['mass', 'handling', 'capacity_review'];
    const days = reasons.map((reason) => ({
        reason, date: '2027-01-09', booked: 2, remaining: 5, windows: []
    }));

    widget.start().respond({
        load_unit: 'kg',
        sample_minutes: 10,
        days,
        load_warnings: [
            {date: '2027-01-09', slot: '', dimension: 'mass', used: '150.25', limit: '125'},
            {date: '2027-01-10', slot: '09:00-10:00', dimension: 'minutes', used: '75', limit: '50'},
            {date: '2027-01-11', slot: '', dimension: 'missing', used: '3', limit: null}
        ]
    });

    assert.equal(nodes.impact.hidden, true);
    assert.equal(nodes['load-warnings'].hidden, false);
    assert.deepEqual(nodes['load-warning-list'].children.map(({textContent}) => textContent), [
        '2027-01-09 · Whole day · Booked weight (kg) is 150.25 against a limit of 125',
        '2027-01-10 · 09:00-10:00 · Booked handling time is 75 minutes against a limit of 50',
        '2027-01-11 · Whole day · Bookings without load measurements (3)'
    ]);
    assert.deepEqual(nodes.dates.children.map((row) => row.children[1].children[0].textContent), [
        'Vehicle weight capacity reached', 'Handling time capacity reached', 'Existing bookings need load measurements'
    ]);
});

test('simulation controls are hidden initially and excluded from config form submission', () => {
    assert.match(template, /data-role="sample" hidden/);
    for (const role of ['sample-weight', 'sample-minutes']) {
        const input = template.match(new RegExp('<input[^>]+data-role="' + role + '"[^>]*>'));
        assert.ok(input);
        assert.doesNotMatch(input[0], /\bname=/);
    }
});

test('preview renders booked stops and temporary holds separately with held window capacity', () => {
    const widget = preview();
    widget.start().respond({days: [{
        date: '2027-01-09', reason: 'available', booked: 2, holds: 3, remaining: 1,
        windows: [{id: '09:00-12:00', remaining: '1', holds: 3}]
    }]});
    const cells = widget.nodes.dates.children[0].children;
    assert.equal(cells[2].textContent, '2');
    assert.equal(cells[3].textContent, '3');
    assert.match(cells[4].textContent, /1/);
    assert.match(cells[5].textContent, /09:00-12:00.*3 temporary holds/);
});

test('service simulation uses store drafts, explains conflicts and never submits customer data on save', () => {
    const groupRules = element({id: operations + 'group_schedules', value: '2|1|1,3|14:00'});
    const panel = preview({
        [groupRules.id]: groupRules,
        [general + 'weekday_limits']: element({value: '1|20'})
    });
    const {nodes, form} = panel;
    panel.start().respond();
    assert.equal(nodes['service-panel'].hidden, false);
    assert.equal(nodes['service-details'].hidden, true);
    nodes.service.checked = true;
    nodes['service-group'].value = '2';
    nodes['service-method'].value = 'flat_rate';
    nodes['service-skus'].value = 'A\nB';
    form.emit('change', {target: nodes.service});
    const request = panel.flush();
    assert.equal(nodes['service-details'].hidden, false);
    assert.equal(request.options.data.fields.group_schedules.value, groupRules.value);
    assert.equal(request.options.data.fields.weekday_limits.value, '1|20');
    assert.equal(request.options.data.sample.group, '2');
    assert.equal(request.options.data.sample.skus, 'A\nB');
    request.respond({service: {conflict: true}});
    assert.match(nodes['service-summary'].textContent, /no weekday or window start in common/);
    nodes['service-skus'].value = 'A\nC';
    form.emit('input', {target: nodes['service-skus']});
    panel.flush(400).respond({service: {
        lead: 2, cutoff: '12:00', weekdays: [1, 3], starts: ['14:00'], destination_incomplete: true
    }});
    assert.match(nodes['service-summary'].textContent, /12:00.*Mon, Wed.*14:00.*destination/);
    nodes.service.checked = false;
    form.emit('change', {target: nodes.service});
    assert.equal(panel.flush().options.data.sample.group, undefined);
    const section = template.split('data-role="service-panel"')[1].split('data-role="sample"')[0];
    assert.doesNotMatch(section, /\bname=/);
});
