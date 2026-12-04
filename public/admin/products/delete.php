<?php
require __DIR__ . '/../../../app/bootstrap.php';
require_once __DIR__ . '/../../../app/product_image.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
    http_response_code(403);
    exit;
}

$productId = isset($_POST['product_id']) && is_string($_POST['product_id'])
    ? filter_var($_POST['product_id'], FILTER_VALIDATE_INT)
    : false;

if ($productId === false || $productId < 1) {
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$outcome = 'deleted';
$phase = 'check';
$deletedImagePath = null;
try {
    if (!$pdo->beginTransaction()) {
        throw new RuntimeException('Product deletion transaction could not be started.');
    }

    $productStatement = $pdo->prepare(
        'SELECT id, image_path
         FROM products
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $productStatement->execute(['id' => $productId]);
    $product = $productStatement->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        $outcome = 'not_found';
    } else {
        $commerceState = commerce_schema_state($pdo);
        if ($commerceState !== 'missing' && $commerceState !== 'ready') {
            $outcome = 'commerce_setup';
        } elseif ($commerceState === 'ready' && product_has_order_history($pdo, (int) $productId)) {
            $outcome = 'blocked';
        }
    }

    if ($outcome === 'deleted') {
        $phase = 'delete';
        $deleteStatement = $pdo->prepare(
            'DELETE FROM products
             WHERE id = :id'
        );
        $deleteStatement->execute(['id' => $productId]);
        if ($deleteStatement->rowCount() !== 1) {
            throw new RuntimeException('The locked product row was not deleted.');
        }

        $deletedImagePath = is_string($product['image_path']) ? $product['image_path'] : null;
        $phase = 'commit';
        if (!$pdo->commit()) {
            throw new RuntimeException('Product deletion commit could not be confirmed.');
        }
    } else {
        if (!stock_rollback_confirmed($pdo)) {
            throw new RuntimeException('Product deletion rollback could not be confirmed.');
        }
    }
} catch (Throwable $exception) {
    error_log('Product deletion failed during ' . $phase . ' (' . get_class($exception) . ').');
    $rolledBack = stock_rollback_confirmed($pdo);

    if ($phase === 'commit' || !$rolledBack) {
        // A lost COMMIT acknowledgement may still have deleted the row; keep the image.
        $outcome = 'unconfirmed';
    } elseif (
        $phase === 'delete'
        && $exception instanceof PDOException
        && $exception->getCode() === '23000'
        && isset($exception->errorInfo[1])
        && (int) $exception->errorInfo[1] === 1451
    ) {
        $outcome = 'blocked';
    } elseif ($phase === 'delete') {
        $outcome = 'delete_failed';
    } else {
        $outcome = 'check_failed';
    }
}

switch ($outcome) {
    case 'not_found':
        require __DIR__ . '/../../errors/404.php';
        exit;
    case 'commerce_setup':
        header('Location: index.php?delete_error=commerce_setup');
        exit;
    case 'blocked':
        header('Location: index.php?delete_blocked=1');
        exit;
    case 'check_failed':
    case 'delete_failed':
    case 'unconfirmed':
        header('Location: index.php?delete_error=' . $outcome);
        exit;
}

delete_unreferenced_product_image($pdo, $deletedImagePath);

header('Location: index.php?deleted=1');
exit;
