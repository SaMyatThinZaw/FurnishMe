<!-- navbar start  -->

<?php $navbarRole = current_account_role(); ?>
<div id="navigation-backdrop" class="navigation-backdrop" hidden></div>
<nav id="site-navigation" class="navbar<?= $navbarRole === 'admin' ? ' navbar-admin' : ($navbarRole === null ? ' navbar-guest' : '') ?>" aria-label="Primary navigation" inert>
    <button type="button" id="closer" class="ri-close-line" aria-label="Close Menu" aria-controls="site-navigation"></button>
    <?php if ($navbarRole === 'admin'): ?>
        <div class="navbar-customer-content">
        <span style="padding: 4px 8px; font-size: 12px; line-height: 1.4; color: #5e473e; opacity: .75;">ADMINISTRATION</span>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-grid-1x2" aria-hidden="true"></i>Dashboard</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('profile.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-person-gear" aria-hidden="true"></i>Account Settings</a>
        <span style="padding: 4px 8px; font-size: 12px; line-height: 1.4; color: #5e473e; opacity: .75;">STOREFRONT PREVIEW</span>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-house" aria-hidden="true"></i>Home</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-bag" aria-hidden="true"></i>Shop</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('about.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-info-circle" aria-hidden="true"></i>About Us</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('team.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-people" aria-hidden="true"></i>Our Team</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('blog.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-journal-text" aria-hidden="true"></i>Blog</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-envelope" aria-hidden="true"></i>Contact Us</a>
        <form action="<?= htmlspecialchars(app_url('logout.php'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="navbar-logout-form" data-logout-form>
            <?= csrf_field() ?>
            <button type="submit" class="navbar-logout-button"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Log Out</button>
        </form>
        </div>
    <?php else: ?>
        <div class="navbar-customer-content">
        <?php if ($navbarRole === null): ?>
        <div class="navbar-welcome">
            <h2>Welcome to FurnishMe</h2>
            <p>Your next favourite piece awaits.</p>
            <div class="navbar-welcome-actions">
            <a class="navbar-welcome-action navbar-welcome-primary" href="<?= htmlspecialchars(app_url('register.php'), ENT_QUOTES, 'UTF-8') ?>">Create an Account</a>
            <a class="navbar-welcome-action navbar-welcome-secondary" href="<?= htmlspecialchars(app_url('login.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>Log In</a>
            </div>
        </div>
        <?php endif; ?>
        <span style="padding: 4px 8px; font-size: 12px; line-height: 1.4; color: #5e473e; opacity: .75; flex-shrink: 0;">STOREFRONT</span>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-house" aria-hidden="true"></i>Home</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-bag" aria-hidden="true"></i>Shop</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('about.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-info-circle" aria-hidden="true"></i>About Us</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('team.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-people" aria-hidden="true"></i>Our Team</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('blog.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-journal-text" aria-hidden="true"></i>Blog</a>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-envelope" aria-hidden="true"></i>Contact Us</a>
        <span style="padding: 4px 8px; font-size: 12px; line-height: 1.4; color: #5e473e; opacity: .75; flex-shrink: 0;"><?= $navbarRole === 'customer' ? 'MY ACCOUNT' : 'ACCOUNT' ?></span>
        <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-cart" aria-hidden="true"></i>Cart (<?= cart_total_units() ?>)</a>
        <?php if ($navbarRole === 'customer'): ?>
            <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('account.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-person" aria-hidden="true"></i>My Account</a>
            <a class="navbar-admin-link" href="<?= htmlspecialchars(app_url('orders.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-clipboard" aria-hidden="true"></i>My Orders</a>
            <form action="<?= htmlspecialchars(app_url('logout.php'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="navbar-logout-form" data-logout-form>
                <?= csrf_field() ?>
                <button type="submit" class="navbar-logout-button"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Log Out</button>
            </form>
        <?php endif; ?>
        </div>
    <?php endif; ?>
</nav>

<!-- navbar end  -->
