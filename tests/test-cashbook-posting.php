<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_posting.php';

function postingTestSqlError(string $state, int $code): PDOException
{
    $error = new PDOException('Simulated driver error');
    $error->errorInfo = [$state, $code, 'Simulated driver error'];
    return $error;
}

/** Produce wire-format metadata rows for the existing restricted schema reader. */
function postingTestMetadata(): array
{
    $metadata = [];
    foreach (cashbook_schema_contract() as $table => $spec) {
        $metadata['TABLES'][] = [
            'TABLE_NAME' => $table, 'TABLE_TYPE' => 'BASE TABLE', 'ENGINE' => 'InnoDB',
            'TABLE_COLLATION' => 'utf8mb4_general_ci',
        ];
        foreach ($spec['columns'] as $name => $column) {
            preg_match('/\A[a-z]+/', $column['type'], $type);
            $generated = $spec['generated'][$name] ?? null;
            $metadata['COLUMNS'][] = [
                'TABLE_NAME' => $table, 'COLUMN_NAME' => $name, 'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'],
                'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $column['default'],
                'EXTRA' => $column['extra'], 'NUMERIC_PRECISION' => 12, 'NUMERIC_SCALE' => 2,
                'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4',
                'COLLATION_NAME' => $column['collation'], 'IS_GENERATED' => $generated === null ? 'NEVER' : 'ALWAYS',
                'GENERATION_EXPRESSION' => $generated,
            ];
        }
        $unique = ['PRIMARY' => $spec['primary']] + $spec['unique'];
        foreach ($unique + $spec['indexes'] as $name => $columns) {
            foreach ($columns as $position => $column) {
                $metadata['STATISTICS'][] = [
                    'TABLE_NAME' => $table, 'INDEX_NAME' => $name, 'NON_UNIQUE' => isset($unique[$name]) ? 0 : 1,
                    'SEQ_IN_INDEX' => $position + 1, 'COLUMN_NAME' => $column, 'SUB_PART' => null, 'INDEX_TYPE' => 'BTREE',
                ];
            }
        }
        foreach ($spec['foreign_keys'] as $name => [$child, $parent, $columns]) {
            $constraint = ['TABLE_NAME' => $table, 'CONSTRAINT_NAME' => $name];
            foreach ($child as $position => $column) {
                $metadata['KEY_COLUMN_USAGE'][] = $constraint + [
                    'COLUMN_NAME' => $column, 'ORDINAL_POSITION' => $position + 1,
                    'POSITION_IN_UNIQUE_CONSTRAINT' => $position + 1, 'REFERENCED_TABLE_SCHEMA' => 'offline_fixture',
                    'REFERENCED_TABLE_NAME' => $parent, 'REFERENCED_COLUMN_NAME' => $columns[$position],
                ];
            }
            if (in_array($table, CASHBOOK_TABLES, true)) {
                $metadata['REFERENTIAL_CONSTRAINTS'][] = $constraint + [
                    'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT', 'UNIQUE_CONSTRAINT_SCHEMA' => 'offline_fixture',
                    'UNIQUE_CONSTRAINT_NAME' => 'PRIMARY', 'REFERENCED_TABLE_NAME' => $parent === 'users' ? null : $parent,
                ];
            }
        }
        foreach ($spec['checks'] ?? [] as $name => $expression) {
            $constraint = ['TABLE_NAME' => $table, 'CONSTRAINT_NAME' => $name];
            $metadata['TABLE_CONSTRAINTS'][] = $constraint;
            $metadata['CHECK_CONSTRAINTS'][] = $constraint + ['CHECK_CLAUSE' => $expression];
        }
    }
    return $metadata;
}

final class PostingTestDatabase
{
    public const DEPLOYMENT = [
        'approved' => true, 'reviewed_restricted_profile' => true,
        'approved_start_date' => '2026-11-18', 'approved_opening_amount' => '125.50',
    ];

    public const SETUP = [
        'action' => 'setup', 'amount' => '125.50', 'description' => 'Cash at cutover', 'reference' => 'OPEN/1',
        'name' => 'Operating Cash', 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'start_date' => '2026-11-18',
    ];

    public const POST = [
        'action' => 'post_entry', 'entry_type' => 'owner_contribution', 'amount' => '12.34',
        'business_date' => '2026-11-18', 'description' => 'Cash deposit', 'reference' => 'IN/2',
    ];

    public const TIME = '2026-11-18 17:29:59';
    public static array $unexpectedSql = [];
    public array $events = [];
    public array $faults = [];
    public array $missingTables = [];
    public array $sessionOverrides = [];
    public array $settingsOverrides = [];
    public array $attributeOverrides = [];
    public array $metadata;
    public array $session = [];
    public CashbookPendingTokens $pending;
    public int $connections = 0;
    public string $clock = self::TIME;
    public array|false $header = false;
    public array $entries = [];
    public ?array $delayedCommit = null;
    public array $payments = [];
    public array $admins = [
        7 => ['id' => '7', 'username' => 'Current Admin', 'role' => 'admin', 'is_active' => '1'],
        8 => ['id' => 8, 'username' => 'Other Admin', 'role' => 'admin', 'is_active' => 1],
    ];

    public function __construct(bool $ready = false)
    {
        $this->pending = new CashbookPendingTokens($this->session);
        $this->metadata = postingTestMetadata();
        if ($ready) {
            $setupToken = str_repeat('a', 64);
            $this->header = [
                'id' => '1', 'name' => 'Operating Cash', 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon',
                'start_date' => '2026-11-18', 'start_at_utc' => '2026-11-17 17:30:00',
                'created_by' => '7', 'created_by_username' => 'Original Admin', 'created_at_utc' => '2026-11-18 00:00:01',
            ];
            $this->entries[1] = [
                'id' => '1', 'cashbook_id' => '1', 'entry_type' => 'opening_balance', 'expense_category' => null,
                'direction' => 'in', 'amount' => '125.50', 'business_date' => '2026-11-18',
                'description' => 'Cash at cutover', 'reference' => 'OPEN/1', 'recorded_by' => '7',
                'recorded_by_username' => 'Original Admin', 'recorded_at_utc' => '2026-11-18 00:00:01',
                'reverses_entry_id' => null, 'replaces_entry_id' => null, 'operation_id' => $setupToken,
                'operation_part' => '1', 'request_hash' => cashbook_intent_hash(cashbook_normalize_intent(self::SETUP, 7)),
                'opening_root_key' => '1',
            ];
        }
    }

    public function service(array $deployment = self::DEPLOYMENT, array $config = ['CASHBOOK_ENABLED' => true]): CashbookPostingService
    {
        return new CashbookPostingService(function (): PDO {
            ++$this->connections;
            $this->event($this->connections, 'connect');
            return new PostingTestPdo($this, $this->connections);
        }, $config, $deployment);
    }

    public function submit(array $input, ?string $token = null, int $actor = 7): array
    {
        return $this->service()->submit($input, $token ?? $this->pending->issue($actor, $input['action']), $actor, $this->pending);
    }

    public function event(int $connection, string $event, array $parameters = []): mixed
    {
        $this->events[] = [$connection, $event, $parameters];
        $fault = $this->faults[$connection][$event] ?? null;
        if ($fault instanceof Throwable) {
            throw $fault;
        }
        return $fault instanceof Closure ? $fault($parameters) : $fault;
    }

    public function labels(?int $connection = null): array
    {
        return array_column(array_filter($this->events, static fn ($event): bool =>
            $connection === null || $event[0] === $connection), 1);
    }

    public function expire(string $token): void
    {
        $this->session['cashbook_pending_operations'][$token]['expires_at'] = 1;
    }
}

/** Simulate transaction state and failure replies without creating a PDO driver connection. */
final class PostingTestPdo extends PDO
{
    private bool $active = false;
    private bool $bookLocked = false;
    private array|false $header = false;
    private array $entries = [];
    private ?array $paymentSnapshot = null;

    public function __construct(private readonly PostingTestDatabase $db, private readonly int $number)
    {
        // Deliberately omit parent::__construct().
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->db->attributeOverrides[$attribute] ?? match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql',
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES, PDO::ATTR_PERSISTENT => false,
            default => throw new LogicException('Unexpected PDO attribute'),
        };
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        $this->db->event($this->number, 'begin');
        $this->active = true;
        $this->header = $this->db->header;
        $this->entries = $this->db->entries;
        return true;
    }

    public function rollBack(): bool
    {
        $this->db->event($this->number, 'rollback');
        $this->active = false;
        return true;
    }

    public function commit(): bool
    {
        $mode = $this->db->event($this->number, 'commit');
        if ($mode === 'defer') {
            $this->db->delayedCommit = [$this->header, $this->entries];
            throw postingTestSqlError('HY000', 2013);
        }
        if ($mode === 'false') {
            return false;
        }
        [$this->db->header, $this->db->entries] = [$this->header, $this->entries];
        $this->active = false;
        if ($mode === 'lost_reply') {
            throw postingTestSqlError('HY000', 2013);
        }
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new PostingTestStatement($this, $query, true);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $statement = new PostingTestStatement($this, $query, false);
        $statement->execute();
        return $statement;
    }

    public function exec(string $statement): int|false
    {
        self::unexpected($statement);
    }

    public function dispatch(string $sql, array $params, bool $prepared): array
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        if (str_starts_with($sql, 'SELECT VERSION() AS version')) {
            $this->db->event($this->number, 'verify_session');
            return [$this->db->sessionOverrides + [
                'version' => '10.4.32-MariaDB', 'db_name' => 'offline_fixture', 'account' => 'cashbook@localhost',
                'time_zone' => '+00:00', 'sql_mode' => 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE',
                'client_charset' => 'utf8mb4', 'tx_isolation' => 'REPEATABLE-READ',
                'foreign_key_checks' => '1', 'check_constraint_checks' => '1',
            ]];
        }
        if (str_starts_with($sql, 'SELECT @@SESSION.autocommit')) {
            return [$this->db->settingsOverrides + [
                'autocommit' => '1', 'tx_read_only' => '0', 'connection_charset' => 'utf8mb4', 'result_charset' => 'utf8mb4',
            ]];
        }
        if (!$this->active) {
            self::unexpected($sql);
        }
        if (preg_match('/\ASELECT \* FROM `([a-z_]+)` LIMIT 0\z/', $sql, $match) === 1) {
            if (in_array($match[1], $this->db->missingTables, true)) {
                throw postingTestSqlError('42S02', 1146);
            }
            return [];
        }
        if (preg_match('/\ASELECT .*? FROM information_schema\.([A-Z_]+)/', $sql, $match) === 1) {
            return array_values(array_filter($this->db->metadata[$match[1]] ?? [],
                fn (array $row): bool => !in_array($row['TABLE_NAME'], $this->db->missingTables, true)));
        }
        if ($sql === 'SELECT * FROM cashbooks WHERE id = 1 FOR UPDATE') {
            $this->db->event($this->number, 'lock_book');
            if (!$this->bookLocked) {
                $this->bookLocked = true;
                $this->header = $this->db->header;
                $this->entries = $this->db->entries;
            }
            return $this->header !== false && (string) $this->header['id'] === '1' ? [$this->header] : [];
        }
        if ($prepared && $sql === 'SELECT id, username, role, is_active FROM users WHERE id = :id FOR UPDATE') {
            $this->db->event($this->number, 'lock_admin', $params);
            return isset($this->db->admins[$params['id']]) ? [$this->db->admins[$params['id']]] : [];
        }
        if ($prepared && $sql === 'SELECT * FROM cashbook_entries WHERE id = :id FOR UPDATE') {
            $this->db->event($this->number, 'lock_target', $params);
            return isset($this->entries[$params['id']]) ? [$this->entries[$params['id']]] : [];
        }
        if ($prepared && preg_match('/\ASELECT id FROM cashbook_entries WHERE (reverses_entry_id|replaces_entry_id) = :id FOR UPDATE\z/',
            $sql, $match) === 1) {
            $this->db->event($this->number, 'lock_correction_link', $params);
            return array_values(array_filter($this->entries, static fn (array $entry): bool =>
                (string) $entry[$match[1]] === (string) $params['id']));
        }
        if ($prepared && $sql === 'SELECT * FROM cashbook_entries WHERE operation_id = :operation_id ORDER BY operation_part FOR UPDATE') {
            $this->db->event($this->number, 'lock_operation', $params);
            $parts = array_values(array_filter($this->entries,
                static fn (array $entry): bool => $entry['operation_id'] === $params['operation_id']));
            usort($parts, static fn (array $left, array $right): int => $left['operation_part'] <=> $right['operation_part']);
            return $parts;
        }
        if ($sql === 'SELECT SQL_NO_CACHE id FROM order_payments LIMIT 1') {
            $this->paymentSnapshot = $this->db->payments;
            $this->db->event($this->number, 'payment_snapshot');
            return array_slice($this->paymentSnapshot, 0, 1);
        }
        if ($sql === 'SELECT UTC_TIMESTAMP(0)') {
            $this->db->event($this->number, 'utc_clock');
            return [[$this->db->clock]];
        }
        if ($sql === 'SELECT id FROM cashbooks WHERE id <> 1 LIMIT 1 LOCK IN SHARE MODE') {
            return $this->header !== false && (string) $this->header['id'] !== '1' ? [$this->header] : [];
        }
        if ($sql === 'SELECT id FROM cashbook_entries LIMIT 1 LOCK IN SHARE MODE') {
            return array_slice($this->entries, 0, 1);
        }
        if ($sql === "SELECT e.* FROM cashbook_entries e WHERE e.operation_id IN ( SELECT root.operation_id FROM cashbook_entries root "
            . "WHERE root.entry_type = 'opening_balance' LOCK IN SHARE MODE ) ORDER BY e.id LOCK IN SHARE MODE") {
            $tokens = array_column(array_filter($this->entries,
                static fn (array $entry): bool => $entry['entry_type'] === 'opening_balance'), 'operation_id');
            return array_values(array_filter($this->entries,
                static fn (array $entry): bool => in_array($entry['operation_id'], $tokens, true)));
        }
        if ($sql === 'SELECT SQL_NO_CACHE id, paid_at, amount, currency, payment_method FROM order_payments') {
            $this->db->event($this->number, 'payment_scan');
            return $this->paymentSnapshot ?? throw new LogicException('Missing payment snapshot');
        }
        if ($prepared && preg_match('/\AINSERT INTO (cashbooks|cashbook_entries) \(([^)]+)\) VALUES \(([^)]+)\)\z/', $sql, $match)) {
            $columns = explode(', ', $match[2]);
            if ($columns !== explode(', ', str_replace(':', '', $match[3]))
                || array_diff($columns, array_keys($params)) !== [] || count($columns) !== count($params)) {
                self::unexpected($sql);
            }
            if ($match[1] === 'cashbooks') {
                $this->db->event($this->number, 'insert_header', $params);
                if ($this->header !== false) {
                    throw postingTestSqlError('23000', 1062);
                }
                $this->header = $params;
            } else {
                $stored = $this->db->event($this->number, 'insert_entry', $params) ?? $params;
                $id = max([0, ...array_keys($this->entries)]) + 1;
                foreach (['reverses_entry_id', 'replaces_entry_id'] as $field) {
                    if ($stored[$field] !== null) {
                        $stored[$field] = (string) $stored[$field];
                    }
                }
                $stored['opening_root_key'] = $stored['entry_type'] === 'opening_balance'
                    && $stored['reverses_entry_id'] === null && $stored['replaces_entry_id'] === null ? '1' : null;
                $this->entries[$id] = ['id' => "$id"] + $stored;
            }
            return [];
        }
        self::unexpected($sql);
    }

    private static function unexpected(string $sql): never
    {
        PostingTestDatabase::$unexpectedSql[] = $sql;
        throw new LogicException("Unexpected SQL: $sql");
    }
}

final class PostingTestStatement extends PDOStatement
{
    private array $rows = [];
    private int $offset = 0;

    public function __construct(private readonly PostingTestPdo $pdo, private readonly string $sql, private readonly bool $prepared)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->rows = $this->pdo->dispatch($this->sql, $params ?? [], $this->prepared);
        $this->offset = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->offset++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $remaining = array_slice($this->rows, $this->offset);
        $this->offset = count($this->rows);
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

function postingTestSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function postingTestOutcome(string $status, string $reason, array $actual): void
{
    postingTestSame([$status, $reason], [$actual['status'], $actual['reason'] ?? null]);
}

$passed = 0;
$failed = 0;
$test = static function (string $name, Closure $check) use (&$passed, &$failed): void {
    try {
        $check();
        ++$passed;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $exception) {
        ++$failed;
        fwrite(STDERR, "FAIL $name. " . $exception->getMessage() . "\n");
    }
};

$test('Setup creates a singleton and a complete immutable opening entry', static function (): void {
    $db = new PostingTestDatabase();
    $result = $db->submit(PostingTestDatabase::SETUP);
    postingTestSame(['committed', false, 1, 1], [$result['status'], $result['replayed'], $result['cashbook_id'], $result['entry_id']]);
    postingTestSame([
        'id' => 1, 'name' => 'Operating Cash', 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon',
        'start_date' => '2026-11-18', 'start_at_utc' => '2026-11-17 17:30:00', 'created_by' => 7,
        'created_by_username' => 'Current Admin', 'created_at_utc' => PostingTestDatabase::TIME,
    ], $db->header);
    $entry = $db->entries[1];
    postingTestSame(['opening_balance', 'in', '125.50', '2026-11-18', 'OPEN/1', 7, 'Current Admin', PostingTestDatabase::TIME],
        [$entry['entry_type'], $entry['direction'], $entry['amount'], $entry['business_date'], $entry['reference'],
            $entry['recorded_by'], $entry['recorded_by_username'], $entry['recorded_at_utc']]);
    postingTestSame(['insert_header', 'insert_entry', 'lock_operation', 'lock_book', 'commit'], array_slice($db->labels(), -5));
    postingTestSame($db->header, $result['header']);
});

foreach (['-0.00' => ['in', '0.00'], '-125.50' => ['out', '125.50'], '9999999999.99' => ['in', '9999999999.99']] as $amount => $expected) {
    $test("Explicit opening amount $amount", static function () use ($amount, $expected): void {
        $db = new PostingTestDatabase();
        $service = $db->service(array_replace(PostingTestDatabase::DEPLOYMENT, ['approved_opening_amount' => $amount]));
        $token = $db->pending->issue(7, 'setup');
        $result = $service->submit(array_replace(PostingTestDatabase::SETUP, ['amount' => $amount]), $token, 7, $db->pending);
        postingTestSame('committed', $result['status']);
        postingTestSame($expected, [$result['entry']['direction'], $result['entry']['amount']]);
    });
}

$test('Setup approval binds both the opening amount and start date', static function (): void {
    $db = new PostingTestDatabase();
    foreach ([['start_date' => '2026-11-17'], ['amount' => '-125.50']] as $change) {
        postingTestOutcome('rejected', 'opening_approval_required', $db->submit(array_replace(PostingTestDatabase::SETUP, $change)));
    }
    postingTestSame(false, $db->header);
});

$test('Setup refuses a future opening even with deployment approval', static function (): void {
    $db = new PostingTestDatabase();
    $db->clock = '2026-11-17 17:29:59';
    postingTestOutcome('rejected', 'business_date_out_of_range', $db->submit(PostingTestDatabase::SETUP));
    postingTestSame([], $db->entries);
});

$test('Exact setup replay returns original setup after approval values are removed', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->entries[1]['operation_id'];
    $result = $db->service(['approved' => true, 'reviewed_restricted_profile' => true])->submit(
        PostingTestDatabase::SETUP, $token, '7'
    );
    postingTestSame(['committed', true, 1, 'Original Admin'],
        [$result['status'], $result['replayed'], $result['entry_id'], $result['entry']['recorded_by_username']]);
    postingTestSame(1, count($db->entries));
    postingTestSame(false, in_array('insert_header', $db->labels(), true));
});

$test('Different setup operation never replaces the existing header', static function (): void {
    $db = new PostingTestDatabase(true);
    $header = $db->header;
    postingTestOutcome('rejected', 'already_initialized', $db->submit(PostingTestDatabase::SETUP));
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(
        array_replace(PostingTestDatabase::SETUP, ['description' => 'Changed']), $db->entries[1]['operation_id']
    ));
    postingTestSame($header, $db->header);
    postingTestSame(1, count($db->entries));
});

$test('Failed opening insert rolls back the header and allows the same token to retry', static function (): void {
    $db = new PostingTestDatabase();
    $token = $db->pending->issue(7, 'setup');
    $db->faults[1]['insert_entry'] = postingTestSqlError('23000', 4025);
    postingTestOutcome('retryable', 'database_error', $db->submit(PostingTestDatabase::SETUP, $token));
    postingTestSame([false, [], 'rollback'], [$db->header, $db->entries, array_slice($db->labels(1), -1)[0]]);
    postingTestSame('committed', $db->submit(PostingTestDatabase::SETUP, $token)['status']);
});

$types = [
    'operating_expense' => ['out', 'other'],
    'inventory_purchase' => ['out', null],
    'owner_contribution' => ['in', null],
    'owner_withdrawal' => ['out', null],
];
foreach ($types as $type => [$direction, $category]) {
    $test("Post $type with derived direction and database attribution", static function () use ($type, $direction, $category): void {
        $db = new PostingTestDatabase(true);
        $input = array_replace(PostingTestDatabase::POST, ['entry_type' => $type]);
        if ($category !== null) {
            $input['expense_category'] = $category;
        }
        $result = $db->submit($input, null, 8);
        postingTestSame('committed', $result['status']);
        $row = $db->entries[2];
        postingTestSame([$type, $direction, $category, '12.34', 1, 8, 'Other Admin', PostingTestDatabase::TIME, null, null],
            [$row['entry_type'], $row['direction'], $row['expense_category'], $row['amount'], $row['operation_part'],
                $row['recorded_by'], $row['recorded_by_username'], $row['recorded_at_utc'], $row['reverses_entry_id'], $row['replaces_entry_id']]);
        postingTestSame(cashbook_intent_hash(cashbook_normalize_intent($input, 8)), $row['request_hash']);
    });
}

foreach (['delivery_transport', 'rent', 'utilities', 'supplies', 'marketing', 'other'] as $category) {
    $test("Expense category $category is accepted", static function () use ($category): void {
        $db = new PostingTestDatabase(true);
        $result = $db->submit(array_replace(PostingTestDatabase::POST,
            ['entry_type' => 'operating_expense', 'expense_category' => $category]));
        postingTestSame(['committed', $category], [$result['status'], $result['entry']['expense_category']]);
    });
}

$invalidIntents = [
    'missing expense category' => ['entry_type' => 'operating_expense'],
    'unknown expense category' => ['entry_type' => 'operating_expense', 'expense_category' => 'inventory'],
    'inapplicable expense category' => ['expense_category' => 'rent'],
    'inapplicable empty category' => ['expense_category' => ''],
    'unsupported COD type' => ['entry_type' => 'cash_on_delivery'],
    'zero amount' => ['amount' => '0.00'],
    'negative amount' => ['amount' => '-1.00'],
    'fractional cents' => ['amount' => '1.001'],
    'excessive amount' => ['amount' => '10000000000.00'],
    'float amount' => ['amount' => 12.34],
    'impossible calendar date' => ['business_date' => '2026-02-29'],
    'blank description' => ['description' => '  '],
    'invalid reference' => ['reference' => "invalid\nreference"],
    'forged direction' => ['direction' => 'in'],
    'forged cents' => ['amount_cents' => '1234'],
    'forged actor' => ['actor_id' => '8'],
    'forged timestamp' => ['recorded_at_utc' => PostingTestDatabase::TIME],
    'forged pending authorization' => ['pending_authorized' => 'true'],
];
foreach ($invalidIntents as $case => $change) {
    $test("Reject $case before a transaction", static function () use ($change): void {
        $db = new PostingTestDatabase(true);
        postingTestOutcome('rejected', 'invalid_intent', $db->submit(array_replace(PostingTestDatabase::POST, $change)));
        postingTestSame(0, $db->connections);
    });
}

$test('Posting enforces opening date and Yangon today', static function (): void {
    $db = new PostingTestDatabase(true);
    foreach (['2026-11-17', '2026-11-19'] as $date) {
        postingTestOutcome('rejected', 'business_date_out_of_range', $db->submit(
            array_replace(PostingTestDatabase::POST, ['business_date' => $date])
        ));
    }
    $db->clock = '2026-11-18 17:30:00';
    postingTestSame('committed', $db->submit(array_replace(PostingTestDatabase::POST, ['business_date' => '2026-11-19']))['status']);
});

$test('Posting requires an initialized book', static function (): void {
    $db = new PostingTestDatabase();
    postingTestOutcome('rejected', 'cashbook_uninitialized', $db->submit(PostingTestDatabase::POST));
    postingTestSame([], $db->entries);
});

$test('Demoted, inactive and missing administrators cannot post or replay', static function (): void {
    $db = new PostingTestDatabase(true);
    $committed = $db->submit(PostingTestDatabase::POST);
    $token = $committed['operation_id'];
    foreach ([['role' => 'customer'], ['is_active' => 0], null] as $change) {
        $db->admins[7] = $change === null ? null : $change + [
            'id' => 7, 'username' => 'Current Admin', 'role' => 'admin', 'is_active' => 1,
        ];
        postingTestOutcome('rejected', 'admin_required', $db->submit(PostingTestDatabase::POST));
        postingTestOutcome('rejected', 'admin_required', $db->submit(PostingTestDatabase::POST, $token));
    }
    postingTestSame(2, count($db->entries));
});

$test('Established lock order is book, current administrator, then all operation parts', static function (): void {
    $db = new PostingTestDatabase(true);
    postingTestSame('committed', $db->submit(PostingTestDatabase::POST)['status']);
    postingTestSame(['connect', 'verify_session', 'begin', 'lock_book', 'lock_admin', 'lock_operation',
        'payment_snapshot', 'utc_clock', 'payment_scan', 'insert_entry', 'lock_operation', 'commit'], $db->labels());
});

$test('Duplicate submission replays exact canonical intent under the original token only', static function (): void {
    $db = new PostingTestDatabase(true);
    $first = $db->submit(PostingTestDatabase::POST);
    $retry = $db->submit(array_replace(PostingTestDatabase::POST, ['amount' => ' 00012.34 ', 'description' => ' Cash deposit ']),
        $first['operation_id']);
    postingTestSame(['committed', true, $first['entry']], [$retry['status'], $retry['replayed'], $retry['entry']]);
    postingTestSame(2, count($db->entries));
    postingTestSame('committed', $db->submit(PostingTestDatabase::POST)['status']);
    postingTestSame(3, count($db->entries));
});

$test('Committed token conflicts with changed intent or a different active administrator', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->submit(PostingTestDatabase::POST)['operation_id'];
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(array_replace(PostingTestDatabase::POST, ['amount' => '12.35']), $token));
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(PostingTestDatabase::POST, $token, 8));
    postingTestSame(2, count($db->entries));
});

$test('Token store issues separate secure identities and keeps up to 32 pending forms', static function (): void {
    $session = ['csrf_token' => str_repeat('h', 64)];
    $tokens = new CashbookPendingTokens($session);
    $issued = [];
    for ($i = 0; $i < 33; ++$i) {
        $issued[] = $tokens->issue(7, 'post_entry');
    }
    postingTestSame(33, count(array_unique($issued)));
    postingTestSame(true, cashbook_operation_id_valid($issued[0]));
    postingTestSame(str_repeat('h', 64), $session['csrf_token']);
    postingTestSame(32, count($session['cashbook_pending_operations']));
    postingTestSame(false, $tokens->permits($issued[0], 7, 'post_entry', str_repeat('b', 64)));
    postingTestSame(true, $tokens->permits($issued[1], 7, 'post_entry', str_repeat('b', 64)));
});

$test('Pending authorization is required, actor/action-bound and expires without sliding', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->pending->issue(7, 'post_entry');
    $issued = $db->session['cashbook_pending_operations'][$token]['expires_at'];
    postingTestOutcome('rejected', 'pending_token_required', $db->service()->submit(PostingTestDatabase::POST, $token, 7));
    postingTestOutcome('rejected', 'pending_token_required', $db->submit(PostingTestDatabase::POST, $token, 8));
    postingTestOutcome('rejected', 'pending_token_required', $db->submit(PostingTestDatabase::SETUP, $token));
    postingTestSame($issued, $db->session['cashbook_pending_operations'][$token]['expires_at']);
    $db->expire($token);
    postingTestOutcome('rejected', 'pending_token_required', $db->submit(PostingTestDatabase::POST, $token));
    postingTestSame(1, count($db->entries));
});

$test('Token expiring during validation cannot authorize a new insert', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->pending->issue(7, 'post_entry');
    $db->faults[1]['payment_scan'] = static fn () => $db->expire($token);
    postingTestOutcome('rejected', 'pending_token_required', $db->submit(PostingTestDatabase::POST, $token));
    postingTestSame(false, in_array('insert_entry', $db->labels(), true));
});

$test('Unissued and malformed tokens are rejected', static function (): void {
    $db = new PostingTestDatabase(true);
    postingTestOutcome('rejected', 'pending_token_required', $db->submit(PostingTestDatabase::POST, str_repeat('c', 64)));
    postingTestOutcome('rejected', 'invalid_operation_id', $db->submit(PostingTestDatabase::POST, str_repeat('C', 64)));
    postingTestSame(1, $db->connections);
});

$test('A caller-supplied boolean cannot act as pending-token authorization', static function (): void {
    $db = new PostingTestDatabase();
    try {
        $db->service()->submit(PostingTestDatabase::POST, str_repeat('c', 64), 7, true);
    } catch (TypeError) {
        postingTestSame(0, $db->connections);
        return;
    }
    throw new RuntimeException('A boolean reached the authorization boundary.');
});

$test('Replay survives expiry, midnight, username change and a replacement session', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->pending->issue(7, 'post_entry');
    $copy = $db->session;
    $first = $db->submit(PostingTestDatabase::POST, $token);
    postingTestSame(false, isset($db->session['cashbook_pending_operations'][$token]));
    $db->session = $copy;
    $db->expire($token);
    $db->clock = '2026-11-18 17:30:00';
    $db->admins[7]['username'] = 'Renamed Admin';
    $expiredReplay = $db->submit(PostingTestDatabase::POST, $token);
    $newSession = $db->service()->submit(PostingTestDatabase::POST, $token, 7);
    postingTestSame($first['entry'], $expiredReplay['entry']);
    postingTestSame($first['entry'], $newSession['entry']);
    postingTestSame(['2026-11-18', PostingTestDatabase::TIME, 'Current Admin'],
        [$newSession['entry']['business_date'], $newSession['entry']['recorded_at_utc'], $newSession['entry']['recorded_by_username']]);
});

foreach (['missing part 1' => ['operation_part' => 2], 'broken link' => ['reverses_entry_id' => 1],
    'altered amount' => ['amount' => '12.35'], 'altered description' => ['description' => 'Wrong'],
    'altered reference' => ['reference' => null], 'invalid snapshot' => ['recorded_by_username' => ' '],
    'invalid recorded date' => ['recorded_at_utc' => '2026-11-17 17:29:59']] as $case => $change) {
    $test("Replay refuses matching hash with $case", static function () use ($change): void {
        $db = new PostingTestDatabase(true);
        $token = $db->submit(PostingTestDatabase::POST)['operation_id'];
        $db->entries[2] = array_replace($db->entries[2], $change);
        postingTestOutcome('retryable', 'persisted_operation_invalid', $db->submit(PostingTestDatabase::POST, $token));
    });
}

$test('Replay refuses unexpected extra part or corrupted setup header', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->submit(PostingTestDatabase::POST)['operation_id'];
    $db->entries[3] = ['id' => 3, 'operation_part' => 2, 'replaces_entry_id' => 1] + $db->entries[2];
    postingTestOutcome('retryable', 'persisted_operation_invalid', $db->submit(PostingTestDatabase::POST, $token));
    $db->header['name'] = 'Different immutable name';
    postingTestOutcome('retryable', 'persisted_operation_invalid', $db->submit(PostingTestDatabase::SETUP, str_repeat('a', 64)));
});

$test('Later reversal does not change original posting replay identity', static function (): void {
    $db = new PostingTestDatabase(true);
    $first = $db->submit(PostingTestDatabase::POST);
    $db->entries[3] = ['id' => 3, 'reverses_entry_id' => 2, 'operation_id' => str_repeat('d', 64), 'direction' => 'out']
        + $db->entries[2];
    postingTestSame($first['entry'], $db->submit(PostingTestDatabase::POST, $first['operation_id'])['entry']);
});

foreach (['insert error' => ['23000', 4025, 'database_error'], 'deadlock' => ['40001', 1213, 'deadlock'],
    'lock timeout' => ['HY000', 1205, 'lock_timeout'], 'disconnect before COMMIT' => ['HY000', 2013, 'connection_lost']]
    as $case => [$state, $code, $reason]) {
    $test("$case is retryable with explicit rollback and no COMMIT", static function () use ($state, $code, $reason): void {
        $db = new PostingTestDatabase(true);
        $db->faults[1]['insert_entry'] = postingTestSqlError($state, $code);
        postingTestOutcome('retryable', $reason, $db->submit(PostingTestDatabase::POST));
        postingTestSame(['rollback', 1], [array_slice($db->labels(), -1)[0], count($db->entries)]);
        postingTestSame(false, in_array('commit', $db->labels(), true));
    });
}

$test('Unexpected stored row aborts before COMMIT', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['insert_entry'] = static fn (array $row): array => ['recorded_by_username' => 'Wrong Admin'] + $row;
    postingTestOutcome('retryable', 'insert_verification_failed', $db->submit(PostingTestDatabase::POST));
    postingTestSame(['rollback', 1], [array_slice($db->labels(), -1)[0], count($db->entries)]);
});

$test('Duplicate-key recovery returns success only for a complete persisted operation', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['insert_entry'] = static function (array $row) use ($db): never {
        $db->entries[2] = ['id' => 2] + $row;
        throw postingTestSqlError('23000', 1062);
    };
    $result = $db->submit(PostingTestDatabase::POST);
    postingTestSame(['committed', true, 2], [$result['status'], $result['replayed'], $result['entry_id']]);
    postingTestSame('rollback', array_slice($db->labels(1), -1)[0]);
    postingTestSame(false, in_array('insert_entry', $db->labels(2), true));
});

$test('Unrelated duplicate key cannot create or report a successful posting', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['insert_entry'] = postingTestSqlError('23000', 1062);
    postingTestOutcome('retryable', 'duplicate_constraint', $db->submit(PostingTestDatabase::POST));
    postingTestSame([1, 2], [count($db->entries), $db->connections]);
    postingTestSame(false, in_array('insert_entry', $db->labels(2), true));
});

$test('Racing singleton insert rolls back and rejects a different setup on fresh read', static function (): void {
    $db = new PostingTestDatabase();
    $db->faults[1]['insert_header'] = static function () use ($db): never {
        $winner = new PostingTestDatabase(true);
        [$db->header, $db->entries] = [$winner->header, $winner->entries];
        throw postingTestSqlError('23000', 1062);
    };
    postingTestOutcome('rejected', 'already_initialized', $db->submit(PostingTestDatabase::SETUP));
    postingTestSame([2, 'rollback', 1], [$db->connections, array_slice($db->labels(1), -1)[0], count($db->entries)]);
    postingTestSame(false, in_array('insert_header', $db->labels(2), true));
});

$test('Lost COMMIT reply resolves atomically committed setup on a separate connection', static function (): void {
    $db = new PostingTestDatabase();
    $db->faults[1]['commit'] = 'lost_reply';
    $result = $db->submit(PostingTestDatabase::SETUP);
    postingTestSame(['committed', true, 1, 2], [$result['status'], $result['replayed'], $result['entry_id'], $db->connections]);
    postingTestSame('commit', array_slice($db->labels(1), -1)[0]);
    postingTestSame(false, in_array('insert_entry', $db->labels(2), true));
    postingTestSame(false, isset($db->session['cashbook_pending_operations'][$result['operation_id']]));
});

foreach (['absent row' => null, 'fresh connection unavailable' => 'connect', 'fresh lock timeout' => 'lock_book']
    as $case => $failure) {
    $test("Uncertain COMMIT with $case remains unknown", static function () use ($failure): void {
        $db = new PostingTestDatabase(true);
        $db->faults[1]['commit'] = 'defer';
        if ($failure !== null) {
            $db->faults[2][$failure] = postingTestSqlError('HY000', $failure === 'connect' ? 2006 : 1205);
        }
        $token = $db->pending->issue(7, 'post_entry');
        $result = $db->submit(PostingTestDatabase::POST, $token);
        postingTestOutcome('unknown_pending', 'commit_unresolved', $result);
        postingTestSame($token, $result['operation_id']);
        postingTestSame('commit', array_slice($db->labels(1), -1)[0]);
        postingTestSame(true, isset($db->session['cashbook_pending_operations'][$token]['unresolved_hash']));
        postingTestSame(false, in_array('insert_entry', $db->labels(2), true));
        postingTestSame(1, count($db->entries));
    });
}

$test('Owner retains original token and intent through resubmission and lock timeout', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['commit'] = 'false';
    $token = $db->pending->issue(7, 'post_entry');
    postingTestOutcome('unknown_pending', 'commit_unresolved', $db->submit(PostingTestDatabase::POST, $token));
    $db->faults[3]['lock_book'] = postingTestSqlError('HY000', 1205);
    postingTestOutcome('unknown_pending', 'lock_timeout', $db->submit(PostingTestDatabase::POST, $token));
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(array_replace(PostingTestDatabase::POST, ['amount' => '12.35']), $token));
    $recovered = $db->submit(PostingTestDatabase::POST, $token);
    postingTestSame(['committed', false, $token, 2],
        [$recovered['status'], $recovered['replayed'], $recovered['operation_id'], count($db->entries)]);
});

$test('Status resolution after expiry checks complete delayed COMMIT in a new session', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['commit'] = 'defer';
    $token = $db->pending->issue(7, 'post_entry');
    postingTestOutcome('unknown_pending', 'commit_unresolved', $db->submit(PostingTestDatabase::POST, $token));
    $db->expire($token);
    postingTestOutcome('unknown_pending', 'operation_unresolved', $db->service()->resolve(PostingTestDatabase::POST, $token, 7));
    [$db->header, $db->entries] = $db->delayedCommit;
    $result = $db->service()->resolve(PostingTestDatabase::POST, $token, 7);
    postingTestSame(['committed', true, $token, 2], [$result['status'], $result['replayed'], $result['operation_id'], $result['entry_id']]);
    postingTestSame(1, count(array_keys($db->labels(), 'insert_entry', true)));
});

$test('Uncertain resolution rechecks administrator authorization and hides the stored result on revocation', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['commit'] = 'lost_reply';
    $db->faults[2]['lock_admin'] = static function () use ($db): void {
        $db->admins[7]['role'] = 'customer';
    };
    $result = $db->submit(PostingTestDatabase::POST);
    postingTestOutcome('unknown_pending', 'commit_unresolved', $result);
    postingTestSame(false, isset($result['entry']));
    postingTestOutcome('rejected', 'admin_required', $db->service()->resolve(PostingTestDatabase::POST, $result['operation_id'], 7));
});

$test('Uncertain recovery refuses a different database identity', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['commit'] = 'lost_reply';
    $db->faults[2]['verify_session'] = static function () use ($db): void {
        $db->sessionOverrides['account'] = 'other@localhost';
    };
    postingTestOutcome('unknown_pending', 'commit_unresolved', $db->submit(PostingTestDatabase::POST));
    postingTestSame(false, in_array('begin', $db->labels(2), true));
});

$test('Uncertain recovery refuses to reuse the original PDO', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['commit'] = 'lost_reply';
    $pdo = new PostingTestPdo($db, 1);
    $service = new CashbookPostingService(static fn (): PDO => $pdo, ['CASHBOOK_ENABLED' => true], PostingTestDatabase::DEPLOYMENT);
    $result = $service->submit(PostingTestDatabase::POST, $db->pending->issue(7, 'post_entry'), 7, $db->pending);
    postingTestOutcome('unknown_pending', 'commit_unresolved', $result);
    postingTestSame('commit', array_slice($db->labels(), -1)[0]);
    postingTestSame(1, count(array_keys($db->labels(), 'verify_session', true)));
});

foreach (['missing' => ['cashbooks', 'cashbook_entries'], 'partial' => ['cashbook_entries'], 'incompatible' => ['order_payments']]
    as $state => $missing) {
    $test("Reject $state schema", static function () use ($state, $missing): void {
        $db = new PostingTestDatabase();
        $db->missingTables = $missing;
        postingTestOutcome('rejected', 'schema_' . $state, $db->submit(PostingTestDatabase::SETUP));
        postingTestSame(['connect', 'verify_session', 'begin', 'rollback'], $db->labels());
    });
}

$test('Wrong entry DECIMAL scale fails schema compatibility', static function (): void {
    $db = new PostingTestDatabase(true);
    foreach ($db->metadata['COLUMNS'] as &$column) {
        if ($column['TABLE_NAME'] === 'cashbook_entries' && $column['COLUMN_NAME'] === 'amount') {
            $column['NUMERIC_SCALE'] = 3;
        }
    }
    unset($column);
    postingTestOutcome('rejected', 'schema_incompatible', $db->submit(PostingTestDatabase::POST));
});

$test('Header without opening and opening without header both fail readiness', static function (): void {
    $partial = new PostingTestDatabase(true);
    $partial->entries = [];
    postingTestOutcome('retryable', 'cashbook_unavailable', $partial->submit(PostingTestDatabase::POST));
    $partial = new PostingTestDatabase(true);
    $partial->header = false;
    postingTestOutcome('retryable', 'cashbook_unavailable', $partial->submit(PostingTestDatabase::SETUP));
});

$test('Invalid historical timestamps or qualifying non-USD source block writes', static function (): void {
    $payment = ['id' => 1, 'paid_at' => '2026-11-17 17:30:00', 'currency' => 'USD', 'amount' => '2.00',
        'payment_method' => 'cash_on_delivery'];
    foreach ([['paid_at' => '0000-00-00 00:00:00'], ['paid_at' => '2026-11-18 17:30:00'], ['currency' => 'MMK']] as $change) {
        $db = new PostingTestDatabase(true);
        $db->payments = [$change + $payment];
        postingTestOutcome('retryable', 'cashbook_unavailable', $db->submit(PostingTestDatabase::POST));
        postingTestSame(1, count($db->entries));
    }
});

$test('Setup validates the approved boundary against COD without mutating source rows', static function (): void {
    $db = new PostingTestDatabase();
    $db->payments = [
        ['id' => 1, 'paid_at' => '2026-11-17 17:29:59', 'currency' => 'MMK', 'amount' => '9.00', 'payment_method' => 'cash_on_delivery'],
        ['id' => 2, 'paid_at' => '2026-11-17 17:30:00', 'currency' => 'MMK', 'amount' => '1.00', 'payment_method' => 'cash_on_delivery'],
    ];
    $payments = $db->payments;
    postingTestOutcome('retryable', 'cashbook_unavailable', $db->submit(PostingTestDatabase::SETUP));
    postingTestSame($payments, $db->payments);
    postingTestSame(false, $db->header);
    $db->payments[1]['currency'] = 'USD';
    postingTestSame('committed', $db->submit(PostingTestDatabase::SETUP)['status']);
});

$test('COD readiness scans the captured payment snapshot and observes later commits next time', static function (): void {
    $db = new PostingTestDatabase(true);
    $db->faults[1]['utc_clock'] = static function () use ($db): void {
        $db->payments[] = ['id' => 1, 'paid_at' => '2026-11-18 17:30:00', 'currency' => 'USD',
            'amount' => '1.00', 'payment_method' => 'cash_on_delivery'];
    };
    postingTestSame('committed', $db->submit(PostingTestDatabase::POST)['status']);
    postingTestOutcome('retryable', 'cashbook_unavailable', $db->submit(PostingTestDatabase::POST));
    postingTestSame(2, count($db->entries));
});

$test('Default activation and unreviewed deployment fail closed before connection', static function (): void {
    $db = new PostingTestDatabase(true);
    $token = $db->pending->issue(7, 'post_entry');
    foreach ([[$db->service(config: []), 'submit'], [$db->service(config: ['CASHBOOK_ENABLED' => 'true']), 'submit'],
        [$db->service(['reviewed_restricted_profile' => true]), 'resolve'], [$db->service(['approved' => true]), 'submit']]
        as [$service, $method]) {
        postingTestOutcome('rejected', 'activation_required', $service->$method(PostingTestDatabase::POST, $token, 7, $db->pending));
    }
    postingTestSame(0, $db->connections);
});

$test('Connection must be dedicated, correctly configured and use the approved UTC session', static function (): void {
    foreach ([['time_zone' => 'SYSTEM'], ['tx_isolation' => 'READ-COMMITTED'], ['foreign_key_checks' => 0],
        ['check_constraint_checks' => 0], ['sql_mode' => ''], ['client_charset' => 'latin1']] as $settings) {
        $db = new PostingTestDatabase();
        $db->sessionOverrides = $settings;
        postingTestOutcome('rejected', 'session_incompatible', $db->submit(PostingTestDatabase::SETUP));
        postingTestSame(false, in_array('begin', $db->labels(), true));
    }
    $db = new PostingTestDatabase();
    $db->attributeOverrides[PDO::ATTR_PERSISTENT] = true;
    postingTestOutcome('rejected', 'session_incompatible', $db->submit(PostingTestDatabase::SETUP));
    $db->attributeOverrides = [];
    $db->settingsOverrides['tx_read_only'] = 1;
    postingTestOutcome('rejected', 'session_incompatible', $db->submit(PostingTestDatabase::SETUP));
});

function postingTestCorrection(string $action, int $targetId, array $fields = []): array
{
    return $fields + ['action' => $action, 'target_entry_id' => (string) $targetId, 'correction_reason' => 'Count corrected'];
}

foreach ([...CASHBOOK_EXPENSE_CATEGORIES, 'inventory_purchase', 'owner_contribution', 'owner_withdrawal'] as $kind) {
    $test("Full reversal of $kind preserves the original and exact amount", static function () use ($kind): void {
        $db = new PostingTestDatabase(true);
        $isExpense = in_array($kind, CASHBOOK_EXPENSE_CATEGORIES, true);
        $input = ['entry_type' => $isExpense ? 'operating_expense' : $kind, 'amount' => '9999999999.99']
            + PostingTestDatabase::POST;
        if ($isExpense) {
            $input['expense_category'] = $kind;
        }
        $original = $db->submit($input);
        postingTestSame('committed', $original['status']);
        $old = $db->entries[$original['entry_id']];
        $db->faults[2]['lock_target'] = static function () use ($db): void {
            $db->clock = '2026-11-18 17:30:00'; // Simulate the Yangon rollover while acquiring locks.
        };
        $intent = postingTestCorrection('reverse_entry', $original['entry_id']);
        $reversal = $db->submit($intent, actor: 8);
        postingTestSame('committed', $reversal['status']);
        $row = $reversal['entry'];
        postingTestSame([$row], $reversal['entries']);
        postingTestSame([$old['entry_type'], $old['expense_category'], $old['amount'], $kind === 'owner_contribution' ? 'out' : 'in',
            '2026-11-19', '2026-11-18 17:30:00', 'Count corrected', null, 8, 'Other Admin', $original['entry_id'], null, 1,
            cashbook_intent_hash(cashbook_normalize_intent($intent, 8))],
            array_map(static fn (string $field) => $row[$field], ['entry_type', 'expense_category', 'amount', 'direction',
                'business_date', 'recorded_at_utc', 'description', 'reference', 'recorded_by', 'recorded_by_username',
                'reverses_entry_id', 'replaces_entry_id', 'operation_part', 'request_hash']));
        postingTestSame($old, $db->entries[$original['entry_id']]);
        postingTestSame(['lock_book', 'lock_admin', 'lock_target', 'lock_operation', 'lock_correction_link', 'lock_correction_link',
            'payment_snapshot', 'utc_clock'], array_slice($db->labels(2), 3, 8));
        postingTestOutcome('rejected', 'target_already_reversed', $db->submit($intent));
        postingTestOutcome('rejected', 'correction_target_ineligible', $db->submit(postingTestCorrection('reverse_entry', $row['id'])));
    });
}

foreach (CASHBOOK_ORDINARY_ENTRY_TYPES as $replacementType) {
    $test("Manual replacement with $replacementType can itself be reversed", static function () use ($replacementType): void {
        $db = new PostingTestDatabase(true);
        $original = $db->submit(['entry_type' => 'operating_expense', 'expense_category' => 'rent'] + PostingTestDatabase::POST);
        $old = $db->entries[$original['entry_id']];
        $fields = ['entry_type' => $replacementType, 'amount' => '5.64', 'description' => 'Updated detail', 'reference' => 'FIX/2'];
        if ($replacementType === 'operating_expense') {
            $fields['expense_category'] = 'supplies';
        }
        $intent = postingTestCorrection('replace_entry', $original['entry_id'], $fields);
        $token = $db->pending->issue(8, 'replace_entry');
        $db->clock = '2026-11-18 17:30:00';
        $result = $db->submit($intent, $token, 8);
        postingTestSame('committed', $result['status']);
        [$reversal, $replacement] = $result['entries'];
        postingTestSame(['rent', '12.34', 'in', 'Count corrected', null, 1, $original['entry_id'], null],
            [$reversal['expense_category'], $reversal['amount'], $reversal['direction'], $reversal['description'],
                $reversal['reference'], $reversal['operation_part'], $reversal['reverses_entry_id'], $reversal['replaces_entry_id']]);
        postingTestSame([$replacementType, $fields['expense_category'] ?? null, '5.64',
            $replacementType === 'owner_contribution' ? 'in' : 'out', 'Updated detail', 'FIX/2', 2, null, $original['entry_id']],
            [$replacement['entry_type'], $replacement['expense_category'], $replacement['amount'], $replacement['direction'],
                $replacement['description'], $replacement['reference'], $replacement['operation_part'],
                $replacement['reverses_entry_id'], $replacement['replaces_entry_id']]);
        foreach ($result['entries'] as $row) {
            postingTestSame([$token, cashbook_intent_hash(cashbook_normalize_intent($intent, 8)), 8, 'Other Admin',
                $db->clock, '2026-11-19'], [$row['operation_id'], $row['request_hash'], $row['recorded_by'],
                $row['recorded_by_username'], $row['recorded_at_utc'], $row['business_date']]);
        }
        postingTestSame($old, $db->entries[$original['entry_id']]);
        $db->clock = '2026-11-19 17:30:00';
        $later = $db->submit(postingTestCorrection('reverse_entry', $replacement['id']));
        postingTestSame('committed', $later['status']);
        $db->admins[8]['username'] = 'Renamed Admin';
        $db->session['cashbook_pending_operations'][$token] = ['actor_id' => 8, 'action' => 'replace_entry', 'expires_at' => 1];
        foreach ([$db->submit($intent, $token, 8), $db->service()->resolve($intent, $token, 8)] as $replay) {
            postingTestSame(['committed', true, $result['entries']], [$replay['status'], $replay['replayed'], $replay['entries']]);
        }
        postingTestSame(5, count($db->entries));
    });
}

$test('Correction intent validation, target eligibility and tokens fail closed', static function (): void {
    $db = new PostingTestDatabase(true);
    $original = $db->submit(PostingTestDatabase::POST);
    $target = $original['entry_id'];
    $reverse = postingTestCorrection('reverse_entry', $target);
    $replace = postingTestCorrection('replace_entry', $target,
        ['entry_type' => 'operating_expense', 'expense_category' => 'rent', 'amount' => '9.99', 'description' => 'Fictional expense']);
    $opening = postingTestCorrection('correct_opening', $target, ['amount' => '-1', 'description' => 'Opening']);
    foreach ([array_diff_key($reverse, ['correction_reason' => true]), ['correction_reason' => ' '] + $reverse,
        ['reference' => ''] + $reverse, ['target_entry_id' => '4294967296'] + $reverse,
        ['business_date' => '2026-11-18'] + $replace, ['amount' => '0'] + $replace, ['amount' => '-0.01'] + $replace,
        ['expense_category' => 'invalid'] + $replace, ['actor_id' => '8'] + $replace, ['amount' => '1.001'] + $opening] as $invalid) {
        postingTestOutcome('rejected', 'invalid_intent', $db->submit($invalid));
    }
    postingTestSame(1, $db->connections);
    postingTestOutcome('rejected', 'correction_target_missing', $db->submit(['target_entry_id' => '900'] + $reverse));
    postingTestOutcome('rejected', 'correction_target_ineligible', $db->submit(['target_entry_id' => '1'] + $reverse));
    postingTestOutcome('rejected', 'correction_target_ineligible', $db->submit($opening));
    $db->entries[$target]['cashbook_id'] = '2'; // Simulated fixture corruption, beyond the real singleton constraint.
    postingTestOutcome('rejected', 'correction_target_ineligible', $db->submit($reverse));
    $db->entries[$target]['cashbook_id'] = '1';
    postingTestOutcome('rejected', 'pending_token_required', $db->submit($reverse, $db->pending->issue(7, 'replace_entry')));
    $token = $db->pending->issue(7, 'reverse_entry');
    $db->expire($token);
    postingTestOutcome('rejected', 'pending_token_required', $db->submit($reverse, $token));
    $db->clock = '2026-11-18 17:29:58';
    postingTestOutcome('rejected', 'correction_target_ineligible', $db->submit($reverse));
    postingTestSame(2, count($db->entries));
});

$test('Same correction token conflicts with changed target, action, actor, amount, category, or reason', static function (): void {
    $db = new PostingTestDatabase(true);
    $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $another = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $intent = postingTestCorrection('replace_entry', $target,
        ['entry_type' => 'operating_expense', 'expense_category' => 'rent', 'amount' => '5.00', 'description' => 'Replacement']);
    $result = $db->submit($intent);
    postingTestSame('committed', $result['status']);
    $token = $result['operation_id'];
    foreach ([['target_entry_id' => (string) $another], ['amount' => '5.01'], ['expense_category' => 'other'],
        ['correction_reason' => 'Different reason']] as $change) {
        postingTestOutcome('rejected', 'operation_conflict', $db->submit($change + $intent, $token));
    }
    postingTestOutcome('rejected', 'operation_conflict', $db->submit($intent, $token, 8));
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(postingTestCorrection('reverse_entry', $target), $token));
    postingTestSame(5, count($db->entries));
});

foreach (['part missing' => null, 'wrong part' => ['operation_part' => 3], 'wrong link' => ['replaces_entry_id' => '1'],
    'wrong date' => ['business_date' => '2026-11-17'], 'wrong instant' => ['recorded_at_utc' => '2026-11-18 17:29:58'],
    'wrong hash' => ['request_hash' => str_repeat('d', 64)], 'wrong actor' => ['recorded_by' => 8],
    'wrong snapshot' => ['recorded_by_username' => 'Other Admin']] as $case => $change) {
    $test("Correction replay refuses $case in persisted replacement", static function () use ($change): void {
        $db = new PostingTestDatabase(true);
        $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
        $intent = postingTestCorrection('replace_entry', $target,
            ['entry_type' => 'owner_contribution', 'amount' => '5.00', 'description' => 'Replacement']);
        $result = $db->submit($intent);
        postingTestSame('committed', $result['status']);
        $id = $result['entries'][1]['id'];
        if ($change === null) {
            unset($db->entries[$id]);
        } else {
            $db->entries[$id] = $change + $db->entries[$id];
        }
        $snapshot = $db->entries;
        postingTestOutcome('retryable', 'persisted_operation_invalid', $db->submit($intent, $result['operation_id']));
        postingTestOutcome('unknown_pending', 'persisted_operation_invalid', $db->service()->resolve($intent, $result['operation_id'], 7));
        postingTestSame($snapshot, $db->entries);
    });
}

$test('Simulated failed second insert rolls back part 1, then same-token retry completes both', static function (): void {
    $db = new PostingTestDatabase(true);
    $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $intent = postingTestCorrection('replace_entry', $target,
        ['entry_type' => 'owner_withdrawal', 'amount' => '5.00', 'description' => 'Replacement']);
    $token = $db->pending->issue(7, 'replace_entry');
    $before = $db->entries;
    $db->faults[2]['insert_entry'] = static function (array $row): void {
        if ($row['operation_part'] === 2) {
            throw postingTestSqlError('23000', 4025);
        }
    };
    postingTestOutcome('retryable', 'database_error', $db->submit($intent, $token));
    postingTestSame(['insert_entry', 'insert_entry', 'rollback'], array_slice($db->labels(2), -3));
    postingTestSame($before, $db->entries);
    $result = $db->submit($intent, $token);
    postingTestSame(['committed', false, 2], [$result['status'], $result['replayed'], count($result['entries'])]);
});

$test('Opening corrections restate the single root from zero through positive, zero, and negative', static function (): void {
    $db = new PostingTestDatabase();
    $service = $db->service(['approved_opening_amount' => '0.00'] + PostingTestDatabase::DEPLOYMENT);
    $result = $service->submit(['amount' => '-0.0'] + PostingTestDatabase::SETUP, $db->pending->issue(7, 'setup'), 7, $db->pending);
    postingTestSame('committed', $result['status']);
    $rootId = $result['entry_id'];
    $root = $db->entries[$rootId];
    $header = $db->header;
    $target = $rootId;
    $db->clock = '2026-11-20 00:10:00';
    $ordinary = $db->submit(PostingTestDatabase::POST);
    $ordinaryRow = $db->entries[$ordinary['entry_id']];
    $db->payments = [['id' => 1, 'paid_at' => '2026-11-18 00:00:00', 'amount' => '10.00', 'currency' => 'USD',
        'payment_method' => 'cash_on_delivery']];
    $payments = $db->payments;
    $replays = [];
    foreach ([['12.50', 'out', 'in', 1250], ['-0.00', 'out', 'in', 0], ['-2.34', 'out', 'out', -234],
        ['3.00', 'in', 'in', 300]] as [$amount, $reverseDirection, $newDirection, $net]) {
        $intent = postingTestCorrection('correct_opening', $target, ['amount' => $amount, 'description' => 'Recounted cash']);
        $result = $db->submit($intent, actor: 8);
        postingTestSame('committed', $result['status']);
        [$reversal, $replacement] = $result['entries'];
        postingTestSame([$rootId, 0, $net], array_values($result['opening_restatement']));
        postingTestSame([$reverseDirection, $newDirection, $target, $target, '2026-11-18', '2026-11-18', $db->clock, $db->clock],
            [$reversal['direction'], $replacement['direction'], $reversal['reverses_entry_id'], $replacement['replaces_entry_id'],
                $reversal['business_date'], $replacement['business_date'], $reversal['recorded_at_utc'], $replacement['recorded_at_utc']]);
        $replays[] = [$intent, $result];
        $target = $replacement['id'];
    }
    $db->clock = '2026-11-21 00:10:00';
    foreach ($replays as [$intent, $result]) {
        $replay = $db->service()->resolve($intent, $result['operation_id'], 8);
        postingTestSame(['committed', true, $result['entries'], $result['opening_restatement']],
            [$replay['status'], $replay['replayed'], $replay['entries'], $replay['opening_restatement']]);
    }
    postingTestSame($root, $db->entries[$rootId]);
    postingTestSame(1, count(array_filter(array_column($db->entries, 'opening_root_key'))));
    postingTestSame([$header, $ordinaryRow, $payments, 10], [$db->header, $db->entries[$ordinary['entry_id']], $db->payments, count($db->entries)]);
    postingTestOutcome('rejected', 'target_already_reversed', $db->submit(postingTestCorrection('correct_opening', $rootId,
        ['amount' => '1.00', 'description' => 'Superseded root'])));
});

$test('Simulated competing Admin replaces under the book lock before the waiting Admin reads current state', static function (): void {
    $db = new PostingTestDatabase(true);
    $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $reverse = postingTestCorrection('reverse_entry', $target);
    $replace = postingTestCorrection('replace_entry', $target,
        ['entry_type' => 'inventory_purchase', 'amount' => '8.00', 'description' => 'Replacement']);
    $winner = null;
    $db->faults[2]['lock_book'] = static function () use ($db, $replace, &$winner): void {
        $winner = $db->submit($replace, actor: 8);
    };
    postingTestOutcome('rejected', 'target_already_reversed', $db->submit($reverse));
    postingTestSame(['committed', 4, 1], [$winner['status'], count($db->entries), count(array_filter(
        $db->entries, static fn (array $row): bool => $row['reverses_entry_id'] === (string) $target))]);
    postingTestSame(false, in_array('insert_entry', $db->labels(2), true));
});

$test('Simulated uncertain correction COMMIT keeps original intent through expiry and resolves both parts', static function (): void {
    $db = new PostingTestDatabase(true);
    $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $intent = postingTestCorrection('replace_entry', $target,
        ['entry_type' => 'owner_contribution', 'amount' => '5.00', 'description' => 'Replacement']);
    $token = $db->pending->issue(7, 'replace_entry');
    $db->faults[2]['commit'] = 'defer';
    postingTestOutcome('unknown_pending', 'commit_unresolved', $db->submit($intent, $token));
    postingTestSame(2, count($db->entries));
    postingTestSame(false, in_array('insert_entry', $db->labels(3), true));
    $db->expire($token);
    postingTestOutcome('rejected', 'operation_conflict', $db->submit(['amount' => '6.00'] + $intent, $token));
    postingTestOutcome('unknown_pending', 'operation_unresolved', $db->service()->resolve($intent, $token, 7));
    [$db->header, $db->entries] = $db->delayedCommit;
    $db->clock = '2026-11-19 20:00:00';
    $replay = $db->service()->resolve($intent, $token, 7, $db->pending);
    postingTestSame(['committed', true, 2, 4, null], [$replay['status'], $replay['replayed'], count($replay['entries']),
        count($db->entries), $db->pending->unresolvedHash($token, 7, 'replace_entry')]);
});

$test('Corrections require activation, ready schema, and a locked active Admin', static function (): void {
    $db = new PostingTestDatabase(true);
    $target = $db->submit(PostingTestDatabase::POST)['entry_id'];
    $intent = postingTestCorrection('reverse_entry', $target);
    $token = $db->pending->issue(7, 'reverse_entry');
    foreach ([$db->service(config: []), $db->service(deployment: ['approved' => false] + PostingTestDatabase::DEPLOYMENT),
        $db->service(deployment: ['reviewed_restricted_profile' => false] + PostingTestDatabase::DEPLOYMENT)] as $service) {
        postingTestOutcome('rejected', 'activation_required', $service->submit($intent, $token, 7, $db->pending));
    }
    postingTestSame(1, $db->connections);
    $db->missingTables = ['cashbook_entries'];
    postingTestOutcome('rejected', 'schema_partial', $db->submit($intent, $token));
    $db->missingTables = [];
    $db->admins[7]['is_active'] = 0;
    postingTestOutcome('rejected', 'admin_required', $db->submit($intent, $token));
    postingTestSame(false, in_array('lock_target', $db->labels(3), true));
    postingTestSame(2, count($db->entries));
});

$test('SQL allowlist permits only the prepared Cashbook inserts and read or lock queries', static function (): void {
    postingTestSame([], PostingTestDatabase::$unexpectedSql);
});

fwrite(STDOUT, "\n$passed passed, $failed failed, 0 skipped (offline PDO-double checks)\n");
exit($failed === 0 ? 0 : 1);
