<?php
$acceptsProductUpload = true;
require __DIR__ . '/../../../app/bootstrap.php';
require_once __DIR__ . '/../../../app/product_image.php';
require_once __DIR__ . '/../../../app/product_validation.php';

require_admin();
$adminActiveSection = 'products';

$productId = isset($_GET['id']) && is_string($_GET['id'])
    ? filter_var($_GET['id'], FILTER_VALIDATE_INT)
    : false;

if ($productId === false || $productId < 1) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$productStatement = $pdo->prepare(
    'SELECT
        id,
        category_id,
        sku,
        name,
        slug,
        description,
        price,
        stock_quantity,
        image_path,
        is_active,
        is_featured
    FROM products
    WHERE id = :id
    LIMIT 1'
);
$productStatement->execute(['id' => $productId]);
$product = $productStatement->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$categories = $pdo->query(
    'SELECT id, name
     FROM categories
     WHERE is_active = 1
     ORDER BY name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$currentCategoryIsListed = false;
foreach ($categories as $category) {
    if ((int) $category['id'] === (int) $product['category_id']) {
        $currentCategoryIsListed = true;
        break;
    }
}

if (!$currentCategoryIsListed) {
    $currentCategoryStatement = $pdo->prepare(
        'SELECT id, name
         FROM categories
         WHERE id = :id
         LIMIT 1'
    );
    $currentCategoryStatement->execute(['id' => (int) $product['category_id']]);
    $currentCategory = $currentCategoryStatement->fetch(PDO::FETCH_ASSOC);
    if ($currentCategory) {
        $currentCategory['name'] .= ' (inactive)';
        $categories[] = $currentCategory;
    }
}

$errors = [];
$categoryId = (string) $product['category_id'];
$sku = (string) $product['sku'];
$name = (string) $product['name'];
$slug = (string) $product['slug'];
$description = (string) ($product['description'] ?? '');
$price = (string) $product['price'];
$stockQuantity = (string) $product['stock_quantity'];
$originalStockQuantity = (string) $product['stock_quantity'];
$stockBaselineDisplay = $originalStockQuantity;
$imagePath = (string) ($product['image_path'] ?? '');
$previewImage = resolve_product_image_path($imagePath);
$isActive = (string) $product['is_active'];
$isFeatured = (string) $product['is_featured'];
$trackStock = stock_automatic_tracking_enabled($config);
$submittedStockOperation = $_POST['stock_operation'] ?? null;
$stockOperation = $trackStock
    ? (stock_operation_id_is_valid($submittedStockOperation) ? $submittedStockOperation : stock_generate_operation_id())
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        exit;
    }

    $categoryId = isset($_POST['category_id']) && is_string($_POST['category_id']) ? trim($_POST['category_id']) : '';
    $sku = isset($_POST['sku']) && is_string($_POST['sku']) ? trim($_POST['sku']) : '';
    $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
    $slug = isset($_POST['slug']) && is_string($_POST['slug']) ? trim($_POST['slug']) : '';
    $description = isset($_POST['description']) && is_string($_POST['description']) ? trim($_POST['description']) : '';
    $price = isset($_POST['price']) && is_string($_POST['price']) ? trim($_POST['price']) : '';
    $stockQuantity = isset($_POST['stock_quantity']) && is_string($_POST['stock_quantity']) ? trim($_POST['stock_quantity']) : '';
    $stockBaseline = isset($_POST['stock_quantity_original']) && is_string($_POST['stock_quantity_original']) ? trim($_POST['stock_quantity_original']) : '';
    $stockBaselineDisplay = isset($_POST['stock_quantity_original']) && is_string($_POST['stock_quantity_original'])
        ? $_POST['stock_quantity_original']
        : $stockBaselineDisplay;
    $isActive = isset($_POST['is_active']) && is_string($_POST['is_active']) ? $_POST['is_active'] : '';
    $isFeatured = isset($_POST['is_featured']) && is_string($_POST['is_featured']) ? $_POST['is_featured'] : '';

    $categoryIdValue = filter_var($categoryId, FILTER_VALIDATE_INT);
    if ($categoryIdValue === false || $categoryIdValue < 1) {
        $errors[] = 'Please choose a valid category.';
    }

    $productErrors = validate_product_fields($sku, $name, $slug, $description, $price, $stockQuantity);
    $errors = array_merge($errors, array_values($productErrors));
    $stockQuantityValue = product_stock_value($stockQuantity);

    $stockBaselineValue = product_stock_value($stockBaseline);
    if ($stockBaselineValue === null) {
        $errors[] = 'The product stock baseline is invalid. It must be a whole number between 0 and 4,294,967,295.';
    }
    $stockWasIntentionallyEdited = $stockQuantityValue !== $stockBaselineValue;
    $recordStockEdit = $trackStock && $stockWasIntentionallyEdited;
    if ($recordStockEdit && !stock_operation_id_is_valid($submittedStockOperation)) {
        $errors[] = 'Review the stock quantity and submit the form again.';
    }

    if (!in_array($isActive, ['0', '1'], true)) {
        $errors[] = 'Please choose a valid product status.';
    }

    if (!in_array($isFeatured, ['0', '1'], true)) {
        $errors[] = 'Please choose Yes or No for Featured.';
    }

    if (!isset($productErrors['sku'])) {
        $skuStatement = $pdo->prepare(
            'SELECT id
             FROM products
             WHERE sku = :sku
             AND id != :id
             LIMIT 1'
        );
        $skuStatement->execute(['sku' => $sku, 'id' => $productId]);
        if ($skuStatement->fetch(PDO::FETCH_ASSOC)) {
            $errors[] = 'Product SKU already exists.';
        }
    }

    if (!isset($productErrors['slug'])) {
        $slugStatement = $pdo->prepare(
            'SELECT id
             FROM products
             WHERE slug = :slug
             AND id != :id
             LIMIT 1'
        );
        $slugStatement->execute(['slug' => $slug, 'id' => $productId]);
        if ($slugStatement->fetch(PDO::FETCH_ASSOC)) {
            $errors[] = 'Product slug already exists.';
        }
    }

    if ($errors === []) {
        $newImagePath = null;
        try {
            $newImagePath = store_product_image($_FILES['image'] ?? [], $config['PRODUCT_IMAGE_PHP_CLI'] ?? null);
        } catch (RuntimeException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            $errors[] = 'The image could not be uploaded. Please try again.';
        }

        if ($errors === []) {
            $replacedImagePath = null;
            $commitAttempted = false;
            $committed = false;
            $transactionStarted = false;
            $rolledBack = false;
            try {
                if ($recordStockEdit) {
                    stock_require_provenance($pdo);
                }
                if (!$pdo->beginTransaction()) {
                    throw new RuntimeException('Product update transaction could not be started.');
                }
                $transactionStarted = true;
                $actor = $recordStockEdit ? stock_lock_actor($pdo, (int) $_SESSION['user_id'], 'admin') : null;

                $currentStatement = $pdo->prepare(
                    'SELECT stock_quantity, image_path, category_id
                     FROM products
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $currentStatement->execute(['id' => $productId]);
                $currentProduct = $currentStatement->fetch(PDO::FETCH_ASSOC);
                if ($currentProduct === false) {
                    $errors[] = 'This product was deleted by another administrator. Your changes were not saved.';
                } elseif ($stockWasIntentionallyEdited && (string) $currentProduct['stock_quantity'] !== $stockBaselineValue) {
                    $errors[] = 'Stock changed after this form was opened. Review the current quantity and save again with the updated value.';
                } elseif (!product_category_assignable($pdo, $categoryIdValue, (int) $currentProduct['category_id'])) {
                    $errors[] = 'Please choose an active category or keep the current category.';
                } else {
                    $updateFields = [
                        'category_id = :category_id',
                        'sku = :sku',
                        'name = :name',
                        'slug = :slug',
                        'description = :description',
                        'price = :price',
                        'is_active = :is_active',
                        'is_featured = :is_featured',
                    ];
                    $updateBindings = [
                        'category_id' => $categoryIdValue,
                        'sku' => $sku,
                        'name' => $name,
                        'slug' => $slug,
                        'description' => $description,
                        'price' => $price,
                        'is_active' => (int) $isActive,
                        'is_featured' => (int) $isFeatured,
                        'id' => $productId,
                    ];

                    if ($newImagePath !== null) {
                        $replacedImagePath = is_string($currentProduct['image_path']) ? $currentProduct['image_path'] : null;
                        $updateFields[] = 'image_path = :image_path';
                        $updateBindings['image_path'] = $newImagePath;
                    }

                    if ($stockWasIntentionallyEdited) {
                        $updateFields[] = 'stock_quantity = :stock_quantity';
                        $updateBindings['stock_quantity'] = $stockQuantityValue;
                    }

                    // The locked row proves the product exists, so zero affected rows is a valid no-op.
                    $query = 'UPDATE products SET ' . implode(', ', $updateFields) . ' WHERE id = :id';
                    $updateStatement = $pdo->prepare($query);
                    $updateStatement->execute($updateBindings);
                    if ($actor !== null) {
                        stock_record_automatic_movement(
                            $pdo,
                            $actor,
                            ['id' => $productId, 'name' => $name, 'sku' => $sku],
                            (int) $currentProduct['stock_quantity'],
                            (int) $stockQuantityValue,
                            'admin_stock_edit',
                            stock_automatic_operation_id('admin_stock_edit', $productId, $stockOperation)
                        );
                    }
                }

                if ($errors === []) {
                    $commitAttempted = true;
                    if (!$pdo->commit()) {
                        throw new RuntimeException('Product update commit could not be confirmed.');
                    }
                    $committed = true;
                } else {
                    $rolledBack = stock_rollback_confirmed($pdo);
                    if (!$rolledBack) {
                        throw new RuntimeException('Product update rollback could not be confirmed.');
                    }
                }
            } catch (Throwable $exception) {
                error_log('Product update failed (' . get_class($exception) . ').');
                $rolledBack = !$transactionStarted || stock_rollback_confirmed($pdo);
                if ($commitAttempted || !$rolledBack) {
                    $errors[] = 'The database did not confirm whether this update was saved. Reload the product and review its current details before trying again.';
                } else {
                    $errors[] = product_duplicate_error($exception) ?? ($stockWasIntentionallyEdited
                        ? 'The product could not be safely updated. Please review the stock and try again.'
                        : 'The product could not be updated. Please try again.');
                }
            }

            // An uncertain update can reference either image. Cleanup requires a confirmed write outcome.
            if ($newImagePath !== null && !$committed) {
                if ($commitAttempted || !$rolledBack) {
                    // A lost COMMIT acknowledgement may still have saved this path; keep the file.
                    error_log('Product update commit unconfirmed; kept new upload ' . $newImagePath . ' for product ' . $productId);
                } else {
                    delete_product_image($newImagePath);
                }
            }

            if ($committed) {
                if ($newImagePath !== null && $replacedImagePath !== null && $replacedImagePath !== $newImagePath) {
                    delete_unreferenced_product_image($pdo, $replacedImagePath);
                }

                header('Location: index.php?updated=1');
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Product | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-product-edit">
            <header class="admin-dash-header admin-orders-header">
                <div>
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Edit Product</h1>
                </div>
            </header>

            <section class="admin-panel admin-product-card">
                <?php if ($errors !== []): ?>
                    <ul class="admin-product-errors">
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <form class="admin-product-form" method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <?php if ($trackStock): ?>
                        <input type="hidden" name="stock_operation" value="<?= htmlspecialchars($stockOperation, ENT_QUOTES, 'UTF-8') ?>">
                    <?php endif; ?>
                    <div class="admin-product-field">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id" required>
                            <option value="">Choose a category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= htmlspecialchars((string) $category['id'], ENT_QUOTES, 'UTF-8') ?>"<?= $categoryId === (string) $category['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $category['name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="admin-product-field">
                        <label for="sku">SKU</label>
                        <input type="text" id="sku" name="sku" value="<?= htmlspecialchars($sku, ENT_QUOTES, 'UTF-8') ?>" maxlength="50" aria-describedby="sku-help" required>
                        <p id="sku-help" class="admin-pay-note">Unique inventory code for each product.<br>Example: FM-CAT-SOF-001.</p>
                    </div>

                    <div class="admin-product-field">
                        <label for="name">Product Name</label>
                        <input type="text" id="name" name="name" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <div class="admin-product-field">
                        <label for="slug">Slug</label>
                        <input type="text" id="slug" name="slug" value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>" maxlength="200" aria-describedby="slug-help" required>
                        <p id="slug-help" class="admin-pay-note">Product URL identifier using lowercase letters, numbers and hyphens.<br>Example: modern-fabric-sofa.</p>
                    </div>

                    <div class="admin-product-field admin-product-field-wide">
                        <label for="description">Description</label>
                        <textarea id="description" name="description"><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>

                    <div class="admin-product-field">
                        <label for="price">Price</label>
                        <input type="number" id="price" name="price" min="0" step="0.01" value="<?= htmlspecialchars($price, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <input type="hidden" name="stock_quantity_original" value="<?= htmlspecialchars($stockBaselineDisplay, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="admin-product-field">
                        <label for="stock_quantity">Stock Quantity</label>
                        <?php if ($originalStockQuantity !== product_stock_value($stockQuantity)): ?>
                            <p class="admin-product-stock-warning">Current stock in database: <?= htmlspecialchars($originalStockQuantity, ENT_QUOTES, 'UTF-8') ?>. Review before saving a replacement quantity.</p>
                        <?php endif; ?>
                        <input type="number" id="stock_quantity" name="stock_quantity" min="0" step="1" value="<?= htmlspecialchars($stockQuantity, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <div class="admin-product-field admin-product-field-wide admin-product-image-field">
                        <div class="admin-product-current-image">
                            <p class="admin-product-image-label">Current Image</p>
                            <?php if ($previewImage !== null): ?>
                                <img src="<?= htmlspecialchars(app_url($previewImage), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">
                            <?php else: ?>
                                <span class="admin-product-image-empty">No image</span>
                            <?php endif; ?>
                        </div>
                        <div class="admin-product-image-upload">
                            <label for="image">Replace Image (Optional)</label>
                            <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp">
                            <?php if ($imagePath !== ''): ?>
                                <p class="admin-product-image-help">Leave empty to keep the current image.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="admin-product-field">
                        <label for="is_active">Status</label>
                        <select id="is_active" name="is_active" required>
                            <option value="1"<?= $isActive === '1' ? ' selected' : '' ?>>Active</option>
                            <option value="0"<?= $isActive === '0' ? ' selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="admin-product-field">
                        <label for="is_featured">Featured</label>
                        <select id="is_featured" name="is_featured" required>
                            <option value="1"<?= $isFeatured === '1' ? ' selected' : '' ?>>Yes</option>
                            <option value="0"<?= $isFeatured === '0' ? ' selected' : '' ?>>No</option>
                        </select>
                    </div>

                    <div class="admin-product-actions admin-product-field-wide">
                        <a class="admin-btn admin-btn-secondary" href="index.php"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Products</a>
                        <button class="admin-btn admin-btn-primary" type="submit">Update Product</button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
