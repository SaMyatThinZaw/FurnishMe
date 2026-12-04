<?php

$headerRole = current_account_role();
?>

<!-- header section starts  -->

<header class="header">
    <a href="<?= htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8') ?>" class="logo" aria-label="FurnishMe home">
        <img src="<?= htmlspecialchars(app_url('static/brand/furnishme-logo-walnut.png'), ENT_QUOTES, 'UTF-8') ?>" alt="FurnishMe" width="2172" height="724">
    </a>

    <form id="header-search-form" action="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>" method="get" class="search-form" aria-label="Search products">
        <input type="search" placeholder="Search furniture" aria-label="Search furniture" id="search-box" name="search" maxlength="100" value="<?= htmlspecialchars(isset($searchTerm) ? $searchTerm : '', ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" aria-label="Search"><i class="bi bi-search" aria-hidden="true"></i><span>Search</span></button>
    </form>

    <div class="icons">
        <?php if ($headerRole !== 'admin'): ?>
            <a href="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" id="cart-btn" class="ri-shopping-cart-line header-cart-link header-link" aria-label="View cart, <?= cart_total_units() ?> item<?= cart_total_units() === 1 ? '' : 's' ?>">
                <span class="header-cart-count" aria-hidden="true"><?= cart_total_units() ?></span>
            </a>
        <?php endif; ?>

        <?php if ($headerRole !== null && isset($_SESSION['username'])): ?>
            <?php if ($headerRole === 'admin'): ?>
            <div class="header-user" aria-label="Current user">
                <i class="ri-user-3-line" aria-hidden="true"></i>

                <span class="header-username">
                    <?= htmlspecialchars($_SESSION['username'], ENT_QUOTES, 'UTF-8') ?>
                </span>

                <span class="header-role">
                    (Admin)
                </span>
            </div>
                <a href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>" class="header-link header-admin-link" aria-label="Open administrator dashboard">Dashboard</a>
            <?php else: ?>
                <a href="<?= htmlspecialchars(app_url('account.php'), ENT_QUOTES, 'UTF-8') ?>" class="header-user header-customer-account" aria-label="My Account" title="My Account">
                    <i class="ri-user-3-line" aria-hidden="true"></i>
                    <span class="header-username"><?= htmlspecialchars($_SESSION['username'], ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            <?php endif; ?>

            <form action="<?= htmlspecialchars(app_url('logout.php'), ENT_QUOTES, 'UTF-8') ?>" method="post" class="header-logout-form" data-logout-form>
                <?= csrf_field() ?>
                <button type="submit" id="logout-btn" class="header-logout-button" title="Log Out" aria-label="Log Out"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Log Out</span></button>
            </form>

        <?php else: ?>
            <a href="<?= htmlspecialchars(app_url('login.php'), ENT_QUOTES, 'UTF-8') ?>" id="login-btn" class="ri-user-line header-link header-login-link" aria-label="Login"></a>
            <a href="<?= htmlspecialchars(app_url('register.php'), ENT_QUOTES, 'UTF-8') ?>" class="header-link header-register-link">Register</a>
        <?php endif; ?>

        <button type="button" id="menu-btn" class="ri-menu-line header-icon-button" aria-label="Open navigation" aria-expanded="false" aria-controls="site-navigation"></button>
    </div>
</header>
<?php require_once __DIR__ . '/logout_confirmation.php'; ?>

<!-- header section ends  -->
