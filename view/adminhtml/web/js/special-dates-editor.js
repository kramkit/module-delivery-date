define(['KramKit_DeliveryDate/js/schedule-format', 'mage/translate'], function (format, $t) {
    'use strict';

    function field(element, role) {
        return element.querySelector('[data-role="' + role + '"]');
    }

    return function (config, root) {
        var source = root.querySelector('textarea'),
            details = source.closest('details'),
            visual = field(root, 'visual'),
            dates = field(root, 'dates'),
            dateTemplate = field(root, 'date-template'),
            windowTemplate = field(root, 'window-template'),
            addDate = field(root, 'add-date'),
            status = field(root, 'status'),
            blankWindow = {start: '', end: '', limit: ''},
            writing = false,
            readable = true;

        function message(text) {
            status.hidden = !text;
            status.textContent = text;
        }

        function refreshState() {
            var locked = source.disabled || source.readOnly;

            visual.disabled = locked || !readable;
            if (locked) {
                message($t('This field is managed by scope inheritance or deployment configuration.'));
            } else if (!readable) {
                message($t('Check the special date text to resume editing. Use the date, daily limit, and delivery choices shown below.'));
            } else {
                message('');
            }
        }

        function saveDates() {
            var entries = Array.from(dates.children, function (row) {
                var date = field(row, 'date').value;

                field(row, 'legend').textContent = date ?
                    $t('Special delivery date %1').replace('%1', date) : $t('Special delivery date');

                return {
                    date: date,
                    limit: field(row, 'daily-limit').value,
                    mode: field(row, 'mode').value,
                    windows: Array.from(field(row, 'windows').children, function (window) {
                        return {
                            start: field(window, 'start').value,
                            end: field(window, 'end').value,
                            limit: field(window, 'window-limit').value
                        };
                    })
                };
            });

            writing = true;
            source.value = format.writeSpecialDates(entries);
            source.dispatchEvent(new Event('change', {bubbles: true}));
            writing = false;

            message(format.readSpecialDates(source.value) ? '' :
                $t('Enter distinct dates, order limits from 0 to 100000, and valid, non-overlapping windows.'));
        }

        function appendWindow(row, window) {
            var item = windowTemplate.content.firstElementChild.cloneNode(true),
                start = field(item, 'start');

            start.value = window.start;
            field(item, 'end').value = window.end;
            field(item, 'window-limit').value = window.limit;
            field(item, 'remove-window').addEventListener('click', function () {
                var next = item.nextElementSibling || item.previousElementSibling;

                item.remove();
                saveDates();
                (next ? field(next, 'start') : field(row, 'add-window')).focus();
            });
            field(row, 'windows').appendChild(item);

            return start;
        }

        function appendDate(entry) {
            var row = dateTemplate.content.firstElementChild.cloneNode(true),
                date = field(row, 'date'),
                mode = field(row, 'mode'),
                windows = field(row, 'windows'),
                custom = field(row, 'custom');

            date.value = entry.date;
            field(row, 'legend').textContent = entry.date ?
                $t('Special delivery date %1').replace('%1', entry.date) : $t('Special delivery date');
            field(row, 'daily-limit').value = entry.limit;
            mode.value = entry.mode;
            custom.hidden = entry.mode !== 'custom';
            entry.windows.forEach(function (window) { appendWindow(row, window); });

            mode.addEventListener('change', function () {
                custom.hidden = mode.value !== 'custom';
                if (!custom.hidden && !windows.children.length) {
                    appendWindow(row, blankWindow);
                }
                saveDates();
            });
            row.addEventListener('input', function (event) {
                if (event.target !== mode) {
                    saveDates();
                }
            });
            field(row, 'add-window').addEventListener('click', function () {
                var start = appendWindow(row, blankWindow);

                saveDates();
                start.focus();
            });
            field(row, 'remove-date').addEventListener('click', function () {
                var next = row.nextElementSibling || row.previousElementSibling;

                row.remove();
                saveDates();
                (next ? field(next, 'date') : addDate).focus();
            });
            dates.appendChild(row);

            return date;
        }

        function loadText() {
            if (writing) {
                return;
            }

            var entries = format.readSpecialDates(source.value);

            readable = entries !== null;
            dates.replaceChildren();
            if (readable) {
                entries.forEach(appendDate);
            } else {
                details.open = true;
            }
            refreshState();
        }

        addDate.addEventListener('click', function () {
            var date = appendDate({date: '', limit: '', mode: 'date-only', windows: []});

            saveDates();
            date.focus();
        });
        source.addEventListener('input', loadText);
        source.addEventListener('change', loadText);
        new MutationObserver(refreshState).observe(source, {
            attributes: true,
            attributeFilter: ['disabled', 'readonly']
        });

        details.open = false;
        loadText();
        visual.hidden = false;
    };
});
