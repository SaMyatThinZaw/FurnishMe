<?php

class DatabaseConnectionUnavailable extends RuntimeException
{
}

function configure_database_session(PDO $pdo): void
{
    $currentModes = explode(',', (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());
    $strictModes = array_unique([
        ...array_diff($currentModes, ['', 'ALLOW_INVALID_DATES']),
        'STRICT_TRANS_TABLES', 'NO_ZERO_IN_DATE', 'NO_ZERO_DATE',
    ]);
    $pdo->prepare('SET SESSION sql_mode = ?')->execute([implode(',', $strictModes)]);

    // Yangon wall time for business TIMESTAMP reads and filters. UTC DATETIME fields are explicit.
    $pdo->exec("SET SESSION time_zone = '+06:30'");
}

function database_connection_options(): array
{
    return [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
}

/**
 * Creates a PDO database connection from the given configuration.
 *
 * Expected config keys: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD.
 */
function createDatabaseConnection(array $config): PDO
{
    require_once __DIR__ . '/config.php';
    validate_database_config($config);
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $config['DB_HOST'],
        $config['DB_PORT'],
        $config['DB_NAME']
    );

    $pdo = new PDO($dsn, $config['DB_USER'], $config['DB_PASSWORD'], database_connection_options());
    configure_database_session($pdo);

    return $pdo;
}
