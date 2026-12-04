'use strict';

document.querySelectorAll('[data-cash-activity-filter]').forEach((form) => {
    form.elements.entry_type.addEventListener('change', () => form.requestSubmit());
});
