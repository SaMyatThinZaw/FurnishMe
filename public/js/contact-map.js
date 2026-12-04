(function () {
    'use strict';

    var trigger = document.querySelector('[data-contact-map-trigger]');
    var dialog = document.getElementById('contact-map-dialog');
    if (!trigger || !dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    var closeButton = dialog.querySelector('[data-contact-map-close]');
    var mapFrame = dialog.querySelector('[data-src]');
    if (!closeButton || !mapFrame) {
        return;
    }

    var scrollPosition = null;
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.setAttribute('aria-controls', dialog.id);
    trigger.hidden = false;

    trigger.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0) {
            return;
        }

        if (!dialog.open) {
            scrollPosition = { x: window.scrollX, y: window.scrollY };
            try {
                dialog.showModal();
            } catch (error) {
                trigger.hidden = true; // The separate Maps search link remains available.
                return;
            }
        }

        event.preventDefault();
        if (!mapFrame.hasAttribute('src')) {
            mapFrame.src = mapFrame.dataset.src;
        }
        closeButton.focus({ preventScroll: true });
    });

    closeButton.addEventListener('click', function () {
        dialog.close();
    });

    dialog.addEventListener('close', function () {
        trigger.focus({ preventScroll: true });
        if (scrollPosition && (window.scrollX !== scrollPosition.x || window.scrollY !== scrollPosition.y)) {
            window.scrollTo({ left: scrollPosition.x, top: scrollPosition.y, behavior: 'instant' });
        }
        scrollPosition = null;
    });
}());
