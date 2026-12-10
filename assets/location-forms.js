/* Prevent accidental double submission; server-side locks remain authoritative. */
(function () {
    'use strict';
    document.querySelectorAll('form[data-location-submit]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') { event.preventDefault(); return; }
            form.dataset.submitting = '1';
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.disabled = true;
            });
        });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-location-submit][data-submitting="1"]').forEach(function (form) {
            delete form.dataset.submitting;
            form.querySelectorAll('button[type="submit"]').forEach(function (button) { button.disabled = false; });
        });
    });
})();
