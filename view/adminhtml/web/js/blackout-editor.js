define(['KramKit_DeliveryDate/js/schedule-format', 'mage/translate'], function (format, $t) {
    'use strict';

    return function (config, root) {
        var document = root.ownerDocument,
            source = root.querySelector('textarea'),
            visual = root.querySelector('[data-role="visual"]'),
            list = root.querySelector('[data-role="closures"]'),
            preset = root.querySelector('[data-role="preset"]'),
            year = root.querySelector('[data-role="year"]'),
            datedFields = root.querySelector('[data-role="dated-fields"]'),
            start = root.querySelector('[data-role="start"]'),
            end = root.querySelector('[data-role="end"]'),
            annualFields = root.querySelector('[data-role="annual-fields"]'),
            annualStart = root.querySelector('[data-role="annual-start"]'),
            annualEnd = root.querySelector('[data-role="annual-end"]'),
            add = root.querySelector('[data-role="add"]'),
            status = root.querySelector('[data-role="status"]'),
            closures = [],
            writing = false;

        function message(text) {
            status.hidden = !text;
            status.textContent = text;
        }

        function refreshState() {
            var locked = source.disabled || source.readOnly;

            visual.disabled = locked || closures === null;
            if (locked) {
                message($t('This field is managed by scope inheritance or deployment configuration.'));
            } else if (closures === null) {
                message($t('Use YYYY-MM-DD or annual MM-DD dates. Join range endpoints with two periods.'));
            } else {
                message('');
            }
        }

        function saveClosures() {
            writing = true;
            source.value = closures.map(format.closureText).join('\n');
            source.dispatchEvent(new Event('change', {bubbles: true}));
            writing = false;
        }

        function renderClosures() {
            list.replaceChildren();
            (closures || []).forEach(function (closure, index) {
                var item = document.createElement('li'),
                    dates = document.createElement('span'),
                    remove = document.createElement('button'),
                    text = closure.start === closure.end ? closure.start :
                        $t('%1 through %2').replace('%1', closure.start).replace('%2', closure.end);

                if (format.validMonthDay(closure.start)) {
                    text = $t('%1 every year').replace('%1', text);
                }
                dates.textContent = text;
                remove.type = 'button';
                remove.className = 'action-default';
                remove.textContent = $t('Remove');
                remove.setAttribute('aria-label', $t('Remove closure %1').replace('%1', text));
                remove.addEventListener('click', function () {
                    closures.splice(index, 1);
                    saveClosures();
                    renderClosures();
                    (list.querySelectorAll('button')[Math.min(index, closures.length - 1)] || add).focus();
                    message($t('Closure removed from the draft.'));
                });
                item.append(dates, remove);
                list.appendChild(item);
            });
            list.hidden = !list.children.length;
        }

        function loadText() {
            if (writing) {
                return;
            }

            closures = format.readBlackouts(source.value);
            if (closures === null) {
                source.closest('details').open = true;
            }
            renderClosures();
            refreshState();
        }

        function updatePreset() {
            var annual = preset.value === 'annual-date' || preset.value === 'annual-range',
                custom = annual || preset.value === 'date' || preset.value === 'range',
                dates = custom ? null : format.presetDates(preset.value, year.value);

            year.parentElement.hidden = custom;
            datedFields.hidden = annual;
            annualFields.hidden = !annual;
            annualEnd.parentElement.hidden = preset.value !== 'annual-range';
            end.parentElement.hidden = preset.value === 'date' || preset.value === 'new-year' ||
                preset.value === 'christmas';
            if (!custom) {
                start.value = dates ? dates.start : '';
                end.value = dates ? dates.end : '';
            }
            message('');
        }

        function choosePreset() {
            var now = new Date(),
                today = String(now.getFullYear()) + '-' + String(now.getMonth() + 1).padStart(2, '0') +
                    '-' + String(now.getDate()).padStart(2, '0'),
                dates = format.presetDates(preset.value, now.getFullYear());

            if (dates) {
                year.value = now.getFullYear() + (dates.end < today ? 1 : 0);
            }
            updatePreset();
        }

        function coversClosure(closure, first, last) {
            if (closure.start.length !== first.length) {
                return false;
            }
            if (closure.start <= closure.end) {
                return first <= last && closure.start <= first && closure.end >= last;
            }

            return first <= last ? first >= closure.start || last <= closure.end :
                first >= closure.start && last <= closure.end;
        }

        preset.addEventListener('change', choosePreset);
        year.addEventListener('input', updatePreset);
        add.addEventListener('click', function () {
            var annual = !annualFields.hidden,
                firstInput = annual ? annualStart : start,
                lastInput = annual ? annualEnd : end,
                first = firstInput.value.trim(),
                last = lastInput.parentElement.hidden ? first : lastInput.value.trim(),
                valid = annual ? format.validMonthDay : format.validDate;

            if (!valid(first) || !valid(last) || (!annual && last < first)) {
                message(annual ? $t('Enter a valid month and day in MM-DD format.') :
                    $t('Enter a valid closure date or an inclusive range in chronological order.'));
                (!valid(first) ? firstInput : lastInput).focus();
                return;
            }
            if (closures.some(function (closure) { return coversClosure(closure, first, last); })) {
                message($t('Those dates are already covered by a closure.'));
                firstInput.focus();
                return;
            }

            closures.push({start: first, end: last});
            saveClosures();
            renderClosures();
            message($t('Closure added to the draft.'));
        });
        source.addEventListener('input', loadText);
        source.addEventListener('change', loadText);
        new MutationObserver(refreshState).observe(source, {
            attributes: true,
            attributeFilter: ['disabled', 'readonly']
        });

        source.closest('details').open = false;
        updatePreset();
        loadText();
        visual.hidden = false;
    };
});
