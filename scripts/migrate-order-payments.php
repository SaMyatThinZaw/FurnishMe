<?php

/**
 * Additive migration runner for the order_payments table.
 * It intentionally has no web entry point and never drops or changes existing
 * application data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This migration can only be run from the command line.\n";
    exit(1);
}

if ($argc !== 2 || !in_array($argv[1], ['check', 'apply'], true)) {
    fwrite(STDERR, "Usage: php scripts/migrate-order-payments.php check|apply\n");
    exit(2);
}

function order_payment_migration_fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Order payment migration: {$message}\n");
    exit($exitCode);
}

function order_payment_migration_partial_fail(string $message): void
{
    fwrite(STDERR, "Order payment migration incomplete: {$message}\n");
    fwrite(STDERR, "MariaDB DDL is not automatically rolled back. Inspect the database before retrying.\n");
    exit(1);
}

function order_payment_migration_statements(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Could not read the checked-in order payment migration SQL.');
    }
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException('Could not prepare the checked-in order payment migration SQL.');
    }

    $statements = [];
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
    if (count($statements) !== 1) {
        throw new RuntimeException('The checked-in order payment migration SQL is malformed.');
    }

    return $statements;
}

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    order_payment_migration_fail('config/config.local.php is missing or unreadable.');
}

$config = require $configPath;
if (!is_array($config)) {
    order_payment_migration_fail('config/config.local.php must return a configuration array.');
}
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (!array_key_exists($key, $config) || !is_string($config[$key])) {
        order_payment_migration_fail('The local database configuration is incomplete.');
    }
}
if (!array_key_exists('DB_PORT', $config) || filter_var($config['DB_PORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
    order_payment_migration_fail('The local database configuration is incomplete.');
}

require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'orders.php';

try {
    $pdo = createDatabaseConnection($config);
    $tableStatement = $pdo->query(
        "SELECT TABLE_TYPE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_payments' LIMIT 1"
    );
    $existingTable = $tableStatement->fetchColumn();
    $commerceState = commerce_schema_state($pdo);
} catch (PDOException $exception) {
    order_payment_migration_fail('Could not inspect the configured database. Check the local connection and permissions.');
}

if ($commerceState !== 'ready') {
    order_payment_migration_fail('Compatible users, categories, products, orders, and order_items tables are required first. Run "php scripts/migrate-orders.php check". No changes were made.');
}

if ($existingTable !== false) {
    if ($existingTable !== 'BASE TABLE') {
        order_payment_migration_fail('An order_payments object exists but is not a base table. No changes were made.');
    }
    try {
        if (!schema_tables_compatible($pdo, ['order_payments'])) {
            order_payment_migration_fail('The existing order_payments table is incompatible. No changes were made; inspect it before proceeding.');
        }
    } catch (PDOException $exception) {
        order_payment_migration_fail('Could not inspect the existing order_payments table.');
    }

    fwrite(STDOUT, "Order payment migration check: already applied and compatible; no changes needed.\n");
    exit(0);
}

if ($argv[1] === 'check') {
    fwrite(STDOUT, "Order payment migration check: ready to apply. No database changes were made.\n");
    fwrite(STDOUT, "Run: php scripts/migrate-order-payments.php apply\n");
    exit(0);
}

try {
    $statements = order_payment_migration_statements(
        $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '20261101_add_order_payments.sql'
    );
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
} catch (Throwable $exception) {
    order_payment_migration_partial_fail('MariaDB could not apply the order-payments statement.');
}

try {
    if (!schema_tables_compatible($pdo, ['order_payments'])) {
        order_payment_migration_partial_fail('The resulting order_payments table did not pass compatibility checks.');
    }
} catch (PDOException $exception) {
    order_payment_migration_partial_fail('The resulting order_payments table could not be verified.');
}

fwrite(STDOUT, "Order payment migration applied successfully: order_payments.\n");
