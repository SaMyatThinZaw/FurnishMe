<?php

function fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Installation failed: {$message}\n");
    exit($exitCode);
}

function failIncomplete(string $message): void
{
    fwrite(STDERR, "Installation incomplete: {$message}\n");
    fwrite(
        STDERR,
        "The database may have been created or partially populated. " .
        "MariaDB DDL is not automatically rolled back. Inspect the database before retrying.\n"
    );
    exit(1);
}

function readSqlStatements(string $path, string $label): array
{
    if (!is_file($path) || !is_readable($path)) {
        fail("Could not read {$label}.");
    }

    $sql = file_get_contents($path);
    if ($sql === false) {
        fail("Could not read {$label}.");
    }

    // Checked-in SQL puts statement terminators at the end of a line.
    // The assessment seed also has semicolons inside product descriptions.
    // Append-only triggers use a single SIGNAL statement with no internal terminator.
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    if ($sql === null) {
        fail("Could not prepare {$label} for import.");
    }

    $statements = [];
    foreach (preg_split('/;[ \t]*(?:\r?\n|$)/', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }

    if ($statements === []) {
        fail("{$label} does not contain any SQL statements.");
    }

    return $statements;
}

function importStatements(PDO $pdo, array $statements, string $label): void
{
    foreach ($statements as $statement) {
        try {
            $pdo->exec($statement);
        } catch (PDOException $exception) {
            throw new RuntimeException("MariaDB rejected a statement in {$label}.", 0, $exception);
        }
    }
}

function getTableNames(PDO $pdo, string $databaseName): array
{
    $query = $pdo->prepare(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :database_name'
    );
    $query->execute(['database_name' => $databaseName]);

    return $query->fetchAll(PDO::FETCH_COLUMN);
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This installer can only be run from the command line.\n";
    exit(1);
}

$profiles = [
    'base' => ['database/seed.sql', 12],
    'assessment' => ['database/seeds/furnishme_demo_catalog.sql', 35],
];
$profile = $argv[2] ?? 'base';
if ($argc < 2 || $argc > 3 || $argv[1] !== 'install' || !isset($profiles[$profile])) {
    fwrite(STDERR, "Usage: php scripts/install.php install [base|assessment]\n");
    exit(2);
}
[$seedPath, $expectedProductCount] = $profiles[$profile];

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';

if (!is_file($configPath) || !is_readable($configPath)) {
    fail(
        'config/config.local.php is missing or unreadable. ' .
        'Copy config/config.example.php to config/config.local.php and configure it first.'
    );
}

$config = require $configPath;
if (!is_array($config)) {
    fail('config/config.local.php must return a configuration array.');
}

foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (!array_key_exists($key, $config) || !is_string($config[$key])) {
        fail("The {$key} setting is missing or invalid in config/config.local.php.");
    }
}

$databaseName = $config['DB_NAME'];
if (
    $databaseName === '' ||
    strlen($databaseName) > 64 ||
    !preg_match('/\A[A-Za-z0-9_]+\z/', $databaseName) ||
    strtolower($databaseName) === 'finaldb' ||
    strtolower($databaseName) === 'your_database_name'
) {
    fail(
        'DB_NAME must be a valid dedicated database name. ' .
        'The legacy finaldb name and the example placeholder are not allowed.'
    );
}

$host = $config['DB_HOST'];
if ($host === '' || strpos($host, ';') !== false) {
    fail('DB_HOST is missing or invalid in config/config.local.php.');
}

$port = filter_var(
    $config['DB_PORT'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 65535]]
);
if ($port === false) {
    fail('DB_PORT must be a valid port number in config/config.local.php.');
}

$schemaStatements = readSqlStatements(
    $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql',
    'database/schema.sql'
);
$seedStatements = readSqlStatements($projectRoot . '/' . $seedPath, $seedPath);

$serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
try {
    $server = new PDO($serverDsn, $config['DB_USER'], $config['DB_PASSWORD'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $exception) {
    fail('Could not connect to MariaDB. Check the server and local database configuration.');
}

try {
    $databaseCheck = $server->prepare(
        'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :database_name'
    );
    $databaseCheck->execute(['database_name' => $databaseName]);
    $databaseExists = $databaseCheck->fetchColumn() !== false;
} catch (PDOException $exception) {
    fail('Could not check whether the configured database exists.');
}

$databaseCreated = false;
if (!$databaseExists) {
    fwrite(STDOUT, "Configured database is missing; requesting permission to create it.\n");
    try {
        $server->exec(
            sprintf(
                'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci',
                $databaseName
            )
        );
        $databaseCreated = true;
    } catch (PDOException $exception) {
        fail(
            'Could not create the configured database. The MariaDB account may not have ' .
            'CREATE DATABASE permission. No tables were imported; ask an administrator ' .
            'to create a dedicated empty database and grant this account access.'
        );
    }
}

$databaseDsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $host,
    $port,
    $databaseName
);
try {
    $database = new PDO($databaseDsn, $config['DB_USER'], $config['DB_PASSWORD'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $exception) {
    if ($databaseCreated) {
        failIncomplete('The database was created, but the installer could not connect to it.');
    }
    fail('Could not connect to the configured database. Check its access permissions.');
}

try {
    $existingTables = getTableNames($database, $databaseName);
} catch (PDOException $exception) {
    if ($databaseCreated) {
        failIncomplete('The database was created, but its contents could not be checked.');
    }
    fail('Could not check the configured database contents.');
}

if ($existingTables !== []) {
    if ($databaseCreated) {
        failIncomplete('The newly created database is no longer empty; no SQL was imported.');
    }

    fail(
        sprintf(
            'The configured database already contains %d table(s) or view(s). ' .
            'Nothing was changed. Choose a dedicated empty database.',
            count($existingTables)
        )
    );
}

try {
    require_once $projectRoot . '/app/database.php';
    // MariaDB stores the installation SQL mode with each trigger it creates.
    configure_database_session($database);
} catch (PDOException $exception) {
    failIncomplete('Could not configure the installation session. No tables were imported.');
}

try {
    importStatements($database, $schemaStatements, 'database/schema.sql');
    importStatements($database, $seedStatements, $seedPath);
} catch (RuntimeException $exception) {
    failIncomplete($exception->getMessage());
}

try {
    $tableNames = getTableNames($database, $databaseName);
    sort($tableNames);
    $expectedTables = ['users', 'categories', 'products', 'orders', 'order_items', 'order_payments',
        'contact_messages', 'stock_movements', 'cashbooks', 'cashbook_entries', 'order_refunds'];
    $expectedTablesSorted = $expectedTables;
    sort($expectedTablesSorted);

    if ($tableNames !== $expectedTablesSorted) {
        failIncomplete('The resulting application tables did not match the expected set.');
    }

    $counts = [];
    foreach ($expectedTables as $tableName) {
        $counts[$tableName] = (int) $database->query(
            sprintf('SELECT COUNT(*) FROM `%s`', $tableName)
        )->fetchColumn();
    }

    if (
        $counts['users'] !== 0 ||
        $counts['categories'] !== 5 ||
        $counts['products'] !== $expectedProductCount ||
        $counts['orders'] !== 0 ||
        $counts['order_items'] !== 0 ||
        $counts['order_payments'] !== 0 ||
        $counts['order_refunds'] !== 0 ||
        $counts['contact_messages'] !== 0 ||
        $counts['stock_movements'] !== 0 ||
        $counts['cashbooks'] !== 0 ||
        $counts['cashbook_entries'] !== 0
    ) {
        failIncomplete('The resulting table record counts did not match the expected seed data.');
    }

    if ($profile === 'assessment') {
        $products = $database->query(
            'SELECT image_path FROM products'
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($products as $imagePath) {
            if (
                !is_string($imagePath) ||
                !preg_match('~\Astatic/catalog/products/[a-z0-9-]+/[a-z0-9-]+\.jpg\z~', $imagePath) ||
                !is_readable($projectRoot . '/public/' . $imagePath) ||
                !is_file($projectRoot . '/public/' . $imagePath)
            ) {
                failIncomplete('An assessment product photograph is missing. Restore the catalogue assets and inspect the installed database.');
            }
        }
    }
} catch (PDOException $exception) {
    failIncomplete('The resulting tables and seed data could not be verified.');
}

fwrite(STDOUT, "Installation successful.\n");
fwrite(STDOUT, 'Tables created: ' . implode(', ', $expectedTables) . ".\n");
fwrite(STDOUT, "Catalogue profile {$profile}: 5 categories and {$expectedProductCount} products.\n");
fwrite(STDOUT, "User records: 0. Administrator account setup is not included.\n");
