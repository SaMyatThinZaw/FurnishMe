<?php

/**
 * Additive migration runner for the orders and order_items tables.
 * It intentionally has no web entry point and never drops or changes existing
 * application data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This migration can only be run from the command line.\n";
    exit(1);
}

if ($argc !== 2 || !in_array($argv[1], ['check', 'apply'], true)) {
    fwrite(STDERR, "Usage: php scripts/migrate-orders.php check|apply\n");
    exit(2);
}

function migration_fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Order migration: {$message}\n");
    exit($exitCode);
}

function migration_partial_fail(string $message): void
{
    fwrite(STDERR, "Order migration incomplete: {$message}\n");
    fwrite(STDERR, "MariaDB DDL is not automatically rolled back. Inspect the database before retrying.\n");
    exit(1);
}

function migration_table_names(PDO $pdo): array
{
    return $pdo->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN);
}

function migration_statements(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Could not read the checked-in order migration SQL.');
    }
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException('Could not prepare the checked-in order migration SQL.');
    }

    $statements = [];
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
    if (count($statements) !== 2) {
        throw new RuntimeException('The checked-in order migration SQL is malformed.');
    }

    return $statements;
}

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    migration_fail('config/config.local.php is missing or unreadable.');
}

$config = require $configPath;
if (!is_array($config)) {
    migration_fail('config/config.local.php must return a configuration array.');
}
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (!array_key_exists($key, $config) || !is_string($config[$key])) {
        migration_fail('The local database configuration is incomplete.');
    }
}
if (!array_key_exists('DB_PORT', $config) || filter_var($config['DB_PORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
    migration_fail('The local database configuration is incomplete.');
}

require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'cart.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'orders.php';

try {
    $pdo = createDatabaseConnection($config);
    $tables = migration_table_names($pdo);
} catch (PDOException $exception) {
    migration_fail('Could not inspect the configured database. Check the local connection and permissions.');
}

$missingCore = array_diff(['users', 'categories', 'products'], $tables);
if ($missingCore !== []) {
    migration_fail('The required users, categories, and products tables must exist before this migration can run.');
}

try {
    $schemaState = commerce_schema_state($pdo);
} catch (PDOException $exception) {
    migration_fail('Could not inspect the existing commerce schema.');
}

if ($schemaState === 'partial' || $schemaState === 'incompatible') {
    migration_fail('Commerce tables are partially installed or incompatible. No changes were made; inspect the database before proceeding.');
}

if ($schemaState === 'ready') {
    fwrite(STDOUT, "Order migration check: already applied and compatible; no changes needed.\n");
    exit(0);
}

try {
    $parentsCompatible = schema_tables_compatible($pdo, ['users', 'categories', 'products']);
} catch (PDOException $exception) {
    migration_fail('Could not inspect the existing users, categories, and products tables.');
}
if (!$parentsCompatible) {
    migration_fail('The users, categories, or products table does not provide the InnoDB primary keys and columns required by ordering. No changes were made; inspect the database before proceeding.');
}

if ($argv[1] === 'check') {
    fwrite(STDOUT, "Order migration check: ready to apply. No database changes were made.\n");
    fwrite(STDOUT, "Run: php scripts/migrate-orders.php apply\n");
    exit(0);
}

try {
    $statements = migration_statements(
        $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '20261028_add_commerce_orders.sql'
    );
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
} catch (Throwable $exception) {
    migration_partial_fail('MariaDB could not apply all order-table statements.');
}

try {
    if (commerce_schema_state($pdo) !== 'ready') {
        migration_partial_fail('The resulting commerce schema did not pass compatibility checks.');
    }
} catch (PDOException $exception) {
    migration_partial_fail('The resulting commerce schema could not be verified.');
}

fwrite(STDOUT, "Order migration applied successfully: orders, order_items.\n");
