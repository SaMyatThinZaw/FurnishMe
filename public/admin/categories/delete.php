<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
    http_response_code(403);
    echo 'Invalid security token. Please refresh and try again.';
    exit;
}

$categoryIdValue = $_POST['category_id'] ?? null;
$categoryId = is_string($categoryIdValue)
    ? filter_var($categoryIdValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($categoryId === false) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

try {
    $statement = $pdo->prepare(
        'SELECT COUNT(*) AS product_count
         FROM products
         WHERE category_id = :category_id'
    );
    $statement->execute(['category_id' => $categoryId]);

    if ((int) $statement->fetchColumn() > 0) {
        header('Location: index.php?error=category-in-use');
        exit;
    }

    $statement = $pdo->prepare(
        'DELETE FROM categories
         WHERE id = :category_id'
    );
    $statement->execute(['category_id' => $categoryId]);
    $deletedRows = $statement->rowCount();
} catch (PDOException $exception) {
    if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1451) {
        header('Location: index.php?error=category-in-use');
    } else {
        error_log('Category deletion failed for category ' . $categoryId . ': ' . $exception->getMessage());
        header('Location: index.php?error=delete-failed');
    }
    exit;
}

if ($deletedRows !== 1) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

header('Location: index.php?deleted=1');
exit;
