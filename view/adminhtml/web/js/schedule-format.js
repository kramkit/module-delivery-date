define([], function () {
    'use strict';

    var time = '(?:[01][0-9]|2[0-3]):[0-5][0-9]',
        windowPattern = new RegExp('^(' + time + ')-(' + time + ')$');

    function trim(value) {
        return value.replace(/^[ \t]+|[ \t]+$/g, '');
    }

    function readWindows(source) {
        var lines = source.split(/\r\n|\r|\n/).map(trim).filter(Boolean),
            windows = [],
            valid = lines.every(function (line) {
                var fields = line.split('|').map(trim),
                    times = fields[0].match(windowPattern),
                    limit = fields[1] || '',
                    days = fields[2] ? fields[2].split(',').map(trim) : [];

                if (!times || fields.length > 3 || !/^\d*$/.test(limit) ||
                    !days.every(function (day) { return /^[1-7]$/.test(day); }) ||
                    new Set(days).size !== days.length) {
                    return false;
                }

                windows.push({start: times[1], end: times[2], limit: limit, days: days});
                return true;
            });

        return valid ? windows : null;
    }

    function writeWindows(windows) {
        return windows.map(function (window) {
            var times = window.start + '-' + window.end;

            if (window.days !== null) {
                return times + '|' + window.limit + '|' + (window.days.join(',') || '0');
            }

            return window.limit === '' ? times : times + '|' + window.limit;
        }).join('\n');
    }

    function validDate(date) {
        var fields = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);

        if (!fields) {
            return false;
        }

        var year = Number(fields[1]),
            month = Number(fields[2]),
            day = Number(fields[3]),
            leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0),
            days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        return year > 0 && month > 0 && month <= 12 && day > 0 && day <= days[month - 1];
    }

    function validMonthDay(monthDay) {
        return validDate('2000-' + monthDay);
    }

    function validSpecialLimit(limit) {
        return /^\d+$/.test(limit) && Number(limit) <= 100000;
    }

    function readSpecialWindows(source) {
        var windows = [],
            entries = source.split(','),
            valid = entries.every(function (entry) {
                var parts = entry.split('@').map(trim),
                    times = parts[0].match(windowPattern);

                if (!times || times[1] >= times[2] || parts.length > 2 ||
                    (parts.length === 2 && !validSpecialLimit(parts[1]))) {
                    return false;
                }

                windows.push({start: times[1], end: times[2], limit: parts[1] || ''});
                return true;
            });

        if (!valid) {
            return null;
        }

        var ordered = windows.slice().sort(function (left, right) { return left.start.localeCompare(right.start); });

        return ordered.some(function (window, index) {
            return index > 0 && window.start < ordered[index - 1].end;
        }) ? null : windows;
    }

    function readSpecialDates(source) {
        var dates = [],
            seen = new Set(),
            valid = source.length <= 65535 && source.split(/\r\n|\r|\n/).map(trim).filter(Boolean)
                .every(function (line) {
                    var parts = line.split('|').map(trim),
                        date = parts[0],
                        limit = parts[1],
                        mode = parts[2];

                    if (parts.length !== 3 || !validDate(date) || seen.has(date) ||
                        (limit !== '' && !validSpecialLimit(limit))) {
                        return false;
                    }

                    var custom = mode !== 'regular' && mode !== 'date-only',
                        windows = custom ? readSpecialWindows(mode) : [];

                    if (windows === null) {
                        return false;
                    }

                    seen.add(date);
                    dates.push({date: date, limit: limit, mode: custom ? 'custom' : mode, windows: windows});
                    return true;
                });

        return valid ? dates : null;
    }

    function writeSpecialDates(dates) {
        return dates.map(function (date) {
            var windows = date.mode === 'custom' ? date.windows.map(function (window) {
                return window.start + '-' + window.end + (window.limit === '' ? '' : '@' + window.limit);
            }).join(',') : date.mode;

            return [date.date, date.limit, windows].join('|');
        }).join('\n');
    }

    function readBlackouts(source) {
        var entries = source.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '')
                .split(/\r\n|\r|\n/).map(trim).filter(Boolean)
                .flatMap(function (line) { return line.split(','); }),
            closures = [],
            valid = entries.every(function (entry) {
                var dates = entry.split('..').map(trim),
                    start = dates[0],
                    end = dates.length === 1 ? start : dates[1],
                    dated = validDate(start) && validDate(end) && start <= end,
                    annual = validMonthDay(start) && validMonthDay(end);

                if (dates.length > 2 || (!dated && !annual)) {
                    return false;
                }

                closures.push({start: start, end: end});
                return true;
            });

        return valid ? closures : null;
    }

    function closureText(closure) {
        return closure.start === closure.end ? closure.start : closure.start + '..' + closure.end;
    }

    function presetDates(preset, year) {
        var calendarYear = String(year).padStart(4, '0');

        if (!/^\d{4}$/.test(calendarYear) || Number(calendarYear) < 1) {
            return null;
        }

        switch (preset) {
            case 'new-year':
                return {start: calendarYear + '-01-01', end: calendarYear + '-01-01'};
            case 'christmas':
                return {start: calendarYear + '-12-25', end: calendarYear + '-12-25'};
            case 'year-end':
                return Number(calendarYear) < 9999 ? {
                    start: calendarYear + '-12-24',
                    end: String(Number(calendarYear) + 1).padStart(4, '0') + '-01-01'
                } : null;
            default:
                return null;
        }
    }

    return {
        readWindows: readWindows,
        writeWindows: writeWindows,
        readSpecialDates: readSpecialDates,
        writeSpecialDates: writeSpecialDates,
        validDate: validDate,
        validMonthDay: validMonthDay,
        readBlackouts: readBlackouts,
        closureText: closureText,
        presetDates: presetDates
    };
});
