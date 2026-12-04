<?php
$acceptsProductUpload = true;
require __DIR__ . '/../../../app/bootstrap.php';
require_once __DIR__ . '/../../../app/product_image.php';
require_once __DIR__ . '/../../../app/product_validation.php';

require_admin();
$adminActiveSection = 'products';

$categories = $pdo->query(
    'SELECT id, name
     FROM categories
     WHERE is_active = 1
     ORDER BY name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$errors = [];
$categoryId = '';
$sku = '';
$name = '';
$slug = '';
$description = '';
$price = '';
$stockQuantity = '';
$imagePath = null;
$isActive = '1';
$isFeatured = '0';
$trackStock = stock_automatic_tracking_enabled($config);
$submittedStockOperation = $_POST['stock_operation'] ?? null;
$stockOperation = $trackStock
    ? (stock_operation_id_is_valid($submittedStockOperation) ? $submittedStockOperation : stock_generate_operation_id())
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh and try again.');
    }

    $categoryId = isset($_POST['category_id']) && is_string($_POST['category_id']) ? trim($_POST['category_id']) : '';
    $sku = isset($_POST['sku']) && is_string($_POST['sku']) ? trim($_POST['sku']) : '';
    $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
    $slug = isset($_POST['slug']) && is_string($_POST['slug']) ? trim($_POST['slug']) : '';
    $description = isset($_POST['description']) && is_string($_POST['description']) ? trim($_POST['description']) : '';
    $price = isset($_POST['price']) && is_string($_POST['price']) ? trim($_POST['price']) : '';
    $stockQuantity = isset($_POST['stock_quantity']) && is_string($_POST['stock_quantity']) ? trim($_POST['stock_quantity']) : '';
    $isActive = isset($_POST['is_active']) && is_string($_POST['is_active']) ? $_POST['is_active'] : '';
    $isFeatured = isset($_POST['is_featured']) && is_string($_POST['is_featured']) ? $_POST['is_featured'] : '';

    $categoryIdValue = filter_var($categoryId, FILTER_VALIDATE_INT);
    if ($categoryIdValue === false || $categoryIdValue < 1) {
        $errors[] = 'Please choose a valid category.';
    }

    $productErrors = validate_product_fields($sku, $name, $slug, $description, $price, $stockQuantity);
    $errors = array_merge($errors, array_values($productErrors));
    $stockQuantityValue = product_stock_value($stockQuantity);
    $recordInitialStock = $trackStock && $stockQuantityValue !== null && $stockQuantityValue !== '0';
    if ($recordInitialStock && !stock_operation_id_is_valid($submittedStockOperation)) {
        $errors[] = 'Review the initial stock and submit the form again.';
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
             LIMIT 1'
        );
        $skuStatement->execute(['sku' => $sku]);
        if ($skuStatement->fetch(PDO::FETCH_ASSOC)) {
            $errors[] = 'Product SKU already exists.';
        }
    }

    if (!isset($productErrors['slug'])) {
        $slugStatement = $pdo->prepare(
            'SELECT id
             FROM products
             WHERE slug = :slug
             LIMIT 1'
        );
        $slugStatement->execute(['slug' => $slug]);
        if ($slugStatement->fetch(PDO::FETCH_ASSOC)) {
            $errors[] = 'Product slug already exists.';
        }
    }

    if ($errors === []) {
        try {
            $imagePath = store_product_image($_FILES['image'] ?? [], $config['PRODUCT_IMAGE_PHP_CLI'] ?? null);
        } catch (RuntimeException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            $errors[] = 'The image could not be uploaded. Please try again.';
        }

        if ($errors === []) {
            $commitAttempted = false;
            $transactionStarted = false;
            try {
                $actor = null;
                if ($recordInitialStock) {
                    stock_require_provenance($pdo);
                }
                if (!$pdo->beginTransaction()) {
                    throw new RuntimeException('Product creation transaction could not be started.');
                }
                $transactionStarted = true;
                if ($recordInitialStock) {
                    $actor = stock_lock_actor($pdo, (int) $_SESSION['user_id'], 'admin');
                }
                if (!product_category_assignable($pdo, $categoryIdValue)) {
                    $errors[] = 'Please choose an active category.';
                    throw new RuntimeException('Product category assignment was rejected.');
                }
                $insertStatement = $pdo->prepare(
                    'INSERT INTO products (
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
                    )
                    VALUES (
                        :category_id,
                        :sku,
                        :name,
                        :slug,
                        :description,
                        :price,
                        :stock_quantity,
                        :image_path,
                        :is_active,
                        :is_featured
                    )'
                );
                $insertStatement->execute([
                    'category_id' => $categoryIdValue,
                    'sku' => $sku,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'price' => $price,
                    'stock_quantity' => $stockQuantityValue,
                    'image_path' => $imagePath,
                    'is_active' => (int) $isActive,
                    'is_featured' => (int) $isFeatured,
                ]);
                if ($actor !== null) {
                    $productId = (int) $pdo->lastInsertId();
                    stock_record_automatic_movement(
                        $pdo,
                        $actor,
                        ['id' => $productId, 'name' => $name, 'sku' => $sku],
                        0,
                        (int) $stockQuantityValue,
                        'product_create',
                        stock_automatic_operation_id('product_create', (int) $actor['id'], $stockOperation)
                    );
                }
                $commitAttempted = true;
                if (!$pdo->commit()) {
                    throw new RuntimeException('Product creation commit could not be confirmed.');
                }
            } catch (Throwable $exception) {
                $rolledBack = !$transactionStarted || stock_rollback_confirmed($pdo);
                // The row may reference the upload until the write outcome can be confirmed.
                if ($commitAttempted || !$rolledBack) {
                    // A lost COMMIT acknowledgement may still have saved the uploaded image path.
                    $errors[] = 'The database did not confirm whether the product was saved. Check the product list before trying again.';
                    error_log('Product creation outcome could not be confirmed.');
                } else {
                    delete_product_image($imagePath);
                    if ($errors === []) {
                        $errors[] = product_duplicate_error($exception) ?? 'The product could not be saved. Please try again.';
                        error_log('Product creation failed (' . get_class($exception) . ').');
                    }
                }
            }

            if ($errors === []) {
                header('Location: index.php?created=1');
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
    <title>Create Product | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-product-create">
            <header class="admin-dash-header admin-orders-header">
                <div>
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Create Product</h1>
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

                    <div class="admin-product-field">
                        <label for="stock_quantity">Stock Quantity</label>
                        <input type="number" id="stock_quantity" name="stock_quantity" min="0" step="1" value="<?= htmlspecialchars($stockQuantity, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <div class="admin-product-field admin-product-field-wide">
                        <label for="image">Product Image (Optional)</label>
                        <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp">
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
                        <button class="admin-btn admin-btn-primary" type="submit">Create Product</button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
