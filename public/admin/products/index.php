<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'products';

$statusOptions = ['' => 'All Products', 'active' => 'Active', 'inactive' => 'Inactive'];
$searchMaxLength = 100;

$selectedStatus = isset($_GET['status']) && is_string($_GET['status']) && array_key_exists($_GET['status'], $statusOptions)
    ? $_GET['status']
    : '';

$searchTerm = isset($_GET['search']) && is_string($_GET['search']) && mb_check_encoding($_GET['search'], 'UTF-8')
    ? mb_substr(trim($_GET['search']), 0, $searchMaxLength, 'UTF-8')
    : '';

$conditions = [];
$params = [];

if ($selectedStatus !== '') {
    $conditions[] = 'products.is_active = :is_active';
    $params[':is_active'] = $selectedStatus === 'active' ? 1 : 0;
}

if ($searchTerm !== '') {
    // "!" is the LIKE escape character so user-entered %, _ and ! match literally.
    $likeTerm = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchTerm) . '%';
    $conditions[] = "(products.name LIKE :search_name ESCAPE '!' OR products.sku LIKE :search_sku ESCAPE '!')";
    $params[':search_name'] = $likeTerm;
    $params[':search_sku'] = $likeTerm;
}

$filtersActive = $conditions !== [];

$productStatement = $pdo->prepare(
    'SELECT
        products.id,
        products.sku,
        products.name,
        products.price,
        products.stock_quantity,
        products.image_path,
        products.is_active,
        products.is_featured,
        products.created_at,
        categories.name AS category_name
    FROM products
    JOIN categories ON products.category_id = categories.id'
    . ($filtersActive ? ' WHERE ' . implode(' AND ', $conditions) : '')
    . ' ORDER BY products.id ASC'
);
$productStatement->execute($params);
$products = $productStatement->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Product Management</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main">
            <header class="admin-dash-header admin-orders-header admin-page-hero admin-products-hero">
                <div class="admin-page-hero-copy">
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Product Management</h1>
                    <div class="admin-toolbar">
                        <a class="admin-dashboard-link" href="../index.php">Dashboard</a>
                        <a class="admin-btn admin-btn-primary" href="create.php">Add New Product</a>
                    </div>
                </div>
            </header>

            <section class="admin-panel admin-management-list admin-product-list">

                <?php if (($_GET['created'] ?? '') === '1'): ?>
                    <p class="admin-message admin-message-success">Product created successfully.</p>
                <?php endif; ?>
                <?php if (($_GET['updated'] ?? '') === '1'): ?>
                    <p class="admin-message admin-message-success">Product updated successfully.</p>
                <?php endif; ?>
                <?php if (($_GET['deleted'] ?? '') === '1'): ?>
                    <p class="admin-message admin-message-success">Product deleted successfully.</p>
                <?php endif; ?>
                <?php if (($_GET['delete_blocked'] ?? '') === '1'): ?>
                    <p class="admin-message admin-message-warning">This product is protected by order or inventory history. Deactivate it to remove it from the storefront.</p>
                <?php endif; ?>
                <?php if (($_GET['delete_error'] ?? '') === 'commerce_setup'): ?>
                    <p class="admin-message admin-message-error">Product deletion was not attempted because the commerce database setup is incomplete or incompatible.</p>
                <?php elseif (($_GET['delete_error'] ?? '') === 'check_failed'): ?>
                    <p class="admin-message admin-message-error">Product deletion could not be checked safely. Please try again later.</p>
                <?php elseif (($_GET['delete_error'] ?? '') === 'delete_failed'): ?>
                    <p class="admin-message admin-message-error">Product deletion could not be completed. The product and its image were kept.</p>
                <?php elseif (($_GET['delete_error'] ?? '') === 'unconfirmed'): ?>
                    <p class="admin-message admin-message-error">The database did not confirm whether the product was deleted. Its image was kept. Refresh the list to check the current state.</p>
                <?php endif; ?>

                <form method="get" action="index.php" class="admin-filter-form admin-product-filters" role="search">
                    <div class="admin-product-filter-field">
                        <label for="product-status">Status</label>
                        <select id="product-status" name="status">
                            <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                                <option value="<?= htmlspecialchars($statusValue, ENT_QUOTES, 'UTF-8') ?>"<?= $selectedStatus === $statusValue ? ' selected' : '' ?>><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-product-filter-field admin-product-filter-search">
                        <label for="product-search">Search Products</label>
                        <input type="search" id="product-search" name="search" value="<?= htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search by Product Name or SKU" maxlength="<?= $searchMaxLength ?>">
                    </div>
                    <button class="admin-btn admin-btn-primary" type="submit">Search</button>
                    <?php if ($filtersActive): ?>
                        <a class="admin-product-filter-clear" href="index.php">Clear Filters</a>
                    <?php endif; ?>
                </form>

                <p class="admin-search-help">Examples: Sofa, Desk, Table, or SKU FM-CAT-SOF-002</p>

                <?php if ($products === []): ?>
                    <p class="admin-empty"><?= $filtersActive ? 'No products match the selected filters.' : 'No products found.' ?></p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table admin-record-table" role="table" aria-label="Product management">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader" scope="col">Product</th>
                                    <th role="columnheader" scope="col">SKU</th>
                                    <th role="columnheader" scope="col" class="admin-col-number">ID</th>
                                    <th role="columnheader" scope="col">Category</th>
                                    <th role="columnheader" scope="col" class="admin-col-money">Price</th>
                                    <th role="columnheader" scope="col">Stock</th>
                                    <th role="columnheader" scope="col">Status</th>
                                    <th role="columnheader" scope="col">Featured</th>
                                    <th role="columnheader" scope="col">Created At</th>
                                    <th role="columnheader" scope="col" class="admin-col-actions">Actions</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                <?php foreach ($products as $product): ?>
                                    <tr role="row">
                                        <th role="rowheader" scope="row" class="admin-record-title">
                                            <div class="admin-product-identity">
                                                <?php $displayImagePath = resolve_product_image_path((string) ($product['image_path'] ?? '')); ?>
                                                <?php if ($displayImagePath !== null): ?>
                                                    <img class="product-image" src="<?= htmlspecialchars('../../' . $displayImagePath, ENT_QUOTES, 'UTF-8') ?>" alt="">
                                                <?php else: ?>
                                                    <span class="admin-no-image">No image</span>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        </th>
                                        <td role="cell" class="admin-col-sku"><span class="admin-record-label" aria-hidden="true">SKU</span><?= htmlspecialchars((string) $product['sku'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-col-number"><span class="admin-record-label" aria-hidden="true">ID</span><?= (int) $product['id'] ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Category</span><?= htmlspecialchars((string) $product['category_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-col-money"><span class="admin-record-label" aria-hidden="true">Price</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $product['price'])), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-col-stock"><span class="admin-record-label" aria-hidden="true">Stock</span>
                                            <span class="admin-col-number"><?= (int) $product['stock_quantity'] ?></span>
                                            <?php if ((int) $product['is_active'] === 1 && (int) $product['stock_quantity'] === 0): ?>
                                                <span class="admin-status admin-status-out-of-stock">Out of Stock</span>
                                            <?php endif; ?>
                                        </td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Status</span>
                                            <span class="admin-status <?= (int) $product['is_active'] === 1 ? 'admin-status-active' : 'admin-status-inactive' ?>">
                                                <?= (int) $product['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                            </span>
                                        </td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Featured</span><?php if ((int) $product['is_featured'] === 1): ?><span class="admin-status">Yes</span><?php else: ?>No<?php endif; ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Created at</span><?= htmlspecialchars((string) $product['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-record-actions admin-col-actions">
                                            <div class="admin-actions">
                                                <a class="admin-icon-btn" href="edit.php?id=<?= (int) $product['id'] ?>" aria-label="<?= htmlspecialchars('Edit product ' . $product['name'], ENT_QUOTES, 'UTF-8') ?>" title="Edit">
                                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                                        <path d="M12 20h9"></path>
                                                        <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"></path>
                                                    </svg>
                                                    <span class="admin-record-action-text" aria-hidden="true">Edit</span>
                                                </a>
                                                <form method="post" action="delete.php" onsubmit="return confirm('Are you sure you want to delete this product?');">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                                    <button type="submit" class="admin-icon-btn admin-icon-delete" aria-label="<?= htmlspecialchars('Delete product ' . $product['name'], ENT_QUOTES, 'UTF-8') ?>" title="Delete">
                                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                                            <path d="M3 6h18"></path>
                                                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"></path>
                                                            <path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                                            <line x1="10" y1="11" x2="10" y2="17"></line>
                                                            <line x1="14" y1="11" x2="14" y2="17"></line>
                                                        </svg>
                                                        <span class="admin-record-action-text" aria-hidden="true">Delete</span>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script>
        document.getElementById('product-status').addEventListener('change', function () {
            this.form.requestSubmit();
        });
    </script>
</body>
</html>
