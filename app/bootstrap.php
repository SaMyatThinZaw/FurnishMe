<?php

/**
 * Application bootstrap.
 *
 * Loads the local configuration into $config and creates
 * the PDO database connection in $pdo and starts the session.
 */

require __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/abuse.php';
require_once __DIR__ . '/database.php';
try {
    $pdo = createDatabaseConnection($config);
} catch (PDOException $exception) {
    throw new DatabaseConnectionUnavailable('FurnishMe could not connect to its database.', 0, $exception);
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/account_identity.php';

require_once __DIR__ . '/product_image.php';
require_once __DIR__ . '/cart.php';
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/contact.php';
