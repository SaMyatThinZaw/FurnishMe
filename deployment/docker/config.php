<?php

// Install as config/config.local.php in the image. Read the service's mounted secret.
$user = getenv('FURNISHME_DB_USER');
if (!in_array($user, ['furnishme_runtime', 'furnishme_installer'], true)) {
    throw new RuntimeException('The Docker database identity is unavailable.');
}
$password = file_get_contents('/run/furnishme/db_password');
if ($password === false || rtrim($password, "\r\n") === '') {
    throw new RuntimeException('The Docker database secret is unavailable.');
}

return [
    'DB_HOST' => 'db',
    'DB_PORT' => 3306,
    'DB_NAME' => 'furnishme_app',
    'DB_USER' => $user,
    'DB_PASSWORD' => rtrim($password, "\r\n"),
    'APP_BASE_PATH' => '',
    'PRODUCT_IMAGE_PHP_CLI' => '/usr/local/bin/php',
    'STOCK_AUTO_MOVEMENTS_ENABLED' => false,
];
