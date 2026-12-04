<?php
require __DIR__ . '/../../../app/bootstrap.php';
require_once __DIR__ . '/../../../app/category_validation.php';

require_admin();
$adminActiveSection = 'categories';

$error_message = '';
$name = '';
$slug = '';
$description = '';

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

    $error_message = category_validation_error($name, $slug, $description) ?? '';
    if ($error_message === '') {
        try {
            $statement = $pdo->prepare(
                'SELECT id
                FROM categories
                WHERE slug = :slug
                LIMIT 1'
            );
            $statement->execute(['slug' => $slug]);

            if ($statement->fetch(PDO::FETCH_ASSOC)) {
                $error_message = 'Category slug already exists.';
            } else {
                $statement = $pdo->prepare(
                    'INSERT INTO categories (name, slug, description)
                    VALUES (:name, :slug, :description)'
                );
                $statement->execute([
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                ]);

                header('Location: index.php');
                exit;
            }
        } catch (PDOException $exception) {
            $errorInfo = $exception->errorInfo;
            if ($exception->getCode() === '23000' && isset($errorInfo[1]) && (int) $errorInfo[1] === 1062) {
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
    <title>Create Category | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-product-create admin-category-create">
            <header class="admin-dash-header admin-orders-header">
                <div>
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Create Category</h1>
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

                    <div class="admin-product-actions admin-product-field-wide">
                        <a class="admin-btn admin-btn-secondary" href="index.php"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Categories</a>
                        <button class="admin-btn admin-btn-primary" type="submit">Create Category</button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
