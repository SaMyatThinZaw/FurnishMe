<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_reporting.php';
require_once __DIR__ . '/../scripts/migrate-cashbook.php';
require_once __DIR__ . '/fixtures/stock-movement-fixture.php';

const REPORT_LIVE_HOST = '127.0.0.1';
const REPORT_LIVE_PORT = 3306;
const REPORT_LIVE_DATABASE = 'furnishme_cashbook_test_p13f_reporting';
const REPORT_LIVE_TARGET = REPORT_LIVE_HOST . ':' . REPORT_LIVE_PORT . '/' . REPORT_LIVE_DATABASE;
const REPORT_LIVE_ACK = '--provision=' . REPORT_LIVE_TARGET;
const REPORT_LIVE_PREFLIGHT_ACK = '--preflight=' . REPORT_LIVE_TARGET;
const REPORT_LIVE_RESUME_ACK = '--resume=' . REPORT_LIVE_TARGET;
const REPORT_LIVE_PASSWORD_ENV = 'CASHBOOK_P13F_PROVISION_PASSWORD';
const REPORT_LIVE_COMMERCE_TABLES = ['users', 'categories', 'products', 'orders', 'order_items', 'order_payments', 'stock_movements', 'order_refunds'];
const REPORT_LIVE_PARTIAL_TABLES = ['categories', 'users'];

function reportLiveRequire(bool $condition, string $detail): void
{
    if (!$condition) {
        throw new RuntimeException($detail);
    }
}

final class ReportLivePdo extends PDO
{
    public ?Closure $afterSnapshotClock = null;
    public bool $startedReadOnlySnapshot = false;

    public function exec(string $statement): int|false
    {
        $result = parent::exec($statement);
        if ($statement === 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' && $result !== false) {
            $this->startedReadOnlySnapshot = true;
        }
        return $result;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $statement = parent::query($query, $fetchMode, ...$fetchModeArgs);
        if ($query === 'SELECT UTC_TIMESTAMP(0)' && $this->afterSnapshotClock !== null) {
            $callback = $this->afterSnapshotClock;
            $this->afterSnapshotClock = null;
            // Buffer this one row before the callback. The service still receives
            // and validates the actual server result below.
            $utc = $statement->fetchColumn();
            $callback($this, $utc);
            return new ReportLiveClock($utc);
        }
        return $statement;
    }
}

final class ReportLiveClock extends PDOStatement
{
    public function __construct(private mixed $utc)
    {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $utc = $this->utc;
        $this->utc = false;
        return $column === 0 ? $utc : false;
    }
}

function reportLiveConnect(array $account, bool $selectDatabase = true, bool $instrument = false): PDO
{
    $dsn = 'mysql:host=' . REPORT_LIVE_HOST . ';port=' . REPORT_LIVE_PORT . ';charset=utf8mb4'
        . ($selectDatabase ? ';dbname=' . REPORT_LIVE_DATABASE : '');
    $class = $instrument ? ReportLivePdo::class : PDO::class;
    $pdo = new $class($dsn, $account['user'], $account['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        (defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false,
    ]);
    reportLiveRequire($pdo->getAttribute(PDO::ATTR_CONNECTION_STATUS) === REPORT_LIVE_HOST . ' via TCP/IP',
        'Expected a loopback TCP connection');
    reportLiveRequire($pdo->query('SELECT DATABASE()')->fetchColumn() === ($selectDatabase ? REPORT_LIVE_DATABASE : null),
        'Unexpected selected database');
    if ($account['user'] !== 'root') {
        reportLiveRequire($pdo->query('SELECT CURRENT_USER()')->fetchColumn() === $account['user'] . '@' . REPORT_LIVE_HOST,
            'Unexpected fixture account');
    }
    if ($selectDatabase) {
        $modes = cashbook_sql_modes((string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());
        $mode = implode(',', array_unique([...$modes, 'STRICT_ALL_TABLES', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE']));
        $statement = $pdo->prepare('SET SESSION sql_mode = :mode');
        $statement->execute(['mode' => $mode]);
        $pdo->exec("SET SESSION time_zone = '+00:00', SESSION tx_isolation = 'REPEATABLE-READ'");
        reportLiveRequire(cashbook_session_compatible(cashbook_read_session($pdo)), 'Fixture session policy is incompatible');
    }
    return $pdo;
}

function reportLiveProvisioner(string $password): PDO
{
    $root = ['user' => 'root', 'password' => $password];
    $server = reportLiveConnect($root, selectDatabase: false);
    $identity = $server->query('SELECT VERSION() AS version, @@port AS port, CURRENT_USER() AS account,
        @@log_bin AS log_bin')->fetch();
    reportLiveRequire(preg_match('/\A(?:5\.5\.5-)?10\.4\.32-MariaDB\b/i', $identity['version']) === 1
        && (int) $identity['port'] === REPORT_LIVE_PORT && str_starts_with($identity['account'], 'root@'),
        'Expected the authorized provisioner on local MariaDB 10.4.32');
    reportLiveRequire((int) $identity['log_bin'] === 0, 'Expected the local XAMPP server with binary logging disabled for trigger installation');
    return $server;
}

function reportLiveFixtureStatements(): array
{
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    reportLiveRequire(is_string($schema), 'Could not read commerce fixture schema');
    foreach (REPORT_LIVE_COMMERCE_TABLES as $table) {
        reportLiveRequire(preg_match('/^CREATE TABLE `' . $table . '` \([\s\S]*?;/m', $schema, $definition) === 1,
            'Could not locate an existing fixture table definition');
        $commerceStatements[$table] = $definition[0];
    }
    $migration = file_get_contents(__DIR__ . '/../database/migrations/20261118_add_cashbook.sql');
    reportLiveRequire(is_string($migration), 'Could not read existing Cashbook fixture definitions');
    return [...$commerceStatements, ...cashbook_migration_statements($migration)];
}

function reportLiveProvision(PDO $server, array $statements, string &$databaseState): array
{
    $database = REPORT_LIVE_DATABASE;
    $query = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE LOWER(SCHEMA_NAME) = ?');
    $query->execute([$database]);
    $exists = (int) $query->fetchColumn() !== 0;
    $databaseState = $exists ? 'pre-existing and untouched' : 'verified absent';
    reportLiveRequire(!$exists, 'Disposable database must be absent before provisioning');
    // A concurrent creation also stops this run. Preserve the database on every path.
    $server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    $databaseState = 'created and preserved';
    fwrite(STDOUT, 'Verified absence and created ' . REPORT_LIVE_TARGET . ' over loopback TCP on MariaDB 10.4.32.' . PHP_EOL);

    foreach (['deploy', 'reader', 'writer'] as $purpose) {
        $user = 'cb_p13f_' . $purpose . '_' . bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(32));
        $accounts[$purpose] = ['user' => $user, 'password' => $secret];
        $principal[$purpose] = "'$user'@'127.0.0.1'";
        // Plaintext test credentials never enter SQL, files or output.
        $hash = '*' . strtoupper(sha1(sha1($secret, true)));
        $server->exec("CREATE USER {$principal[$purpose]} IDENTIFIED BY PASSWORD '$hash'");
    }
    foreach (reportLiveDeploymentGrants() as $table => $privileges) {
        $server->exec("GRANT $privileges ON `$database`.`$table` TO {$principal['deploy']}");
    }

    reportLiveInstall(reportLiveConnect($accounts['deploy']), $statements);
    reportLiveGrantExecutionAccounts($server, $principal);
    return ['reader' => $accounts['reader'], 'writer' => $accounts['writer']];
}

function reportLiveDeploymentGrants(bool $original = false): array
{
    $grants = array_fill_keys(REPORT_LIVE_COMMERCE_TABLES, 'CREATE');
    foreach (CASHBOOK_SCHEMA_DEPENDENCIES as $table) {
        $grants[$table] = 'SELECT, CREATE';
    }
    if (!$original) {
        $grants['categories'] = $grants['products'] = 'CREATE, REFERENCES';
        $grants['users'] = $grants['order_payments'] = 'SELECT, CREATE, REFERENCES';
    } else {
        unset($grants['order_refunds']);
    }
    return $grants + array_fill_keys(CASHBOOK_TABLES, 'SELECT, CREATE, TRIGGER');
}

function reportLiveInstall(PDO $deployment, array $statements): void
{
    foreach ($statements as $object => $statement) {
        try {
            $deployment->exec($statement);
        } catch (PDOException $exception) {
            $code = (int) ($exception->errorInfo[1] ?? 0);
            throw new RuntimeException("Fixture DDL failed at $object (driver code $code)");
        }
    }
    $session = cashbook_read_session($deployment);
    $reviewed = ['definer' => $session['account'], 'sql_mode' => $session['sql_mode'], 'client_charset' => $session['client_charset'],
        'connection_collation' => $session['connection_collation'], 'database_collation' => $session['database_collation']];
    // Table-level grants can hide CHECK_CONSTRAINTS. Read the same SHOW CREATE
    // fallback as runtime, then apply the full deployment classifier and trigger checks.
    $schemaResult = cashbook_classify_schema(cashbook_read_schema_metadata($deployment, restricted: true),
        REPORT_LIVE_DATABASE, $reviewed);
    reportLiveRequire($schemaResult['state'] === 'compatible', 'Disposable fixture failed privileged schema verification: '
        . $schemaResult['state'] . '. ' . $schemaResult['detail']);
    reportLiveRequire(cashbook_show_create_state($deployment, REPORT_LIVE_DATABASE, installed: true) === 'compatible',
        'Disposable fixture failed deployment SHOW CREATE verification');
    fwrite(STDOUT, "Dedicated deployment account installed and verified the fixture schema and four triggers.\n");
}

function reportLiveRuntimeGrants(): array
{
    // A non-DML privilege exposes the Cashbook FK actions to this read-only account.
    return array_fill_keys(CASHBOOK_SCHEMA_DEPENDENCIES, 'SELECT')
        + ['order_refunds' => 'SELECT']
        + array_fill_keys(CASHBOOK_TABLES, 'SELECT, REFERENCES');
}

function reportLiveGrantExecutionAccounts(PDO $server, array $principal): void
{
    $database = REPORT_LIVE_DATABASE;
    foreach (reportLiveRuntimeGrants() as $table => $privileges) {
        $server->exec("GRANT $privileges ON `$database`.`$table` TO {$principal['reader']}");
    }
    foreach ([...REPORT_LIVE_COMMERCE_TABLES, ...CASHBOOK_TABLES] as $table) {
        $privileges = $table === 'categories' ? 'INSERT' : 'SELECT, INSERT';
        $server->exec("GRANT $privileges ON `$database`.`$table` TO {$principal['writer']}");
    }
}

function reportLiveGrantMap(PDO $pdo, ?string $principal = null): array
{
    $sql = $principal === null ? 'SHOW GRANTS' : "SHOW GRANTS FOR $principal";
    $grants = [];
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        // Authentication clauses are deliberately excluded from the result and diagnostics.
        reportLiveRequire(!str_contains($grant, 'WITH GRANT OPTION'), 'Unexpected grant option on a fixture account');
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
            continue;
        }
        $scope = preg_quote(REPORT_LIVE_DATABASE, '/');
        reportLiveRequire(preg_match('/\AGRANT ([A-Z, ]+) ON `' . $scope . '`\.`([a-z_]+)` TO /', $grant, $parts) === 1,
            'Unexpected privilege, role or grant scope on a fixture account');
        reportLiveRequire(!isset($grants[$parts[2]]), 'Duplicate fixture grant scope');
        $grants[$parts[2]] = $parts[1];
    }
    return $grants;
}

function reportLiveAssertPartialFixture(PDO $server, array $statements): void
{
    $database = REPORT_LIVE_DATABASE;
    $server->exec("USE `$database`");
    reportLiveRequire($server->query('SELECT DATABASE()')->fetchColumn() === $database, 'Unexpected resume database');
    $query = $server->query('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
        FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME = DATABASE()');
    reportLiveRequire($query->fetch(PDO::FETCH_NUM) === ['utf8mb4', 'utf8mb4_general_ci'], 'Unexpected fixture database defaults');
    $tables = $server->query('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES
        WHERE BINARY TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_KEY_PAIR);
    reportLiveRequire($tables === array_fill_keys(REPORT_LIVE_PARTIAL_TABLES, 'BASE TABLE'),
        'Resume requires exactly the preserved categories and users tables');
    foreach (['TRIGGER', 'ROUTINE', 'EVENT'] as $kind) {
        $count = $server->query("SELECT COUNT(*) FROM information_schema.{$kind}S
            WHERE BINARY {$kind}_SCHEMA = DATABASE()")->fetchColumn();
        reportLiveRequire((int) $count === 0, 'Unexpected fixture trigger, routine or event');
    }
    foreach (REPORT_LIVE_PARTIAL_TABLES as $table) {
        $actual = $server->query("SHOW CREATE TABLE `$table`")->fetch()['Create Table'];
        // Normalize only the render differences observed on the exact MariaDB version.
        $expected = cashbook_sql_tokens(rtrim($statements[$table], ';'));
        $expected = str_replace([' int unsigned ', ' current_timestamp ', ' text null '],
            [' int ( 10 ) unsigned ', ' current_timestamp ( ) ', ' text default null '], $expected . ' ');
        reportLiveRequire(cashbook_sql_tokens($actual) === trim($expected), "Incompatible preserved fixture definition for $table");
        reportLiveRequire($server->query("SELECT 1 FROM `$table` LIMIT 1")->fetchColumn() === false,
            "Unexpected existing data in fixture table $table");
    }
}

function reportLiveResumeAccounts(PDO $server): array
{
    $rows = $server->query("SELECT User, Host, JSON_VALUE(Priv, '$.access') AS global_access,
        JSON_VALUE(Priv, '$.plugin') AS authentication_plugin FROM mysql.global_priv
        WHERE BINARY LEFT(User, 8) = 'cb_p13f_'")->fetchAll();
    reportLiveRequire(count($rows) === 3, 'Expected exactly three previously created reporting test accounts');
    $accounts = $principal = [];
    foreach ($rows as ['User' => $user, 'Host' => $host, 'global_access' => $globalAccess,
        'authentication_plugin' => $plugin]) {
        reportLiveRequire($host === REPORT_LIVE_HOST && preg_match('/\Acb_p13f_(deploy|reader|writer)_[0-9a-f]{8}\z/', $user, $match) === 1
            && !isset($accounts[$match[1]]), 'Unexpected reporting test account identity');
        reportLiveRequire((string) $globalAccess === '0' && $plugin === 'mysql_native_password',
            'Unexpected reporting account global privileges or authentication method');
        $purpose = $match[1];
        $accounts[$purpose] = ['user' => $user];
        $principal[$purpose] = "'$user'@'$host'";
        $grants = reportLiveGrantMap($server, $principal[$purpose]);
        reportLiveRequire($grants == ($purpose === 'deploy' ? reportLiveDeploymentGrants(original: true) : []),
            "Unexpected existing grant profile for the $purpose account");
    }
    $targetGrantees = $server->query('SELECT DISTINCT User, Host FROM mysql.tables_priv
        WHERE BINARY Db = DATABASE()')->fetchAll();
    reportLiveRequire($targetGrantees === [['User' => $accounts['deploy']['user'], 'Host' => REPORT_LIVE_HOST]],
        'Unexpected table grantee on the preserved fixture');
    foreach (['db', 'columns_priv', 'procs_priv'] as $table) {
        reportLiveRequire((int) $server->query("SELECT COUNT(*) FROM mysql.`$table` WHERE BINARY Db = DATABASE()")->fetchColumn() === 0,
            'Unexpected database, column or routine grant on the preserved fixture');
    }
    return [$accounts, $principal];
}

function reportLiveResume(PDO $server, array $statements, bool $inspectOnly): array
{
    reportLiveAssertPartialFixture($server, $statements);
    [$accounts, $principal] = reportLiveResumeAccounts($server);
    fwrite(STDOUT, "Verified exact local target, two compatible empty fixture tables, and the three original grant profiles.\n");
    if ($inspectOnly) {
        return [];
    }
    foreach ($accounts as $purpose => &$account) {
        $environment = 'CASHBOOK_P13F_' . strtoupper($purpose) . '_PASSWORD';
        $password = getenv($environment);
        reportLiveRequire(is_string($password) && $password !== '', "Existing $purpose account password is required in $environment");
        $account['password'] = $password;
        putenv($environment);
    }
    unset($account, $password);
    // Authenticate all three accounts before altering grants or resuming fixture DDL.
    reportLiveConnect($accounts['reader'], selectDatabase: false);
    reportLiveConnect($accounts['writer'], selectDatabase: false);
    $deployment = reportLiveConnect($accounts['deploy']);
    $lock = $deployment->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([REPORT_LIVE_DATABASE . '_resume']);
    reportLiveRequire((int) $lock->fetchColumn() === 1, 'Another fixture resume is in progress');
    $lock->closeCursor();
    reportLiveAssertPartialFixture($server, $statements);
    reportLiveResumeAccounts($server);

    $denied = false;
    try {
        $deployment->exec($statements['products']);
    } catch (PDOException $exception) {
        $denied = (int) ($exception->errorInfo[1] ?? 0) === 1142
            && preg_match('/\bREFERENCES command denied\b.*\bcategories\b/i', $exception->errorInfo[2] ?? '') === 1;
    }
    reportLiveRequire($denied, 'The original products DDL denial did not match REFERENCES on categories');
    fwrite(STDOUT, "Reproduced MariaDB 1142: CREATE TABLE products was denied REFERENCES on categories.\n");

    $database = REPORT_LIVE_DATABASE;
    $server->exec("GRANT REFERENCES ON `$database`.`categories` TO {$principal['deploy']}");
    // Retain the original CREATE in the GRANT because products does not yet exist.
    $server->exec("GRANT CREATE, REFERENCES ON `$database`.`products` TO {$principal['deploy']}");
    foreach (['users', 'order_payments'] as $parent) {
        $server->exec("GRANT REFERENCES ON `$database`.`$parent` TO {$principal['deploy']}");
    }
    $server->exec("GRANT CREATE ON `$database`.`order_refunds` TO {$principal['deploy']}");
    reportLiveRequire(reportLiveGrantMap($deployment) == reportLiveDeploymentGrants(), 'Incorrect corrected deployment grants');
    reportLiveInstall($deployment, array_diff_key($statements, array_flip(REPORT_LIVE_PARTIAL_TABLES)));
    reportLiveGrantExecutionAccounts($server, $principal);
    return ['reader' => $accounts['reader'], 'writer' => $accounts['writer']];
}

function reportLiveExec(PDO $pdo, string $sql, array $parameters): void
{
    $pdo->prepare($sql)->execute($parameters);
}

function reportLiveActorsAndStock(PDO $pdo): void
{
    $pdo->exec("INSERT INTO users (id, username, email, password_hash, role, is_active) VALUES
        (1, 'Fictional Current Admin', 'admin@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (2, 'Fictional Buyer', 'buyer@example.invalid', 'fixture-login-disabled', 'customer', 1),
        (3, 'Fictional Inactive', 'inactive@example.invalid', 'fixture-login-disabled', 'admin', 0)");
    $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (1, 'Fixture Furniture', 'fixture-furniture')");
    $pdo->exec("INSERT INTO products (id, category_id, sku, name, slug, price, stock_quantity) VALUES
        (1, 1, 'FIX-SKU-1', 'Fixture Desk', 'fixture-desk', 6.00, 7),
        (2, 1, 'FIX-SKU-2', 'Fixture Lamp', 'fixture-lamp', 4.00, 8)");
    stock_fixture_insert_manual_movement($pdo, ['product_id' => 1, 'actor_user_id' => 1, 'product_name' => 'Fixture Desk',
        'sku' => 'FIX-SKU-1', 'actor_username' => 'Fictional Current Admin', 'delta' => 2, 'quantity_before' => 5,
        'quantity_after' => 7, 'reason' => 'Fictional fixture', 'operation_id' => hash('sha256', 'p13f stock operation'),
        'request_hash' => hash('sha256', 'p13f stock intent')]);
}

function reportLiveOrder(PDO $pdo, int $id, string $total, string $status = 'pending'): void
{
    reportLiveExec($pdo, 'INSERT INTO orders (id, order_reference, user_id, recipient_name, phone_number,
            delivery_address, order_total, checkout_token, status)
        VALUES (?, ?, 2, ?, ?, ?, ?, ?, ?)', [$id, "FIX-ORDER-$id", 'Fixture Recipient', '000',
        'Fictional address', $total, hash('sha256', "p13f fictional checkout $id"), $status]);
}

function reportLivePayment(PDO $pdo, int $id, string $amount, string $utc, string $currency = 'USD', string $method = 'cash_on_delivery'): void
{
    reportLiveExec($pdo, 'INSERT INTO order_payments (id, order_id, receipt_reference, amount, currency, payment_method, recorded_by, paid_at)
        VALUES (?, ?, ?, ?, ?, ?, 1, ?)', [$id, $id, "FIX-RECEIPT-$id", $amount, $currency, $method, $utc]);
}

function reportLiveEntry(PDO $pdo, int $id, string $type, string $direction, string $amount, string $date, string $utc,
    ?string $category = null, ?int $reverse = null, ?int $replace = null, ?int $operation = null): void
{
    $operation ??= $id;
    reportLiveExec($pdo, 'INSERT INTO cashbook_entries (id, cashbook_id, entry_type, expense_category, direction,
            amount, business_date, description, reference, recorded_by, recorded_by_username, recorded_at_utc,
            reverses_entry_id, replaces_entry_id, operation_id, operation_part, request_hash)
        VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)', [$id, $type, $category, $direction, $amount, $date,
        $reverse === null ? 'Fictional entry' : 'Fictional correction reason', $reverse === null ? 'FIX-REF' : null,
        'Fictional Admin at Posting', $utc, $reverse, $replace, hash('sha256', "p13f fixture operation $operation"),
        $replace === null ? 1 : 2, hash('sha256', "p13f fixture intent $operation")]);
}

function reportLiveBook(PDO $pdo, string $start, string $boundary, string $today, string $utc): void
{
    reportLiveExec($pdo, "INSERT INTO cashbooks (id, name, currency, business_timezone, start_date, start_at_utc,
        created_by, created_by_username, created_at_utc) VALUES (1, 'Fixture Operating Cash', 'USD', 'Asia/Yangon', ?, ?, 1, ?, ?)",
        [$start, $boundary, 'Fictional Admin at Posting', $boundary]);
    reportLiveEntry($pdo, 1, 'opening_balance', 'in', '100.00', $start, $boundary);
    reportLiveEntry($pdo, 2, 'operating_expense', 'out', '25.00', $start, $boundary, 'delivery_transport');
    reportLiveEntry($pdo, 3, 'inventory_purchase', 'out', '30.00', $start, $boundary);
    reportLiveEntry($pdo, 4, 'owner_contribution', 'in', '12.34', $start, $boundary);
    reportLiveEntry($pdo, 5, 'operating_expense', 'in', '25.00', $today, $utc, 'delivery_transport', reverse: 2);
    reportLiveEntry($pdo, 6, 'operating_expense', 'out', '20.00', $today, $utc, 'supplies', replace: 2, operation: 5);
    reportLiveEntry($pdo, 7, 'opening_balance', 'out', '100.00', $start, $utc, reverse: 1);
    reportLiveEntry($pdo, 8, 'opening_balance', 'in', '80.00', $start, $utc, replace: 1, operation: 7);
    reportLiveEntry($pdo, 9, 'owner_withdrawal', 'out', '100.00', $today, $utc);
}

function reportLiveService(array $account, ?Closure $hook = null): CashbookReportingService
{
    return new CashbookReportingService(static function () use ($account, $hook): PDO {
        $pdo = reportLiveConnect($account, instrument: $hook !== null);
        if ($hook !== null) {
            $pdo->afterSnapshotClock = $hook;
        }
        return $pdo;
    }, ['CASHBOOK_ENABLED' => true, 'DB_NAME' => REPORT_LIVE_DATABASE],
        ['approved' => true, 'reviewed_restricted_profile' => true]);
}

function reportLiveReady(CashbookReportingService $service, array $filters = []): array
{
    $report = $service->report(1, $filters);
    reportLiveRequire($report['state'] === 'ready', 'Expected ready report. Returned ' . $report['state'] . ' ' . ($report['reason'] ?? $report['detail']));
    return $report;
}

function reportLiveRows(PDO $pdo): array
{
    $rows = [];
    foreach (['users', 'products', 'stock_movements', 'orders', 'order_items', 'order_payments', 'order_refunds', ...CASHBOOK_TABLES] as $table) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll();
    }
    return $rows;
}

function reportLiveDenied(PDO $pdo, string $sql, int $code): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $exception) {
        reportLiveRequire((int) ($exception->errorInfo[1] ?? 0) === $code, 'Expected a different MariaDB denial reason');
        return;
    }
    throw new RuntimeException('Unexpected write access in reporting permission probe');
}

function reportLiveInvalidPayment(CashbookReportingService $service, array $filters, int $id, string $reason, int $count): void
{
    $report = $service->report(1, $filters);
    reportLiveRequire($report['state'] === 'unavailable' && ($report['reason'] ?? null) === 'invalid_payment_source'
        && array_intersect(['lifetime', 'period', 'history', 'opening'], array_keys($report)) === []
        && $report['payment_diagnostics']['count'] === $count,
        'Source integrity failure did not suppress combined figures and history');
    $samples = array_column($report['payment_diagnostics']['samples'], 'reason', 'payment_id');
    reportLiveRequire(($samples[$id] ?? null) === $reason, 'Source integrity diagnostic did not identify the failing receipt');
}

function reportLiveDates(string $utc): array
{
    $today = cashbook_business_date_from_instant(cashbook_read_utc_instant($utc));
    $start = cashbook_parse_calendar_date($today)->modify('first day of last month')->modify('+14 days')->format('Y-m-d');
    return [$start, $today];
}

function reportLiveRun(array $accounts, Closure $pass): void
{
    $writer = reportLiveConnect($accounts['writer']);
    $service = reportLiveService($accounts['reader']);
    reportLiveActorsAndStock($writer);
    reportLiveRequire($service->report(1)['state'] === 'uninitialized', 'An empty book should be uninitialized');
    foreach ([2, 3, 4] as $actor) {
        reportLiveRequire(($service->report($actor)['reason'] ?? null) === 'admin_required', 'Non-active-admin actor acquired report access');
    }
    $pass('Restricted schema readiness and active administrator gate');

    $utc = $writer->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    [$start, $today] = reportLiveDates($utc);
    $startUtc = cashbook_setup_start_utc($start);
    $boundary = $startUtc->format('Y-m-d H:i:s');
    $all = ['range' => 'all'];
    fwrite(STDOUT, "Fixture Cashbook start $start Asia/Yangon ($boundary UTC), current business date $today.\n");
    reportLiveBook($writer, $start, $boundary, $today, $utc);
    reportLiveOrder($writer, 1, '999.99', 'completed');
    reportLiveRequire(reportLiveReady($service, $all)['lifetime']['cod_received_cents'] === 0, 'Unpaid completed order contributed cash');
    $pass('Unpaid completed order contributes zero COD');

    foreach ([2 => '40.00', 3 => '10.00', 4 => '10.00', 5 => '1.23'] as $id => $amount) {
        reportLiveOrder($writer, $id, $amount);
    }
    $writer->exec("INSERT INTO order_items (order_id, product_id, product_name, sku, unit_price, quantity, line_total)
        VALUES (3, 1, 'Fixture Desk', 'FIX-SKU-1', 6.00, 1, 6.00), (3, 2, 'Fixture Lamp', 'FIX-SKU-2', 4.00, 1, 4.00)");
    reportLivePayment($writer, 2, '40.00', $startUtc->modify('-1 second')->format('Y-m-d H:i:s'), 'EUR');
    reportLivePayment($writer, 3, '10.00', $boundary);
    reportLivePayment($writer, 4, '10.00', $boundary);
    reportLivePayment($writer, 5, '1.23', cashbook_business_midnight_utc(substr($today, 0, 7) . '-01')->format('Y-m-d H:i:s'));
    reportLiveVerifySeededReports($writer, $accounts['reader'], $utc, $pass);
}

function reportLiveVerifySeededReports(PDO $writer, array $readerAccount, string $utc, Closure $pass): void
{
    $service = reportLiveService($readerAccount);
    $now = cashbook_read_utc_instant($utc);
    [$start] = reportLiveDates($utc);
    $month = ['range' => 'month', 'month' => substr($start, 0, 7)];
    $all = ['range' => 'all'];
    $before = reportLiveRows($writer);
    $report = reportLiveReady($service, $all);
    $codHistory = reportLiveReady($service, $all + ['entry_type' => 'cod_payment'])['history']['rows'];
    reportLiveRequire($report['lifetime']['cod_received_cents'] === 2123 && array_column($codHistory, 'source_id') === [5, 4, 3]
        && $codHistory[2]['business_date'] === $start && $codHistory[2]['order']['id'] === 3
        && $codHistory[2]['order']['receipt_reference'] === 'FIX-RECEIPT-3'
        && $codHistory[2]['administrator']['name_kind'] === 'current', 'COD amount, boundary or source attribution mismatch');
    $pass('Equal receipts count twice, payment ID counts once, opening cutoff excludes earlier receipts');

    $life = $report['lifetime'];
    reportLiveRequire($life['net_owner_contributions_cents'] === 1234 && $life['net_inventory_purchase_payments_cents'] === 3000
        && $life['net_owner_withdrawals_cents'] === 10000 && $life['gross_manual_in_cents'] === 3734
        && $life['gross_manual_out_cents'] === 17500 && $life['recorded_balance_cents'] === -3643, 'Manual summaries or negative balance mismatch');
    $pass('Manual expenses, owner movements, gross totals, and negative recorded balance');

    $opening = reportLiveReady($service, ['history_view' => 'opening'] + $month);
    reportLiveRequire($report['opening']['original_cents'] === 10000 && $report['opening']['current_cents'] === 8000
        && array_column($opening['history']['rows'], 'source_id') === [8, 7, 1]
        && $life['expense_category_net_cents']['delivery_transport'] === 0
        && $life['expense_category_net_cents']['supplies'] === 2000 && $life['net_operating_expenses_cents'] === 2000,
        'Opening restatement or ordinary correction mismatch');
    $pass('Opening restatement and original, reversal, replacement history');

    $history = reportLiveReady($service, $month);
    $current = reportLiveReady($service);
    $filtered = reportLiveReady($service, ['expense_category' => 'delivery_transport']);
    reportLiveRequire($history['period']['from'] === $start && $history['period']['closing_balance_cents'] === 5734
        && $current['period']['brought_forward_cents'] === 5734 && $current['period']['movement_cents'] === -9377
        && $current['period']['closing_balance_cents'] === -3643 && $filtered['lifetime'] === $current['lifetime']
        && $filtered['period'] === $current['period'] && array_column($filtered['history']['rows'], 'source_id') === [5],
        'Historical/current month, brought-forward or category filter mismatch');
    $day = reportLiveReady($service, ['range' => 'custom', 'from' => $start, 'to' => $start]);
    reportLiveRequire($day['period']['cod_received_cents'] === 2000, 'Custom Yangon day did not include both boundary payments');
    $pass('Current and historical date ranges, custom boundary, and category-independent totals');

    $page1 = reportLiveReady($service, $all + ['page_size' => 5]);
    $page2 = reportLiveReady($service, $all + ['page_size' => 5, 'page' => 2]);
    reportLiveRequire($page1['history']['has_next'] && !$page2['history']['has_next']
        && [...array_column($page1['history']['rows'], 'source_key'), ...array_column($page2['history']['rows'], 'source_key')]
            === array_column($report['history']['rows'], 'source_key'), 'Deterministic SQL pagination mismatch');
    reportLiveRequire($before === reportLiveRows($writer), 'Reporting changed stock, commerce or cashbook rows');
    $pass('Stable SQL pagination and unchanged stock, order, payment and Cashbook records');

    $reader = reportLiveConnect($readerAccount);
    reportLiveRequire(reportLiveGrantMap($reader) == reportLiveRuntimeGrants(), 'Unexpected reporting runtime grants');
    reportLiveDenied($reader, 'UPDATE order_payments SET amount = amount WHERE id = 0', 1142);
    reportLiveDenied($reader, 'UPDATE order_refunds SET amount = amount WHERE id = 0', 1142);
    reportLiveDenied($reader, 'DELETE FROM cashbook_entries WHERE id = 0', 1142);
    $columns = 'id, cashbook_id, entry_type, expense_category, direction, amount, business_date, description, reference,
        recorded_by, recorded_by_username, recorded_at_utc, reverses_entry_id, replaces_entry_id, operation_id, operation_part, request_hash';
    $insert = "INSERT INTO cashbook_entries ($columns) SELECT $columns FROM cashbook_entries WHERE id = 0";
    reportLiveDenied($reader, $insert, 1142);
    $writer->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $writer->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        reportLiveDenied($writer, $insert, 1792);
    } finally {
        $writer->rollBack();
    }
    $probed = false;
    $withProbe = reportLiveService($readerAccount, static function (ReportLivePdo $pdo) use (&$probed, $insert): void {
        reportLiveRequire($pdo->startedReadOnlySnapshot && $pdo->inTransaction(), 'Report must have an active read-only snapshot');
        reportLiveDenied($pdo, $insert, 1142);
        $probed = true;
    });
    reportLiveReady($withProbe, $all);
    reportLiveRequire($probed && $before === reportLiveRows($writer), 'Read-only transaction probe did not execute safely');
    $pass('Runtime DML denied (1142), live report started a read-only snapshot, and insert-capable control was denied (1792)');

    $writerId = (int) $writer->query('SELECT CONNECTION_ID()')->fetchColumn();
    $readerId = 0;
    $commitCutoff = null;
    $afterCommitRows = null;
    $during = reportLiveService($readerAccount, static function (PDO $reader, string $asOf)
        use ($writer, $writerId, &$readerId, &$commitCutoff, &$afterCommitRows): void {
        $readerId = (int) $reader->query('SELECT CONNECTION_ID()')->fetchColumn();
        reportLiveRequire($writerId > 0 && $readerId > 0 && $readerId !== $writerId && $reader->inTransaction(),
            'Concurrent fixture requires an active report snapshot and an independent writer connection');
        $commitCutoff = $asOf;
        $writer->beginTransaction();
        try {
            reportLiveOrder($writer, 6, '2.00');
            reportLivePayment($writer, 6, '2.00', $asOf);
            reportLiveEntry($writer, 10, 'owner_contribution', 'in', '3.00',
                cashbook_business_date_from_instant(cashbook_read_utc_instant($asOf)), $asOf);
            $writer->commit();
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollBack();
            }
        }
        $afterCommitRows = reportLiveRows($writer);
    });
    $oldSnapshot = reportLiveReady($during, $all);
    $newSnapshot = reportLiveReady($service, $all);
    reportLiveRequire($oldSnapshot['as_of_utc'] === $commitCutoff && $oldSnapshot['lifetime'] === $report['lifetime']
        && $oldSnapshot['period']['closing_balance_cents'] === -3643
        && $oldSnapshot['history']['rows'] === $report['history']['rows'] && $newSnapshot['lifetime']['recorded_balance_cents'] === -3143
        && $newSnapshot['lifetime']['cod_received_cents'] === 2323 && $newSnapshot['lifetime']['net_owner_contributions_cents'] === 1534
        && count($newSnapshot['history']['rows']) === count($oldSnapshot['history']['rows']) + 2,
        'Concurrent entries at the same cutoff leaked into the established snapshot or were absent later');
    reportLiveRequire($afterCommitRows === reportLiveRows($writer), 'Snapshot reports changed persisted fixture rows');
    $pass("Concurrent COD and manual commits at $commitCutoff UTC appear only in a later report snapshot"
        . " (reader connection $readerId, writer connection $writerId)");

    reportLiveExec($writer, 'INSERT INTO order_refunds (payment_id, operation_id, recorded_by, reason, amount, currency, paid_out_at_utc)
        VALUES (3, ?, 1, ?, 10.00, ?, UTC_TIMESTAMP(0))', [hash('sha256', 'p13f fixture refund'), 'Fictional full payout', 'USD']);
    $withRefund = reportLiveReady($service, $all + ['entry_type' => 'customer_refund']);
    reportLiveRequire($withRefund['lifetime']['cod_received_cents'] === 2323
        && $withRefund['lifetime']['customer_refunds_cents'] === 1000
        && $withRefund['lifetime']['recorded_balance_cents'] === -4143
        && array_column($withRefund['history']['rows'], 'entry_type') === ['customer_refund'],
        'Restricted reader did not report the refund separately from gross COD');
    $pass('Restricted reader reports a full refund without changing gross COD');

    // Keep the integrity-test evidence in the disposable database. Never
    // rewrite earlier payment timestamps or relax SQL mode to create a fixture.
    reportLiveOrder($writer, 7, '1.00');
    reportLivePayment($writer, 7, '1.00', $utc, 'EUR');
    reportLiveInvalidPayment($service, $month, 7, 'invalid_currency', 1);
    reportLiveOrder($writer, 8, '1.00');
    reportLivePayment($writer, 8, '-0.01', $utc);
    reportLiveInvalidPayment($service, $month, 8, 'invalid_amount', 2);
    $pass('Mixed currency and negative amount invalidate even a historical report');

    reportLiveOrder($writer, 9, '1.00');
    reportLivePayment($writer, 9, '1.00', $now->modify('+1 day')->format('Y-m-d H:i:s'));
    reportLiveInvalidPayment($service, $month, 9, 'future_timestamp', 3);
    $pass('Future payment timestamp invalidates every financial result');

    $count = 3;
    foreach ([10 => ['0000-00-00 00:00:00', 'cash_on_delivery', 'invalid_timestamp'],
        11 => [$utc, 'fixture_bad_method', 'invalid_method']] as $id => [$paidAt, $method, $reason]) {
        reportLiveOrder($writer, $id, '1.00');
        try {
            reportLivePayment($writer, $id, '1.00', $paidAt, method: $method);
        } catch (PDOException $exception) {
            $code = (int) ($exception->errorInfo[1] ?? 0);
            reportLiveRequire(in_array($code, [1265, 1292, 1525], true),
                'Unexpected error while attempting a strict-mode invalid fixture');
            fwrite(STDOUT, "LIMITATION Strict SQL mode rejected the $reason fixture (driver code $code). Its report-path rejection is covered offline.\n");
            continue;
        }
        reportLiveInvalidPayment($service, $month, $id, $reason, ++$count);
        $pass("Historical report detects $reason data accepted by the fixture server");
    }
}

function reportLiveMain(array $arguments): int
{
    if ($arguments === ['--help']) {
        fwrite(STDOUT, 'Usage: php tests/test-cashbook-reporting-live.php <exact option>' . PHP_EOL
            . '  ' . REPORT_LIVE_ACK . '    Create an absent database with fresh-fixture approval.' . PHP_EOL
            . '  ' . REPORT_LIVE_PREFLIGHT_ACK . '    Inspect the preserved partial fixture without changes.' . PHP_EOL
            . '  ' . REPORT_LIVE_RESUME_ACK . '    Resume only the verified empty partial fixture with explicit approval.' . PHP_EOL
            . 'Supply ' . REPORT_LIVE_PASSWORD_ENV . ' explicitly in the harness process environment.' . PHP_EOL
            . 'For resume, inject CASHBOOK_P13F_DEPLOY_PASSWORD, CASHBOOK_P13F_READER_PASSWORD and '
            . 'CASHBOOK_P13F_WRITER_PASSWORD from a local credential store into that process only.' . PHP_EOL);
        return 0;
    }

    $password = getenv(REPORT_LIVE_PASSWORD_ENV);
    if (!in_array($arguments, [[REPORT_LIVE_ACK], [REPORT_LIVE_PREFLIGHT_ACK], [REPORT_LIVE_RESUME_ACK]], true) || $password === false) {
        fwrite(STDOUT, 'SKIPPED Live reporting requires exact target acknowledgment and provisioner credentials for '
            . REPORT_LIVE_TARGET . '. No server connection was opened.' . PHP_EOL);
        return 2;
    }

    $databaseState = 'preserved';
    $passed = 0;
    try {
        cashbook_require_64_bit_php();
        $statements = reportLiveFixtureStatements();
        $server = reportLiveProvisioner($password);
        unset($password);
        putenv(REPORT_LIVE_PASSWORD_ENV);
        $inspectOnly = $arguments === [REPORT_LIVE_PREFLIGHT_ACK];
        $accounts = $arguments === [REPORT_LIVE_ACK]
            ? reportLiveProvision($server, $statements, $databaseState) : reportLiveResume($server, $statements, $inspectOnly);
        unset($server);
        if ($inspectOnly) {
            return 0;
        }
        reportLiveRun($accounts, static function (string $detail) use (&$passed): void {
            $passed++;
            fwrite(STDOUT, "PASS $detail\n");
        });
        fwrite(STDOUT, "Cashbook reporting live: $passed passed, 0 failed. Disposable database $databaseState.\n");
        return 0;
    } catch (PDOException $exception) {
        $code = (int) ($exception->errorInfo[1] ?? 0);
        fwrite(STDERR, "FAIL MariaDB operation (driver code $code). $passed passed. Disposable database $databaseState.\n");
    } catch (RuntimeException $exception) {
        fwrite(STDERR, "FAIL {$exception->getMessage()}. $passed passed. Disposable database $databaseState.\n");
    } catch (Throwable) {
        fwrite(STDERR, "FAIL Unexpected fixture error. $passed passed. Disposable database $databaseState.\n");
    }
    return 1;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(reportLiveMain(array_slice($argv, 1)));
}
