const closer = document.querySelector('#closer');
const navbar = document.querySelector('.navbar');
const navigationBackdrop = document.querySelector('#navigation-backdrop');
const menuButton = document.querySelector('#menu-btn');
const logoutDialog = document.querySelector('#logout-confirmation');
let lastFocusedTrigger = null;

function setExpandedState(button, expanded) {
    if (!button) {
        return;
    }

    button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
}

function syncNavigationState(isOpen) {
    if (navbar) {
        navbar.inert = !isOpen;
    }
    if (navigationBackdrop) {
        navigationBackdrop.hidden = !isOpen;
    }
}

function closeNavigation() {
    if (navbar) {
        navbar.classList.remove('active');
    }

    setExpandedState(menuButton, false);
    syncNavigationState(false);

    if (lastFocusedTrigger && typeof lastFocusedTrigger.focus === 'function') {
        lastFocusedTrigger.focus({ preventScroll: true });
    }
}

closer?.addEventListener('click', closeNavigation);
navigationBackdrop?.addEventListener('click', closeNavigation);

if (navbar) {
    navbar.addEventListener('click', function (event) {
        if (event.target.closest('a')) {
            closeNavigation();
        }
    });
}

if (menuButton && navbar) {
    menuButton.addEventListener('click', function () {
        if (navbar.classList.contains('active')) {
            closeNavigation();
            return;
        }

        lastFocusedTrigger = menuButton;
        navbar.classList.add('active');
        setExpandedState(menuButton, true);
        syncNavigationState(true);
        closer?.focus({ preventScroll: true });
    });
}

document.addEventListener('keydown', function (event) {
    if (!navbar?.classList.contains('active') || logoutDialog?.open) return;

    if (event.key === 'Escape') {
        event.preventDefault();
        closeNavigation();
        return;
    }

    if (event.key === 'Tab') {
        const controls = Array.from(navbar.querySelectorAll('a[href], button:not([disabled])'))
            .filter(control => control.getClientRects().length > 0);
        if (!controls.length) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
});

window.addEventListener('resize', function () {
    if (!navbar?.classList.contains('active') || logoutDialog?.open) return;

    const focused = document.activeElement;
    if (!navbar.contains(focused) || !focused.getClientRects().length) {
        closer?.focus({ preventScroll: true });
    }
});

logoutDialog?.addEventListener('close', function () {
    // The shared dialog restores its trigger first. A breakpoint can hide that trigger.
    requestAnimationFrame(() => {
        const focused = document.activeElement;
        if (logoutDialog.open || (focused !== document.body && !logoutDialog.contains(focused))) return;

        const fallback = navbar?.classList.contains('active') ? closer : menuButton;
        fallback?.focus({ preventScroll: true });
    });
});
