<?php

declare(strict_types=1);

header('Cache-Control: no-store');

try {
    require __DIR__ . '/../../../app/bootstrap.php';
} catch (Throwable) {
    require_once __DIR__ . '/../../../app/auth.php';
    authorization_unavailable();
}

require_admin();
$stockAdminId = normalize_session_account_id($_SESSION['user_id'] ?? null);
if ($stockAdminId === null || $stockAdminId > 4294967295) {
    authorization_unavailable();
}

require_once __DIR__ . '/_inventory.php';
require_once __DIR__ . '/_layout.php';
