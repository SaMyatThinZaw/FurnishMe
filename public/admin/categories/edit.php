<?php
require __DIR__ . '/../../../app/bootstrap.php';
require_once __DIR__ . '/../../../app/category_validation.php';

require_admin();
$adminActiveSection = 'categories';

$idValue = $_GET['id'] ?? null;
$id = is_string($idValue)
    ? filter_var($idValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($id === false) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$statement = $pdo->prepare(
    'SELECT id, name, slug, description, is_active
    FROM categories
    WHERE id = :id
    LIMIT 1'
);
$statement->execute(['id' => $id]);
$category = $statement->fetch(PDO::FETCH_ASSOC);

if (!$category) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$error_message = '';
$name = (string) $category['name'];
$slug = (string) $category['slug'];
$description = (string) ($category['description'] ?? '');
$is_active = (string) $category['is_active'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        echo 'Invalid security token. Please refresh and try again.';
        exit;
    }

    $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
    $slug = isset($_POST['slug']) && is_string($_POST['slug']) ? trim($_POST['slug']) : '';
    $description = isset($_POST['description']) && is_string($_POST['description'])
        ? trim($_POST['description'])
        : '';
    $is_active = isset($_POST['is_active']) && is_string($_POST['is_active'])
        ? $_POST['is_active']
        : '';

    $error_message = category_validation_error($name, $slug, $description, $is_active) ?? '';
    if ($error_message === '') {
        $commitAttempted = false;
        try {
            if (!$pdo->beginTransaction()) {
                throw new RuntimeException('Category edit transaction could not start.');
            }
            $locked = $pdo->prepare('SELECT id FROM categories WHERE id = :id FOR UPDATE');
            $locked->execute(['id' => $id]);
            if ($locked->fetchColumn() === false) {
                $error_message = 'This category was deleted by another administrator.';
                http_response_code(404);
            } else {
                // The unique slug index also protects concurrent edits.
                $statement = $pdo->prepare(
                    'UPDATE categories
                    SET name = :name, slug = :slug, description = :description, is_active = :is_active
                    WHERE id = :id'
                );
                $statement->execute([
                    'name' => $name, 'slug' => $slug, 'description' => $description,
                    'is_active' => (int) $is_active, 'id' => $id,
                ]);
                $commitAttempted = true;
                if (!$pdo->commit()) {
                    throw new RuntimeException('Category edit commit could not be confirmed.');
                }
                header('Location: index.php');
                exit;
            }
            if (!stock_rollback_confirmed($pdo)) {
                throw new RuntimeException('Category edit transaction could not close.');
            }
        } catch (Throwable $exception) {
            $rolledBack = stock_rollback_confirmed($pdo);
            if ($commitAttempted || !$rolledBack) {
                $error_message = 'The database did not confirm this change. Reload the category before retrying.';
            } elseif ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                $error_message = 'Category slug already exists.';
            } else {
                $error_message = 'Category could not be saved. Please try again.';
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
    <title>Edit Category | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-product-create admin-category-edit">
            <header class="admin-dash-header admin-orders-header">
                <div>
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Edit Category</h1>
                </div>
            </header>

            <section class="admin-panel admin-product-card">
                <?php if ($error_message !== ''): ?>
                    <ul class="admin-product-errors">
                        <li><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></li>
                    </ul>
                <?php endif; ?>

                <form class="admin-product-form" method="post">
                    <?= csrf_field() ?>
                    <div class="admin-product-field">
                        <label for="name">Category Name</label>
                        <input type="text" id="name" name="name" maxlength="120" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <div class="admin-product-field">
                        <label for="slug">Slug</label>
                        <input type="text" id="slug" name="slug" maxlength="150" value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>" aria-describedby="slug-help" required>
                        <p class="admin-field-help" id="slug-help">Example: office-chairs</p>
                    </div>

                    <div class="admin-product-field admin-product-field-wide">
                        <label for="description">Description</label>
                        <textarea id="description" name="description" maxlength="<?= CATEGORY_DESCRIPTION_MAX_LENGTH ?>" aria-describedby="description-help"><?= htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                        <p class="admin-field-help" id="description-help">Up to <?= number_format(CATEGORY_DESCRIPTION_MAX_LENGTH) ?> characters. Some symbols, including many emoji, count as two.</p>
                    </div>

                    <div class="admin-product-field">
                        <label for="is_active">Status</label>
                        <select id="is_active" name="is_active">
                            <option value="1" <?= $is_active === '1' ? 'selected' : '' ?>>Active</option>
                            <option value="0" <?= $is_active === '0' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="admin-product-actions admin-product-field-wide">
                        <a class="admin-btn admin-btn-secondary" href="index.php"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Categories</a>
                        <button class="admin-btn admin-btn-primary" type="submit">Update Category</button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
