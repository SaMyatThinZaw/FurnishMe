<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'categories';

$categories = $pdo->query(
    'SELECT id, name, slug, description, is_active, created_at
    FROM categories
    ORDER BY id ASC'
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Category Management | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main">
            <header class="admin-dash-header admin-orders-header admin-page-hero admin-categories-hero">
                <div class="admin-page-hero-copy">
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Category Management</h1>
                    <div class="admin-toolbar">
                        <a class="admin-dashboard-link" href="../index.php">Dashboard</a>
                        <a class="admin-btn admin-btn-primary" href="create.php">Add New Category</a>
                    </div>
                </div>
            </header>

            <section class="admin-panel admin-management-list admin-category-list">

                <?php if (($_GET['error'] ?? '') === 'category-in-use'): ?>
                    <p class="admin-message admin-message-error">This category cannot be deleted because products are assigned to it.</p>
                <?php elseif (($_GET['error'] ?? '') === 'delete-failed'): ?>
                    <p class="admin-message admin-message-error">The category could not be deleted. Please try again.</p>
                <?php elseif (($_GET['deleted'] ?? '') === '1'): ?>
                    <p class="admin-message admin-message-success">Category deleted successfully.</p>
                <?php endif; ?>

                <?php if ($categories === []): ?>
                    <p class="admin-empty">No categories found.</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table admin-record-table" role="table" aria-label="Category management">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader" scope="col">Name</th>
                                    <th role="columnheader" scope="col">ID</th>
                                    <th role="columnheader" scope="col">Slug</th>
                                    <th role="columnheader" scope="col">Description</th>
                                    <th role="columnheader" scope="col">Status</th>
                                    <th role="columnheader" scope="col">Created At</th>
                                    <th role="columnheader" scope="col" class="admin-col-actions">Actions</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                <?php foreach ($categories as $category): ?>
                                    <tr role="row">
                                        <th role="rowheader" scope="row" class="admin-record-title"><?= htmlspecialchars((string) $category['name'], ENT_QUOTES, 'UTF-8') ?></th>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">ID</span><?= htmlspecialchars((string) $category['id'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Slug</span><?= htmlspecialchars((string) $category['slug'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-record-description"><span class="admin-record-label" aria-hidden="true">Description</span><?= htmlspecialchars((string) $category['description'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Status</span>
                                            <span class="admin-status <?= (int) $category['is_active'] === 1 ? 'admin-status-active' : 'admin-status-inactive' ?>">
                                                <?= (int) $category['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                            </span>
                                        </td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Created at</span><?= htmlspecialchars((string) $category['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell" class="admin-record-actions admin-col-actions">
                                            <div class="admin-actions">
                                                <a class="admin-icon-btn" href="edit.php?id=<?= (int) $category['id'] ?>" aria-label="<?= htmlspecialchars('Edit category ' . $category['name'], ENT_QUOTES, 'UTF-8') ?>" title="Edit">
                                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                                        <path d="M12 20h9"></path>
                                                        <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"></path>
                                                    </svg>
                                                    <span class="admin-record-action-text" aria-hidden="true">Edit</span>
                                                </a>
                                                <form method="post" action="delete.php" onsubmit="return confirm('Are you sure you want to delete this category?');">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                                                    <button type="submit" class="admin-icon-btn admin-icon-delete" aria-label="<?= htmlspecialchars('Delete category ' . $category['name'], ENT_QUOTES, 'UTF-8') ?>" title="Delete">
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
</body>
</html>
