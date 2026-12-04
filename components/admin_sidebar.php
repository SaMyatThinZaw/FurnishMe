<?php
$currentSection = isset($adminActiveSection) && is_string($adminActiveSection)
    ? $adminActiveSection
    : '';
$newMessageCount = isset($newMessages) && is_array($newMessages)
    && ($newMessages['state'] ?? '') === 'ok'
    && isset($newMessages['count']) && is_int($newMessages['count'])
    ? $newMessages['count']
    : 0;
?>
<div class="admin-sidebar-mobile-bar">
    <button type="button" class="admin-sidebar-menu" aria-label="Open admin navigation" aria-expanded="false" aria-controls="admin-sidebar"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 6h16M4 12h16M4 18h16"/></svg><span>Menu</span></button>
</div>
<div class="admin-sidebar-backdrop" hidden></div>
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin sidebar">
    <div class="admin-sidebar-header">
        <a class="admin-sidebar-brand" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>">
            <img class="admin-sidebar-logo admin-sidebar-logo-full" src="<?= htmlspecialchars(app_url('static/brand/furnishme-logo-walnut.png'), ENT_QUOTES, 'UTF-8') ?>" alt="FurnishMe" width="2172" height="724">
            <img class="admin-sidebar-logo admin-sidebar-logo-mark" src="<?= htmlspecialchars(app_url('static/brand/furnishme-mark-walnut.png'), ENT_QUOTES, 'UTF-8') ?>" alt="FurnishMe" width="1254" height="1254">
            <span>Admin</span>
        </a>
        <button type="button" class="admin-sidebar-toggle" aria-label="Collapse sidebar" aria-expanded="true" aria-controls="admin-sidebar"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m14 6-6 6 6 6"/></svg></button>
    </div>
    <nav class="admin-sidebar-nav" aria-label="Admin navigation">
        <p class="admin-sidebar-label">Manage</p>
        <ul>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'dashboard' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 5.5A1.5 1.5 0 0 1 5.5 4h5A1.5 1.5 0 0 1 12 5.5v5A1.5 1.5 0 0 1 10.5 12h-5A1.5 1.5 0 0 1 4 10.5zm8 0A1.5 1.5 0 0 1 13.5 4H18A1.5 1.5 0 0 1 19.5 5.5v5A1.5 1.5 0 0 1 18 12h-4.5A1.5 1.5 0 0 1 12 10.5zm-8 8A1.5 1.5 0 0 1 5.5 12h5A1.5 1.5 0 0 1 12 13.5v5A1.5 1.5 0 0 1 10.5 20h-5A1.5 1.5 0 0 1 4 18.5zm8 0A1.5 1.5 0 0 1 13.5 12H18A1.5 1.5 0 0 1 19.5 13.5v5A1.5 1.5 0 0 1 18 20h-4.5A1.5 1.5 0 0 1 12 18.5z"/></svg><span class="admin-sidebar-link-text">Dashboard</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/orders/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'orders' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7.5 4.5h9a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2h-9a2 2 0 0 1-2-2v-11a2 2 0 0 1 2-2zm1.5 4.5h6M9 12h6m-6 3h4"/></svg><span class="admin-sidebar-link-text">Orders</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/cashbook/history.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'cashbook' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 4.5h12v15H7.5a2 2 0 0 1-2-2v-11a2 2 0 0 1 2-2M9 4.5v15m3-11h3m-3 4h3M6 16h12"/></svg><span class="admin-sidebar-link-text">Cash Activity</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/products/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'products' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 8.5 12 4l8 4.5v7L12 20l-8-4.5zm8 11.5V9.5m8-1-8 4.5-8-4.5"/></svg><span class="admin-sidebar-link-text">Products</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/stock/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'stock' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4.5 9h15v10h-15zM3.5 5h17v4h-17zM10 13h4"/></svg><span class="admin-sidebar-link-text">Stock</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/categories/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'categories' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3.5 7a2 2 0 0 1 2-2h4l1.4 2H18.5a2 2 0 0 1 2 2v7.5a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7z"/></svg><span class="admin-sidebar-link-text">Categories</span></span></a></li>
            <li>
                <a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('admin/messages/index.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'messages' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4.5 7.5A2.5 2.5 0 0 1 7 5h10a2.5 2.5 0 0 1 2.5 2.5v9A2.5 2.5 0 0 1 17 19H7a2.5 2.5 0 0 1-2.5-2.5zm0 0 7.5 5 7.5-5"/></svg><span class="admin-sidebar-link-text">Contact Inbox</span></span><?php if ($newMessageCount > 0): ?> <span class="admin-sidebar-badge" aria-label="<?= $newMessageCount ?> new messages"><?= $newMessageCount ?></span><?php endif; ?></a>
            </li>
        </ul>
        <p class="admin-sidebar-label">Account</p>
        <ul>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('profile.php'), ENT_QUOTES, 'UTF-8') ?>"<?= $currentSection === 'account' ? ' aria-current="page"' : '' ?>><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 12.5A3.25 3.25 0 1 0 12 6a3.25 3.25 0 0 0 0 6.5zm-6.5 6.5c1.3-2.2 3.6-3.5 6.5-3.5s5.2 1.3 6.5 3.5"/></svg><span class="admin-sidebar-link-text">Account Settings</span></span></a></li>
            <li><a class="admin-sidebar-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>"><span class="admin-sidebar-link-wrap"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 4.5h8l2.5 3.5v9.5a2 2 0 0 1-2 2H7.5a2 2 0 0 1-2-2V8l2.5-3.5zm0 0 1.8 3.5h4.4L16 4.5M7.5 11.5h9"/></svg><span class="admin-sidebar-link-text">Preview Catalogue</span></span></a></li>
        </ul>
    </nav>
    <form class="admin-sidebar-logout" method="post" action="<?= htmlspecialchars(app_url('logout.php'), ENT_QUOTES, 'UTF-8') ?>" data-logout-form>
        <?= csrf_field() ?>
        <button type="submit"><svg class="admin-sidebar-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 7V5.5A1.5 1.5 0 0 1 10.5 4h7A1.5 1.5 0 0 1 19 5.5v13a1.5 1.5 0 0 1-1.5 1.5h-7A1.5 1.5 0 0 1 9 18.5V17m-4-4h10m0 0-3.5-3.5M15 13l-3.5 3.5"/></svg><span>Logout</span></button>
    </form>
</aside>
<?php require_once __DIR__ . '/logout_confirmation.php'; ?>
<script src="<?= htmlspecialchars(app_url('js/admin-sidebar.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/../public/js/admin-sidebar.js') ?>" defer></script>
