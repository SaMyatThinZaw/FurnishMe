<?php require_once __DIR__ . '/../app/bootstrap.php'; ?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>About | FurnishMe</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>

</head>

<body class="about-page storefront-page">
    <?php include(__DIR__ . '/../components/header.php'); ?>

    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <main class="about-main storefront-main">
        <section class="storefront-page-header" aria-labelledby="about-page-title">
            <h1 class="storefront-page-title" id="about-page-title">About FurnishMe</h1>
        </section>

        <section class="about-intro" aria-labelledby="about-intro-title">
            <div class="about-media">
                <img src="static/catalog/products/desks/fm-dsk-001-white-workstation-desk.jpg" alt="White desk in a workstation setting">
            </div>

            <div class="about-copy">
                <p class="about-eyebrow">Welcome to FurnishMe</p>
                <h2 id="about-intro-title">Furniture for the way you live and work.</h2>
                <p>Discover furniture for your home and workspace. FurnishMe brings product discovery, clear pricing and convenient ordering together in one place.</p>

                <section class="about-purpose" aria-labelledby="about-purpose-title">
                    <h3 id="about-purpose-title">Our Purpose</h3>
                    <p>Making furniture shopping simple, clear and convenient.</p>
                </section>

                <div class="about-actions">
                    <a href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>" class="about-primary-action">Browse Furniture</a>
                    <a href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>" class="about-secondary-action">Contact Us</a>
                </div>
            </div>
        </section>

        <section class="about-why" aria-labelledby="about-why-title">
            <h2 id="about-why-title">Why FurnishMe?</h2>
            <div class="about-why-list">
                <div class="about-why-item">
                    <i class="bi bi-house-door" aria-hidden="true"></i>
                    <h3>Furniture for Every Space</h3>
                    <p>Explore furniture for home and office.</p>
                </div>
                <div class="about-why-item">
                    <i class="bi bi-tag" aria-hidden="true"></i>
                    <h3>Clear Product Information</h3>
                    <p>View product details, prices and availability.</p>
                </div>
                <div class="about-why-item">
                    <i class="bi bi-bag" aria-hidden="true"></i>
                    <h3>Convenient Ordering</h3>
                    <p>Order with Cash on Delivery and track your order status.</p>
                </div>
            </div>
        </section>

        <?php $businessInformationTitle = 'Get in Touch'; include __DIR__ . '/../components/business_information.php'; ?>
    </main>

    <?php include(__DIR__ . '/../components/footer.php'); ?>
    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
