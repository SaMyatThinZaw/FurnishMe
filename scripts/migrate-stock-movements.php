<?php

const STOCK_LEGACY_MIGRATION_FILE = '20261117_add_stock_movements.sql';
const STOCK_PROVENANCE_MIGRATION_FILE = '20261119_upgrade_stock_movement_provenance.sql';

function stock_migration_fail(string $message): int
{
    fwrite(STDERR, "Stock movement migration: {$message}\n");

    return 1;
}

function stock_migration_incomplete(string $message): int
{
    fwrite(STDERR, "Stock movement migration incomplete: {$message}\n");
    fwrite(STDERR, "DDL is not protected by ordinary transaction rollback. Nothing was automatically undone; inspect the database before retrying.\n");

    return 1;
}

function stock_migration_sql(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Could not read the checked-in stock movement migration SQL.');
    }
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Could not read the checked-in stock movement migration SQL.');
    }
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException('Could not prepare the checked-in stock movement migration SQL.');
    }
    return array_values(array_filter(array_map('trim', explode(';', $sql)), static function (string $statement): bool {
        return $statement !== '';
    }));
}

function stock_migration_statement(string $path): string
{
    $statements = stock_migration_sql($path);
    if (count($statements) !== 1 || preg_match('/\ACREATE TABLE `stock_movements`\s*\(/', $statements[0]) !== 1) {
        throw new RuntimeException('The checked-in stock movement migration SQL is malformed.');
    }

    return $statements[0];
}

function stock_provenance_statements(string $path): array
{
    $statements = stock_migration_sql($path);
    if (count($statements) !== 2 || preg_match('/\AALTER TABLE `stock_movements`\s+DROP FOREIGN KEY\b/', $statements[0]) !== 1 ||
        $statements[1] !== 'ALTER TABLE `stock_movements` ALTER COLUMN `origin` DROP DEFAULT') {
        throw new RuntimeException('The checked-in stock provenance migration SQL is malformed.');
    }

    return $statements;
}

function stock_migration_runtime_matches(array $runtime): bool
{
    return PHP_INT_SIZE >= 8
        && preg_match('/\A(?:5\.5\.5-)?(\d+\.\d+\.\d+)-MariaDB\b/i', (string) ($runtime['version'] ?? ''), $version) === 1
        && version_compare($version[1], '10.4.0', '>=')
        && (string) ($runtime['foreign_key_checks'] ?? '') === '1'
        && (string) ($runtime['check_constraint_checks'] ?? '') === '1';
}

function stock_migration_state(PDO $pdo): string
{
    $runtime = $pdo->query(
        'SELECT VERSION() AS version, @@SESSION.foreign_key_checks AS foreign_key_checks,
                @@SESSION.check_constraint_checks AS check_constraint_checks'
    )->fetch(PDO::FETCH_ASSOC);
    if (!is_array($runtime) || !stock_migration_runtime_matches($runtime)) {
        return 'unsupported_runtime';
    }
    $meta = schema_metadata($pdo, ['users', 'products', 'stock_movements']);
    return schema_stock_movement_state($pdo, $meta);
}

function stock_provenance_rows_valid(PDO $pdo, string $state): bool
{
    $actor = $state === 'legacy' ? 'admin_id' : 'actor_user_id';
    $origin = $state === 'legacy' ? '' : "OR m.origin <> 'manual_adjustment'";
    // Detect data written with checks disabled, and refuse to classify unexpected rows as manual history.
    $invalid = $pdo->query(
        "SELECT m.id FROM stock_movements AS m
         LEFT JOIN users AS u ON u.id = m.{$actor}
         LEFT JOIN products AS p ON p.id = m.product_id
         WHERE u.id IS NULL OR p.id IS NULL
            OR m.delta NOT BETWEEN -4294967295 AND 4294967295 OR m.delta = 0
            OR CAST(m.quantity_after AS SIGNED) <> CAST(m.quantity_before AS SIGNED) + m.delta
            OR CHAR_LENGTH(TRIM(m.reason)) NOT BETWEEN 1 AND 255
            OR m.operation_id NOT REGEXP BINARY '^[0-9a-f]{64}$'
            OR m.request_hash NOT REGEXP BINARY '^[0-9a-f]{64}$'
            {$origin}
         LIMIT 1"
    );

    return $invalid->fetchColumn() === false;
}

function stock_provenance_migrate(PDO $pdo, string $state, bool $apply): int
{
    if ($state === 'ready') {
        fwrite(STDOUT, "Stock provenance: already compatible; no changes needed.\n");
        return 0;
    }
    if ($state === 'missing') {
        return stock_migration_fail('Apply the original stock migration before this upgrade. No changes were made.');
    }
    if (!in_array($state, ['legacy', 'provenance_pending'], true)) {
        return stock_migration_fail('A compatible legacy or staged provenance schema could not be verified. No changes were made.');
    }
    try {
        if (!stock_provenance_rows_valid($pdo, $state)) {
            return stock_migration_fail('Existing rows do not match the manual movement contract. No changes were made.');
        }
        $statements = stock_provenance_statements(dirname(__DIR__) . '/database/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE);
    } catch (Throwable $exception) {
        return stock_migration_fail('Could not verify existing rows or read the upgrade SQL. No changes were made.');
    }
    if (!$apply) {
        fwrite(STDOUT, "Stock provenance check passed. Keep all stock writers paused through apply and verification.\n");
        fwrite(STDOUT, "Run: php scripts/migrate-stock-movements.php apply-provenance\n");
        return 0;
    }

    fwrite(STDOUT, "Upgrading stock_movements only. Keep stock writers paused. DDL is not protected by ordinary transaction rollback.\n");
    try {
        if ($state === 'legacy') {
            $pdo->exec($statements[0]);
            if (stock_migration_state($pdo) !== 'provenance_pending' || !stock_provenance_rows_valid($pdo, 'provenance_pending')) {
                return stock_migration_incomplete('The first ALTER could not be verified. The origin default was not removed.');
            }
        }
        $pdo->exec($statements[1]);
        if (stock_migration_state($pdo) !== 'ready') {
            return stock_migration_incomplete('The final provenance schema could not be verified.');
        }
    } catch (Throwable $exception) {
        return stock_migration_incomplete('An ALTER or its verification failed. Run check-provenance before retrying.');
    }
    fwrite(STDOUT, "Stock provenance applied and schema verified. Automatic tracking remains controlled by local configuration.\n");

    return 0;
}

function stock_migration_main(array $arguments): int
{
    if (count($arguments) !== 2 || !in_array($arguments[1], ['check', 'apply', 'check-provenance', 'apply-provenance'], true)) {
        fwrite(STDERR, "Usage: php scripts/migrate-stock-movements.php check|apply|check-provenance|apply-provenance\n");

        return 2;
    }
    if (PHP_INT_SIZE < 8 || !extension_loaded('pdo_mysql')) {
        return stock_migration_fail('64-bit PHP and PDO MySQL are required. No changes were made.');
    }

    $projectRoot = dirname(__DIR__);
    $configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        return stock_migration_fail('config/config.local.php is missing or unreadable.');
    }
    $config = require $configPath;
    if (!is_array($config)) {
        return stock_migration_fail('config/config.local.php must return a configuration array.');
    }
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
        if (!array_key_exists($key, $config) || !is_string($config[$key])) {
            return stock_migration_fail('The local database configuration is incomplete.');
        }
    }
    if (
        $config['DB_HOST'] === '' || strpos($config['DB_HOST'], ';') !== false ||
        preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $config['DB_NAME']) !== 1 ||
        filter_var($config['DB_PORT'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false
    ) {
        return stock_migration_fail('The local database configuration is invalid.');
    }

    require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'schema_compat.php';

    try {
        $pdo = createDatabaseConnection($config);
        $state = stock_migration_state($pdo);
    } catch (Throwable $exception) {
        return stock_migration_fail('Could not inspect the configured database. Check MariaDB support, the local connection, and metadata permissions.');
    }

    if (in_array($arguments[1], ['check-provenance', 'apply-provenance'], true)) {
        return stock_provenance_migrate($pdo, $state, $arguments[1] === 'apply-provenance');
    }

    $refusals = [
        'unsupported_runtime' => 'MariaDB 10.4 or newer with foreign_key_checks and check_constraint_checks enabled is required.',
        'incompatible_parents' => 'Compatible InnoDB products and users tables, unsigned IDs, stock quantity, and snapshot source columns are required.',
        'incompatible' => 'An incompatible stock_movements table or other object already exists. No automatic repair is permitted.',
        'unverified' => 'The presence or schema of stock_movements could not be verified with this account.',
        'provenance_pending' => 'The provenance upgrade is incomplete. Run check-provenance before resuming it.',
    ];
    if (isset($refusals[$state])) {
        return stock_migration_fail($refusals[$state] . ' No changes were made.');
    }
    if (in_array($state, ['legacy', 'ready'], true)) {
        fwrite(STDOUT, "Stock movement migration: already applied and compatible; no changes needed.\n");

        return 0;
    }
    if ($arguments[1] === 'check') {
        fwrite(STDOUT, "Stock movement migration check: compatible parents and no stock_movements table; ready to create. No database changes were made.\n");
        fwrite(STDOUT, "Run: php scripts/migrate-stock-movements.php apply\n");
        fwrite(STDOUT, "DDL is not protected by ordinary transaction rollback.\n");

        return 0;
    }

    try {
        $statement = stock_migration_statement(
            $projectRoot . '/database/migrations/' . STOCK_LEGACY_MIGRATION_FILE
        );
    } catch (RuntimeException $exception) {
        return stock_migration_fail('Could not prepare the checked-in stock movement migration SQL. No changes were made.');
    }

    fwrite(STDOUT, "Creating stock_movements only. DDL is not protected by ordinary transaction rollback.\n");
    $concurrentCreation = false;
    try {
        $pdo->exec($statement);
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1050) {
            return stock_migration_incomplete('The CREATE TABLE statement failed or its outcome is uncertain.');
        }
        $concurrentCreation = true;
    } catch (Throwable $exception) {
        return stock_migration_incomplete('The CREATE TABLE outcome is uncertain.');
    }

    try {
        if (!in_array(stock_migration_state($pdo), ['legacy', 'ready'], true)) {
            return stock_migration_incomplete('The resulting object, parents, or runtime settings did not pass compatibility checks. No repair was attempted.');
        }
    } catch (Throwable $exception) {
        return stock_migration_incomplete('The resulting stock_movements table could not be verified.');
    }

    fwrite(STDOUT, $concurrentCreation
        ? "Stock movement migration: concurrent creation reinspected and compatible; no changes needed.\n"
        : "Stock movement migration applied successfully: stock_movements.\n");

    return 0;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        echo "This migration can only be run from the command line.\n";
        exit(1);
    }

    exit(stock_migration_main($argv));
}
