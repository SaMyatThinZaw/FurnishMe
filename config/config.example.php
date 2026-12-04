<?php

/**
 * Example configuration file.
 *
 * Copy this file to config.local.php and fill in your real values.
 * Never commit config.local.php (it is listed in .gitignore).
 */

return [
    'DB_HOST'     => 'localhost',
    'DB_PORT'     => 3306,
    'DB_NAME'     => 'your_database_name',
    'DB_USER'     => 'your_database_user',
    'DB_PASSWORD' => 'your_database_password',
    'APP_BASE_PATH' => '', // Use a leading-slash prefix such as '/furnishme' for an intentionally mounted site.
    // Enable only after verifying the provenance schema and runtime account in acceptance testing.
    'STOCK_AUTO_MOVEMENTS_ENABLED' => false,
    // PHP CLI with GD JPEG, PNG and WebP support, when PHP_BINDIR does not locate it.
    // 'PRODUCT_IMAGE_PHP_CLI' => 'C:/xampp/php/php.exe',
    // Session cookie name is derived from APP_BASE_PATH; HTTPS comes from trusted server configuration.
    'SESSION_IDLE_SECONDS' => 1800,
    'SESSION_ABSOLUTE_SECONDS' => 28800,
    // Private local filesystem, writable only by the PHP identity. Never place under public/.
    'ABUSE_STORAGE_PATH' => dirname(__DIR__) . '/storage/security',
];
