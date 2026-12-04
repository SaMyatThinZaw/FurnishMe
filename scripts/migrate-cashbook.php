<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/cashbook_schema.php';

function cashbook_migration_usage(): string
{
    return <<<'USAGE'
Usage
  php scripts/migrate-cashbook.php --help
  php scripts/migrate-cashbook.php check --host HOST --port PORT --database DB --user USER
  php scripts/migrate-cashbook.php apply --host HOST --port PORT --database DB --user USER --ack APPLY-CASHBOOK-DDL:HOST:PORT:DB

Set the following deployment environment variables before check or apply.
  CASHBOOK_MIGRATION_PASSWORD              Explicit database password, including empty if intended
  CASHBOOK_TRIGGER_DEFINER                 Reviewed MariaDB user@host
  CASHBOOK_TRIGGER_SQL_MODE                Reviewed comma-separated creation SQL mode
  CASHBOOK_TRIGGER_CLIENT_CHARSET          Reviewed creation character_set_client
  CASHBOOK_TRIGGER_CONNECTION_COLLATION    Reviewed creation collation_connection
  CASHBOOK_TRIGGER_DATABASE_COLLATION      Reviewed creation database collation

The runner uses only the explicit target and sets the reviewed SQL mode and UTC on
its dedicated session. It expects MariaDB 10.4.32, enforced CHECKs and FKs, and
strict mode with zero/invalid dates disallowed. Check inspects definitions.
Apply creates two empty tables and four
triggers. It may leave partial DDL. Test actual enforcement and obtain release
approval separately before Cashbook activation.
USAGE;
}

function cashbook_migration_options(array $arguments): array
{
    if ($arguments === ['--help'] || $arguments === ['-h']) {
        return ['mode' => 'help'];
    }
    $mode = array_shift($arguments);
    if (!in_array($mode, ['check', 'apply'], true) || count($arguments) % 2 !== 0) {
        throw new InvalidArgumentException('Specify check or apply with an explicit target.');
    }
    $allowed = ['--host', '--port', '--database', '--user'];
    if ($mode === 'apply') {
        $allowed[] = '--ack';
    }
    $options = [];
    foreach (array_chunk($arguments, 2) as [$key, $value]) {
        if (!in_array($key, $allowed, true) || isset($options[$key])) {
            throw new InvalidArgumentException('An option is unknown or repeated.');
        }
        $options[$key] = $value;
    }
    if (count($options) !== count($allowed)) {
        throw new InvalidArgumentException('All target options and any required apply acknowledgment must be explicit.');
    }
    $host = $options['--host'];
    $port = filter_var($options['--port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $database = $options['--database'];
    $user = $options['--user'];
    if ((preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/', $host) !== 1
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)
        || $port === false || (string) $port !== $options['--port']
        || preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $database) !== 1
        || in_array(strtolower($database), ['mysql', 'information_schema', 'performance_schema', 'sys', 'finaldb',
            'your_database_name'], true)
        || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.@-]{0,79}\z/', $user) !== 1) {
        throw new InvalidArgumentException('The explicit connection target is invalid.');
    }
    if ($mode === 'apply' && $options['--ack'] !== "APPLY-CASHBOOK-DDL:$host:$port:$database") {
        throw new InvalidArgumentException('Apply requires the exact target-specific DDL acknowledgment.');
    }

    return ['mode' => $mode, 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_NAME' => $database, 'DB_USER' => $user];
}

function cashbook_migration_trigger_context(array $env): array
{
    $reviewed = [
        'definer' => $env['CASHBOOK_TRIGGER_DEFINER'] ?? false,
        'sql_mode' => $env['CASHBOOK_TRIGGER_SQL_MODE'] ?? false,
        'client_charset' => $env['CASHBOOK_TRIGGER_CLIENT_CHARSET'] ?? false,
        'connection_collation' => $env['CASHBOOK_TRIGGER_CONNECTION_COLLATION'] ?? false,
        'database_collation' => $env['CASHBOOK_TRIGGER_DATABASE_COLLATION'] ?? false,
    ];
    if (!is_string($reviewed['definer']) || preg_match('/\A[^@\x00-\x20]+@[^@\x00-\x20]+\z/', $reviewed['definer']) !== 1
        || !is_string($reviewed['sql_mode']) || preg_match('/\A[A-Z0-9_]+(?:,[A-Z0-9_]+)*\z/', $reviewed['sql_mode']) !== 1) {
        throw new InvalidArgumentException('Provide the reviewed trigger definer and creation SQL mode.');
    }
    foreach (['client_charset', 'connection_collation', 'database_collation'] as $setting) {
        if (!is_string($reviewed[$setting]) || preg_match('/\A[a-z0-9_]+\z/', $reviewed[$setting]) !== 1) {
            throw new InvalidArgumentException('Provide the reviewed trigger character settings.');
        }
    }

    return $reviewed;
}

/** Same full-line comment and semicolon convention as the repository installer. */
function cashbook_migration_statements(string $sql): array
{
    $sql = (string) preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    $statements = [];
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
    $names = [...CASHBOOK_TABLES, ...array_keys(cashbook_required_triggers())];
    if (!str_ends_with(rtrim($sql), ';') || count($statements) !== count($names)) {
        throw new InvalidArgumentException('The Cashbook migration must contain six terminated statements.');
    }
    foreach (CASHBOOK_TABLES as $position => $table) {
        if (!str_starts_with($statements[$position], "CREATE TABLE `$table` (")) {
            throw new InvalidArgumentException('The Cashbook migration table list is unexpected.');
        }
    }
    $position = count(CASHBOOK_TABLES);
    foreach (cashbook_required_triggers() as $name => [$table, $event]) {
        $expected = "CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW " . CASHBOOK_TRIGGER_BODY;
        if (cashbook_sql_tokens($statements[$position++]) !== cashbook_sql_tokens($expected)) {
            throw new InvalidArgumentException('The Cashbook migration trigger definitions are unexpected.');
        }
    }

    return array_combine($names, $statements);
}

function cashbook_migration_creation_matches(array $session, array $reviewed): bool
{
    return cashbook_trigger_context_matches([
        'DEFINER' => $session['account'],
        'SQL_MODE' => $session['sql_mode'],
        'CHARACTER_SET_CLIENT' => $session['client_charset'],
        'COLLATION_CONNECTION' => $session['connection_collation'],
        'DATABASE_COLLATION' => $session['database_collation'],
    ], $reviewed);
}

function cashbook_migration_main(array $arguments): int
{
    try {
        $config = cashbook_migration_options($arguments);
        if ($config['mode'] === 'help') {
            fwrite(STDOUT, cashbook_migration_usage() . "\n");
            return 0;
        }
        $reviewed = cashbook_migration_trigger_context(getenv());
        $password = getenv('CASHBOOK_MIGRATION_PASSWORD');
        if ($password === false) {
            throw new InvalidArgumentException('Set the explicit deployment password environment variable.');
        }
        $config['DB_PASSWORD'] = $password;
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n" . cashbook_migration_usage() . "\n");
        return 2;
    }

    if (PHP_INT_SIZE < 8 || !extension_loaded('pdo_mysql')) {
        fwrite(STDERR, "Cashbook migration requires 64-bit PHP and PDO MySQL.\n");
        return 1;
    }
    require_once __DIR__ . '/../app/database.php';

    $apply = $config['mode'] === 'apply';
    try {
        $pdo = createDatabaseConnection($config);
        $mode = $reviewed['sql_mode'];
        $pdo->exec("SET SESSION sql_mode = '$mode', SESSION time_zone = '+00:00'");
        $session = cashbook_read_session($pdo);
        if ($session['db_name'] !== $config['DB_NAME']) {
            fwrite(STDERR, "Cashbook migration refused because the selected schema did not match the explicit target.\n");
            return 1;
        }
        if ($apply) {
            // A session lock serializes cooperating apply runs. Closing the dedicated connection releases it.
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute(['cashbook_ddl_' . substr(hash('sha256', strtolower($session['db_name'])), 0, 50)]);
            if ((string) $lock->fetchColumn() !== '1') {
                fwrite(STDERR, "Cashbook migration could not obtain the apply lock. Inspect other migration activity.\n");
                return 1;
            }
        }
        $result = cashbook_deployment_schema($pdo, $session, $reviewed);
    } catch (Throwable $exception) {
        fwrite(STDERR, "Cashbook migration could not connect to or inspect the explicit target.\n");
        return 1;
    }

    if ($result['state'] === 'compatible') {
        fwrite(STDOUT, "Cashbook schema is already installed and structurally compatible. No DDL ran.\n");
        return 0;
    }
    if ($result['state'] !== 'missing') {
        fwrite(STDERR, "Cashbook schema {$result['state']}. {$result['detail']} No DDL ran.\n");
        return 1;
    }
    if (!$apply) {
        fwrite(STDOUT, "Cashbook tables are absent and dependency definitions passed. No DDL ran.\n");
        return 0;
    }
    if (!cashbook_migration_creation_matches($session, $reviewed)) {
        fwrite(STDERR, "The deployment session does not match the reviewed trigger creation settings. No DDL ran.\n");
        return 1;
    }

    try {
        $sql = @file_get_contents(__DIR__ . '/../database/migrations/20261118_add_cashbook.sql');
        if ($sql === false) {
            throw new RuntimeException('Cashbook migration SQL is unreadable.');
        }
        $statements = cashbook_migration_statements($sql);
    } catch (Throwable $exception) {
        fwrite(STDERR, "The checked-in Cashbook SQL could not be prepared. No DDL ran.\n");
        return 1;
    }

    fwrite(STDOUT, "Applying Cashbook DDL. Inspect the target after any interruption because completed statements persist.\n");
    foreach ($statements as $object => $statement) {
        try {
            $pdo->exec($statement);
        } catch (Throwable $exception) {
            fwrite(STDERR, "Cashbook DDL stopped at $object. Its outcome may be uncertain. Earlier successful statements were reported above. Inspect for a partial installation before retrying.\n");
            return 1;
        }
        fwrite(STDOUT, "Created $object.\n");
    }

    try {
        $result = cashbook_deployment_schema($pdo, cashbook_read_session($pdo), $reviewed);
    } catch (Throwable $exception) {
        fwrite(STDERR, "All six CREATE statements returned success. Post-apply validation could not finish. The DDL remains in place.\n");
        return 1;
    }
    if ($result['state'] !== 'compatible') {
        fwrite(STDERR, "All six CREATE statements returned success. Post-apply validation reported {$result['state']}. {$result['detail']} The DDL remains in place.\n");
        return 1;
    }
    fwrite(STDOUT, "Cashbook schema applied and structurally verified. Disposable enforcement testing and operator approval are still required before activation.\n");

    return 0;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit(1);
    }
    exit(cashbook_migration_main(array_slice($argv, 1)));
}
