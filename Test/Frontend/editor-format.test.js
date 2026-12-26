'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

let format;
runInNewContext(
    readFileSync(resolve(__dirname, '../../view/adminhtml/web/js/schedule-format.js'), 'utf8'),
    { define: (_ids, factory) => { format = factory(); } }
);

function plain(value) {
    return JSON.parse(JSON.stringify(value));
}

test('window text preserves explicit weekdays, inherited weekdays and capacities above JS safe integers', () => {
    const windows = plain(format.readWindows(
        '09:00-11:00|09007199254740993| 1 , 3,5\r\n12:00-14:00\n17:00-19:00||7'
    ));
    assert.deepEqual(windows, [
        { start: '09:00', end: '11:00', limit: '09007199254740993', days: ['1', '3', '5'] },
        { start: '12:00', end: '14:00', limit: '', days: [] },
        { start: '17:00', end: '19:00', limit: '', days: ['7'] }
    ]);
    windows[1].days = null;
    assert.equal(
        format.writeWindows(windows),
        '09:00-11:00|09007199254740993|1,3,5\n12:00-14:00\n17:00-19:00||7'
    );
});

test('failed window imports remain text and empty explicit weekdays cannot become all days', () => {
    assert.equal(format.readWindows('09:00-11:00||2,2'), null);
    assert.equal(format.readWindows('24:00-24:30||6'), null);
    assert.equal(format.readWindows('09:00-11:00|3\ninvalid import'), null);
    assert.equal(format.writeWindows([{ start: '09:00', end: '11:00', limit: '1', days: [] }]), '09:00-11:00|1|0');
    assert.deepEqual(plain(format.readWindows(' \n ')), []);
});

test('closure imports accept comma and line-separated ISO dates and honor leap years', () => {
    assert.deepEqual(plain(format.readBlackouts('2028-02-29, 2028-12-24 .. 2029-01-01\r\n2029-02-01')), [
        { start: '2028-02-29', end: '2028-02-29' },
        { start: '2028-12-24', end: '2029-01-01' },
        { start: '2029-02-01', end: '2029-02-01' }
    ]);
    assert.equal(format.readBlackouts('2100-02-29'), null);
    assert.equal(format.readBlackouts('2028-02-01..2028-01-31'), null);
    assert.equal(format.readBlackouts('2028-02-01,'), null);
});

test('holiday presets create explicit single dates and inclusive ranges across years', () => {
    assert.deepEqual(plain(format.presetDates('new-year', 2028)), { start: '2028-01-01', end: '2028-01-01' });
    assert.deepEqual(plain(format.presetDates('christmas', 2028)), { start: '2028-12-25', end: '2028-12-25' });
    assert.equal(format.closureText(format.presetDates('year-end', 2028)), '2028-12-24..2029-01-01');
    assert.equal(format.presetDates('year-end', 9999), null);
});

test('annual ISO month and day closures round trip alongside dated closures', () => {
    const closures = plain(format.readBlackouts('02-29,12-24 .. 01-02\r\n2027-05-01\n06-10..06-12'));
    assert.deepEqual(closures, [
        { start: '02-29', end: '02-29' },
        { start: '12-24', end: '01-02' },
        { start: '2027-05-01', end: '2027-05-01' },
        { start: '06-10', end: '06-12' }
    ]);
    assert.equal(closures.map(format.closureText).join('\n'), '02-29\n12-24..01-02\n2027-05-01\n06-10..06-12');
    for (const source of ['02-30', '13-01', '5-01', '12-24..2028-01-02', '2028-12-24..01-02', '01-01..02-02..03-03']) {
        assert.equal(format.readBlackouts(source), null, source);
    }
});

test('the closure editor adds and removes a year-end annual range while preserving dated rules', () => {
    function element(tag, properties = {}) {
        const listeners = new Map();

        return {
            tag, value: '', children: [], parentElement: {},
            addEventListener(name, handler) { listeners.set(name, handler); },
            dispatchEvent(event) { listeners.get(event.type)(event); },
            emit(name) { this.dispatchEvent(new Event(name)); },
            replaceChildren() { this.children.length = 0; },
            append(...children) { this.children.push(...children); },
            appendChild(child) { this.append(child); },
            querySelectorAll(selector) {
                return this.children.flatMap((child) => child.children.filter((node) => node.tag === selector));
            },
            setAttribute() {},
            focus() {},
            ...properties
        };
    }

    const roles = [
        'visual', 'closures', 'preset', 'year', 'dated-fields', 'start', 'end',
        'annual-fields', 'annual-start', 'annual-end', 'add', 'status'
    ];
    const nodes = Object.fromEntries(roles.map((role) => [role, element()]));
    const details = element('details');
    const source = element('textarea', { value: '2027-05-01\n02-29', closest: () => details });
    const root = {
        ownerDocument: { createElement: element },
        querySelector(selector) {
            return selector === 'textarea' ? source : nodes[selector.match(/"([^"]+)"/)[1]];
        }
    };

    nodes.preset.value = 'date';
    runInNewContext(readFileSync(resolve(__dirname, '../../view/adminhtml/web/js/blackout-editor.js'), 'utf8'), {
        define: (_dependencies, factory) => factory(format, (text) => text)({}, root),
        Event,
        MutationObserver: class { observe() {} }
    });

    assert.equal(nodes.closures.children[1].children[0].textContent, '02-29 every year');
    nodes.preset.value = 'annual-range';
    nodes.preset.emit('change');
    assert.equal(nodes['dated-fields'].hidden, true);
    assert.equal(nodes['annual-end'].parentElement.hidden, false);
    nodes['annual-start'].value = '12-24';
    nodes['annual-end'].value = '01-02';
    nodes.add.emit('click');
    assert.equal(source.value, '2027-05-01\n02-29\n12-24..01-02');

    nodes['annual-start'].value = '01-01';
    nodes.add.emit('click');
    assert.equal(nodes.status.textContent, 'Those dates are already covered by a closure.');
    nodes.closures.children[2].children[1].emit('click');
    assert.equal(source.value, '2027-05-01\n02-29');
});

test('special date text round trips daily and window limits, date only and inherited windows', () => {
    const source = '2028-02-29||regular\r\n2028-03-01| 0 |date-only\n2028-03-04|4|09:00-12:00@2, 12:00-14:00';
    const dates = plain(format.readSpecialDates(source));

    assert.deepEqual(dates, [
        { date: '2028-02-29', limit: '', mode: 'regular', windows: [] },
        { date: '2028-03-01', limit: '0', mode: 'date-only', windows: [] },
        { date: '2028-03-04', limit: '4', mode: 'custom', windows: [
            { start: '09:00', end: '12:00', limit: '2' },
            { start: '12:00', end: '14:00', limit: '' }
        ] }
    ]);
    assert.equal(format.writeSpecialDates(dates),
        '2028-02-29||regular\n2028-03-01|0|date-only\n2028-03-04|4|09:00-12:00@2,12:00-14:00');
    assert.deepEqual(plain(format.readSpecialDates(' \r\n\t ')), []);
});

test('special date text rejects duplicate dates, invalid limits and overlapping custom windows', () => {
    [
        '2028-02-29|5|date-only\n2028-02-29||regular',
        '2027-02-29||date-only',
        '2028-03-04|100001|regular',
        '2028-03-04||',
        '2028-03-04||12:00-14:00,09:00-13:00@2',
        '2028-03-04||09:00-12:00@',
        '2028-03-04||09:00-12:00@-1',
        '2028-03-04||09:00-12:00@100001',
        '2028-03-04||22:00-02:00',
        ' '.repeat(65536)
    ].forEach((source) => assert.equal(format.readSpecialDates(source), null));
});
