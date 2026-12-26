define([
    'uiComponent',
    'ko',
    'mage/translate',
    'KramKit_DeliveryDate/js/model/delivery-date',
    'KramKit_DeliveryDate/js/format-delivery'
], function (Component, ko, $t, delivery, format) {
    'use strict';

    var locale = document.documentElement.lang.replace(/_/g, '-') || undefined,
        weekdayFormatter = new Intl.DateTimeFormat(locale, {weekday: 'short', timeZone: 'UTC'}),
        dayFormatter = new Intl.DateTimeFormat(locale, {day: 'numeric', month: 'short', timeZone: 'UTC'}),
        rangeFormatter = new Intl.DateTimeFormat(locale, {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC'
        }),
        daysPerWeek = 7;

    function reasonLabel(reason) {
        switch (reason) {
            case 'route':
                return $t('No delivery service for this order');
            case 'incompatible':
                return $t('No shared delivery time for this order');
            case 'closed':
                return $t('Closed');
            case 'blackout':
                return $t('No deliveries');
            case 'lead':
                return $t('Too soon to schedule');
            case 'cutoff':
                return $t('Booking cutoff passed');
            case 'full':
                return $t('Fully booked');
            case 'elapsed':
                return $t('Delivery windows have already started');
            case 'no_slots':
                return $t('No delivery windows');
            case 'mass':
                return $t('No space for this order’s weight');
            case 'handling':
                return $t('No capacity for this order’s handling needs');
            case 'capacity_review':
                return $t('Delivery capacity needs confirmation');
            default:
                return $t('Unavailable');
        }
    }

    function civilDate(date) {
        return new Date(date + 'T00:00:00Z');
    }

    function weekLabel(first, last) {
        if (first.getTime() === last.getTime()) {
            return rangeFormatter.format(first);
        }

        if (rangeFormatter.formatRange) {
            return rangeFormatter.formatRange(first, last);
        }

        return format.phrase($t('%1 – %2'), rangeFormatter.format(first), rangeFormatter.format(last));
    }

    return Component.extend({
        defaults: {
            template: 'KramKit_DeliveryDate/delivery-date'
        },

        initialize: function () {
            this._super();
            this.delivery = delivery;
            this.weekRequest = ko.observable(null);
            this.focusedDay = ko.observable(null);
            this.weeks = ko.pureComputed(this.getWeeks, this);
            this.weekIndex = ko.pureComputed({read: this.getWeekIndex, write: this.showWeek, owner: this});
            this.currentWeek = ko.pureComputed(this.getCurrentWeek, this);
            this.firstAvailableDate = ko.pureComputed(this.getFirstAvailableDate, this);
            this.tabStopDate = ko.pureComputed(this.getTabStopDate, this);
            this.windowOptions = ko.pureComputed(this.getWindowOptions, this);
            this.statusText = ko.pureComputed(this.getStatusText, this);
            this.earliestText = ko.pureComputed(this.getEarliestText, this);
            this.selectionText = ko.pureComputed(this.getSelectionText, this);

            return this;
        },

        getWeeks: function () {
            var weeks = [],
                days = delivery.days();

            for (var start = 0; start < days.length; start += daysPerWeek) {
                var options = days.slice(start, start + daysPerWeek).map(function (day) {
                    var date = civilDate(day.date),
                        available = delivery.availableDay(day),
                        status = available ? $t('Available') : reasonLabel(day.reason);

                    return {
                        day: day,
                        date: day.date,
                        weekday: weekdayFormatter.format(date),
                        shortDate: dayFormatter.format(date),
                        available: available,
                        status: status,
                        label: format.phrase($t('%1, %2'), format.date(day.date), status)
                    };
                });

                weeks.push({
                    index: weeks.length,
                    label: weekLabel(civilDate(options[0].date), civilDate(options[options.length - 1].date)),
                    options: options
                });
            }

            return weeks;
        },

        getWeekIndex: function () {
            var preference = this.weekRequest(),
                days = delivery.days(),
                selected = delivery.date(),
                weeks = this.weeks(),
                index;

            if (preference && preference.days === days) {
                return preference.index;
            }

            index = selected ? weeks.findIndex(function (week) {
                return week.options.some(function (option) {
                    return option.date === selected;
                });
            }) : -1;

            return Math.max(0, index);
        },

        getCurrentWeek: function () {
            return this.weeks()[this.weekIndex()];
        },

        showWeek: function (index) {
            if (!Number.isInteger(index) || index < 0 || index >= this.weeks().length) {
                return;
            }

            if (index !== this.weekIndex()) {
                this.focusedDay(null);
            }

            this.weekRequest({days: delivery.days(), index: index});
        },

        earlierWeek: function () {
            this.showWeek(this.weekIndex() - 1);
        },

        laterWeek: function () {
            this.showWeek(this.weekIndex() + 1);
        },

        getFirstAvailableDate: function () {
            var week = this.currentWeek(),
                day = week && week.options.find(function (option) {
                    return option.available;
                });

            return day ? day.date : '';
        },

        getTabStopDate: function () {
            var week = this.currentWeek(),
                focused = this.focusedDay(),
                selected = delivery.date(),
                stop;

            if (!week) {
                return '';
            }

            stop = week.options.find(function (option) {
                return option.day === focused;
            }) || week.options.find(function (option) {
                return option.date === selected;
            });

            return stop ? stop.date : this.firstAvailableDate() || week.options[0].date;
        },

        rememberDateFocus: function (option) {
            this.focusedDay(option.day);

            return true;
        },

        moveDateFocus: function (option, event) {
            var week = this.currentWeek(),
                rail = event.currentTarget.parentElement,
                index,
                direction,
                next,
                target;

            if (!week || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
                return true;
            }

            switch (event.key) {
                case 'Home':
                    next = 0;
                    break;
                case 'End':
                    next = week.options.length - 1;
                    break;
                case 'ArrowLeft':
                case 'ArrowRight':
                    index = week.options.findIndex(function (candidate) {
                        return candidate.day === option.day;
                    });
                    direction = rail.ownerDocument.defaultView.getComputedStyle(rail).direction === 'rtl' ? -1 : 1;
                    next = index + (event.key === 'ArrowRight' ? direction : -direction);
                    break;
                default:
                    return true;
            }

            target = rail.querySelectorAll('button')[next];

            if (target) {
                target.focus();
            }

            return false;
        },

        canChooseDate: function (day) {
            return delivery.visible() && delivery.state() === 'ready' &&
                delivery.days().indexOf(day) !== -1 && delivery.availableDay(day);
        },

        chooseDate: function (option) {
            if (this.canChooseDate(option.day)) {
                this.focusedDay(option.day);
                delivery.date(option.date);
            }
        },

        chooseEarliest: function () {
            var day = delivery.earliestDay(),
                week;

            if (!this.canChooseDate(day)) {
                return;
            }

            week = this.weeks().find(function (candidate) {
                return candidate.options.some(function (option) {
                    return option.day === day;
                });
            });
            this.showWeek(week.index);
            this.focusedDay(day);
            delivery.date(day.date);
            delivery.slot(day.slots[0].id);
        },

        clearDate: function () {
            var target;

            if (!delivery.visible() || delivery.state() !== 'ready' || delivery.required() || !delivery.date()) {
                return;
            }

            this.showWeek(this.weekIndex());
            delivery.date('');
            delivery.note('');
            target = document.getElementById('kramkit-delivery-date');

            if (target) {
                target.focus();
            }
        },

        getWindowOptions: function () {
            var day = delivery.selectedDay();

            return day ? day.slots.filter(function (item) {
                return item.id !== '';
            }).map(function (item) {
                return {id: item.id, label: format.window(item.id), day: day};
            }) : [];
        },

        chooseWindow: function (option) {
            if (this.canChooseDate(option.day) && delivery.selectedDay() === option.day &&
                option.day.slots.some(function (slot) {
                    return slot.id === option.id;
                })) {
                delivery.slot(option.id);
            }
        },

        refreshAvailability: function () {
            if (delivery.state() !== 'loading') {
                delivery.refresh();
            }
        },

        getStatusText: function () {
            if (delivery.state() === 'loading') {
                return $t('Checking delivery dates…');
            }

            if (delivery.state() === 'error') {
                return delivery.availabilityError();
            }

            if (delivery.state() !== 'ready') {
                return '';
            }

            if (!delivery.earliestDay()) {
                if (delivery.days().some(function (day) { return day.reason === 'incompatible'; })) {
                    return $t('There is no common delivery time for this order. Try another shipping method or contact the store.');
                }
                return $t('No delivery dates are currently available for this shipping method.');
            }

            return delivery.selectionChanged() ? $t('Your previous delivery choice is no longer available.') : '';
        },

        getEarliestText: function () {
            var earliest = delivery.earliestDay();

            if (!earliest) {
                return '';
            }

            return earliest.slots[0].id ?
                format.phrase($t('%1, %2'), format.date(earliest.date), format.window(earliest.slots[0].id)) :
                format.date(earliest.date);
        },

        getSelectionText: function () {
            var day = delivery.selectedDay(),
                slot = delivery.slot();

            if (delivery.state() !== 'ready' || !day) {
                return '';
            }

            return slot ?
                format.phrase($t('You selected %1, %2'), format.date(day.date), format.window(slot)) :
                format.phrase($t('You selected %1'), format.date(day.date));
        },

        getWindowHeading: function () {
            var day = delivery.selectedDay();

            return day ? format.phrase($t('Delivery window for %1'), format.date(day.date)) : '';
        },

        getTimezoneText: function () {
            return delivery.timezone() ?
                format.phrase($t('Delivery times use the %1 time zone.'), delivery.timezone()) :
                '';
        },

        earliestAttributes: function () {
            return this.validationAttributes('date', !this.firstAvailableDate());
        },

        dateAttributes: function (option) {
            return Object.assign(this.validationAttributes('date', this.firstAvailableDate() === option.date), {
                'aria-disabled': option.available ? null : 'true',
                'aria-label': option.label,
                'aria-pressed': delivery.date() === option.date ? 'true' : 'false',
                tabindex: this.tabStopDate() === option.date ? 0 : -1
            });
        },

        windowAttributes: function (option) {
            var first = this.windowOptions()[0];

            return Object.assign(this.validationAttributes('slot', first && first.id === option.id), {
                'aria-pressed': delivery.slot() === option.id ? 'true' : 'false'
            });
        },

        validationAttributes: function (field, focusTarget) {
            var invalid = focusTarget && delivery.invalidField() === field,
                descriptions = [];

            if (field === 'note') {
                descriptions.push('kramkit-delivery-note-limit');
            } else if (field === 'slot' && delivery.timezone()) {
                descriptions.push('kramkit-delivery-timezone');
            }

            if (invalid) {
                descriptions.push('kramkit-delivery-error');
            }

            return {
                id: focusTarget ? 'kramkit-delivery-' + field : null,
                'aria-invalid': invalid ? 'true' : null,
                'aria-describedby': descriptions.join(' ') || null
            };
        }
    });
});
