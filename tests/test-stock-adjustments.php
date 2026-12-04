<?php

function stock_test_usage(): void
{
    fwrite(STDOUT, <<<'TEXT'
Usage: php tests/test-stock-adjustments.php <command>

  --help                         Show this help; no database connection.
  list                           List prepared cases; no database connection.
  check-config [NONSTANDARD_ACK]  Validate environment only; no database connection.
  schema-sql schema|migration     Print fixture DDL only; no connection.
  run --ack-disposable=DB_NAME [NONSTANDARD_ACK]
                                 Connect, verify isolation, write fixtures, test, clean up.

  NONSTANDARD_ACK is --ack-nonstandard-target=HOST:PORT/DB_NAME and is required only
  when FM_TEST_DB_NAME is outside the default prefix.

Required environment (no defaults or application configuration fallback):
  FM_TEST_DB_HOST       Explicit TCP hostname/IP; use an address rather than localhost.
  FM_TEST_DB_PORT       Explicit port, 1 through 65535.
  FM_TEST_DB_NAME       furnishme_stock_test_ followed by letters, digits or underscores.
                        Another name needs NONSTANDARD_ACK, a separate _test word
                        (never the shared test or test_* namespace), and must differ
                        from DB_NAME in config/config.local.php.
  FM_TEST_DB_USER       Dedicated non-root account restricted to this test database.
  FM_TEST_DB_PASSWORD   Explicit nonempty password; never passed on the command line.

Before running, a database administrator must provision a disposable MariaDB 10.4+
DATABASE and import the reviewed output of schema-sql into it. The output contains
only users, categories, products and stock_movements, without seeds. Use separate
empty databases for the schema and migration variants. Never import a store dump.
This harness does not execute DDL, create/drop databases, or run a migration entrypoint.

Use 64-bit PHP with pdo_mysql. Require InnoDB, autocommit, foreign_key_checks and
check_constraint_checks enabled. The four tables must be empty, with no other
objects, and reserved exclusively for this run. Do not run concurrently or point an
application at them. Metadata can hide triggers/routines/events from restricted
accounts; the provisioning administrator must independently verify their absence.

Grant SELECT on the entire exact database, so the table inventory cannot hide other
tables, and INSERT, UPDATE and DELETE only on the four exact fixture tables.
MariaDB may also require REFERENCES on that exact database to expose foreign-key
target names in REFERENTIAL_CONSTRAINTS; table-level REFERENCES is not allowed.
Database-wide SELECT/REFERENCES must escape every underscore with backslash:
`furnishme\_stock\_test\_example`.*. No global privileges except USAGE, roles,
wildcard database grants, GRANT OPTION, DDL or cross-database grants are allowed.
Do not use provisioning/admin credentials to run tests.

--ack-disposable must equal FM_TEST_DB_NAME exactly. It acknowledges fixture writes
and that this is an exclusive disposable database, not the working store database.
--ack-nonstandard-target must equal FM_TEST_DB_HOST:FM_TEST_DB_PORT/FM_TEST_DB_NAME
exactly. It relaxes only the name prefix; grant, schema, four-table and empty-table
preflight checks are unchanged, so populated or shared databases are still refused.
Fixtures use unpredictable run-specific names and IDs; normal cleanup removes only
this run's rows. A failed/uncertain cleanup leaves rows for manual inspection, never
a broad purge. Interrupted runs may require administrator inspection before rerunning.

Exit codes: 0 success; 1 failed test, connection, isolation or cleanup; 2 invalid usage/config.
No command is run automatically. Only run connects to a database.
TEXT
    );
    fwrite(STDOUT, "\n");
}

function stock_test_cases(): array
{
    return [
        'schema' => 'Schema and migration compatibility',
        'add' => 'Add 5 to stock 10 -> 15',
        'reduce' => 'Reduce 3 from stock 10 -> 7',
        'insufficient' => 'Insufficient stock rejection',
        'overflow' => 'Maximum-stock overflow rejection',
        'replay' => 'Duplicate request applies only once',
        'conflict' => 'Changed-payload replay conflict',
        'atomic' => 'Stock and movement atomicity',
        'attribution' => 'Correct acting-admin attribution',
        'history' => 'Manual history values',
    ];
}

function stock_test_protected_names(string $appConfigFile): array
{
    if (!file_exists($appConfigFile)) {
        return [];
    }
    $appConfig = is_readable($appConfigFile) ? (static fn(string $file) => include $file)($appConfigFile) : null;
    if (!is_array($appConfig) || !is_string($appConfig['DB_NAME'] ?? null) || $appConfig['DB_NAME'] === '') {
        throw new InvalidArgumentException('Could not read DB_NAME from the application configuration; refusing a nonstandard target.');
    }

    return [$appConfig['DB_NAME']];
}

function stock_test_nonstandard_target(array $config, string $acknowledgment, string $appConfigFile): void
{
    $name = $config['NAME'];
    if ($acknowledgment !== '--ack-nonstandard-target=' . $config['HOST'] . ':' . $config['PORT'] . '/' . $name) {
        throw new InvalidArgumentException('--ack-nonstandard-target must equal FM_TEST_DB_HOST:FM_TEST_DB_PORT/FM_TEST_DB_NAME exactly.');
    }
    // MariaDB installs commonly grant anonymous access to the shared test and test_* databases.
    if (preg_match('/_test(?:_|\z)/i', $name) !== 1 || preg_match('/\Atest(?:_|\z)/i', $name) === 1) {
        throw new InvalidArgumentException('A nonstandard FM_TEST_DB_NAME needs a separate _test word and must not use the shared test or test_* namespace.');
    }
    foreach (stock_test_protected_names($appConfigFile) as $protected) {
        if (strcasecmp($protected, $name) === 0) {
            throw new InvalidArgumentException('FM_TEST_DB_NAME matches the application database; refusing it as a disposable target.');
        }
    }
}

function stock_test_config(?string $nonstandardAck = null, ?string $appConfigFile = null): array
{
    $config = [];
    foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $field) {
        $value = getenv('FM_TEST_DB_' . $field);
        if ($value === false || $value === '') {
            throw new InvalidArgumentException('FM_TEST_DB_' . $field . ' must be explicitly set and nonempty.');
        }
        $config[$field] = $value;
    }
    if (
        $config['HOST'] !== trim($config['HOST']) ||
        strcasecmp($config['HOST'], 'localhost') === 0 ||
        (preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]*\z/', $config['HOST']) !== 1 &&
            filter_var($config['HOST'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)
    ) {
        throw new InvalidArgumentException('FM_TEST_DB_HOST must be an explicit TCP hostname or IP, without DSN delimiters.');
    }
    if (
        preg_match('/\A[1-9][0-9]{0,4}\z/', $config['PORT']) !== 1 ||
        (int) $config['PORT'] > 65535
    ) {
        throw new InvalidArgumentException('FM_TEST_DB_PORT must be a decimal port from 1 through 65535.');
    }
    $standardName = preg_match('/\Afurnishme_stock_test_[A-Za-z0-9_]+\z/', $config['NAME']) === 1;
    if (
        strlen($config['NAME']) > 64 ||
        preg_match('/\A[A-Za-z0-9_]+\z/', $config['NAME']) !== 1 ||
        ($nonstandardAck === null && !$standardName)
    ) {
        throw new InvalidArgumentException('FM_TEST_DB_NAME must start with furnishme_stock_test_ and be a safe identifier of at most 64 characters.');
    }
    if ($nonstandardAck !== null && $standardName) {
        throw new InvalidArgumentException('FM_TEST_DB_NAME already uses the default prefix; omit --ack-nonstandard-target.');
    }
    if (
        trim($config['USER']) !== $config['USER'] || strcasecmp($config['USER'], 'root') === 0 ||
        preg_match('/[\x00-\x1f\x7f]/', $config['USER']) === 1 || strpos($config['PASSWORD'], "\0") !== false
    ) {
        throw new InvalidArgumentException('Use a dedicated non-root FM_TEST_DB_USER and a password without NUL bytes.');
    }
    if ($nonstandardAck !== null) {
        stock_test_nonstandard_target($config, $nonstandardAck, $appConfigFile ?? dirname(__DIR__) . '/config/config.local.php');
    }

    return $config;
}

function stock_test_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual) . '.');
    }
}

function stock_test_require(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function stock_test_schema_statements(string $source): array
{
    require_once __DIR__ . '/../scripts/migrate-stock-movements.php';
    $sql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    stock_test_require(is_string($sql), 'Could not read the schema SQL.');
    $sql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    stock_test_require(is_string($sql), 'Could not parse the schema SQL.');
    $tables = [];
    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        // Cashbook and refund append-only triggers are outside the stock fixture.
        if (
            preg_match(
                "/\ACREATE TRIGGER `(cashbooks|cashbook_entries|order_refunds)_no_(update|delete)`"
                . "\s+BEFORE (UPDATE|DELETE) ON `\\1` FOR EACH ROW"
                . "\s+SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '[^']+'\z/",
                $statement,
                $trigger
            ) === 1 && $trigger[2] === strtolower($trigger[3])
        ) {
            continue;
        }
        stock_test_require(
            preg_match('/\ACREATE TABLE `([a-z_]+)`\s*\(.*\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci\z/s', $statement, $match) === 1,
            'Schema SQL contains a statement outside the supported CREATE TABLE contract.'
        );
        stock_test_require(!isset($tables[$match[1]]), 'Duplicate CREATE TABLE statement.');
        $tables[$match[1]] = $statement;
    }
    $selected = [];
    foreach (['users', 'categories', 'products', 'stock_movements'] as $table) {
        stock_test_require(isset($tables[$table]), 'Missing required schema table: ' . $table);
        $selected[$table] = $tables[$table];
    }
    $migrations = dirname(__DIR__) . '/database/migrations/';
    $legacy = stock_migration_statement($migrations . STOCK_LEGACY_MIGRATION_FILE);
    $upgrade = stock_provenance_statements($migrations . STOCK_PROVENANCE_MIGRATION_FILE);
    stock_test_same(
        stock_test_table_clauses($selected['stock_movements']),
        stock_test_upgraded_clauses($legacy, $upgrade[0]),
        'Fresh schema and the original migration plus provenance upgrade must agree'
    );
    if ($source === 'migration') {
        $selected['stock_movements'] = $legacy;
        $selected = array_merge($selected, $upgrade);
    }

    return $selected;
}

function stock_test_table_clauses(string $sql): array
{
    stock_test_require(preg_match('/\ACREATE TABLE `stock_movements` \(\R(.*)\R\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci\z/s',
        $sql, $table) === 1, 'Unexpected stock table definition.');
    $clauses = array_map(static fn(string $sql): string => trim(preg_replace('/\s+/', ' ', $sql)), preg_split('/,\R/', $table[1]));
    sort($clauses);
    return $clauses;
}

// Project the reviewed ALTER clauses onto the original table definition without a database.
function stock_test_upgraded_clauses(string $legacy, string $upgrade): array
{
    $clauses = stock_test_table_clauses($legacy);
    stock_test_require(preg_match('/\AALTER TABLE `stock_movements`\R(.*)\z/s', $upgrade, $alter) === 1, 'Missing provenance ALTER.');
    foreach (preg_split('/,\R/', $alter[1]) as $raw) {
        $clause = trim(preg_replace('/\s+/', ' ', $raw));
        if (preg_match('/\ADROP (FOREIGN KEY|INDEX) (`[^`]+`)\z/', $clause, $drop) === 1) {
            $prefix = ($drop[1] === 'INDEX' ? 'KEY ' : 'CONSTRAINT ') . $drop[2] . ' ';
            $matching = array_filter($clauses, static fn(string $sql): bool => str_starts_with($sql, $prefix));
            stock_test_same(1, count($matching), 'ALTER must drop exactly one known index or constraint');
            $clauses = array_diff_key($clauses, $matching);
        } elseif (preg_match('/\ACHANGE COLUMN (`[^`]+`) (`[^`]+`) (.+)\z/', $clause, $rename) === 1) {
            $position = array_search($rename[1] . ' ' . $rename[3], $clauses, true);
            stock_test_require($position !== false, 'Attribution columns must be renamed without data conversion.');
            $clauses[$position] = $rename[2] . ' ' . $rename[3];
        } elseif (preg_match("/\AADD COLUMN (`origin` .+) DEFAULT 'manual_adjustment' AFTER `actor_username`\z/", $clause, $origin) === 1) {
            $clauses[] = $origin[1]; // The validated second ALTER removes this temporary default.
        } elseif (preg_match('/\AADD ((?:KEY|CONSTRAINT) .+)\z/', $clause, $addition) === 1) {
            $clauses[] = $addition[1];
        } else {
            stock_test_same('ALGORITHM=COPY', $clause, 'Unknown ALTER clause');
        }
    }
    sort($clauses);
    return $clauses;
}

function stock_test_restricted_grants(PDO $pdo, string $database): void
{
    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    stock_test_require($grants !== [], 'Could not inspect test-account grants.');
    $databaseScope = '`' . str_replace('_', '\\_', $database) . '`.*';
    $hasDatabaseSelect = false;
    $tableScopes = [];
    foreach (['users', 'categories', 'products', 'stock_movements'] as $table) {
        $tableScopes[] = '`' . $database . '`.`' . $table . '`';
    }
    foreach ($grants as $grant) {
        stock_test_require(
            stripos($grant, 'WITH GRANT OPTION') === false &&
            preg_match('/\AGRANT (.+?) ON (.+?) TO /', $grant, $match) === 1,
            'Test account has unsupported grants, role membership or GRANT OPTION.'
        );
        $privileges = array_map('trim', explode(',', $match[1]));
        if ($privileges === ['USAGE'] && $match[2] === '*.*') {
            continue;
        }
        if ($match[2] === $databaseScope) {
            stock_test_require(
                array_diff($privileges, ['SELECT', 'REFERENCES']) === [],
                'Database-wide privileges must contain only SELECT and REFERENCES.'
            );
            $hasDatabaseSelect = $hasDatabaseSelect || in_array('SELECT', $privileges, true);
            continue;
        }
        stock_test_require(
            in_array($match[2], $tableScopes, true),
            'Test account has global, wildcard, cross-database or unrelated-table privileges.'
        );
        stock_test_require(
            array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']) === [],
            'Fixture-table grants must contain only SELECT, INSERT, UPDATE and DELETE.'
        );
    }
    stock_test_require($hasDatabaseSelect, 'Exact-database SELECT is required to inspect the complete table inventory.');
}

function stock_test_connect(array $config): PDO
{
    $pdo = new PDO(
        'mysql:host=' . $config['HOST'] . ';port=' . $config['PORT'] . ';dbname=' . $config['NAME'] . ';charset=utf8mb4',
        $config['USER'],
        $config['PASSWORD'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 5,
            (defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false,
        ]
    );
    stock_test_same($config['NAME'], (string) $pdo->query('SELECT DATABASE()')->fetchColumn(), 'Connected database');
    $identity = (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
    stock_test_require($identity !== '' && $identity[0] !== '@' && stripos($identity, 'root@') !== 0, 'Anonymous/root database identities are forbidden.');
    stock_test_restricted_grants($pdo, $config['NAME']);

    return $pdo;
}

function stock_test_preflight(PDO $pdo): void
{
    $expected = ['categories', 'products', 'stock_movements', 'users'];
    $objects = $pdo->query(
        'SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
    )->fetchAll();
    stock_test_same($expected, array_column($objects, 'TABLE_NAME'), 'Disposable database must contain exactly the four test tables');
    foreach ($objects as $object) {
        stock_test_same('BASE TABLE', $object['TABLE_TYPE'], 'Fixture object type');
        stock_test_same('innodb', strtolower((string) $object['ENGINE']), 'Fixture storage engine');
    }
    foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $table => $column) {
        stock_test_same('0', (string) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.' . $table . ' WHERE ' . $column . ' = DATABASE()'
        )->fetchColumn(), 'Visible non-table objects are forbidden: ' . $table);
    }
    stock_test_same('ready', stock_schema_state($pdo), 'Stock backend schema/runtime compatibility');
    stock_test_same('ready', stock_migration_state($pdo), 'Migration compatibility');
    stock_test_require(schema_tables_compatible($pdo, $expected), 'Fixture table contracts are incompatible.');
    foreach ($expected as $table) {
        stock_test_same(false, $pdo->query('SELECT 1 FROM `' . $table . '` LIMIT 1')->fetchColumn(), 'Refusing a populated fixture table: ' . $table);
    }
}

function stock_test_fixtures(PDO $pdo, array &$fixtures): void
{
    $pdo->beginTransaction();
    try {
        $insertUser = $pdo->prepare(
            "INSERT INTO users (username, email, password_hash, role, is_active) VALUES (:username, :email, :password_hash, 'admin', 1)"
        );
        foreach (['actor', 'other'] as $key) {
            $username = $fixtures['tag'] . '_' . $key;
            $email = $username . '@example.invalid';
            $insertUser->execute([
                'username' => $username,
                'email' => $email,
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            ]);
            $fixtures['admins'][$key] = ['id' => (string) $pdo->lastInsertId(), 'username' => $username, 'email' => $email];
        }
        $category = $pdo->prepare('INSERT INTO categories (name, slug, is_active) VALUES (:name, :slug, 0)');
        $category->execute(['name' => $fixtures['tag'], 'slug' => $fixtures['tag']]);
        $fixtures['category_id'] = (string) $pdo->lastInsertId();
        $insertProduct = $pdo->prepare(
            'INSERT INTO products (category_id, sku, name, slug, price, stock_quantity, is_active, is_featured)
             VALUES (:category_id, :sku, :name, :slug, 1.00, :stock_quantity, 0, 0)'
        );
        foreach (array_keys(stock_test_cases()) as $key) {
            if ($key === 'schema') {
                continue;
            }
            $name = $fixtures['tag'] . '_' . $key;
            $insertProduct->execute([
                'category_id' => $fixtures['category_id'],
                'sku' => $name,
                'name' => $name,
                'slug' => $name,
                'stock_quantity' => $key === 'overflow' ? '4294967295' : '10',
            ]);
            $fixtures['products'][$key] = ['id' => (string) $pdo->lastInsertId(), 'name' => $name, 'sku' => $name, 'slug' => $name];
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        stock_rollback_confirmed($pdo);
        throw $exception;
    }
}

function stock_test_request(array &$fixtures, string $case, string $operation, string $quantity, string $reference = ''): array
{
    $operationId = stock_generate_operation_id();
    $fixtures['operations'][] = $operationId;

    return [
        'product_id' => $fixtures['products'][$case]['id'],
        'operation' => $operation,
        'quantity' => $quantity,
        'reason' => 'Manual test ' . $fixtures['tag'] . ' ' . $case,
        'reference' => $reference,
        'operation_id' => $operationId,
    ];
}

function stock_test_outcome(PDO $pdo, array $result, array $input, string $status): void
{
    stock_test_same($status, $result['status'] ?? null, 'Adjustment status');
    stock_test_same($input['operation_id'], $result['operation_id'] ?? null, 'Returned operation ID');
    stock_test_same(false, $result['lookup_required'] ?? null, 'Unexpected uncertain outcome');
    stock_test_same(false, $result['discard_connection'] ?? null, 'Unexpected unusable connection');
    stock_test_same(false, $pdo->inTransaction(), 'Backend must close its transaction');
    if (!in_array($status, ['applied', 'replayed'], true)) {
        stock_test_same(null, $result['movement'] ?? null, 'Rejected request must not return a movement');
    }
}

function stock_test_balance(PDO $pdo, string $productId, string $quantity, int $movements): void
{
    $statement = $pdo->prepare('SELECT stock_quantity FROM products WHERE id = :id');
    $statement->execute(['id' => $productId]);
    stock_test_same($quantity, (string) $statement->fetchColumn(), 'Persisted stock');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE product_id = :id');
    $statement->execute(['id' => $productId]);
    stock_test_same((string) $movements, (string) $statement->fetchColumn(), 'Persisted movement count');
}

function stock_test_history(PDO $pdo, array $fixtures, string $case, array $input, array $result, string $delta, string $before, string $after): void
{
    $statement = $pdo->prepare('SELECT * FROM stock_movements WHERE operation_id = :operation_id');
    $statement->execute(['operation_id' => $input['operation_id']]);
    $rows = $statement->fetchAll();
    stock_test_same(1, count($rows), 'Exactly one history row for the operation');
    $row = $rows[0];
    $actor = $fixtures['admins']['actor'];
    $product = $fixtures['products'][$case];
    $expected = [
        'product_id' => $product['id'],
        'actor_user_id' => $actor['id'],
        'product_name' => $product['name'],
        'sku' => $product['sku'],
        'actor_username' => $actor['username'],
        'origin' => 'manual_adjustment',
        'delta' => $delta,
        'quantity_before' => $before,
        'quantity_after' => $after,
        'reason' => trim($input['reason']),
        'reference' => trim($input['reference']) === '' ? null : trim($input['reference']),
        'operation_id' => $input['operation_id'],
    ];
    $expected['request_hash'] = hash('sha256', json_encode([
        'stock-adjustment-v1', $actor['id'], $product['id'], $input['operation'],
        (string) (int) $input['quantity'], $expected['reason'], $expected['reference'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    foreach ($expected as $field => $value) {
        stock_test_same($value, $row[$field] === null ? null : (string) $row[$field], 'History field ' . $field);
    }
    stock_test_require(stock_id_value((string) $row['id']) !== null, 'History ID must be a valid positive ID.');
    stock_test_require(preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $row['created_at']) === 1, 'History creation timestamp is missing/invalid.');
    stock_test_same((string) $row['actor_user_id'], $result['movement']['admin_id'] ?? null, 'Manual service Admin identity');
    foreach (['id', 'product_id', 'delta', 'quantity_before', 'quantity_after', 'created_at'] as $field) {
        stock_test_same((string) $row[$field], $result['movement'][$field] ?? null, 'Returned movement field ' . $field);
    }
}

class StockTestInsertFailure
{
    public ?PDO $pdo = null;
    public string $operationId;
    public bool $triggered = false;
    public ?string $stockDuringInsert = null;
    public ?int $driverError = null;
}

class StockTestStatement extends PDOStatement
{
    private StockTestInsertFailure $failure;

    protected function __construct(StockTestInsertFailure $failure)
    {
        $this->failure = $failure;
    }

    public function execute(?array $params = null): bool
    {
        if (
            preg_match('/\A\s*INSERT INTO stock_movements\s*\(/i', $this->queryString) === 1 &&
            ($params['operation_id'] ?? null) === $this->failure->operationId
        ) {
            $this->failure->triggered = true;
            $probe = $this->failure->pdo->prepare('SELECT stock_quantity FROM products WHERE id = :id');
            $probe->execute(['id' => $params['product_id']]);
            $this->failure->stockDuringInsert = (string) $probe->fetchColumn();
            // Force a real CHECK failure after the real UPDATE, without changing backend code or schema.
            $params['reason'] = '';
            try {
                return parent::execute($params);
            } catch (PDOException $exception) {
                $this->failure->driverError = (int) ($exception->errorInfo[1] ?? 0);
                throw $exception;
            }
        }

        return parent::execute($params);
    }
}

function stock_test_case(PDO $pdo, array $config, array &$fixtures, string $case): void
{
    $actorId = $fixtures['admins']['actor']['id'];
    $productId = $fixtures['products'][$case]['id'];
    if (in_array($case, ['add', 'reduce', 'insufficient', 'overflow'], true)) {
        $settings = [
            'add' => ['add', '5', 'applied', '15', 1, '5', '10'],
            'reduce' => ['reduce', '3', 'applied', '7', 1, '-3', '10'],
            'insufficient' => ['reduce', '11', 'insufficient_stock', '10', 0, null, '10'],
            'overflow' => ['add', '1', 'stock_overflow', '4294967295', 0, null, '4294967295'],
        ];
        [$operation, $quantity, $status, $after, $count, $delta, $before] = $settings[$case];
        $input = stock_test_request($fixtures, $case, $operation, $quantity);
        $result = apply_manual_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $result, $input, $status);
        stock_test_balance($pdo, $productId, $after, $count);
        if ($status === 'applied') {
            stock_test_history($pdo, $fixtures, $case, $input, $result, $delta, $before, $after);
        } else {
            stock_test_outcome($pdo, lookup_stock_adjustment($pdo, $actorId, $input), $input, 'not_found');
        }

        return;
    }
    if ($case === 'replay' || $case === 'conflict') {
        $input = stock_test_request($fixtures, $case, 'add', '5');
        $first = apply_manual_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $first, $input, 'applied');
        if ($case === 'replay') {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $replayed = apply_manual_stock_adjustment($pdo, $actorId, $input);
                stock_test_outcome($pdo, $replayed, $input, 'replayed');
                stock_test_same($first['movement'], $replayed['movement'], 'Replay returns the original movement');
            }
        } else {
            foreach (['operation' => 'reduce', 'quantity' => '6', 'reason' => 'Changed reason', 'reference' => 'Changed reference', 'product_id' => $fixtures['products']['history']['id']] as $field => $value) {
                $changed = $input;
                $changed[$field] = $value;
                stock_test_outcome($pdo, apply_manual_stock_adjustment($pdo, $actorId, $changed), $changed, 'operation_conflict');
                stock_test_outcome($pdo, lookup_stock_adjustment($pdo, $actorId, $changed), $changed, 'operation_conflict');
            }
            stock_test_outcome($pdo, apply_manual_stock_adjustment($pdo, $fixtures['admins']['other']['id'], $input), $input, 'operation_conflict');
            stock_test_balance($pdo, $fixtures['products']['history']['id'], '10', 0);
        }
        $lookup = lookup_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $lookup, $input, 'replayed');
        stock_test_same($first['movement'], $lookup['movement'], 'Lookup returns the original movement');
        stock_test_balance($pdo, $productId, '15', 1);
        stock_test_history($pdo, $fixtures, $case, $input, $first, '5', '10', '15');

        return;
    }
    if ($case === 'atomic') {
        $input = stock_test_request($fixtures, $case, 'add', '5');
        $failure = new StockTestInsertFailure();
        $failure->operationId = $input['operation_id'];
        $faultPdo = stock_test_connect($config);
        $failure->pdo = $faultPdo;
        try {
            $faultPdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StockTestStatement::class, [$failure]]);
            $result = apply_manual_stock_adjustment($faultPdo, $actorId, $input);
            stock_test_outcome($faultPdo, $result, $input, 'database_error');
            stock_test_same(true, $failure->triggered, 'Failure must occur at the movement INSERT');
            stock_test_same('15', $failure->stockDuringInsert, 'Product UPDATE must occur before injected failure');
            stock_test_same(4025, $failure->driverError, 'MariaDB must reject the history CHECK constraint');
        } finally {
            $rolledBack = stock_rollback_confirmed($faultPdo);
            $failure->pdo = null;
            $faultPdo = null;
            stock_test_require($rolledBack, 'Fault-injection connection rollback was not confirmed.');
        }
        stock_test_balance($pdo, $productId, '10', 0);
        stock_test_outcome($pdo, lookup_stock_adjustment($pdo, $actorId, $input), $input, 'not_found');
        $result = apply_manual_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $result, $input, 'applied');
        stock_test_balance($pdo, $productId, '15', 1);
        stock_test_history($pdo, $fixtures, $case, $input, $result, '5', '10', '15');

        return;
    }
    if ($case === 'attribution') {
        $input = stock_test_request($fixtures, $case, 'add', '5');
        $input['admin_id'] = $fixtures['admins']['other']['id'];
        $input['admin_username'] = $fixtures['admins']['other']['username'];
        $result = apply_manual_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $result, $input, 'applied');
        stock_test_history($pdo, $fixtures, $case, $input, $result, '5', '10', '15');
        stock_test_outcome($pdo, lookup_stock_adjustment($pdo, $fixtures['admins']['other']['id'], $input), $input, 'operation_conflict');
        stock_test_balance($pdo, $productId, '15', 1);

        return;
    }
    if ($case === 'history') {
        $input = stock_test_request($fixtures, $case, 'reduce', '0002', '  REF-' . $fixtures['tag'] . '  ');
        $input['reason'] = "  Manual shelf count \u{2013} caf\u{00e9}  ";
        $result = apply_manual_stock_adjustment($pdo, $actorId, $input);
        stock_test_outcome($pdo, $result, $input, 'applied');
        stock_test_balance($pdo, $productId, '8', 1);
        stock_test_history($pdo, $fixtures, $case, $input, $result, '-2', '10', '8');

        return;
    }

    throw new RuntimeException('Unknown stock test case.');
}

function stock_test_cleanup(PDO $pdo, array $fixtures): void
{
    $pdo->beginTransaction();
    try {
        $productIds = array_column($fixtures['products'], 'id');
        $adminIds = array_column($fixtures['admins'], 'id');
        if ($fixtures['operations'] !== [] && $productIds !== [] && $adminIds !== []) {
            $products = implode(',', array_fill(0, count($productIds), '?'));
            $admins = implode(',', array_fill(0, count($adminIds), '?'));
            $movement = $pdo->prepare('DELETE FROM stock_movements WHERE operation_id = ? AND product_id IN (' . $products . ') AND actor_user_id IN (' . $admins . ')');
            foreach ($fixtures['operations'] as $operationId) {
                $movement->execute(array_merge([$operationId], $productIds, $adminIds));
            }
        }
        $product = $pdo->prepare('DELETE FROM products WHERE id = :id AND sku = :sku AND slug = :slug AND category_id = :category_id');
        foreach ($fixtures['products'] as $fixture) {
            $product->execute(['id' => $fixture['id'], 'sku' => $fixture['sku'], 'slug' => $fixture['slug'], 'category_id' => $fixtures['category_id']]);
            $remaining = $pdo->prepare('SELECT COUNT(*) FROM products WHERE id = :id');
            $remaining->execute(['id' => $fixture['id']]);
            stock_test_same('0', (string) $remaining->fetchColumn(), 'Cleanup refused a product with changed ownership markers');
        }
        if ($fixtures['category_id'] !== null) {
            $category = $pdo->prepare('DELETE FROM categories WHERE id = :id AND slug = :slug');
            $category->execute(['id' => $fixtures['category_id'], 'slug' => $fixtures['tag']]);
            $remaining = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE id = :id');
            $remaining->execute(['id' => $fixtures['category_id']]);
            stock_test_same('0', (string) $remaining->fetchColumn(), 'Cleanup refused a category with changed ownership markers');
        }
        $admin = $pdo->prepare('DELETE FROM users WHERE id = :id AND username = :username AND email = :email');
        foreach ($fixtures['admins'] as $fixture) {
            $admin->execute($fixture);
            $remaining = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = :id');
            $remaining->execute(['id' => $fixture['id']]);
            stock_test_same('0', (string) $remaining->fetchColumn(), 'Cleanup refused an account with changed ownership markers');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        stock_rollback_confirmed($pdo);
        throw $exception;
    }
}

function stock_test_error(Throwable $exception): string
{
    return $exception instanceof PDOException
        ? 'Database operation failed; check the isolated server, grants and schema. Connection details are not printed.'
        : $exception->getMessage();
}

function stock_test_run(array $config): int
{
    require_once dirname(__DIR__) . '/app/stock.php';
    require_once dirname(__DIR__) . '/app/schema_compat.php';
    $fixtures = ['tag' => 'fmst_' . bin2hex(random_bytes(12)), 'admins' => [], 'products' => [], 'category_id' => null, 'operations' => []];
    $pdo = null;
    $fixturesStarted = false;
    $passed = 0;
    $failed = false;
    try {
        stock_test_schema_statements('schema');
        $pdo = stock_test_connect($config);
        stock_test_preflight($pdo);
        fwrite(STDOUT, 'Run ' . $fixtures['tag'] . ' on disposable database ' . $config['NAME'] . "\n");
        fwrite(STDOUT, 'PASS 1/10 ' . stock_test_cases()['schema'] . " (DDL agreement and live compatibility; no migration applied)\n");
        $passed++;
        $fixturesStarted = true;
        stock_test_fixtures($pdo, $fixtures);
        foreach (stock_test_cases() as $case => $label) {
            if ($case === 'schema') {
                continue;
            }
            stock_test_case($pdo, $config, $fixtures, $case);
            $passed++;
            fwrite(STDOUT, 'PASS ' . $passed . '/10 ' . $label . "\n");
        }
    } catch (Throwable $exception) {
        $failed = true;
        fwrite(STDERR, 'FAIL ' . (isset($label) ? $label : 'schema/isolation/fixture setup') . ': ' . stock_test_error($exception) . "\n");
    } finally {
        $rolledBack = $pdo === null || stock_rollback_confirmed($pdo);
        $pdo = null;
        if (!$rolledBack) {
            $failed = true;
            fwrite(STDERR, "Rollback was not confirmed; cleanup skipped. Inspect the disposable database manually.\n");
        } elseif ($fixturesStarted) {
            try {
                $cleanupPdo = stock_test_connect($config);
                stock_test_same('ready', stock_schema_state($cleanupPdo), 'Cleanup requires the unchanged compatible schema/runtime');
                stock_test_cleanup($cleanupPdo, $fixtures);
                fwrite(STDOUT, "PASS scoped fixture cleanup\n");
            } catch (Throwable $exception) {
                $failed = true;
                fwrite(STDERR, 'FAIL scoped fixture cleanup: ' . stock_test_error($exception) . "\n");
            } finally {
                $cleanupPdo = null;
            }
        }
        if ($failed && $fixturesStarted) {
            fwrite(STDERR, 'Inspection identifiers: ' . json_encode($fixtures, JSON_UNESCAPED_SLASHES) . "\n");
        }
    }
    fwrite(STDOUT, $passed . '/10 cases passed; ' . ($failed ? 'FAILED or incomplete.' : 'all passed and fixtures cleaned.') . "\n");

    return $failed ? 1 : 0;
}

function stock_test_main(array $arguments): int
{
    $command = $arguments[1] ?? '--help';
    if (($command === '--help' || $command === 'help') && count($arguments) <= 2) {
        stock_test_usage();

        return count($arguments) === 1 ? 2 : 0;
    }
    if ($command === 'list' && count($arguments) === 2) {
        foreach (array_values(stock_test_cases()) as $index => $label) {
            fwrite(STDOUT, ($index + 1) . '. ' . $label . "\n");
        }

        return 0;
    }
    if ($command === 'schema-sql' && count($arguments) === 3 && in_array($arguments[2], ['schema', 'migration'], true)) {
        foreach (stock_test_schema_statements($arguments[2]) as $statement) {
            fwrite(STDOUT, $statement . ";\n\n");
        }

        return 0;
    }
    $isCheck = $command === 'check-config' && in_array(count($arguments), [2, 3], true);
    $isRun = $command === 'run' && in_array(count($arguments), [3, 4], true);
    if (!$isCheck && !$isRun) {
        throw new InvalidArgumentException('Invalid arguments. Use --help; no database connection was opened.');
    }
    $nonstandardAck = $arguments[$isRun ? 3 : 2] ?? null;
    $config = stock_test_config($nonstandardAck);
    if ($command === 'check-config') {
        if ($nonstandardAck !== null) {
            fwrite(STDOUT, "Nonstandard disposable target acknowledged; run still requires the unchanged isolation preflight.\n");
        }
        fwrite(STDOUT, "Configuration syntax is valid. No connection, grant check, database preflight or writes performed.\n");

        return 0;
    }
    if ($arguments[2] !== '--ack-disposable=' . $config['NAME']) {
        throw new InvalidArgumentException('Run requires --ack-disposable equal to FM_TEST_DB_NAME. No connection was opened.');
    }
    if (PHP_INT_SIZE < 8 || !extension_loaded('pdo_mysql')) {
        throw new InvalidArgumentException('64-bit PHP with pdo_mysql is required. No connection was opened.');
    }

    return stock_test_run($config);
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        echo "This test harness can only be run from the command line.\n";
        exit(1);
    }
    try {
        exit(stock_test_main($argv));
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(2);
    } catch (Throwable $exception) {
        fwrite(STDERR, stock_test_error($exception) . "\n");
        exit(1);
    }
}
