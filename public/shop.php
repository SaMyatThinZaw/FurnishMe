<?php
require __DIR__ . '/../app/bootstrap.php';

$canShop = current_account_role() !== 'admin';
$cartProductQuantities = $canShop ? cart_quantities() : [];

$searchTerm = '';
if (isset($_GET['search']) && is_string($_GET['search']) && mb_check_encoding($_GET['search'], 'UTF-8')) {
    $searchTerm = mb_substr(trim($_GET['search']), 0, 100, 'UTF-8');
}

$categorySlug = '';
$invalidCategory = false;
if (isset($_GET['category']) && is_string($_GET['category'])) {
    $candidate = strtolower(trim($_GET['category']));
    if (preg_match('/\A[a-z0-9-]{1,150}\z/', $candidate)) {
        $categorySlug = $candidate;
    } else {
        $invalidCategory = $candidate !== '';
    }
}

$sortKey = 'default';
if (isset($_GET['sort']) && is_string($_GET['sort'])) {
    $candidateSort = trim($_GET['sort']);
    $validSortKeys = ['default', 'newest', 'name_asc', 'price_asc', 'price_desc'];
    if (in_array($candidateSort, $validSortKeys, true)) {
        $sortKey = $candidateSort;
    }
}

$inStockOnly = isset($_GET['in_stock']) && $_GET['in_stock'] === '1';

$pageInput = $_GET['page'] ?? '1';
$page = 1;
if (is_scalar($pageInput) && !is_array($pageInput) && trim((string) $pageInput) !== '') {
    $validatedPage = filter_var((string) $pageInput, FILTER_VALIDATE_INT);
    if ($validatedPage !== false && $validatedPage >= 1) {
        $page = (int) $validatedPage;
    }
}

$sortMap = [
    'default' => 'products.id ASC, products.created_at DESC, products.name ASC',
    'newest' => 'products.created_at DESC, products.id DESC',
    'name_asc' => 'products.name ASC, products.id ASC',
    'price_asc' => 'products.price ASC, products.id ASC',
    'price_desc' => 'products.price DESC, products.id DESC',
];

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

$categories = [];
$catalogError = null;
try {
    $categoriesStatement = $pdo->query(
        'SELECT id, name, slug
        FROM categories
        WHERE is_active = 1
        ORDER BY name ASC'
    );
    $categories = $categoriesStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Shop categories could not be loaded (' . get_class($exception) . ').');
    $catalogError = 'The catalogue is temporarily unavailable.';
}

$selectedCategory = null;
foreach ($categories as $category) {
    if (($category['slug'] ?? '') === $categorySlug) {
        $selectedCategory = $category;
        break;
    }
}

$productConditions = [
    'products.is_active = 1',
    'categories.is_active = 1',
];
$productParameters = [];

if ($searchTerm !== '') {
    // Limit plural variants to known catalogue terms; SKU always uses the original input.
    $variants = [
        'sofa' => 'sofas', 'sofas' => 'sofa', 'desk' => 'desks', 'desks' => 'desk',
        'chair' => 'chairs', 'chairs' => 'chair', 'office chair' => 'office chairs',
        'office chairs' => 'office chair', 'side table' => 'side tables',
        'side tables' => 'side table', 'wardrobe' => 'wardrobes', 'wardrobes' => 'wardrobe',
    ];
    $terms = [$searchTerm];
    $alias = $variants[mb_strtolower($searchTerm, 'UTF-8')] ?? null;
    if ($alias !== null) {
        $terms[] = $alias;
    }
    $searchConditions = [];
    foreach ($terms as $index => $term) {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
        foreach (['name' => 'products.name', 'description' => 'products.description', 'category' => 'categories.name'] as $field => $column) {
            $key = $field . '_search_' . $index;
            $searchConditions[] = $column . " LIKE :" . $key . " ESCAPE '!'";
            $productParameters[$key] = $pattern;
        }
        if ($index === 0) {
            $searchConditions[] = "products.sku LIKE :sku_search ESCAPE '!'";
            $productParameters['sku_search'] = $pattern;
        }
    }
    $productConditions[] = '(' . implode(' OR ', $searchConditions) . ')';
}

if ($invalidCategory) {
    $productConditions[] = '1 = 0';
} elseif ($categorySlug !== '') {
    $productConditions[] = 'categories.slug = :category_slug';
    $productParameters['category_slug'] = $categorySlug;
}

if ($inStockOnly) {
    $productConditions[] = 'products.stock_quantity > 0';
}

$whereClause = 'WHERE ' . implode(' AND ', $productConditions);
$totalCount = 0;
$pageSize = 12;
$products = [];
$totalPages = 1;

$buildShopUrl = function (int $targetPage) use ($searchTerm, $categorySlug, $sortKey, $inStockOnly): string {
    $params = [];
    if ($searchTerm !== '') {
        $params['search'] = $searchTerm;
    }
    if ($categorySlug !== '') {
        $params['category'] = $categorySlug;
    }
    if ($sortKey !== 'default') {
        $params['sort'] = $sortKey;
    }
    if ($inStockOnly) {
        $params['in_stock'] = '1';
    }
    $params['page'] = (string) $targetPage;

    return app_url('shop.php') . '?' . http_build_query($params) . '#shop-products';
};

try {
    $countStatement = $pdo->prepare(
        'SELECT COUNT(*)
        FROM products
        JOIN categories ON categories.id = products.category_id
        ' . $whereClause
    );
    $countStatement->execute($productParameters);
    $totalCount = (int) $countStatement->fetchColumn();

    $totalPages = $totalCount > 0 ? (int) ceil($totalCount / $pageSize) : 1;
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $pageSize;
    $sortSql = $sortMap[$sortKey] ?? $sortMap['default'];

    $productStatement = $pdo->prepare(
        'SELECT products.id, products.name, products.price, products.stock_quantity, products.image_path, products.slug,
            categories.name AS category_name
        FROM products
        JOIN categories ON products.category_id = categories.id
        ' . $whereClause . '
        ORDER BY ' . $sortSql . '
        LIMIT :limit OFFSET :offset'
    );
    $productStatement->bindValue(':limit', $pageSize, PDO::PARAM_INT);
    $productStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
    foreach ($productParameters as $key => $value) {
        $productStatement->bindValue(':' . $key, $value);
    }
    $productStatement->execute();
    $products = $productStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Shop products could not be loaded (' . get_class($exception) . ').');
    $catalogError = 'The catalogue is temporarily unavailable.';
    $products = [];
    $totalCount = 0;
    $page = 1;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shop | FurnishMe</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body class="shop-page storefront-page<?= $canShop ? ' customer-shopping' : '' ?>">
    <?php include(__DIR__ . '/../components/header.php'); ?>
    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <main class="shop-content storefront-main">
    <section class="storefront-page-header" aria-labelledby="shop-page-title">
        <div class="storefront-page-heading-row">
            <h1 class="storefront-page-title" id="shop-page-title">Shop Furniture</h1>
            <?php if (!$canShop): ?>
                <div class="shop-admin-tools storefront-page-actions" aria-label="Admin actions">
                    <a href="admin/categories/create.php" class="btn btn-secondary shop-admin-action">Add New Category</a>
                    <a href="admin/products/create.php" class="btn btn-secondary shop-admin-action">Add New Product</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="category shop-category" aria-labelledby="shop-category-heading">
        <h2 id="shop-category-heading" class="title">
            <span>Browse Categories</span>
        </h2>

        <div class="box-container shop-category-nav">
            <?php
            $allCategoriesUrl = app_url('shop.php');
            $allCategoryQuery = [];
            if ($sortKey !== 'default') {
                $allCategoryQuery['sort'] = $sortKey;
            }
            if ($inStockOnly) {
                $allCategoryQuery['in_stock'] = '1';
            }
            if ($allCategoryQuery !== []) {
                $allCategoriesUrl .= '?' . http_build_query($allCategoryQuery);
            }
            $allCategoriesUrl .= '#shop-products';
            ?>
            <a href="<?= htmlspecialchars($allCategoriesUrl, ENT_QUOTES, 'UTF-8') ?>" class="box category-all<?= $categorySlug === '' ? ' selected' : '' ?>"<?= $categorySlug === '' ? ' aria-current="page"' : '' ?>>
                <h3>All Furniture</h3>
            </a>

            <?php if ($catalogError !== null || count($categories) === 0): ?>
                <p class="shop-empty-state">No categories available.</p>
            <?php else: ?>
                <?php foreach ($categories as $category): ?>
                    <?php
                    $categoryParameters = ['category' => (string) ($category['slug'] ?? '')];
                    if ($sortKey !== 'default') {
                        $categoryParameters['sort'] = $sortKey;
                    }
                    if ($inStockOnly) {
                        $categoryParameters['in_stock'] = '1';
                    }
                    $categoryUrl = app_url('shop.php') . '?' . http_build_query($categoryParameters) . '#shop-products';
                    $isSelectedCategory = ($category['slug'] ?? '') === $categorySlug;
                    $categoryCardClass = $categoryCardClasses[(string) ($category['slug'] ?? '')] ?? '';
                    ?>
                    <a href="<?= htmlspecialchars($categoryUrl, ENT_QUOTES, 'UTF-8') ?>" class="box<?= $categoryCardClass !== '' ? ' ' . htmlspecialchars($categoryCardClass, ENT_QUOTES, 'UTF-8') : '' ?><?= $isSelectedCategory ? ' selected' : '' ?>"<?= $isSelectedCategory ? ' aria-current="page"' : '' ?>>
                        <img src="static/<?= htmlspecialchars($categoryIcons[(string) ($category['slug'] ?? '')] ?? 'categories/icon-1.png', ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) ($category['name'] ?? 'Category'), ENT_QUOTES, 'UTF-8') ?>">
                        <h3><?= htmlspecialchars((string) ($category['name'] ?? 'Unnamed category'), ENT_QUOTES, 'UTF-8') ?></h3>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <section id="shop-products" class="products shop-product-section" aria-labelledby="shop-product-heading">
        <div class="shop-products-header">
            <h2 id="shop-product-heading" class="title">
                <span><?= $searchTerm !== '' ? 'Search Results' : 'Shop Products' ?></span>
            </h2>
            <form method="get" class="shop-toolbar-form" action="<?= htmlspecialchars(app_url('shop.php') . '#shop-products', ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($categorySlug !== ''): ?>
                    <input type="hidden" name="category" value="<?= htmlspecialchars($categorySlug, ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>
                <?php if ($searchTerm !== ''): ?>
                    <input type="hidden" name="search" value="<?= htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>
                <div class="shop-sort-control">
                    <label class="shop-field-label" for="shop-sort-select">Sort By</label>
                    <select id="shop-sort-select" name="sort">
                        <option value="default"<?= $sortKey === 'default' ? ' selected' : '' ?>>Default</option>
                        <option value="newest"<?= $sortKey === 'newest' ? ' selected' : '' ?>>Newest</option>
                        <option value="name_asc"<?= $sortKey === 'name_asc' ? ' selected' : '' ?>>Name, A–Z</option>
                        <option value="price_asc"<?= $sortKey === 'price_asc' ? ' selected' : '' ?>>Price, low to high</option>
                        <option value="price_desc"<?= $sortKey === 'price_desc' ? ' selected' : '' ?>>Price, high to low</option>
                    </select>
                </div>
                <div class="shop-toolbar-actions">
                    <label class="shop-stock-toggle" for="shop-in-stock-only">
                        <input id="shop-in-stock-only" type="checkbox" name="in_stock" value="1"<?= $inStockOnly ? ' checked' : '' ?>>
                        In Stock Only
                    </label>
                    <noscript>
                        <button type="submit" class="btn shop-apply-fallback">Apply</button>
                    </noscript>
                    <?php if ($searchTerm !== '' || $categorySlug !== '' || $sortKey !== 'default' || $inStockOnly): ?>
                        <a href="<?= htmlspecialchars(app_url('shop.php') . '#shop-products', ENT_QUOTES, 'UTF-8') ?>" class="shop-clear-link">Clear Filters</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <script>
            (() => {
                const shopFilterForm = document.querySelector('.shop-toolbar-form');
                if (!shopFilterForm) {
                    return;
                }

                let submissionRequested = false;
                shopFilterForm.addEventListener('change', (event) => {
                    if (
                        submissionRequested
                        || !['shop-sort-select', 'shop-in-stock-only'].includes(event.target.id)
                    ) {
                        return;
                    }

                    submissionRequested = true;
                    shopFilterForm.requestSubmit();
                });
            })();
        </script>

        <?php if ($searchTerm !== ''): ?>
            <?php
            $clearSearchParameters = [];
            if ($categorySlug !== '') {
                $clearSearchParameters['category'] = $categorySlug;
            }
            if ($sortKey !== 'default') {
                $clearSearchParameters['sort'] = $sortKey;
            }
            if ($inStockOnly) {
                $clearSearchParameters['in_stock'] = '1';
            }
            $clearSearchUrl = app_url('shop.php');
            if ($clearSearchParameters !== []) {
                $clearSearchUrl .= '?' . http_build_query($clearSearchParameters);
            }
            ?>
            <div class="shop-search-status">
                <i class="bi bi-search" aria-hidden="true"></i>
                <p>Showing results for <strong>"<?= htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8') ?>"</strong></p>
                <?php if ($catalogError === null): ?>
                    <span class="shop-search-total"><?= (int) $totalCount ?> matching product<?= $totalCount === 1 ? '' : 's' ?></span>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($clearSearchUrl, ENT_QUOTES, 'UTF-8') ?>" class="shop-clear-search">Clear Search</a>
            </div>
        <?php endif; ?>

        <?php if ($categorySlug !== '' || $invalidCategory): ?>
            <div class="shop-filter-status">
                <p>Category: <strong><?= htmlspecialchars($selectedCategory['name'] ?? 'Unavailable category', ENT_QUOTES, 'UTF-8') ?></strong></p>
            </div>
        <?php endif; ?>

        <?php if ($catalogError !== null): ?>
            <p class="shop-empty-state"><?= htmlspecialchars($catalogError, ENT_QUOTES, 'UTF-8') ?></p>
        <?php elseif ($totalCount === 0): ?>
            <div class="shop-no-results">
                <i class="bi bi-search" aria-hidden="true"></i>
                <h3>No Products Found</h3>
                <p>We couldn't find any furniture matching your search. Try a different keyword or clear your filters.</p>
                <div class="shop-no-results-actions">
                    <a class="btn" href="<?= htmlspecialchars(app_url('shop.php') . '#shop-products', ENT_QUOTES, 'UTF-8') ?>">Browse All Furniture</a>
                    <?php if ($searchTerm !== '' && ($categorySlug !== '' || $sortKey !== 'default' || $inStockOnly)): ?>
                        <a class="shop-clear-search" href="<?= htmlspecialchars($clearSearchUrl . '#shop-products', ENT_QUOTES, 'UTF-8') ?>">Clear Search</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <?php
            $resultRangeStart = (($page - 1) * $pageSize) + 1;
            $resultRangeEnd = min($page * $pageSize, $totalCount);
            ?>
            <p class="shop-results-count">Showing <?= (int) $resultRangeStart ?>–<?= (int) $resultRangeEnd ?> of <?= (int) $totalCount ?> product<?= $totalCount === 1 ? '' : 's' ?></p>
            <div class="box-container shop-product-grid">
                <?php foreach ($products as $product): ?>
                    <?php
                    $productUrl = app_url('product.php') . '?slug=' . rawurlencode((string) $product['slug']);
                    $priceCents = money_to_cents((string) $product['price']);
                    $imagePath = $product['image_path'];
                    $imageUrl = resolve_product_image_path($imagePath);
                    $isOutOfStock = (int) $product['stock_quantity'] === 0;
                    ?>
                    <article class="box shop-product-card">
                        <div class="shop-product-media">
                            <a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="View <?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>">
                                <?php if ($imageUrl !== null): ?>
                                    <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>">
                                <?php else: ?>
                                    <div class="no-image" role="img" aria-label="No image available">No image available</div>
                                <?php endif; ?>
                            </a>
                        </div>
                        <div class="shop-product-body">
                            <h3><a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></a></h3>
                            <div class="price"><?= htmlspecialchars(format_usd_cents($priceCents), ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="shop-product-availability">
                                <p class="product-stock-status<?= $isOutOfStock ? ' out-of-stock' : '' ?>"><?= $isOutOfStock ? 'Out of stock' : 'In stock' ?></p>
                                <?php if ($canShop): ?>
                                    <?php $cartProductQuantity = (int) ($cartProductQuantities[(int) $product['id']] ?? 0); ?>
                                    <p class="shop-cart-indicator" data-cart-indicator data-product-id="<?= (int) $product['id'] ?>"<?= $cartProductQuantity > 0 ? '' : ' hidden' ?>><i class="ri-check-line" aria-hidden="true"></i><span data-cart-indicator-quantity><?= $cartProductQuantity ?></span> in Cart</p>
                                <?php endif; ?>
                            </div>
                            <div class="shop-product-actions">
                            <a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn shop-product-button shop-product-details-link" aria-label="View details for <?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>">View Details</a>
                            <?php if (!$isOutOfStock && $canShop): ?>
                            <form method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" class="product-card-cart-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="add">
                                <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                <input type="hidden" name="quantity" value="1">
                                <input type="hidden" name="add_token" value="<?= cart_add_token((int) $product['id']) ?>">
                                <button type="submit" class="btn shop-product-button" aria-label="Add <?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?> to cart" title="Add to cart">Add to Cart</button>
                                <p class="shop-cart-feedback" data-shop-cart-feedback role="status" aria-live="polite" aria-atomic="true"></p>
                            </form>
                            <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="shop-pagination" aria-label="Shop pagination">
                    <?php if ($page > 1): ?>
                        <a href="<?= htmlspecialchars($buildShopUrl($page - 1), ENT_QUOTES, 'UTF-8') ?>" aria-label="Previous page">Previous</a>
                    <?php else: ?>
                        <span aria-disabled="true">Previous</span>
                    <?php endif; ?>

                    <span class="shop-pagination-meta">Page <?= (int) $page ?> of <?= (int) $totalPages ?></span>

                    <?php if ($page < $totalPages): ?>
                        <a href="<?= htmlspecialchars($buildShopUrl($page + 1), ENT_QUOTES, 'UTF-8') ?>" aria-label="Next page">Next</a>
                    <?php else: ?>
                        <span aria-disabled="true">Next</span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    </main>

    <?php include(__DIR__ . '/../components/footer.php'); ?>
    <?php include(__DIR__ . '/../components/js.php'); ?>
    <script src="<?= htmlspecialchars(app_url('js/cart-request.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/cart-request.js') ?>"></script>
    <script src="<?= htmlspecialchars(app_url('js/shop-cart.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/shop-cart.js') ?>"></script>
</body>

</html>
