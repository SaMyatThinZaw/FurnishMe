<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This migration can only be run from the command line.\n";
    exit(1);
}

if ($argc !== 2 || !in_array($argv[1], ['check', 'apply'], true)) {
    fwrite(STDERR, "Usage: php scripts/migrate-contact.php check|apply\n");
    exit(2);
}

function contact_migration_fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Contact migration: {$message}\n");
    exit($exitCode);
}

function contact_migration_statements(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Could not read the checked-in contact migration SQL.');
    }
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException('Could not prepare the checked-in contact migration SQL.');
    }

    $statements = [];
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
    if (count($statements) !== 1) {
        throw new RuntimeException('The checked-in contact migration SQL is malformed.');
    }

    return $statements;
}

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    contact_migration_fail('config/config.local.php is missing or unreadable.');
}

$config = require $configPath;
if (!is_array($config)) {
    contact_migration_fail('config/config.local.php must return a configuration array.');
}
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (!array_key_exists($key, $config) || !is_string($config[$key])) {
        contact_migration_fail('The local database configuration is incomplete.');
    }
}
if (
    !array_key_exists('DB_PORT', $config) ||
    filter_var($config['DB_PORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false
) {
    contact_migration_fail('The local database configuration is incomplete.');
}

require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'schema_compat.php';

try {
    $pdo = createDatabaseConnection($config);
    $tableStatement = $pdo->query(
        "SELECT TABLE_TYPE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' LIMIT 1"
    );
    $existingTable = $tableStatement->fetchColumn();
} catch (PDOException $exception) {
    contact_migration_fail('Could not inspect the configured database. Check the local connection and permissions.');
}

if ($existingTable !== false) {
    if ($existingTable !== 'BASE TABLE') {
        contact_migration_fail('A contact_messages object exists but is not a base table. No changes were made.');
    }
    try {
        if (!schema_tables_compatible($pdo, ['contact_messages'])) {
            contact_migration_fail('The existing contact_messages table is incompatible. No changes were made; inspect it before proceeding.');
        }
    } catch (PDOException $exception) {
        contact_migration_fail('Could not inspect the existing contact_messages table.');
    }

    fwrite(STDOUT, "Contact migration check: already applied and compatible; no changes needed.\n");
    exit(0);
}

if ($argv[1] === 'check') {
    fwrite(STDOUT, "Contact migration check: ready to apply. No database changes were made.\n");
    fwrite(STDOUT, "Run: php scripts/migrate-contact.php apply\n");
    exit(0);
}

try {
    $statements = contact_migration_statements(
        $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '20261028_add_contact_messages.sql'
    );
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
} catch (Throwable $exception) {
    contact_migration_fail('MariaDB could not apply the contact-table migration. Inspect the database before retrying.');
}

try {
    if (!schema_tables_compatible($pdo, ['contact_messages'])) {
        contact_migration_fail('The resulting contact_messages table did not pass compatibility checks.');
    }
} catch (PDOException $exception) {
    contact_migration_fail('The resulting contact_messages table could not be verified.');
}

fwrite(STDOUT, "Contact migration applied successfully: contact_messages.\n");
