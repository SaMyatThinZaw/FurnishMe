<?php
require __DIR__ . '/../app/bootstrap.php';

$canShop = current_account_role() !== 'admin';

$slug = $_GET['slug'] ?? null;
if (!is_string($slug) || preg_match('/\A[a-z0-9-]{1,200}\z/', $slug) !== 1) {
    http_response_code(404);
    require __DIR__ . '/errors/404.php';
    exit;
}

$productStatement = $pdo->prepare(
    'SELECT products.id, products.category_id, products.sku, products.name, products.slug,
        products.description, products.price, products.stock_quantity,
        products.image_path, products.is_featured,
        categories.name AS category_name, categories.slug AS category_slug
    FROM products
    JOIN categories ON products.category_id = categories.id
    WHERE products.slug = :slug
        AND products.is_active = 1
        AND categories.is_active = 1
    LIMIT 1'
);
$productStatement->execute(['slug' => $slug]);
$product = $productStatement->fetch(PDO::FETCH_ASSOC);

if ($product === false) {
    http_response_code(404);
    require __DIR__ . '/errors/404.php';
    exit;
}

$imageUrl = resolve_product_image_path($product['image_path'] ?? null);

$description = is_string($product['description']) ? trim($product['description']) : '';
$stockQuantity = (int) $product['stock_quantity'];
$priceCents = money_to_cents((string) $product['price']);

$relatedProducts = [];
try {
    $relatedStatement = $pdo->prepare(
        'SELECT products.id, products.name, products.slug, products.price,
            products.stock_quantity, products.image_path,
            categories.name AS category_name
        FROM products
        JOIN categories ON categories.id = products.category_id
        WHERE products.category_id = :category_id
            AND products.id != :product_id
            AND products.is_active = 1
            AND categories.is_active = 1
        ORDER BY products.created_at DESC, products.id DESC
        LIMIT 4'
    );
    $relatedStatement->execute([
        'category_id' => (int) $product['category_id'] ?? 0,
        'product_id' => (int) $product['id'],
    ]);
    $relatedProducts = $relatedStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Related products could not be loaded (' . get_class($exception) . ').');
    $relatedProducts = [];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?> | FurnishMe</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body class="product-detail-body">

    <?php include(__DIR__ . '/../components/header.php'); ?>
    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <main class="product-detail-page">
        <section class="product-detail">
            <nav class="product-detail-breadcrumbs" aria-label="Breadcrumb">
                <ol>
                    <li><a href="<?= htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8') ?>">Home</a></li>
                    <li><i class="bi bi-chevron-right" aria-hidden="true"></i><a href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Shop</a></li>
                    <?php if (!empty($product['category_slug'])): ?>
                        <li><i class="bi bi-chevron-right" aria-hidden="true"></i><a href="<?= htmlspecialchars(app_url('shop.php') . '?category=' . rawurlencode((string) $product['category_slug']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $product['category_name'], ENT_QUOTES, 'UTF-8') ?></a></li>
                    <?php endif; ?>
                    <li><i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page"><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></span></li>
                </ol>
            </nav>

            <div class="product-detail-layout">
                <div class="product-detail-image">
                    <?php if ($imageUrl !== null): ?>
                        <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>">
                    <?php else: ?>
                        <div class="product-detail-no-image" role="img" aria-label="No image available">No image available</div>
                    <?php endif; ?>
                </div>

                <div class="product-detail-content">
                    <div class="product-detail-header">
                        <?php if ((int) $product['is_featured'] === 1): ?>
                            <span class="product-detail-featured">Featured</span>
                        <?php endif; ?>
                        <a class="product-detail-back-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">
                            <span class="ri-arrow-left-line" aria-hidden="true"></span>
                            Back to Shop
                        </a>
                    </div>

                    <h1><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></h1>
                    <p class="product-detail-price"><?= htmlspecialchars(format_usd_cents($priceCents), ENT_QUOTES, 'UTF-8') ?></p>

                    <p class="product-detail-stock<?= $stockQuantity === 0 ? ' out-of-stock' : '' ?>">
                        <?= $stockQuantity === 0 ? 'Out of Stock' : 'In Stock - ' . $stockQuantity . ' available' ?>
                    </p>

                    <div class="product-detail-description">
                        <h2>Description</h2>
                        <p><?= $description !== '' ? nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8')) : 'No description available.' ?></p>
                    </div>

                    <dl class="product-detail-meta">
                        <div>
                            <dt>Category</dt>
                            <dd><a href="<?= htmlspecialchars(app_url('shop.php') . '?category=' . rawurlencode((string) $product['category_slug']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $product['category_name'], ENT_QUOTES, 'UTF-8') ?></a></dd>
                        </div>
                        <div>
                            <dt>SKU</dt>
                            <dd><?= htmlspecialchars((string) $product['sku'], ENT_QUOTES, 'UTF-8') ?></dd>
                        </div>
                    </dl>
                    <?php if (!$canShop): ?>
                        <p class="product-detail-unavailable">Catalogue preview. Shopping is not available for administrator accounts.</p>
                    <?php elseif ($stockQuantity > 0): ?>
                        <form class="product-detail-cart-form" method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                            <input type="hidden" name="add_token" value="<?= cart_add_token((int) $product['id']) ?>">
                            <div class="product-detail-quantity">
                                <label for="product-quantity">Quantity</label>
                                <input id="product-quantity" type="number" name="quantity" min="1" max="<?= min(CART_MAX_QUANTITY, $stockQuantity) ?>" value="1">
                            </div>
                            <button class="btn" type="submit">Add to Cart</button>
                        </form>
                    <?php else: ?>
                        <p class="product-detail-unavailable">This product is currently unavailable. Please check back later.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($relatedProducts !== []): ?>
                <section class="products related-products">
                    <h2 class="title">
                        <span>More From This Category</span>
                    </h2>
                    <div class="box-container">
                        <?php foreach ($relatedProducts as $relatedProduct): ?>
                            <?php
                            $relatedProductUrl = app_url('product.php') . '?slug=' . rawurlencode((string) $relatedProduct['slug']);
                            $relatedImagePath = $relatedProduct['image_path'] ?? null;
                            $relatedImageUrl = resolve_product_image_path($relatedImagePath);
                            $relatedPriceCents = money_to_cents((string) $relatedProduct['price']);
                            $relatedStock = (int) ($relatedProduct['stock_quantity'] ?? 0);
                            ?>
                            <div class="box">
                                <div class="image">
                                    <div class="icons">
                                        <?php if ($canShop && $relatedStock > 0): ?>
                                        <form method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" class="product-card-cart-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="add">
                                            <input type="hidden" name="product_id" value="<?= (int) $relatedProduct['id'] ?>">
                                            <input type="hidden" name="add_token" value="<?= cart_add_token((int) $relatedProduct['id']) ?>">
                                            <input type="hidden" name="quantity" value="1">
                                            <button type="submit" class="ri-shopping-cart-line" aria-label="Add <?= htmlspecialchars((string) $relatedProduct['name'], ENT_QUOTES, 'UTF-8') ?> to cart" title="Add to cart"<?= $relatedStock < 1 ? ' disabled' : '' ?>></button>
                                        </form>
                                        <?php endif; ?>
                                        <a href="<?= htmlspecialchars($relatedProductUrl, ENT_QUOTES, 'UTF-8') ?>" class="ri-eye-line" aria-label="View <?= htmlspecialchars((string) $relatedProduct['name'], ENT_QUOTES, 'UTF-8') ?>" title="View product"></a>
                                    </div>
                                    <a href="<?= htmlspecialchars($relatedProductUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="View <?= htmlspecialchars((string) $relatedProduct['name'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?php if ($relatedImageUrl !== null): ?>
                                            <img src="<?= htmlspecialchars($relatedImageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $relatedProduct['name'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?php else: ?>
                                            <div class="no-image" role="img" aria-label="No image available">No image available</div>
                                        <?php endif; ?>
                                    </a>
                                </div>
                                <div class="content">
                                    <div class="price"><?= htmlspecialchars(format_usd_cents($relatedPriceCents), ENT_QUOTES, 'UTF-8') ?></div>
                                    <h3><a href="<?= htmlspecialchars($relatedProductUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $relatedProduct['name'], ENT_QUOTES, 'UTF-8') ?></a></h3>
                                    <p class="product-stock-status<?= $relatedStock === 0 ? ' out-of-stock' : '' ?>"><?= $relatedStock === 0 ? 'Out of stock' : 'In stock' ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
        </section>
    </main>

    <?php include(__DIR__ . '/../components/footer.php'); ?>

    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
