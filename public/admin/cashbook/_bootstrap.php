<?php

declare(strict_types=1);

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try {
    require __DIR__ . '/../../../app/bootstrap.php';
} catch (Throwable) {
    require_once __DIR__ . '/../../../app/auth.php';
    authorization_unavailable();
}
require_admin();
