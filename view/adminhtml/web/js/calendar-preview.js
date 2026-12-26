define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var prefix = 'kramkit_deliverydate_general_',
        operationsPrefix = 'kramkit_deliverydate_operations_',
        fleetId = operationsPrefix + 'fleet',
        operationFields = ['load_limits', 'handling_times', 'routes', 'products', 'item_schedules', 'group_schedules'],
        fields = {
            enabled: $t('Enabled'),
            methods: $t('Shipping Methods'),
            weekday_limits: $t('Weekday stop limits'),
            routes: $t('Delivery Routes'),
            products: $t('Product Preparation'),
            group_schedules: $t('Customer group schedules'),
            item_schedules: $t('Item schedules'),
            weekdays: $t('Delivery Weekdays'),
            blackouts: $t('Blackout Dates'),
            special_dates: $t('Special Dates'),
            slots: $t('Delivery Windows'),
            lead_days: $t('Lead Time'),
            horizon: $t('Booking Horizon'),
            cutoff: $t('Daily Cutoff'),
            day_limit: $t('Daily Capacity'),
            load_limits: $t('Vehicle and service limits'),
            handling_times: $t('Handling minutes')
        },
        reasons = {
            available: $t('Available'),
            incompatible: $t('No common delivery time'),
            route: $t('No service for this order on this weekday'),
            closed: $t('Closed for deliveries'),
            blackout: $t('Blackout closure'),
            lead: $t('Before the earliest date allowed by lead time'),
            cutoff: $t('Same-day booking cutoff reached'),
            day_full: $t('Daily capacity reached'),
            windows_full: $t('All remaining delivery windows are full'),
            elapsed: $t('Today’s delivery windows have started'),
            no_slots: $t('No delivery windows on this date'),
            mass: $t('Vehicle weight capacity reached'),
            handling: $t('Handling time capacity reached'),
            capacity_review: $t('Existing bookings need load measurements')
        };

    function collectFields(document) {
        var draft = {};

        Object.keys(fields).forEach(function (field) {
            var id = (operationFields.indexOf(field) === -1 ? prefix : operationsPrefix) + field,
                input = document.getElementById(id),
                inherited = document.getElementById(id + '_inherit');

            if (inherited && inherited.checked && !inherited.disabled) {
                draft[field] = {inherit: '1'};
            } else if (input && !input.disabled && !input.readOnly) {
                draft[field] = {
                    value: input.multiple ? Array.from(input.selectedOptions, function (option) {
                        return option.value;
                    }).join(',') : input.value
                };
            }
        });

        return draft;
    }

    function formatCapacity(remaining) {
        return remaining === null ? $t('Unlimited') : String(remaining);
    }

    function weightUnit(unit) {
        return unit === 'lb' ? $t('lb') : $t('kg');
    }

    return function (config, root) {
        var document = root.ownerDocument,
            form = root.closest('form'),
            store = root.querySelector('[data-role="store"]'),
            fleet = document.getElementById(fleetId),
            initialFleet = fleet ? fleet.value : '',
            fleetDraft = root.querySelector('[data-role="fleet-draft"]'),
            servicePanel = root.querySelector('[data-role="service-panel"]'),
            service = root.querySelector('[data-role="service"]'),
            serviceDetails = root.querySelector('[data-role="service-details"]'),
            serviceSummary = root.querySelector('[data-role="service-summary"]'),
            serviceFields = ['group', 'method', 'country', 'postcode', 'skus'],
            sample = root.querySelector('[data-role="sample"]'),
            sampleWeight = root.querySelector('[data-role="sample-weight"]'),
            sampleMinutes = root.querySelector('[data-role="sample-minutes"]'),
            weightLabel = root.querySelector('[data-role="sample-weight-label"]'),
            effectiveMinutes = root.querySelector('[data-role="effective-minutes"]'),
            status = root.querySelector('[data-role="status"]'),
            results = root.querySelector('[data-role="results"]'),
            summary = root.querySelector('[data-role="summary"]'),
            owner = root.querySelector('[data-role="owner"]'),
            overrides = root.querySelector('[data-role="overrides"]'),
            dates = root.querySelector('[data-role="dates"]'),
            impact = root.querySelector('[data-role="impact"]'),
            impactSummary = root.querySelector('[data-role="impact-summary"]'),
            impactDates = root.querySelector('[data-role="impact-dates"]'),
            loadWarnings = root.querySelector('[data-role="load-warnings"]'),
            loadWarningList = root.querySelector('[data-role="load-warning-list"]'),
            refreshButton = root.querySelector('[data-role="refresh"]'),
            active = false,
            revision = 0,
            queuedSignature = null,
            pendingSignature = null,
            successfulSignature = null,
            successfulResponse,
            timer,
            pending;

        if (!form || !store) {
            return;
        }

        function addCell(row, name, text) {
            var cell = document.createElement(name);

            cell.textContent = text;
            row.appendChild(cell);

            return cell;
        }

        function renderDays(days) {
            dates.replaceChildren();
            days.forEach(function (day) {
                var row = document.createElement('tr'),
                    date = addCell(row, 'th', ''),
                    time = document.createElement('time'),
                    label = addCell(row, 'td', ''),
                    badge = document.createElement('span'),
                    windows = day.windows.map(function (window) {
                        if (!window.id) {
                            return $t('Date only');
                        }

                        if (!window.holds) {
                            return $t('%1 (%2)').replace('%1', window.id).replace('%2', formatCapacity(window.remaining));
                        }

                        return (window.holds === 1 ? $t('%1 (%2 · 1 temporary hold)') :
                            $t('%1 (%2 · %3 temporary holds)')).replace('%1', window.id)
                            .replace('%2', formatCapacity(window.remaining)).replace('%3', String(window.holds));
                    }).join(', ');

                date.scope = 'row';
                time.dateTime = day.date;
                time.textContent = day.date;
                date.appendChild(time);

                badge.className = 'kk-delivery-preview__badge' +
                    (day.reason === 'available' ? ' kk-delivery-preview__badge--available' : '');
                badge.textContent = reasons[day.reason] || day.reason;
                label.appendChild(badge);
                if (day.special_date) {
                    var specialDate = document.createElement('span');

                    specialDate.className = 'kk-delivery-preview__special-date';
                    specialDate.textContent = $t('Special delivery date');
                    label.appendChild(specialDate);
                }

                addCell(row, 'td', String(day.booked));
                addCell(row, 'td', String(day.holds || 0));
                addCell(row, 'td', formatCapacity(day.remaining));
                addCell(row, 'td', windows || '—');
                dates.appendChild(row);
            });
        }

        function renderImpact(affected, hasLoadWarnings) {
            impactDates.replaceChildren();
            impact.hidden = affected !== null && affected.length === 0 && hasLoadWarnings;

            if (affected === null) {
                impactSummary.textContent = $t('The saved schedule has errors. Booking change counts are unavailable.');
                return;
            }
            if (affected.length === 0) {
                impactSummary.textContent = $t('No existing bookings affected by closures, changed windows, or lower limits in the next 90 days.');
                return;
            }

            impactSummary.textContent = $t('Review the affected bookings before saving. Capacity counts can overlap with other changes.');
            affected.forEach(function (day) {
                var item = document.createElement('li'),
                    details = [];

                if (day.closed) {
                    details.push($t('Closure (%1 booked)').replace('%1', String(day.closed)));
                }
                if (day.changed_windows) {
                    details.push($t('Changed windows (%1 booked)').replace('%1', String(day.changed_windows)));
                }
                if (day.daily_excess) {
                    details.push($t('Daily limit (%1 additional over capacity)').replace('%1', String(day.daily_excess)));
                }
                if (day.window_excess) {
                    details.push($t('Window limits (%1 additional over capacity)').replace('%1', String(day.window_excess)));
                }

                item.textContent = $t('%1 · %2').replace('%1', day.date).replace('%2', details.join(' · '));
                impactDates.appendChild(item);
            });
        }

        function sampleValues() {
            var values = {weight: sampleWeight.value, minutes: sampleMinutes.value};

            if (service.checked) {
                values.service = '1';
                serviceFields.forEach(function (name) {
                    values[name] = root.querySelector('[data-role="service-' + name + '"]').value;
                });
            }

            return values;
        }

        function explainService(plan) {
            var names = [$t('Mon'), $t('Tue'), $t('Wed'), $t('Thu'), $t('Fri'), $t('Sat'), $t('Sun')],
                details;

            serviceSummary.hidden = !plan;
            serviceSummary.textContent = '';
            if (!plan) {
                return;
            }
            if (plan.conflict) {
                serviceSummary.textContent = $t('The route, customer group and items have no weekday or window start in common. Review the matching rules or remove a sample item.');
                return;
            }
            details = [plan.lead === 1 ? $t('Minimum lead of one working day') :
                $t('Minimum lead of %1 working days').replace('%1', plan.lead)];
            if (plan.cutoff) {
                details.push($t('Cutoff at %1').replace('%1', plan.cutoff));
            }
            if (plan.weekdays.length) {
                details.push($t('Eligible weekdays %1').replace('%1', plan.weekdays.map(function (n) {
                    return names[n - 1];
                }).join(', ')));
            }
            if (plan.starts.length) {
                details.push($t('Window starts %1').replace('%1', plan.starts.join(', ')));
            }
            if (plan.destination_incomplete) {
                details.push($t('More destination details may change the result.'));
            }
            serviceSummary.textContent = details.join(' · ');
        }

        function renderSample(response) {
            var unit = response.load_unit;

            sample.hidden = unit !== 'lb' && unit !== 'kg';
            effectiveMinutes.textContent = '';
            if (!sample.hidden) {
                weightLabel.textContent = $t('Total sample weight (%1)').replace('%1', weightUnit(unit));
                effectiveMinutes.textContent = $t('The sample uses %1 handling minutes.')
                    .replace('%1', String(response.sample_minutes));
            }
        }

        function renderLoadWarnings(warnings, unit) {
            loadWarnings.hidden = warnings.length === 0;
            loadWarningList.replaceChildren();
            warnings.forEach(function (warning) {
                var item = document.createElement('li'),
                    location = warning.slot || $t('Whole day'),
                    details;

                if (warning.dimension === 'missing') {
                    details = $t('Bookings without load measurements (%1)').replace('%1', warning.used);
                } else if (warning.dimension === 'mass') {
                    details = $t('Booked weight (%1) is %2 against a limit of %3').replace('%1', weightUnit(unit))
                        .replace('%2', warning.used).replace('%3', warning.limit);
                } else {
                    details = $t('Booked handling time is %1 minutes against a limit of %2')
                        .replace('%1', warning.used).replace('%2', warning.limit);
                }

                item.textContent = $t('%1 · %2 · %3').replace('%1', warning.date)
                    .replace('%2', location).replace('%3', details);
                loadWarningList.appendChild(item);
            });
        }

        function render(response) {
            var first = response.days.find(function (day) { return day.reason === 'available'; }),
                brief = first ? $t('First available date: %1.').replace('%1', first.date) :
                    $t('No bookable dates in the current horizon.'),
                warnings = Array.isArray(response.load_warnings) ? response.load_warnings : [];

            summary.textContent = (response.enabled ? '' : $t('Scheduling is disabled for this store view.') + ' ') +
                brief + ' ' + $t('Store clock: %1 (%2).')
                    .replace('%1', response.now).replace('%2', response.timezone);
            owner.hidden = response.owner === null;
            if (response.owner !== null) {
                owner.textContent = (response.owner_edits_apply ?
                    $t('This store view uses the base calendar from %1.') :
                    $t('This store view uses the saved base calendar from %1. Edit that store view to change the fleet schedule.'))
                    .replace('%1', response.owner);
            }
            overrides.hidden = response.overrides.length === 0;
            overrides.textContent = $t('Narrower scope overrides retained: %1.')
                .replace('%1', response.overrides.map(function (field) { return fields[field] || field; }).join(', '));

            explainService(response.service);
            renderSample(response);
            renderImpact(response.impact, warnings.length > 0);
            renderLoadWarnings(warnings, response.load_unit);
            renderDays(response.days);
            results.hidden = false;
            status.classList.remove('kk-delivery-preview__status--error');
            status.textContent = brief;
            status.classList.add('kk-delivery-preview__status--sr-only');
        }

        function showError(message) {
            results.hidden = true;
            effectiveMinutes.textContent = '';
            status.classList.add('kk-delivery-preview__status--error');
            status.textContent = message;
        }

        function isVisible() {
            return root.getClientRects().length > 0;
        }

        function pause() {
            results.hidden = true;
            status.classList.remove('kk-delivery-preview__status--sr-only', 'kk-delivery-preview__status--error');
            status.textContent = $t('Select Refresh preview to check the latest schedule.');
        }

        function cancelWork() {
            var request = pending;

            window.clearTimeout(timer);
            timer = null;
            queuedSignature = null;
            pending = null;
            pendingSignature = null;
            revision += 1;
            if (request) {
                request.abort();
            }
            results.removeAttribute('aria-busy');
        }

        function refresh(data, signature, requestRevision) {
            timer = null;
            queuedSignature = null;
            if (!isVisible()) {
                results.removeAttribute('aria-busy');
                pause();
                return;
            }

            status.classList.remove('kk-delivery-preview__status--sr-only', 'kk-delivery-preview__status--error');
            status.textContent = $t('Updating schedule preview…');
            results.setAttribute('aria-busy', 'true');
            pendingSignature = signature;
            pending = $.ajax({
                url: root.dataset.previewUrl,
                type: 'POST',
                dataType: 'json',
                // Override Admin's ajaxSetup error callback for this inline validator only.
                error: function (request, reason) {
                    if (requestRevision === revision && reason !== 'abort') {
                        showError(request.responseJSON && request.responseJSON.message ||
                            $t('The schedule preview could not load. Refresh the preview or reload this page.'));
                    }
                },
                data: data
            }).done(function (response) {
                if (requestRevision !== revision) {
                    return;
                }
                if (!isVisible()) {
                    pause();
                    return;
                }
                if (response && Array.isArray(response.days)) {
                    successfulSignature = signature;
                    successfulResponse = response;
                    render(response);
                    return;
                }

                showError(response && response.message || $t('Reload this page and try the schedule preview again.'));
            }).always(function () {
                if (requestRevision === revision) {
                    results.removeAttribute('aria-busy');
                    pending = null;
                    pendingSignature = null;
                }
            });
        }

        function queue(delay, force) {
            var key, data, signature, requestRevision;

            if (!active) {
                return;
            }
            if (!isVisible()) {
                cancelWork();
                pause();
                return;
            }
            key = form.elements.namedItem('form_key');
            data = {
                form_key: key ? key.value : window.FORM_KEY,
                preview_store: store.value,
                fields: collectFields(document),
                sample: sampleValues()
            };
            signature = JSON.stringify(data);
            if (signature === pendingSignature || (!force && signature === queuedSignature)) {
                return;
            }
            cancelWork();
            if (!force && signature === successfulSignature) {
                render(successfulResponse);
                return;
            }
            requestRevision = revision;
            queuedSignature = signature;
            timer = window.setTimeout(function () { refresh(data, signature, requestRevision); }, delay);
        }

        function changed(event) {
            var id = event.target.id || '';

            if (event.target === service) {
                serviceDetails.hidden = !service.checked;
                queue(0);
            } else if (fleet && id === fleetId) {
                fleetDraft.hidden = fleet.value === initialFleet;
            } else if (event.target === sampleWeight || event.target === sampleMinutes ||
                serviceFields.some(function (name) {
                    return event.target === root.querySelector('[data-role="service-' + name + '"]');
                }) || Object.keys(fields).some(function (field) {
                    var fieldId = (operationFields.indexOf(field) === -1 ? prefix : operationsPrefix) + field;

                    return id === fieldId || id === fieldId + '_inherit';
                })) {
                queue(400);
            }
        }

        function onEnter(event) {
            if (event.key === 'Enter' && !event.isComposing && event.target.tagName !== 'TEXTAREA' &&
                event.target.tagName !== 'SELECT') {
                event.preventDefault();
                event.stopPropagation();
                queue(0, true);
            }
        }
        sample.addEventListener('keydown', onEnter);
        servicePanel.addEventListener('keydown', onEnter);
        serviceDetails.hidden = !service.checked;
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        store.addEventListener('change', function () { queue(0); });
        refreshButton.addEventListener('click', function () {
            if (!isVisible()) {
                return;
            }
            active = true;
            refreshButton.textContent = $t('Refresh preview');
            servicePanel.hidden = false;
            queue(0, true);
        });
        root.querySelector('[data-role="toolbar"]').hidden = false;
    };
});
