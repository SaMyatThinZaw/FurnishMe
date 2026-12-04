    <!-- footer section start -->
    <?php $footerRole = current_account_role(); ?>
    <footer>
        <section class="footer<?= $footerRole === 'admin' ? '' : ' footer-with-account' ?>">
            <div class="box-container">
                <div class="box">
                    <h3>Quick Links</h3>
                    <a href="<?= htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8') ?>">Home</a>
                    <a href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Shop</a>
                    <a href="<?= htmlspecialchars(app_url('index.php#categories'), ENT_QUOTES, 'UTF-8') ?>">Browse Categories</a>
                </div>

                <div class="box">
                    <h3>Company</h3>
                    <a href="<?= htmlspecialchars(app_url('about.php'), ENT_QUOTES, 'UTF-8') ?>">About Us</a>
                    <a href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>">Contact Us</a>
                </div>

                <?php if ($footerRole !== 'admin'): ?>
                <div class="box">
                    <h3>Your Account</h3>
                    <?php if ($footerRole === 'customer'): ?>
                    <a href="<?= htmlspecialchars(app_url('account.php'), ENT_QUOTES, 'UTF-8') ?>">My Account</a>
                    <a href="<?= htmlspecialchars(app_url('orders.php'), ENT_QUOTES, 'UTF-8') ?>">My Orders</a>
                    <?php else: ?>
                    <a href="<?= htmlspecialchars(app_url('login.php'), ENT_QUOTES, 'UTF-8') ?>">Log In</a>
                    <a class="footer-register-link" href="<?= htmlspecialchars(app_url('register.php'), ENT_QUOTES, 'UTF-8') ?>">Create an Account</a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="box footer-help">
                    <h3>Need Assistance?</h3>
                    <p>Contact us with questions about products or orders.</p>
                    <a href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>" class="btn footer-cta">Contact Form</a>
                </div>
            </div>
        </section>

        <section class="credit">
            FurnishMe · Developed by Sa Myat Thin Zaw
        </section>
    </footer>
    <!-- footer section end -->
