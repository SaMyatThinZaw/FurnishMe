(function () {
    'use strict';

    var FEEDBACK_MS = 1600;
    var LOGO_WAIT_MS = 1500;
    var PRINT_CLICK_GUARD_MS = 350;
    var logo = document.querySelector('.customer-order-brand-logo');
    var fallback = document.querySelector('.customer-order-brand-fallback');
    var printPending = false;

    function showBrandFallback(image) {
        if (fallback) {
            fallback.hidden = false;
        }
        if (image) {
            image.hidden = true;
        }
    }

    if (logo && logo.complete && logo.naturalWidth === 0) {
        showBrandFallback(logo);
    } else if (logo && !logo.complete) {
        logo.addEventListener('error', function () {
            showBrandFallback(logo);
        }, { once: true });
        logo.addEventListener('load', function () {
            if (logo.naturalWidth === 0) {
                showBrandFallback(logo);
            }
        }, { once: true });
    }

    window.customerOrderPrint = function () {
        if (printPending) return;
        printPending = true;
        var timer;
        var finish = function () {
            window.clearTimeout(timer);
            if (logo) {
                logo.removeEventListener('load', finish);
                logo.removeEventListener('error', finish);
                if (!logo.complete || logo.naturalWidth === 0) {
                    showBrandFallback(logo);
                    // Detach a stalled request so the document can finish loading for print.
                    if (!logo.complete) logo.removeAttribute('src');
                }
            }
            try {
                window.print();
            } finally {
                window.setTimeout(function () { printPending = false; }, PRINT_CLICK_GUARD_MS);
            }
        };
        if (!logo || logo.complete) {
            finish();
            return;
        }
        logo.addEventListener('load', finish, { once: true });
        logo.addEventListener('error', finish, { once: true });
        timer = window.setTimeout(finish, LOGO_WAIT_MS);
    };

    function referenceField(button) {
        return button.closest('[data-reference-field]');
    }

    function revealFullReference(button) {
        var field = referenceField(button);
        var details = field ? field.querySelector('.customer-order-reference-details') : null;
        if (details) {
            details.open = true;
        }
    }

    function setFeedback(button, message, copied) {
        var field = referenceField(button);
        var status = field ? field.querySelector('.customer-order-copy-status') : null;
        if (field) {
            field.classList.toggle('is-copied', copied);
        }
        if (status) {
            status.textContent = message;
        }
        if (button.customerOrderFeedbackTimer) {
            window.clearTimeout(button.customerOrderFeedbackTimer);
        }
        button.customerOrderFeedbackTimer = window.setTimeout(function () {
            if (field) {
                field.classList.remove('is-copied');
            }
            if (status) {
                status.textContent = '';
            }
        }, FEEDBACK_MS);
    }

    function legacyCopy(value) {
        var input = document.createElement('textarea');
        input.value = value;
        input.setAttribute('readonly', '');
        input.style.position = 'fixed';
        input.style.left = '-9999px';
        input.style.top = '0';
        document.body.appendChild(input);
        input.select();
        input.setSelectionRange(0, value.length);
        var copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        }
        document.body.removeChild(input);
        return copied;
    }

    async function copyReference(button) {
        var value = button.getAttribute('data-copy-reference') || '';
        if (value === '') {
            revealFullReference(button);
            return;
        }

        var copied = false;
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            try {
                await navigator.clipboard.writeText(value);
                copied = true;
            } catch (error) {
                copied = false;
            }
        }
        if (!copied) {
            copied = legacyCopy(value);
        }

        if (copied) {
            setFeedback(button, 'Copied', true);
        } else {
            revealFullReference(button);
            setFeedback(button, 'Full reference shown', false);
        }
        button.focus();
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-copy-reference]'), function (button) {
        button.addEventListener('click', function () {
            copyReference(button);
        });
    });
}());
