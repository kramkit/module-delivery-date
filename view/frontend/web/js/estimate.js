(function () {
    'use strict';

    // Magento and themes can move deferred scripts to the end of the document.
    const current = document.querySelector('[data-kk-delivery-estimate]');
    if (!current || current.dataset.estimateActive) {
        return;
    }

    function formKey() {
        if (typeof window.hyva?.getFormKey === 'function') {
            return window.hyva.getFormKey();
        }

        const cookie = document.cookie.match(/(?:^|;\s*)form_key=([a-zA-Z0-9]+)(?=;|$)/);

        return cookie?.[1] || window.FORM_KEY || document.querySelector('input[name="form_key"]')?.value;
    }

    function initialize(root) {
        if (root.dataset.estimateActive) {
            return;
        }

        const form = root.querySelector('form');
        const status = root.querySelector('[data-estimate-status]');
        const date = root.querySelector('[data-estimate-date]');
        const time = date.querySelector('time');
        const note = root.querySelector('[data-estimate-note]');
        const button = form.querySelector('button[type="submit"]');
        let pending;

        function reset() {
            date.hidden = true;
            note.hidden = true;
            status.textContent = '';
        }

        function setBusy(busy) {
            button.disabled = busy;
            if (busy) {
                form.setAttribute('aria-busy', 'true');
            } else {
                form.removeAttribute('aria-busy');
            }
        }

        function invalidate() {
            if (pending) {
                pending.abort();
                pending = undefined;
                setBusy(false);
            }
            reset();
        }

        form.addEventListener('input', invalidate);
        form.addEventListener('change', invalidate);
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (pending) {
                return;
            }

            reset();
            const key = formKey();
            if (!key) {
                status.textContent = root.dataset.reload;
                return;
            }

            const parameters = new URLSearchParams(new FormData(form));
            parameters.set('form_key', key);
            const request = new AbortController();
            pending = request;
            setBusy(true);
            status.textContent = root.dataset.checking;

            try {
                const response = await window.fetch(form.action, {
                    credentials: 'same-origin',
                    method: 'POST',
                    body: parameters,
                    signal: request.signal
                });
                const estimate = await response.json();
                if (pending !== request || !root.isConnected) {
                    return;
                }

                status.textContent = '';
                if (!response.ok) {
                    status.textContent = estimate.message || root.dataset.error;
                } else if (!estimate.enabled) {
                    status.textContent = root.dataset.unavailable;
                } else {
                    note.hidden = !estimate.destinationIncomplete;
                    if (estimate.date) {
                        time.dateTime = estimate.date;
                        time.textContent = estimate.label;
                        date.hidden = false;
                    } else {
                        status.textContent = root.dataset.noDates;
                    }
                }
            } catch (error) {
                if (pending === request && root.isConnected) {
                    status.textContent = root.dataset.error;
                }
            } finally {
                if (pending === request) {
                    pending = undefined;
                    setBusy(false);
                }
            }
        });

        root.dataset.estimateActive = '1';
        root.hidden = false;
    }

    initialize(current);

    const cartWidget = '[data-kk-delivery-estimate="cart"]';
    if (window.hyva && current.matches(cartWidget)) {
        let cartEstimate = current;

        // Hyvä dispatches this event after replacing the cart content.
        window.addEventListener('reload-customer-section-data', function () {
            if (cartEstimate.isConnected) {
                return;
            }

            const replacement = document.getElementById('maincontent')?.querySelector(cartWidget);
            if (replacement) {
                initialize(replacement);
                cartEstimate = replacement;
            }
        });
    }
}());
