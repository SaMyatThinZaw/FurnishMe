<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_adjustment.php';

$productId = stock_id_value($_GET['product_id'] ?? null);
$invalidSelection = isset($_GET['product_id']) && $productId === null;
if ($invalidSelection) {
    http_response_code(404);
}
admin_stock_show_form($pdo, $productId, [], [], $invalidSelection ? 'Select a valid product from the stock overview.' : null);
