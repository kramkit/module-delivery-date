define([], function () {
    'use strict';

    return function (config, element) {
        const orders = Array.from(element.querySelectorAll('input[name="orders[]"]'));
        const selection = element.querySelector('[data-role="selection-all"]');
        const selectAll = selection.querySelector('input');
        const count = element.querySelector('[data-role="selection-count"]');
        const preview = element.querySelector('[data-role="preview-plan"]');
        const from = element.querySelector('input[name="from"]');
        const through = element.querySelector('input[name="through"]');
        const limit = Math.min(Number(count.dataset.limit), orders.length);

        function updateSelection() {
            const selected = orders.filter((order) => order.checked).length;

            orders.forEach((order) => {
                order.disabled = !order.checked && selected >= limit;
            });
            selectAll.checked = selected >= limit;
            selectAll.indeterminate = selected > 0 && selected < limit;
            preview.disabled = selected === 0 || selected > limit;
            count.textContent = count.dataset.summary.replace('%1', selected).replace('%2', limit);
        }

        function updateDates() {
            through.min = from.value || from.min;
        }

        selectAll.addEventListener('change', () => {
            if (selectAll.checked) {
                const selected = orders.filter((order) => order.checked).length;
                orders.filter((order) => !order.checked).slice(0, limit - selected).forEach((order) => {
                    order.checked = true;
                });
            } else {
                orders.forEach((order) => {
                    order.checked = false;
                });
            }
            updateSelection();
        });
        orders.forEach((order) => order.addEventListener('change', updateSelection));
        from.addEventListener('change', updateDates);
        updateDates();
        updateSelection();
        count.hidden = false;
        selection.hidden = false;
        element.querySelector('[data-role="selection-heading"]').hidden = true;
    };
});
