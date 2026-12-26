define(['KramKit_DeliveryDate/js/schedule-format', 'mage/translate'], function (format, $t) {
    'use strict';

    return function (config, root) {
        var source = root.querySelector('textarea'),
            visual = root.querySelector('[data-role="visual"]'),
            container = root.querySelector('[data-role="rows"]'),
            template = root.querySelector('[data-role="row-template"]'),
            empty = root.querySelector('[data-role="empty"]'),
            add = root.querySelector('[data-role="add"]'),
            status = root.querySelector('[data-role="status"]'),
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
                message($t('Check the window text to resume editing. Use HH:MM-HH:MM, an optional limit, and optional ISO weekdays.'));
            } else {
                message('');
            }
        }

        function updateRowNumbers() {
            var rows = Array.from(container.children);

            rows.forEach(function (row, index) {
                var number = String(index + 1);

                row.querySelector('[data-role="legend"]').textContent = $t('Window %1').replace('%1', number);
                row.querySelector('[data-role="remove"]').setAttribute(
                    'aria-label',
                    $t('Remove window %1').replace('%1', number)
                );
            });

            empty.hidden = rows.length > 0 || !readable;
        }

        function saveRows() {
            var windows = Array.from(container.children).map(function (row) {
                return {
                    start: row.querySelector('[data-role="start"]').value,
                    end: row.querySelector('[data-role="end"]').value,
                    limit: row.querySelector('[data-role="limit"]').value,
                    days: row.querySelector('[data-role="all-days"]').checked ? null :
                        Array.from(row.querySelectorAll('[data-role="day"]:checked'), function (day) {
                            return day.value;
                        })
                };
            });

            writing = true;
            source.value = format.writeWindows(windows);
            source.dispatchEvent(new Event('change', {bubbles: true}));
            writing = false;
            if (windows.some(function (window) { return !window.start || window.start >= window.end; })) {
                message($t('Each window needs a start time and a later end time.'));
            } else if (windows.some(function (window) { return !/^\d*$/.test(window.limit); })) {
                message($t('Enter a whole number for each order limit, or leave it blank.'));
            } else if (windows.some(function (window) { return window.days !== null && !window.days.length; })) {
                message($t('Choose at least one weekday for each window.'));
            } else {
                message('');
            }
        }

        function appendRow(window) {
            var row = template.content.firstElementChild.cloneNode(true),
                start = row.querySelector('[data-role="start"]'),
                end = row.querySelector('[data-role="end"]'),
                limit = row.querySelector('[data-role="limit"]'),
                all = row.querySelector('[data-role="all-days"]'),
                days = row.querySelector('[data-role="days"]'),
                dayOptions = Array.from(row.querySelectorAll('[data-role="day"]'));

            start.value = window.start;
            end.value = window.end;
            limit.value = window.limit;
            all.checked = window.days.length === 0;
            days.hidden = all.checked;

            dayOptions.forEach(function (day) {
                day.checked = window.days.includes(day.value);
            });

            all.addEventListener('change', function () {
                days.hidden = all.checked;
                if (!all.checked && !dayOptions.some(function (day) { return day.checked; })) {
                    var weekdays = root.ownerDocument.getElementById('kramkit_deliverydate_general_weekdays'),
                        selected = weekdays ? Array.from(weekdays.selectedOptions, function (option) {
                            return option.value;
                        }) : ['1', '2', '3', '4', '5', '6', '7'];

                    dayOptions.forEach(function (day) {
                        day.checked = selected.includes(day.value);
                    });
                }
                saveRows();
            });
            [start, end, limit].concat(dayOptions).forEach(function (input) {
                input.addEventListener('input', saveRows);
            });
            row.querySelector('[data-role="remove"]').addEventListener('click', function () {
                var next = row.nextElementSibling || row.previousElementSibling;

                row.remove();
                updateRowNumbers();
                saveRows();
                (next ? next.querySelector('[data-role="start"]') : add).focus();
            });

            container.appendChild(row);

            return start;
        }

        function loadText() {
            if (writing) {
                return;
            }

            var windows = format.readWindows(source.value);

            readable = windows !== null;
            container.replaceChildren();
            if (readable) {
                windows.forEach(appendRow);
            } else {
                source.closest('details').open = true;
            }
            updateRowNumbers();
            refreshState();
        }

        add.addEventListener('click', function () {
            var start = appendRow({start: '', end: '', limit: '', days: []});

            updateRowNumbers();
            saveRows();
            start.focus();
        });
        source.addEventListener('input', loadText);
        source.addEventListener('change', loadText);
        new MutationObserver(refreshState).observe(source, {
            attributes: true,
            attributeFilter: ['disabled', 'readonly']
        });

        source.closest('details').open = false;
        loadText();
        visual.hidden = false;
    };
});
