(() => {
    'use strict';

    const sidebar = document.getElementById('admin-sidebar');
    if (!sidebar) return;
    const shell = sidebar.closest('.admin-shell');
    const main = shell.querySelector('.admin-main');
    const toggle = sidebar.querySelector('.admin-sidebar-toggle');
    const menu = shell.querySelector('.admin-sidebar-menu');
    const backdrop = shell.querySelector('.admin-sidebar-backdrop');
    const logoutDialog = document.getElementById('logout-confirmation');
    const mobile = window.matchMedia('(max-width: 900px)');
    const tablet = window.matchMedia('(max-width: 1100px)');
    const storageKey = 'furnishme.admin.sidebar';
    let preference = null;
    let open = false;
    try {
        const saved = localStorage.getItem(storageKey);
        if (saved === 'collapsed' || saved === 'expanded') preference = saved;
    } catch (_) { /* Storage can be disabled by browser privacy settings. */ }

    const tooltip = document.createElement('div');
    tooltip.className = 'admin-sidebar-tooltip';
    tooltip.hidden = true;
    document.body.append(tooltip);
    const hideTooltip = () => { tooltip.hidden = true; };
    sidebar.querySelectorAll('.admin-sidebar-link, .admin-sidebar-logout button').forEach(item => {
        const showTooltip = () => {
            if (!shell.classList.contains('admin-sidebar-collapsed')) return;
            const badge = item.querySelector('.admin-sidebar-badge');
            tooltip.textContent = item.textContent.trim() + (badge ? ` (${badge.getAttribute('aria-label')})` : '');
            const rect = item.getBoundingClientRect();
            tooltip.style.left = `${rect.right + 10}px`;
            tooltip.style.top = `${Math.max(8, Math.min(rect.top, window.innerHeight - 48))}px`;
            tooltip.hidden = false;
        };
        item.addEventListener('mouseenter', showTooltip);
        item.addEventListener('focus', showTooltip);
        item.addEventListener('mouseleave', hideTooltip);
        item.addEventListener('blur', hideTooltip);
    });

    function render() {
        const collapsed = !mobile.matches && (preference === 'collapsed' || (preference === null && tablet.matches));
        shell.classList.toggle('admin-sidebar-collapsed', collapsed);
        shell.classList.toggle('admin-sidebar-open', mobile.matches && open);
        sidebar.inert = mobile.matches && !open;
        main.inert = mobile.matches && open;
        menu.inert = mobile.matches && open;
        backdrop.hidden = !mobile.matches || !open;
        toggle.setAttribute('aria-expanded', String(mobile.matches ? open : !collapsed));
        toggle.setAttribute('aria-label', mobile.matches ? 'Close admin navigation' : collapsed ? 'Expand sidebar' : 'Collapse sidebar');
        menu.setAttribute('aria-expanded', String(mobile.matches && open));
        if (mobile.matches && open) {
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-modal', 'true');
        } else {
            sidebar.removeAttribute('role');
            sidebar.removeAttribute('aria-modal');
        }
        hideTooltip();
    }

    function closeDrawer() {
        open = false;
        render();
        menu.focus();
    }

    menu.addEventListener('click', () => {
        open = true;
        render();
        toggle.focus();
    });
    toggle.addEventListener('click', () => {
        if (mobile.matches) return closeDrawer();
        preference = shell.classList.contains('admin-sidebar-collapsed') ? 'expanded' : 'collapsed';
        try { localStorage.setItem(storageKey, preference); } catch (_) { /* Keep the toggle usable without storage. */ }
        render();
    });
    backdrop.addEventListener('click', closeDrawer);
    sidebar.addEventListener('click', event => {
        if (mobile.matches && open && event.target.closest('a')) closeDrawer();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') hideTooltip();
        if (!mobile.matches || !open) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeDrawer();
        }
        if (event.key === 'Tab') {
            const items = [...sidebar.querySelectorAll('a[href], button')].filter(item => item.getClientRects().length);
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    function resize() {
        const focusInSidebar = sidebar.contains(document.activeElement);
        const focusOnMenu = document.activeElement === menu;
        open = false;
        render();
        if (mobile.matches && focusInSidebar) menu.focus();
        if (!mobile.matches && focusOnMenu) toggle.focus();
    }
    mobile.addEventListener('change', resize);
    tablet.addEventListener('change', resize);
    sidebar.addEventListener('scroll', hideTooltip);
    logoutDialog?.addEventListener('close', () => {
        if (mobile.matches && !open) menu.focus();
    });
    window.addEventListener('resize', hideTooltip);
    window.addEventListener('pageshow', resize);
    shell.classList.add('admin-sidebar-ready');
    render();
})();
