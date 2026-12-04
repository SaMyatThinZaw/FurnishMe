(() => {
    'use strict';
    const dialog = document.getElementById('logout-confirmation');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const cancel = dialog.querySelector('[data-logout-cancel]');
    const confirm = dialog.querySelector('[data-logout-confirm]');
    let form = null;
    let trigger = null;
    let submitting = false;

    document.addEventListener('submit', event => {
        if (!event.target.matches('[data-logout-form]')) return;
        event.preventDefault();
        if (submitting || dialog.open) return;
        form = event.target;
        trigger = event.submitter || form.querySelector('button[type="submit"]');
        dialog.showModal();
        cancel.focus();
    });
    const close = () => {
        if (!submitting) dialog.close();
    };
    cancel.addEventListener('click', close);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        close();
    });
    dialog.addEventListener('click', event => {
        const rect = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) close();
    });
    dialog.addEventListener('close', () => {
        if (!submitting) {
            trigger?.focus();
            form = null;
            trigger = null;
        }
    });
    document.addEventListener('keydown', event => {
        if (!dialog.open) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            close();
        } else if (event.key === 'Tab') {
            event.stopImmediatePropagation();
            if (event.shiftKey && document.activeElement === cancel) {
                event.preventDefault();
                confirm.focus();
            } else if (!event.shiftKey && document.activeElement === confirm) {
                event.preventDefault();
                cancel.focus();
            }
        }
    }, true);
    confirm.addEventListener('click', () => {
        if (submitting || !form) return;
        submitting = true;
        cancel.disabled = true;
        confirm.disabled = true;
        form.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = true; });
        HTMLFormElement.prototype.submit.call(form);
    });
    window.addEventListener('pageshow', () => {
        submitting = false;
        cancel.disabled = false;
        confirm.disabled = false;
        document.querySelectorAll('[data-logout-form] button[type="submit"]').forEach(button => { button.disabled = false; });
        if (dialog.open) dialog.close();
    });
})();
