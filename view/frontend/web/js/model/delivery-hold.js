define(['ko'], function (ko) {
    'use strict';

    var config = (window.checkoutConfig || {}).kramkitDeliveryDate || {},
        enabled = !!config.enabled && config.holdMinutes > 0,
        remaining = ko.observable(null),
        deadline = 0,
        timeout = null,
        revision = 0;

    function stopTimer() {
        if (timeout !== null) {
            window.clearTimeout(timeout);
            timeout = null;
        }
    }

    function clear() {
        revision++;
        stopTimer();
        deadline = 0;
        remaining(null);
    }

    function update() {
        var milliseconds = deadline - Date.now(),
            seconds = Math.max(0, Math.ceil(milliseconds / 1000));

        stopTimer();
        remaining(seconds);

        if (seconds > 0) {
            timeout = window.setTimeout(update, milliseconds - (seconds - 1) * 1000);
        }
    }

    function start(seconds, elapsed) {
        if (!Number.isSafeInteger(seconds) || seconds <= 0) {
            return;
        }

        deadline = Date.now() + seconds * 1000 - elapsed;
        update();
    }

    function timeSinceCheckoutResponse() {
        var performance = window.performance,
            navigation = performance && performance.getEntriesByType && performance.getEntriesByType('navigation')[0];

        return navigation && navigation.responseStart > 0 ?
            Math.max(0, performance.now() - navigation.responseStart) :
            0;
    }

    function updateIfRunning() {
        if (remaining() > 0) {
            update();
        }
    }

    if (enabled) {
        start(config.holdSeconds, timeSinceCheckoutResponse());
        document.addEventListener('visibilitychange', updateIfRunning);
        window.addEventListener('pageshow', updateIfRunning);
    }

    return {
        enabled: enabled,
        remaining: remaining,
        clear: clear,
        observeShippingSave: function (request) {
            var currentRevision;

            clear();
            currentRevision = revision;
            request.done(function (response) {
                var attributes = response && response.extension_attributes;

                if (currentRevision === revision && attributes) {
                    start(attributes.kramkit_delivery_hold_seconds, 0);
                }
            });

            return request;
        }
    };
});
