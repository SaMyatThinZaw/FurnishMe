<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_http.php';

const HTTP_TEST_CSRF = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const HTTP_TEST_TYPE = 'application/x-www-form-urlencoded';
const HTTP_TEST_SETUP = [
    'action' => 'setup', 'amount' => '500', 'description' => 'Opening cash', 'name' => 'Operating Cash',
    'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'start_date' => '2026-11-18',
];
const HTTP_TEST_POST = [
    'action' => 'post_entry', 'entry_type' => 'operating_expense', 'expense_category' => 'delivery_transport',
    'amount' => ' 00025.00 ', 'business_date' => '2026-11-18', 'description' => ' Delivery / transport ', 'reference' => ' ',
];

/** In-memory PDO wire fixtures for the actual posting and authorization code. */
final class CashbookHttpTestDatabase
{
    public const ENABLED = ['CASHBOOK_ENABLED' => true, 'DB_NAME' => 'offline_http'];
    public const APPROVED = [
        'approved' => true, 'reviewed_restricted_profile' => true,
        'approved_start_date' => '2026-11-18', 'approved_opening_amount' => '500',
    ];
    public ?array $account = ['id' => '7', 'role' => 'admin', 'is_active' => '1', 'username' => 'Fictional Admin'];
    public bool $authorizationError = false;
    public bool $revokeOnLock = false;
    public bool $loseCommitReply = false;
    public bool $failInsertion = false;
    public int $connections = 0;
    public int $authorizations = 0;
    public int $transactions = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public array $headers = [];
    public array $entries = [];
    public array $unexpectedSql = [];

    public function service(array $config = self::ENABLED, array $deployment = self::APPROVED): CashbookPostingService
    {
        return new CashbookPostingService(function (): PDO {
            ++$this->connections;
            if ($this->loseCommitReply && $this->connections > 1) {
                throw new PDOException('Private fixture connection diagnostic');
            }
            return new CashbookHttpTestPdo($this);
        }, $config, $deployment);
    }
}

/** @return array<string, list<array>> Metadata as returned by the restricted PDO profile. */
function cashbook_http_test_metadata(): array
{
    static $metadata = null;
    if ($metadata !== null) {
        return $metadata;
    }
    $metadata = [];
    foreach (cashbook_schema_contract() as $table => $spec) {
        $row = ['TABLE_NAME' => $table];
        $metadata['TABLES'][] = $row + ['TABLE_TYPE' => 'BASE TABLE', 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_general_ci'];
        foreach ($spec['columns'] as $name => $column) {
            preg_match('/\A[a-z]+/', $column['type'], $type);
            $generated = $spec['generated'][$name] ?? null;
            $metadata['COLUMNS'][] = $row + [
                'COLUMN_NAME' => $name, 'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'],
                'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $column['default'],
                'EXTRA' => $column['extra'], 'NUMERIC_PRECISION' => 12, 'NUMERIC_SCALE' => 2,
                'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4',
                'COLLATION_NAME' => $column['collation'], 'IS_GENERATED' => $generated === null ? 'NEVER' : 'ALWAYS',
                'GENERATION_EXPRESSION' => $generated,
            ];
        }
        $unique = ['PRIMARY' => $spec['primary']] + $spec['unique'];
        foreach ($unique + $spec['indexes'] as $index => $columns) {
            foreach ($columns as $position => $column) {
                $metadata['STATISTICS'][] = $row + [
                    'INDEX_NAME' => $index, 'NON_UNIQUE' => isset($unique[$index]) ? 0 : 1,
                    'SEQ_IN_INDEX' => $position + 1, 'COLUMN_NAME' => $column, 'SUB_PART' => null, 'INDEX_TYPE' => 'BTREE',
                ];
            }
        }
        foreach ($spec['foreign_keys'] as $name => [$child, $parent, $columns]) {
            $constraint = $row + ['CONSTRAINT_NAME' => $name];
            foreach ($child as $position => $column) {
                $metadata['KEY_COLUMN_USAGE'][] = $constraint + [
                    'COLUMN_NAME' => $column, 'ORDINAL_POSITION' => $position + 1, 'POSITION_IN_UNIQUE_CONSTRAINT' => $position + 1,
                    'REFERENCED_TABLE_SCHEMA' => 'offline_http', 'REFERENCED_TABLE_NAME' => $parent, 'REFERENCED_COLUMN_NAME' => $columns[$position],
                ];
            }
            if (in_array($table, CASHBOOK_TABLES, true)) {
                $metadata['REFERENTIAL_CONSTRAINTS'][] = $constraint + [
                    'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT', 'UNIQUE_CONSTRAINT_SCHEMA' => 'offline_http',
                    'UNIQUE_CONSTRAINT_NAME' => 'PRIMARY', 'REFERENCED_TABLE_NAME' => $parent === 'users' ? null : $parent,
                ];
            }
        }
        foreach ($spec['checks'] ?? [] as $name => $expression) {
            $constraint = $row + ['CONSTRAINT_NAME' => $name];
            $metadata['TABLE_CONSTRAINTS'][] = $constraint;
            $metadata['CHECK_CONSTRAINTS'][] = $constraint + ['CHECK_CLAUSE' => $expression];
        }
    }
    return $metadata;
}

final class CashbookHttpTestPdo extends PDO
{
    private bool $active = false;
    private array $headers = [];
    private array $entries = [];

    public function __construct(private readonly CashbookHttpTestDatabase $database)
    {
        // The PDO constructor is deliberately omitted.
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql',
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES, PDO::ATTR_PERSISTENT => false,
        };
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        ++$this->database->transactions;
        $this->headers = $this->database->headers;
        $this->entries = $this->database->entries;
        $this->active = true;
        return true;
    }

    public function rollBack(): bool
    {
        ++$this->database->rollbacks;
        $this->active = false;
        return true;
    }

    public function commit(): bool
    {
        ++$this->database->commits;
        $this->database->headers = $this->headers;
        $this->database->entries = $this->entries;
        $this->active = false;
        if ($this->database->loseCommitReply) {
            throw new PDOException('Private fixture COMMIT diagnostic');
        }
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new CashbookHttpTestStatement(fn (array $params): array => $this->rows($query, $params));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $statement = $this->prepare($query);
        $statement->execute();
        return $statement;
    }

    private function rows(string $sql, array $params): array
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        if ($sql === 'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1') {
            ++$this->database->authorizations;
            if ($this->database->authorizationError) {
                throw new PDOException('Private fixture authorization diagnostic');
            }
            // Return the fixture even on an ID mismatch so auth must compare it.
            return $this->database->account === null ? [] : [$this->database->account];
        }
        if (str_starts_with($sql, 'SELECT VERSION() AS version')) {
            return [[
                'version' => '10.4.32-MariaDB', 'db_name' => 'offline_http', 'account' => 'cashbook@localhost',
                'time_zone' => '+00:00', 'sql_mode' => 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE',
                'client_charset' => 'utf8mb4', 'tx_isolation' => 'REPEATABLE-READ',
                'foreign_key_checks' => '1', 'check_constraint_checks' => '1',
            ]];
        }
        if (str_starts_with($sql, 'SELECT @@SESSION.autocommit')) {
            return [['autocommit' => '1', 'tx_read_only' => '0', 'connection_charset' => 'utf8mb4', 'result_charset' => 'utf8mb4']];
        }
        if (preg_match('/\ASELECT .*? FROM information_schema\.([A-Z_]+)/', $sql, $match) === 1) {
            return cashbook_http_test_metadata()[$match[1]] ?? [];
        }
        if (preg_match('/\ASELECT \* FROM `[a-z_]+` LIMIT 0\z/', $sql) === 1) {
            return [];
        }
        if (str_starts_with($sql, 'INSERT INTO cashbooks ')) {
            $this->headers[] = $params;
            return [];
        }
        if (str_starts_with($sql, 'INSERT INTO cashbook_entries ')) {
            if ($this->database->failInsertion) {
                throw new PDOException('Private fixture INSERT diagnostic');
            }
            foreach (['reverses_entry_id', 'replaces_entry_id'] as $field) {
                if ($params[$field] !== null) {
                    $params[$field] = (string) $params[$field];
                }
            }
            $this->entries[] = ['id' => (string) (count($this->entries) + 1)] + $params;
            return [];
        }
        if (preg_match('/\ASELECT id FROM cashbook_entries WHERE (reverses_entry_id|replaces_entry_id) = :id FOR UPDATE\z/', $sql, $match) === 1) {
            return array_values(array_filter($this->entries, static fn (array $row): bool => $row[$match[1]] === (string) $params['id']));
        }
        return match ($sql) {
            'SELECT * FROM cashbooks WHERE id = 1 FOR UPDATE' => $this->headers,
            'SELECT id, username, role, is_active FROM users WHERE id = :id FOR UPDATE' =>
                $this->database->revokeOnLock || (string) $params['id'] !== ($this->database->account['id'] ?? null)
                    ? [] : [$this->database->account],
            'SELECT * FROM cashbook_entries WHERE operation_id = :operation_id ORDER BY operation_part FOR UPDATE' =>
                array_values(array_filter($this->entries, static fn (array $row): bool => $row['operation_id'] === $params['operation_id'])),
            'SELECT * FROM cashbook_entries WHERE id = :id FOR UPDATE' =>
                array_values(array_filter($this->entries, static fn (array $row): bool => $row['id'] === (string) $params['id'])),
            'SELECT UTC_TIMESTAMP(0)' => [['2026-11-18 12:00:00']],
            'SELECT id FROM cashbook_entries LIMIT 1 LOCK IN SHARE MODE' => array_slice($this->entries, 0, 1),
            "SELECT e.* FROM cashbook_entries e WHERE e.operation_id IN ( SELECT root.operation_id FROM cashbook_entries root WHERE root.entry_type = 'opening_balance' LOCK IN SHARE MODE ) ORDER BY e.id LOCK IN SHARE MODE" =>
                array_values(array_filter($this->entries, static fn (array $row): bool => $row['entry_type'] === 'opening_balance')),
            'SELECT SQL_NO_CACHE id FROM order_payments LIMIT 1',
            'SELECT SQL_NO_CACHE id, paid_at, amount, currency, payment_method FROM order_payments',
            'SELECT id FROM cashbooks WHERE id <> 1 LIMIT 1 LOCK IN SHARE MODE' => [],
            default => $this->unexpected($sql),
        };
    }

    private function unexpected(string $sql): never
    {
        $this->database->unexpectedSql[] = $sql;
        throw new LogicException('Unexpected fixture query');
    }
}

final class CashbookHttpTestStatement extends PDOStatement
{
    private array $rows = [];
    private int $position = 0;

    public function __construct(private readonly Closure $read)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->rows = ($this->read)($params ?? []);
        $this->position = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->position++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $remaining = array_slice($this->rows, $this->position);
        $this->position = count($this->rows);
        return $remaining;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        return $row === false ? false : array_values($row)[$column];
    }

    public function closeCursor(): bool
    {
        $this->rows = [];
        return true;
    }
}

function cashbook_http_test_same(mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        throw new LogicException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function cashbook_http_test_body(array $intent = HTTP_TEST_SETUP, ?string $token = null): string
{
    return http_build_query($intent + ['csrf_token' => HTTP_TEST_CSRF, 'operation_id' => $token ?? str_repeat('b', 64)], '', '&');
}

function cashbook_http_test_request(
    CashbookHttpTestDatabase $database,
    ?string $body,
    array $server = [],
    bool $resolveOnly = false,
    ?CashbookPostingService $service = null
): array {
    $result = cashbook_handle_http_request(
        $service ?? $database->service(),
        new CashbookHttpTestPdo($database),
        $server + ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => HTTP_TEST_TYPE],
        $resolveOnly,
        static function () use ($body) {
            if ($body === null) {
                return false;
            }
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $body);
            rewind($stream);
            return $stream;
        }
    );
    cashbook_http_test_same([], $database->unexpectedSql);
    return $result;
}

function cashbook_http_test_rejected(string $reason, array $result): void
{
    cashbook_http_test_same(['status' => 'rejected', 'reason' => $reason], $result);
}

function cashbook_http_test_issue(string $action = 'setup', int $actor = 7): string
{
    return (new CashbookPendingTokens($_SESSION))->issue($actor, $action);
}

$results = [];
$test = static function (string $label, Closure $check) use (&$results): void {
    $_SESSION = ['user_id' => '7', 'role' => 'admin', 'csrf_token' => HTTP_TEST_CSRF];
    try {
        $check(new CashbookHttpTestDatabase());
        $results[] = ['PASS', $label];
    } catch (Throwable $exception) {
        $results[] = ['FAIL', "$label. {$exception->getMessage()}"];
    }
};

$test('A forged session map cannot replace an active PHP session', static function (CashbookHttpTestDatabase $database): void {
    cashbook_http_test_rejected('invalid_csrf', cashbook_http_test_request($database, cashbook_http_test_body()));
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

// Use a disposable, in-memory PHP session with no cookies, files or application bootstrap.
ini_set('session.use_cookies', '0');
session_cache_limiter('');
$sessionHandler = new class implements SessionHandlerInterface {
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        return '';
    }

    public function write(string $id, string $data): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }
};
if (!session_set_save_handler($sessionHandler) || !session_start()) {
    fwrite(STDERR, "FAIL Could not start the offline session fixture.\n");
    exit(1);
}

$fixtures = [
    [HTTP_TEST_SETUP, 'd48fd70db6b6fd705e75910017870bdea5eb6cb30713a3a9f60533047a383d8b'],
    [HTTP_TEST_POST, 'e77f3c0028a1f73c6441e9b6a93d5e8d04e3fe8a9a8e66601243df47f3c03363'],
    [['action' => 'reverse_entry', 'target_entry_id' => '00042', 'correction_reason' => ' Duplicate entry '],
        '5e30240304e2a53965249fff63a19e3b7d83699587306ca5f2eba415cb3e510a'],
    [['action' => 'replace_entry', 'target_entry_id' => '42', 'correction_reason' => 'Wrong amount/category',
        'entry_type' => 'operating_expense', 'expense_category' => 'supplies', 'amount' => '20',
        'description' => 'Packing supplies', 'reference' => 'INV-9'], 'bbca61714b33f88707b7f65fcfaefc5d976c644639d31ca0608444418cfb7215'],
    [['action' => 'correct_opening', 'target_entry_id' => '1', 'correction_reason' => 'Count correction',
        'amount' => '480', 'description' => 'Reconciled opening'], 'f9042ddaa239ec7186dca4b33ef574f6ebffb25632532deab9010ee3ed3d2622'],
];
foreach ($fixtures as [$input, $expectedHash]) {
    $test("{$input['action']} form preserves the published v1 hash", static function () use ($input, $expectedHash): void {
        $parsed = cashbook_parse_http_form(cashbook_http_test_body($input));
        $intent = cashbook_validate_http_intent($parsed, 7);
        cashbook_http_test_same($input, $intent);
        cashbook_http_test_same($expectedHash, cashbook_intent_hash(cashbook_normalize_intent($intent, 7)));
    });
}

$test('Literal separators split first and values decode exactly once', static function (): void {
    $form = cashbook_parse_http_form('%64escription=caf%C3%A9+%26x%3D1=a%2BB%2526');
    cashbook_http_test_same(['description' => "caf\u{00E9} &x=1=a+B%26"], $form);
});

$test('Raw body limit is inclusive and independent of Content-Length', static function (CashbookHttpTestDatabase $database): void {
    $prefix = cashbook_http_test_body(['description' => ''] + HTTP_TEST_SETUP);
    $body = str_replace('description=', 'description=' . str_repeat('x', 131072 - strlen($prefix)), $prefix);
    cashbook_http_test_same(131072, strlen($body));
    cashbook_http_test_rejected('invalid_intent', cashbook_http_test_request($database, $body, ['CONTENT_LENGTH' => '1']));
    cashbook_http_test_rejected('body_too_large', cashbook_http_test_request($database, $body . 'x', ['CONTENT_LENGTH' => '1']));
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Field limit is inclusive and evaluated before intent validation', static function (CashbookHttpTestDatabase $database): void {
    $pairs = array_map(static fn (string $key): string => "$key=", array_slice(CASHBOOK_HTTP_FIELDS, 0, 12));
    cashbook_http_test_same(12, count(cashbook_parse_http_form(implode('&', $pairs))));
    cashbook_http_test_rejected('too_many_fields', cashbook_http_test_request($database, implode('&', [...$pairs, 'currency=USD'])));
});

foreach ([
    'empty segments or absent equals' => ['', 'action=setup&', '&action=setup', 'action=setup&&amount=500', 'action', '=x'],
    'duplicate decoded names' => ['amount=1&amount=2', 'amount=1&%61mount=2', 'csrf_token=x&csrf%5Ftoken=y', 'operation_id=x&operation%5fid=y'],
    'brackets and PHP aliases' => ['amount[]=1', 'amount%5B0%5D=1', 'amount%5b%5d=1', 'Amount=1', '%20amount=1', 'csrf+token=x', 'csrf.token=x', '%2561mount=1'],
    'malformed percent encoding' => ['amount=%', 'amount=%a', 'amount=%0x', 'am%ount=1', 'description=x%2%20'],
    'forged authority and derived fields' => ['actor_id=8', 'user_id=8', 'role=admin', 'direction=out', 'recorded_at_utc=x',
        'CASHBOOK_ENABLED=1', 'approved=1', 'reviewed_restricted_profile=1', 'cashbook_id=1', 'request_hash=x', 'amount_cents=10'],
] as $label => $bodies) {
    $test("Rejects $label with no authorization, dispatch or session changes", static function (CashbookHttpTestDatabase $database) use ($bodies): void {
        cashbook_http_test_issue();
        $session = $_SESSION;
        foreach ($bodies as $body) {
            cashbook_http_test_rejected('malformed_form', cashbook_http_test_request($database, $body));
        }
        cashbook_http_test_same([0, 0, 0, [], $session], [$database->authorizations, $database->connections, $database->commits, $database->entries, $_SESSION]);
    });
}

$test('Content type accepts URL-encoded bodies with absent or explicit UTF-8 charset', static function (): void {
    foreach ([HTTP_TEST_TYPE, 'Application/X-WWW-Form-Urlencoded; charset=UTF-8', HTTP_TEST_TYPE . ';charset="utf-8"'] as $type) {
        cashbook_http_test_same(true, cashbook_http_accepts_content_type($type));
    }
});

$test('Rejects other, malformed and ambiguous content types before dispatch', static function (CashbookHttpTestDatabase $database): void {
    foreach ([null, [], '', 'application/json', 'multipart/form-data; boundary=x', 'text/plain', HTTP_TEST_TYPE . ';charset=latin1',
        HTTP_TEST_TYPE . ';charset=utf-8;charset=utf-8', HTTP_TEST_TYPE . ';foo=bar', HTTP_TEST_TYPE . ';', HTTP_TEST_TYPE . ', ' . HTTP_TEST_TYPE,
        HTTP_TEST_TYPE . "\r\n"] as $type) {
        cashbook_http_test_rejected('unsupported_content_type', cashbook_http_test_request($database, null, ['CONTENT_TYPE' => $type]));
    }
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Only POST enters validation in submit and resolve modes', static function (CashbookHttpTestDatabase $database): void {
    foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'post', null] as $method) {
        foreach ([false, true] as $resolve) {
            cashbook_http_test_rejected('post_required', cashbook_http_test_request($database, null, ['REQUEST_METHOD' => $method], $resolve));
        }
    }
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Unreadable bodies fail closed', static function (CashbookHttpTestDatabase $database): void {
    cashbook_http_test_rejected('body_unreadable', cashbook_http_test_request($database, null));
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Scalar and action rules reject invalid or inapplicable fields before dispatch', static function (CashbookHttpTestDatabase $database): void {
    foreach ([['description' => "\xC0\xAF"], ['description' => "\xED\xA0\x80"], ['description' => "a\0b"],
        ['description' => "a\tb"], ['description' => "\u{009F}"], ['description' => "\u{2028}"], ['description' => "\u{FEFF}"],
        ['description' => str_repeat('x', 256)], ['description' => str_repeat(' ', 4096) . 'x'],
        ['business_date' => ''], ['action' => 'unknown'], ['amount' => '+500'], ['entry_type' => 'opening_balance']] as $change) {
        cashbook_http_test_rejected('invalid_intent', cashbook_http_test_request($database, cashbook_http_test_body($change + HTTP_TEST_SETUP)));
    }
    cashbook_http_test_same([0, 0, []], [$database->authorizations, $database->connections, $database->entries]);
});

$test('Decoded byte cap applies before ASCII trimming', static function (): void {
    $description = str_repeat(' ', 4095) . 'x';
    $input = ['description' => $description] + HTTP_TEST_SETUP;
    $body = cashbook_http_test_body($input);
    cashbook_http_test_same($input, cashbook_validate_http_intent(cashbook_parse_http_form($body), 7));
});

$test('Missing, forged and stale CSRF are rejected without dispatch', static function (CashbookHttpTestDatabase $database): void {
    $body = cashbook_http_test_body(token: cashbook_http_test_issue());
    foreach ([str_replace('csrf_token', 'reference', $body), str_replace(HTTP_TEST_CSRF, str_repeat('f', 64), $body)] as $invalid) {
        cashbook_http_test_rejected('invalid_csrf', cashbook_http_test_request($database, $invalid));
    }
    foreach ([null, 'corrupt', str_repeat('e', 64)] as $stored) {
        $_SESSION['csrf_token'] = $stored;
        cashbook_http_test_rejected('invalid_csrf', cashbook_http_test_request($database, $body, resolveOnly: true));
    }
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Missing and malformed operation IDs are rejected and query or POST maps cannot supply them', static function (CashbookHttpTestDatabase $database): void {
    $token = cashbook_http_test_issue();
    $body = str_replace('&operation_id=' . $token, '', cashbook_http_test_body(token: $token));
    $_GET['operation_id'] = $token;
    $_POST['operation_id'] = $token;
    try {
        cashbook_http_test_rejected('invalid_operation_id', cashbook_http_test_request($database, $body));
    } finally {
        unset($_GET['operation_id'], $_POST['operation_id']);
    }
    foreach (['', str_repeat('A', 64), str_repeat('a', 63), ' ' . $token] as $invalid) {
        cashbook_http_test_rejected('invalid_operation_id', cashbook_http_test_request($database, cashbook_http_test_body(token: $invalid)));
    }
    cashbook_http_test_same([0, 0], [$database->authorizations, $database->connections]);
});

$test('Session role claims and forged identity cannot authorize a mutation', static function (CashbookHttpTestDatabase $database): void {
    $body = cashbook_http_test_body(token: cashbook_http_test_issue());
    $admin = $database->account;
    foreach ([null, ['id' => '8'] + $admin, ['role' => 'customer'] + $admin, ['is_active' => '0'] + $admin] as $account) {
        $database->account = $account;
        cashbook_http_test_rejected('admin_required', cashbook_http_test_request($database, $body));
    }
    $database->account = $admin;
    $_SESSION['user_id'] = ['7'];
    cashbook_http_test_rejected('admin_required', cashbook_http_test_request($database, $body));
    $_SESSION['user_id'] = '7';
    $database->authorizationError = true;
    cashbook_http_test_rejected('authorization_unavailable', cashbook_http_test_request($database, $body));
    cashbook_http_test_same([5, 0], [$database->authorizations, $database->connections]);
});

$test('Posting service rechecks the administrator under its transaction lock', static function (CashbookHttpTestDatabase $database): void {
    $database->revokeOnLock = true;
    cashbook_http_test_rejected('admin_required', cashbook_http_test_request($database, cashbook_http_test_body(token: cashbook_http_test_issue())));
    cashbook_http_test_same([1, 1, 1, 0], [$database->authorizations, $database->connections, $database->transactions, $database->commits]);
});

$test('Activation defaults off and requires Boolean true and both deployment approvals', static function (CashbookHttpTestDatabase $database): void {
    $body = cashbook_http_test_body(token: cashbook_http_test_issue());
    foreach ([[], ['CASHBOOK_ENABLED' => false], ['CASHBOOK_ENABLED' => 'true'], ['CASHBOOK_ENABLED' => 1]] as $config) {
        cashbook_http_test_rejected('activation_required', cashbook_http_test_request($database, $body, service: $database->service($config)));
    }
    foreach ([[], ['approved' => false] + CashbookHttpTestDatabase::APPROVED, ['reviewed_restricted_profile' => false] + CashbookHttpTestDatabase::APPROVED] as $deployment) {
        cashbook_http_test_rejected('activation_required', cashbook_http_test_request($database, $body, service: $database->service(deployment: $deployment)));
    }
    cashbook_http_test_same([0, 0, []], [$database->connections, $database->commits, $database->entries]);
});

$test('Well-formed tokens still require matching pending authorization for new writes', static function (CashbookHttpTestDatabase $database): void {
    foreach ([str_repeat('b', 64), cashbook_http_test_issue('post_entry'), cashbook_http_test_issue(actor: 8)] as $token) {
        cashbook_http_test_rejected('pending_token_required', cashbook_http_test_request($database, cashbook_http_test_body(token: $token)));
    }
    cashbook_http_test_same([0, []], [$database->commits, $database->entries]);
});

$test('Runtime readiness and opening clearance still gate authorized requests', static function (CashbookHttpTestDatabase $database): void {
    $post = cashbook_http_test_body(HTTP_TEST_POST, cashbook_http_test_issue('post_entry'));
    cashbook_http_test_rejected('cashbook_uninitialized', cashbook_http_test_request($database, $post));
    $changedOpening = cashbook_http_test_body(['amount' => '501'] + HTTP_TEST_SETUP, cashbook_http_test_issue());
    cashbook_http_test_rejected('opening_approval_required', cashbook_http_test_request($database, $changedOpening));
    cashbook_http_test_same([0, []], [$database->commits, $database->entries]);
});

$test('Authorized setup and post commit and produce only the redirect data', static function (CashbookHttpTestDatabase $database): void {
    $setupToken = cashbook_http_test_issue();
    $setup = cashbook_http_test_body(token: $setupToken);
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 1, 'replayed' => false], cashbook_http_test_request($database, $setup));
    $post = cashbook_http_test_body(HTTP_TEST_POST, cashbook_http_test_issue('post_entry'));
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 2, 'replayed' => false], cashbook_http_test_request($database, $post));
    cashbook_http_test_same(7, $database->entries[1]['recorded_by']);
    cashbook_http_test_same('out', $database->entries[1]['direction']);
    cashbook_http_test_same([], $_SESSION['cashbook_pending_operations']);
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 1, 'replayed' => true], cashbook_http_test_request($database, $setup));
    cashbook_http_test_same(2, $database->commits);
});

$test('Authorized correction forms dispatch and preserve verified correction part IDs', static function (CashbookHttpTestDatabase $database) use ($fixtures): void {
    $send = static function (array $input) use ($database): array {
        return cashbook_http_test_request($database, cashbook_http_test_body($input, cashbook_http_test_issue($input['action'])));
    };
    cashbook_http_test_same('committed', $send(HTTP_TEST_SETUP)['status']);
    cashbook_http_test_same(2, $send(HTTP_TEST_POST)['entry_id']);
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 3, 'replayed' => false, 'entry_ids' => [3]],
        $send(['target_entry_id' => '2'] + $fixtures[2][0]));
    cashbook_http_test_same(4, $send(HTTP_TEST_POST)['entry_id']);
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 5, 'replayed' => false, 'entry_ids' => [5, 6]],
        $send(['target_entry_id' => '4'] + $fixtures[3][0]));
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 7, 'replayed' => false, 'entry_ids' => [7, 8]], $send($fixtures[4][0]));
    cashbook_http_test_same([6, 8, []], [$database->commits, count($database->entries), $_SESSION['cashbook_pending_operations']]);
});

$test('Changed intent conflicts after commit even when the pending token was retired', static function (CashbookHttpTestDatabase $database): void {
    $token = cashbook_http_test_issue();
    cashbook_http_test_same('committed', cashbook_http_test_request($database, cashbook_http_test_body(token: $token))['status']);
    $changed = cashbook_http_test_body(['description' => 'Changed opening description'] + HTTP_TEST_SETUP, $token);
    cashbook_http_test_rejected('operation_conflict', cashbook_http_test_request($database, $changed));
    cashbook_http_test_same([1, 1], [$database->commits, count($database->entries)]);
});

$test('Known rollback returns retryable with original data and no driver diagnostic', static function (CashbookHttpTestDatabase $database): void {
    $database->failInsertion = true;
    $token = cashbook_http_test_issue();
    $session = $_SESSION;
    cashbook_http_test_same([
        'status' => 'retryable', 'reason' => 'cashbook_unavailable',
        'same_operation' => ['operation_id' => $token, 'intent_fields' => HTTP_TEST_SETUP],
    ], cashbook_http_test_request($database, cashbook_http_test_body(token: $token)));
    cashbook_http_test_same([1, 0, [], [], $session], [$database->rollbacks, $database->commits, $database->headers, $database->entries, $_SESSION]);
});

$test('Uncertain COMMIT retains the same token and intent, rejects conflicts, and resolves by lookup', static function (CashbookHttpTestDatabase $database): void {
    $database->loseCommitReply = true;
    $token = cashbook_http_test_issue();
    $body = cashbook_http_test_body(token: $token);
    cashbook_http_test_same([
        'status' => 'unknown_pending', 'reason' => 'operation_unresolved',
        'same_operation' => ['operation_id' => $token, 'intent_fields' => HTTP_TEST_SETUP],
    ], cashbook_http_test_request($database, $body));
    cashbook_http_test_same([2, 1, 0, [$token]], [
        $database->connections, $database->commits, $database->rollbacks, array_keys($_SESSION['cashbook_pending_operations']),
    ]);
    $hash = cashbook_intent_hash(cashbook_normalize_intent(HTTP_TEST_SETUP, 7));
    cashbook_http_test_same($hash, (new CashbookPendingTokens($_SESSION))->unresolvedHash($token, 7, 'setup'));
    $database->loseCommitReply = false;
    $changed = cashbook_http_test_body(['description' => 'Different intent'] + HTTP_TEST_SETUP, $token);
    cashbook_http_test_rejected('operation_conflict', cashbook_http_test_request($database, $changed, resolveOnly: true));
    $_SESSION = ['csrf_token' => str_repeat('f', 64), 'user_id' => '7'];
    $newBody = str_replace(HTTP_TEST_CSRF, $_SESSION['csrf_token'], $body);
    cashbook_http_test_same(['status' => 'committed', 'entry_id' => 1, 'replayed' => true], cashbook_http_test_request($database, $newBody, resolveOnly: true));
    cashbook_http_test_same([1, 1, false], [$database->commits, count($database->entries), isset($_SESSION['cashbook_pending_operations'])]);
});

$test('Lookup-only recovery cannot write even with a valid unused pending token', static function (CashbookHttpTestDatabase $database): void {
    $token = cashbook_http_test_issue();
    $session = $_SESSION;
    $result = cashbook_http_test_request($database, cashbook_http_test_body(token: $token), resolveOnly: true);
    cashbook_http_test_same(['status' => 'unknown_pending', 'reason' => 'operation_unresolved',
        'same_operation' => ['operation_id' => $token, 'intent_fields' => HTTP_TEST_SETUP]], $result);
    cashbook_http_test_same([0, [], $session], [$database->commits, $database->entries, $_SESSION]);
});

session_abort();
$passed = 0;
$failed = 0;
foreach ($results as [$status, $label]) {
    if ($status === 'PASS') {
        ++$passed;
        fwrite(STDOUT, "PASS $label\n");
    } else {
        ++$failed;
        fwrite(STDERR, "FAIL $label\n");
    }
}
fwrite(STDOUT, "$passed PASS, $failed FAIL, 0 SKIP\n");
exit($failed === 0 ? 0 : 1);
