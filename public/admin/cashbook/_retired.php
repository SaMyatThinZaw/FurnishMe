<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_navigation.php';

if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $filters = admin_cash_activity_filters($_GET);
    header('Location: ' . admin_cash_activity_url($filters['entry_type'], $filters['page']), true, 302);
    exit;
}

http_response_code(410);
header('Content-Type: text/plain; charset=UTF-8');
exit('Manual Cashbook actions have been retired. View Cash Activity for recorded payments and refunds.');
