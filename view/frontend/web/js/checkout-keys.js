(() => {
    'use strict';

    // A closed select can trigger the first submit button (Edit) in a multi-action review form.
    document.getElementById('checkout')?.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229 ||
            !event.target.matches('select[name="kramkit_delivery[choice]"]')) {
            return;
        }
        if (window.CSS?.supports('selector(:open)') && event.target.matches(':open')) {
            return;
        }
        event.preventDefault();
    });
})();
