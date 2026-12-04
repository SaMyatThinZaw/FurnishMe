<?php
require_once __DIR__ . '/../app/bootstrap.php';

$categoryIcons = [
    'sofas' => 'categories/icon-1.png',
    'desks' => 'categories/icon-2.png',
    'side-tables' => 'categories/icon-3.png',
    'office-chairs' => 'categories/icon-4.png',
    'wardrobes' => 'categories/icon-5.png',
];

$categoryCardClasses = [
    'desks' => 'category-card--desks',
    'office-chairs' => 'category-card--office-chairs',
    'side-tables' => 'category-card--side-tables',
    'sofas' => 'category-card--sofas',
    'wardrobes' => 'category-card--wardrobes',
];

$homeCatalogError = null;
$categories = [];
try {
    $categoriesStatement = $pdo->query(
        'SELECT id, name, slug FROM categories WHERE is_active = 1 ORDER BY name ASC'
    );
    $categories = $categoriesStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Home catalogue categories could not be loaded (' . get_class($exception) . ').');
    $homeCatalogError = 'The catalogue is temporarily unavailable.';
}

$featuredProducts = [];
// Home is curated. The Featured flag enables a card within the five-SKU selection.
try {
    $featuredProductsStatement = $pdo->prepare(
        "SELECT products.id, products.name, products.slug, products.price,
            products.stock_quantity, products.image_path,
            categories.name AS category_name, categories.slug AS category_slug
        FROM products
        JOIN categories ON categories.id = products.category_id
        WHERE products.is_active = 1
            AND categories.is_active = 1
            AND products.is_featured = 1
            AND products.sku IN (
                'FM-CAT-SOF-002',
                'FM-CAT-DSK-001',
                'FM-CAT-TBL-002',
                'FM-CAT-CHR-001',
                'FM-CAT-WRD-001'
            )
        ORDER BY FIELD(
            products.sku,
            'FM-CAT-SOF-002',
            'FM-CAT-DSK-001',
            'FM-CAT-TBL-002',
            'FM-CAT-CHR-001',
            'FM-CAT-WRD-001'
        )"
    );
    $featuredProductsStatement->execute();
    $featuredProducts = $featuredProductsStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Featured catalogue products could not be loaded (' . get_class($exception) . ').');
    $homeCatalogError = 'The catalogue is temporarily unavailable.';
}

// Slugs match the existing catalogue; names use the active category records.
$heroCategoryNames = array_column($categories, 'name', 'slug');
$heroSlides = [
    [
        'slug' => 'sofas',
        'name' => 'Sofas',
        'headline' => ['Make room', 'for living.'],
        'description' => 'Explore sofas designed for the way you live.',
        'image' => 'sofas.webp',
        'alt' => 'Sofa in a warm, plant-filled living room.',
        'width' => 1440,
        'height' => 961,
        'position' => '50% 63%',
    ],
    [
        'slug' => 'desks',
        'name' => 'Desks',
        'headline' => ['Space to create', 'and work.'],
        'description' => 'Discover desks for focused, comfortable and beautiful workspaces.',
        'image' => 'desks.webp',
        'alt' => 'Wood writing desk with books and stationery in a calm, light workspace.',
        'width' => 1600,
        'height' => 1067,
        'position' => '50% 78%',
    ],
    [
        'slug' => 'office-chairs',
        'name' => 'Office Chairs',
        'headline' => ['Comfort meets', 'productivity.'],
        'description' => 'Explore seating designed for long, comfortable working days.',
        'image' => 'office-chairs.webp',
        'alt' => 'Black mesh office chair beside a wood desk in a bright home office.',
        'width' => 1600,
        'height' => 1068,
        'position' => '35% 62%',
    ],
    [
        'slug' => 'side-tables',
        'name' => 'Side Tables',
        'headline' => ['Little details.', 'Beautiful spaces.'],
        'description' => 'Find versatile tables that bring everyday spaces together.',
        'image' => 'side-tables.webp',
        'alt' => 'Wood side table with flowers and a glass beside a cream sofa.',
        'width' => 1068,
        'height' => 1600,
        'position' => '50% 72%',
    ],
    [
        'slug' => 'wardrobes',
        'name' => 'Wardrobes',
        'headline' => ['A place for', 'everything.'],
        'description' => 'Discover thoughtful storage for a beautifully organized home.',
        'image' => 'wardrobes.webp',
        'alt' => 'Empty wood wardrobe with shelves and drawers.',
        'width' => 1600,
        'height' => 1068,
        'position' => '52% 50%',
    ],
];

$canShop = current_account_role() !== 'admin';

$renderProductCard = function (array $product) use ($canShop): void {
    $productUrl = app_url('product.php') . '?slug=' . rawurlencode((string) $product['slug']);
    $priceCents = money_to_cents((string) $product['price']);
    $rawImagePath = isset($product['image_path']) && is_string($product['image_path']) ? $product['image_path'] : null;
    $imageUrl = resolve_product_image_path($rawImagePath);
    $stockQuantity = (int) ($product['stock_quantity'] ?? 0);
    $categoryName = isset($product['category_name']) && is_string($product['category_name']) ? $product['category_name'] : null;
    ?>
    <div class="box">
        <div class="icons">
            <?php if ($canShop): ?>
            <form method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" class="product-card-cart-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= (int) ($product['id'] ?? 0) ?>">
                <input type="hidden" name="add_token" value="<?= cart_add_token((int) $product['id']) ?>">
                <input type="hidden" name="quantity" value="1">
                <button type="submit" class="ri-shopping-cart-line" aria-label="Add <?= htmlspecialchars((string) ($product['name'] ?? 'product'), ENT_QUOTES, 'UTF-8') ?> to cart" title="Add to cart"<?= $stockQuantity < 1 ? ' disabled' : '' ?>></button>
            </form>
            <?php endif; ?>
            <a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="ri-eye-line" aria-label="View <?= htmlspecialchars((string) ($product['name'] ?? 'product'), ENT_QUOTES, 'UTF-8') ?>" title="View product"></a>
        </div>
        <div class="image">
            <a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="View <?= htmlspecialchars((string) ($product['name'] ?? 'product'), ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($imageUrl !== null): ?>
                    <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) ($product['name'] ?? 'Product image'), ENT_QUOTES, 'UTF-8') ?>">
                <?php else: ?>
                    <div class="no-image" role="img" aria-label="No image available">No image available</div>
                <?php endif; ?>
            </a>
        </div>
        <div class="content">
            <?php if ($categoryName !== null && $categoryName !== ''): ?>
                <p class="product-category-label"><?= htmlspecialchars($categoryName, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <div class="price"><?= htmlspecialchars(format_usd_cents($priceCents), ENT_QUOTES, 'UTF-8') ?></div>
            <h3><a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($product['name'] ?? 'Untitled product'), ENT_QUOTES, 'UTF-8') ?></a></h3>
            <p class="product-stock-status<?= $stockQuantity === 0 ? ' out-of-stock' : '' ?>"><?= $stockQuantity === 0 ? 'Out of stock' : 'In stock' ?></p>
        </div>
    </div>
    <?php
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FurnishMe | Home</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body>

    <?php include(__DIR__ . '/../components/header.php'); ?>
    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <section class="home home-hero" data-home-hero role="region" aria-roledescription="carousel" aria-label="Furniture collections">
        <div class="slides-container" id="home-hero-slides" aria-live="off">
            <?php foreach ($heroSlides as $slideIndex => $heroSlide): ?>
                <?php
                $heroCategoryName = (string) ($heroCategoryNames[$heroSlide['slug']] ?? $heroSlide['name']);
                $heroCategoryAvailable = isset($heroCategoryNames[$heroSlide['slug']]);
                $heroCategoryUrl = $heroCategoryAvailable
                    ? app_url('shop.php') . '?category=' . rawurlencode($heroSlide['slug'])
                    : app_url('shop.php#shop-products');
                ?>
            <div id="home-hero-slide-<?= $slideIndex + 1 ?>" class="slide home-hero-slide--<?= htmlspecialchars($heroSlide['slug'], ENT_QUOTES, 'UTF-8') ?><?= $slideIndex === 0 ? ' active' : '' ?>" role="group" aria-roledescription="slide" aria-label="<?= $slideIndex + 1 ?> of <?= count($heroSlides) ?>: <?= htmlspecialchars($heroCategoryName, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="<?= $slideIndex === 0 ? 'false' : 'true' ?>"<?= $slideIndex === 0 ? '' : ' inert' ?> style="--hero-image-position: <?= htmlspecialchars($heroSlide['position'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="content home-hero-content">
                    <span>FURNISHME COLLECTION</span>
                    <h1><?= implode('<br>', array_map(static function (string $line): string { return htmlspecialchars($line, ENT_QUOTES, 'UTF-8'); }, $heroSlide['headline'])) ?></h1>
                    <p><?= htmlspecialchars($heroSlide['description'], ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="home-actions">
                        <a href="<?= htmlspecialchars($heroCategoryUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn home-primary-action">
                            <?= $heroCategoryAvailable ? 'Explore ' . htmlspecialchars($heroCategoryName, ENT_QUOTES, 'UTF-8') : 'Explore Furniture' ?>
                            <i class="bi bi-arrow-right" aria-hidden="true"></i>
                        </a>
                        <a href="#categories" class="btn home-secondary-link">Browse Categories</a>
                    </div>
                </div>
                <div class="image home-hero-image">
                    <img src="<?= htmlspecialchars(app_url('static/homepage/hero/' . $heroSlide['image']), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($heroSlide['alt'], ENT_QUOTES, 'UTF-8') ?>" width="<?= $heroSlide['width'] ?>" height="<?= $heroSlide['height'] ?>" loading="<?= $slideIndex === 0 ? 'eager' : 'lazy' ?>" fetchpriority="<?= $slideIndex === 0 ? 'high' : 'low' ?>" decoding="async">
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="home-hero-controls" role="group" aria-label="Slideshow controls" hidden>
            <button type="button" class="home-hero-control home-hero-rotation" data-hero-rotation aria-label="Pause slideshow" aria-controls="home-hero-slides" title="Pause slideshow"><i class="bi bi-pause-fill" aria-hidden="true"></i></button>
            <button type="button" class="home-hero-control" data-hero-previous aria-label="Previous slide" aria-controls="home-hero-slides" title="Previous slide"><i class="ri-arrow-left-s-line" aria-hidden="true"></i></button>
            <div class="home-hero-pagination" role="group" aria-label="Choose a slide">
                <?php foreach ($heroSlides as $slideIndex => $heroSlide): ?>
                <button type="button" class="home-hero-dot" data-hero-dot="<?= $slideIndex ?>" aria-label="Go to slide <?= $slideIndex + 1 ?>: <?= htmlspecialchars((string) ($heroCategoryNames[$heroSlide['slug']] ?? $heroSlide['name']), ENT_QUOTES, 'UTF-8') ?>" aria-controls="home-hero-slide-<?= $slideIndex + 1 ?>"<?= $slideIndex === 0 ? ' aria-current="true"' : '' ?>><span aria-hidden="true"></span></button>
                <?php endforeach; ?>
            </div>
            <button type="button" class="home-hero-control" data-hero-next aria-label="Next slide" aria-controls="home-hero-slides" title="Next slide"><i class="ri-arrow-right-s-line" aria-hidden="true"></i></button>
        </div>
        <p class="home-hero-status" data-hero-status role="status" aria-live="polite" aria-atomic="true"></p>
    </section>

    <section class="home-introduction" aria-labelledby="home-introduction-title">
        <div class="home-introduction-inner">
            <div class="home-introduction-copy">
                <p class="home-introduction-eyebrow">GET TO KNOW FURNISHME</p>
                <h2 id="home-introduction-title">Welcome to FurnishMe</h2>
                <p>Discover sofas, desks, chairs, tables, and storage in one place. Explore furniture, compare prices, check availability, and place Cash on Delivery orders.</p>

                <div class="home-introduction-purpose">
                    <h3>Our Purpose</h3>
                    <p>Making furniture discovery and ordering simple, clear, and convenient.</p>
                </div>

                <p class="home-introduction-detail">Product pages bring together descriptions, prices, category details, and current stock status, making it easier to compare options for your home or workspace.</p>

                <div class="home-introduction-actions">
                    <a href="<?= htmlspecialchars(app_url('about.php'), ENT_QUOTES, 'UTF-8') ?>" class="btn home-introduction-primary-action">About FurnishMe</a>
                    <a href="<?= htmlspecialchars(app_url('contact.php'), ENT_QUOTES, 'UTF-8') ?>" class="home-introduction-secondary-link">Contact Us</a>
                </div>
            </div>

            <div class="home-introduction-media">
                <img src="<?= htmlspecialchars(app_url('static/catalog/products/office-chairs/fm-chr-005-mesh-office-chair-desk.jpg'), ENT_QUOTES, 'UTF-8') ?>" alt="Desk and office chair in a bright home workspace">
            </div>
        </div>
    </section>

    <section id="categories" class="category home-categories">
        <div class="home-category-intro">
            <span class="home-category-eyebrow">EXPLORE THE COLLECTION</span>
            <h2 class="title">
                <span>Shop by Category</span>
            </h2>
            <p class="home-category-description">Discover furniture for living, working, and every space in between.</p>
        </div>

        <div class="box-container">
            <?php if ($homeCatalogError !== null || $categories === []): ?>
                <p class="shop-empty-state">Categories are currently unavailable.</p>
            <?php else: ?>
                <?php foreach ($categories as $category): ?>
                    <?php
                    $categorySlug = (string) ($category['slug'] ?? '');
                    $categoryUrl = app_url('shop.php') . '?category=' . rawurlencode($categorySlug);
                    $categoryCardClass = $categoryCardClasses[$categorySlug] ?? '';
                    ?>
                    <a href="<?= htmlspecialchars($categoryUrl, ENT_QUOTES, 'UTF-8') ?>" class="box category-card<?= $categoryCardClass !== '' ? ' ' . htmlspecialchars($categoryCardClass, ENT_QUOTES, 'UTF-8') : '' ?>">
                        <span class="category-card-icon" aria-hidden="true">
                            <img src="static/<?= htmlspecialchars($categoryIcons[$categorySlug] ?? 'categories/icon-1.png', ENT_QUOTES, 'UTF-8') ?>" alt="">
                        </span>
                        <h3><?= htmlspecialchars((string) ($category['name'] ?? 'Unnamed category'), ENT_QUOTES, 'UTF-8') ?></h3>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($homeCatalogError === null && $featuredProducts !== []): ?>
        <section class="products home-products home-featured-products">
            <h2 class="title">
                <span>Featured Products</span>
            </h2>
            <div class="box-container">
                <?php foreach ($featuredProducts as $product): ?>
                    <?php $renderProductCard($product); ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php elseif ($homeCatalogError === null): ?>
        <section class="products home-products home-featured-products">
            <h2 class="title">
                <span>Featured Products</span>
            </h2>
            <p class="shop-empty-state">Featured products are not available right now.</p>
        </section>
    <?php endif; ?>

    <section class="home-ordering-guide" aria-labelledby="home-ordering-guide-title">
        <div class="home-ordering-guide-inner">
            <h2 id="home-ordering-guide-title">How FurnishMe Works</h2>
            <p>From finding a piece you like to placing your order, here is what to expect.</p>

            <div class="home-ordering-steps">
                <article class="home-ordering-step">
                    <span class="home-ordering-step-number" aria-hidden="true">01</span>
                    <h3>Browse and Choose</h3>
                    <p>Explore furniture categories, review product details, and check current availability.</p>
                </article>

                <article class="home-ordering-step">
                    <span class="home-ordering-step-number" aria-hidden="true">02</span>
                    <h3>Sign In and Order</h3>
                    <p>Add available items to your cart, then sign in and enter your delivery details to place your order.</p>
                </article>

                <article class="home-ordering-step">
                    <span class="home-ordering-step-number" aria-hidden="true">03</span>
                    <h3>Pay on Delivery</h3>
                    <p>Payment is collected on delivery. You can check your order status in My Orders.</p>
                </article>
            </div>
        </div>
    </section>

    <?php if ($homeCatalogError !== null): ?>
        <section class="products">
            <h1 class="title"><span>catalogue</span></h1>
            <p class="shop-empty-state"><?= htmlspecialchars($homeCatalogError, ENT_QUOTES, 'UTF-8') ?></p>
        </section>
    <?php endif; ?>

    <?php include(__DIR__ . '/../components/footer.php'); ?>
    <?php include(__DIR__ . '/../components/js.php'); ?>
    <script src="<?= htmlspecialchars(app_url('js/home-hero-slider.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/js/home-hero-slider.js') ?>" defer></script>

</body>

</html>
