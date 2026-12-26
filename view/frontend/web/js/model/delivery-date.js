define([
    'jquery',
    'ko',
    'Magento_Checkout/js/model/quote',
    'mage/translate',
    'mage/url',
    'mage/cookies'
], function ($, ko, quote, $t, url) {
    'use strict';

    var config = (window.checkoutConfig || {}).kramkitDeliveryDate || {},
        methods = config.methods || [],
        savedSelection = config.selection,
        selectionToCheck = null,
        method = '',
        address = { country: '', postcode: '' },
        activeRequest = null,
        addressRefresh = null,
        addressDelay = 250,
        visible = ko.observable(false),
        state = ko.observable('idle'),
        days = ko.observableArray([]),
        required = ko.observable(!!config.required),
        allowNote = ko.observable(!!config.allowNote),
        timezone = ko.observable(''),
        date = ko.observable(''),
        slot = ko.observable(''),
        note = ko.observable(''),
        availabilityError = ko.observable(''),
        selectionChanged = ko.observable(false),
        validationMessage = ko.observable(''),
        invalidField = ko.observable(''),
        noteLimit = 250;

    function availableDay(day) {
        return !day.reason && day.slots.length > 0;
    }

    function dayForDate(value) {
        return days().find(function (day) {
            return day.date === value && availableDay(day);
        });
    }

    function hasSlot(day, value) {
        return !!day && day.slots.some(function (windowOption) {
            return windowOption.id === value;
        });
    }

    function hasSelection() {
        return visible() && state() === 'ready' && hasSlot(dayForDate(date()), slot());
    }

    function validNote(value) {
        var text = value.replace(/\r\n?/g, '\n').replace(/^[ \t\n]+|[ \t\n]+$/g, '');

        return Array.from(text).length <= noteLimit && !/[<>\u0000-\u0009\u000b-\u001f\u007f]/.test(text);
    }

    function clearValidation() {
        validationMessage('');
        invalidField('');
    }

    function resetSelection() {
        date('');
        slot('');
        note('');
    }

    function compare(field) {
        return function (first, second) {
            return first[field].localeCompare(second[field]);
        };
    }

    function restoreSelection(previous) {
        var day,
            valid;

        if (!previous || !previous.date) {
            return;
        }

        day = dayForDate(previous.date);
        valid = hasSlot(day, previous.slot);

        if (valid || (day && !previous.saved)) {
            date(previous.date);
            slot(valid ? previous.slot : '');

            if (allowNote() && typeof previous.note === 'string' && validNote(previous.note)) {
                note(previous.note);
            }
        }

        selectionChanged(!valid && (!!previous.slot || previous.saved || !day));
    }

    function receiveAvailability(response) {
        if (response && response.enabled === false) {
            selectionToCheck = null;
            visible(false);
            state('idle');

            return;
        }

        if (!response || response.error || response.enabled !== true || !Array.isArray(response.days)) {
            failAvailability(response);

            return;
        }

        required(!!response.required);
        allowNote(!!response.allowNote);
        timezone(response.timezone || '');
        days(response.days.map(function (entry) {
            return {
                date: entry.date,
                reason: entry.reason,
                slots: entry.slots.slice().sort(compare('id'))
            };
        }).sort(compare('date')));
        restoreSelection(selectionToCheck);
        selectionToCheck = null;
        clearValidation();
        state('ready');
    }

    function failAvailability(response) {
        var message = response && response.message;

        availabilityError(typeof message === 'string' && message ?
            message :
            $t('Delivery dates could not be loaded. Refresh delivery dates to try again.'));
        clearValidation();
        state('error');
    }

    function cancelAvailability() {
        var request = activeRequest;

        if (addressRefresh !== null) {
            window.clearTimeout(addressRefresh);
            addressRefresh = null;
        }

        if (request) {
            activeRequest = null;
            request.abort();
        }
    }

    function requestAvailability() {
        var request = $.ajax({
            url: url.build('kramkitdelivery/availability/index'),
            type: 'POST',
            dataType: 'json',
            timeout: 15000,
            data: {
                form_key: $.mage.cookies.get('form_key') || window.FORM_KEY || '',
                country: address.country,
                postcode: address.postcode,
                method: method
            }
        });

        activeRequest = request;
        request.done(function (response) {
            if (activeRequest === request) {
                activeRequest = null;
                receiveAvailability(response);
            }
        }).fail(function (response) {
            if (activeRequest === request) {
                activeRequest = null;
                failAvailability(response.responseJSON);
            }
        });
    }

    function refreshAvailability(destination, debounce) {
        cancelAvailability();
        address = destination;

        if (state() !== 'loading') {
            if (state() === 'ready') {
                selectionToCheck = { date: date(), slot: slot(), note: note(), saved: false };
            }

            state('loading');
            days([]);
            timezone('');
            availabilityError('');
            selectionChanged(false);
            resetSelection();
            clearValidation();
        }

        if (debounce) {
            addressRefresh = window.setTimeout(function () {
                addressRefresh = null;
                requestAvailability();
            }, addressDelay);

            return;
        }

        requestAvailability();
    }

    function refresh() {
        if (visible()) {
            refreshAvailability(destination(), false);
        }
    }

    function selectMethod(shippingMethod) {
        var code = shippingMethod && shippingMethod.carrier_code && shippingMethod.method_code ?
            shippingMethod.carrier_code + '_' + shippingMethod.method_code :
            '';

        if (code === method) {
            return;
        }

        method = code;
        state('idle');
        days([]);
        timezone('');
        resetSelection();
        clearValidation();
        selectionChanged(false);
        selectionToCheck = null;
        required(!!config.required);
        allowNote(!!config.allowNote);
        visible(!!code && (!methods.length || methods.indexOf(code) !== -1));

        if (visible() && savedSelection && savedSelection.method === code) {
            selectionToCheck = {
                date: savedSelection.date,
                slot: savedSelection.slot,
                note: savedSelection.note,
                saved: true
            };
            savedSelection = null;
        }

        if (visible()) {
            refresh();
        } else {
            cancelAvailability();
        }
    }

    function invalid(field, message) {
        invalidField(field);
        validationMessage(message);

        return false;
    }

    function validate() {
        var day;

        clearValidation();

        if (!visible()) {
            return true;
        }

        if (state() === 'loading') {
            return !(required() || (selectionToCheck && selectionToCheck.date)) ||
                invalid('refresh', $t('Please wait while delivery dates are being checked.'));
        }

        if (state() === 'error') {
            return !required() ||
                invalid('refresh', $t('Refresh delivery dates before continuing.'));
        }

        if (!date()) {
            if (!required()) {
                return true;
            }

            return days().some(availableDay) ?
                invalid('date', $t('Choose a delivery date to continue.')) :
                invalid('refresh', $t('Refresh delivery dates or choose another shipping method.'));
        }

        day = dayForDate(date());

        if (!day) {
            return invalid('date', $t('Choose an available delivery date.'));
        }

        if (!hasSlot(day, slot())) {
            return invalid('slot', $t('Choose a delivery window to continue.'));
        }

        if (allowNote() && !validNote(note())) {
            return invalid('note', $t('Use up to 250 plain text characters for delivery instructions.'));
        }

        return true;
    }

    date.subscribe(function () {
        slot('');
        selectionChanged(false);
        clearValidation();
    });
    slot.subscribe(clearValidation);
    note.subscribe(clearValidation);

    function destination() {
        var shippingAddress = (quote.shippingAddress && quote.shippingAddress()) || {};

        return { country: shippingAddress.countryId || '', postcode: shippingAddress.postcode || '' };
    }

    function refreshAddress() {
        var currentAddress;

        if (!visible()) {
            return;
        }

        currentAddress = destination();
        if (currentAddress.country !== address.country || currentAddress.postcode !== address.postcode) {
            refreshAvailability(currentAddress, true);
        }
    }

    if (config.enabled) {
        if (quote.shippingAddress) {
            quote.shippingAddress.subscribe(refreshAddress);
        }
        quote.shippingMethod.subscribe(selectMethod);
        selectMethod(quote.shippingMethod());
    }

    return {
        enabled: !!config.enabled,
        holdsEnabled: config.holdMinutes > 0,
        visible: visible,
        state: state,
        days: days,
        required: required,
        allowNote: allowNote,
        timezone: timezone,
        date: date,
        slot: slot,
        note: note,
        availabilityError: availabilityError,
        selectionChanged: selectionChanged,
        validationMessage: validationMessage,
        invalidField: invalidField,
        refresh: refresh,
        validate: validate,
        availableDay: availableDay,
        hasSelection: ko.pureComputed(hasSelection),
        selectedDay: ko.pureComputed(function () {
            return dayForDate(date());
        }),
        earliestDay: ko.pureComputed(function () {
            return days().find(availableDay);
        }),
        getSelection: function (shippingMethod) {
            if (shippingMethod === method && hasSelection()) {
                return { date: date(), slot: slot(), note: allowNote() ? note() : '' };
            }

            return { date: '', slot: '', note: '' };
        }
    };
});
