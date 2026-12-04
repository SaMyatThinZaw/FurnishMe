<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_reporting.php';

function reportTestSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function reportTestError(string $state, int $code): PDOException
{
    $error = new PDOException('Simulated driver failure');
    $error->errorInfo = [$state, $code, 'Simulated driver failure'];
    return $error;
}

/** Build the wire metadata used by the actual Cashbook schema reader. */
function reportTestMetadata(): array
{
    $metadata = [];
    foreach (cashbook_schema_contract() as $table => $spec) {
        $tableKey = ['TABLE_NAME' => $table];
        $metadata['TABLES'][] = $tableKey + ['TABLE_TYPE' => 'BASE TABLE', 'ENGINE' => 'InnoDB',
            'TABLE_COLLATION' => 'utf8mb4_general_ci'];
        foreach ($spec['columns'] as $name => $column) {
            preg_match('/\A[a-z]+/', $column['type'], $type);
            $generated = $spec['generated'][$name] ?? null;
            $metadata['COLUMNS'][] = $tableKey + [
                'COLUMN_NAME' => $name, 'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'],
                'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $column['default'],
                'EXTRA' => $column['extra'], 'NUMERIC_PRECISION' => 12, 'NUMERIC_SCALE' => 2,
                'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4',
                'COLLATION_NAME' => $column['collation'], 'IS_GENERATED' => $generated === null ? 'NEVER' : 'ALWAYS',
                'GENERATION_EXPRESSION' => $generated,
            ];
        }
        $unique = ['PRIMARY' => $spec['primary']] + $spec['unique'];
        foreach ($unique + $spec['indexes'] as $name => $columns) {
            foreach ($columns as $index => $column) {
                $metadata['STATISTICS'][] = $tableKey + ['INDEX_NAME' => $name, 'COLUMN_NAME' => $column,
                    'NON_UNIQUE' => isset($unique[$name]) ? 0 : 1, 'SEQ_IN_INDEX' => $index + 1,
                    'SUB_PART' => null, 'INDEX_TYPE' => 'BTREE'];
            }
        }
        foreach ($spec['foreign_keys'] as $name => [$child, $parent, $columns]) {
            $key = $tableKey + ['CONSTRAINT_NAME' => $name];
            foreach ($child as $index => $column) {
                $metadata['KEY_COLUMN_USAGE'][] = $key + ['COLUMN_NAME' => $column, 'ORDINAL_POSITION' => $index + 1,
                    'POSITION_IN_UNIQUE_CONSTRAINT' => $index + 1, 'REFERENCED_TABLE_SCHEMA' => 'report_fixture',
                    'REFERENCED_TABLE_NAME' => $parent, 'REFERENCED_COLUMN_NAME' => $columns[$index]];
            }
            if (in_array($table, CASHBOOK_TABLES, true)) {
                $metadata['REFERENTIAL_CONSTRAINTS'][] = $key + ['UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT',
                    'UNIQUE_CONSTRAINT_SCHEMA' => 'report_fixture', 'UNIQUE_CONSTRAINT_NAME' => 'PRIMARY',
                    'REFERENCED_TABLE_NAME' => $parent === 'users' ? null : $parent];
            }
        }
        foreach ($spec['checks'] ?? [] as $name => $expression) {
            $key = $tableKey + ['CONSTRAINT_NAME' => $name];
            $metadata['TABLE_CONSTRAINTS'][] = $key;
            $metadata['CHECK_CONSTRAINTS'][] = $key + ['CHECK_CLAUSE' => $expression];
        }
    }
    return $metadata;
}

final class ReportTestFixture
{
    public const UTC = '2026-12-01 17:30:00';
    public const ENABLED = ['CASHBOOK_ENABLED' => true, 'DB_NAME' => 'report_fixture'];
    public const APPROVED = ['approved' => true, 'reviewed_restricted_profile' => true];
    public const ISOLATION = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
    public const BEGIN = 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
    public const END = 'ROLLBACK AND NO CHAIN NO RELEASE';
    public const NOVEMBER = ['range' => 'month', 'month' => '2026-11'];

    public array $headers = [[
        'id' => '1', 'name' => 'Operating Cash', 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon',
        'start_date' => '2026-11-18', 'start_at_utc' => '2026-11-17 17:30:00', 'created_by' => '1',
        'created_by_username' => 'Fixture Admin', 'created_at_utc' => '2026-11-17 17:30:00',
    ]];
    public array $entries;
    public array $payments;
    public array $refunds = [];
    public array $metadata;
    public array $missing = [];
    public array $denied = [];
    public array $session = [];
    public array $log = [];
    public array $unexpected = [];
    public array $aggregateOverride = [];
    public string $utc = self::UTC;
    public bool $failRollback = false;
    public bool $failStart = false;
    public bool $alreadyInTransaction = false;
    public ?Closure $afterClock = null;

    public function __construct()
    {
        $nov = '2026-11-18';
        $dec = '2026-12-02';
        $expense = 'operating_expense';
        $opening = 'opening_balance';
        $this->entries = [
            self::entry(1, $opening, 'in', '100.00', $nov, '2026-11-17 17:30:00'),
            self::entry(2, $expense, 'out', '25.00', $nov, '2026-11-18 00:00:00', 'delivery_transport'),
            self::entry(3, 'inventory_purchase', 'out', '30.00', $nov, '2026-11-18 00:00:00'),
            self::entry(4, 'owner_contribution', 'in', '12.34', $nov, '2026-11-18 00:00:00'),
            self::entry(5, $expense, 'in', '25.00', $dec, self::UTC, 'delivery_transport', 2),
            self::entry(6, $expense, 'out', '20.00', $dec, self::UTC, 'supplies', replaces: 2, operation: 5),
            self::entry(7, $opening, 'out', '100.00', $nov, self::UTC, reverses: 1),
            self::entry(8, $opening, 'in', '80.00', $nov, self::UTC, replaces: 1, operation: 7),
            self::entry(9, 'owner_withdrawal', 'out', '100.00', $dec, self::UTC),
        ];
        $this->payments = [
            self::payment(1, '40.00', '2026-11-17 17:29:59', currency: 'EUR'),
            self::payment(2, '10.00', '2026-11-17 17:30:00'),
            self::payment(3, '10.00', '2026-11-18 00:00:00'),
            self::payment(4, '1.23', self::UTC),
            self::payment(5, '0.00', '2026-11-30 17:30:00'),
        ];
        $this->metadata = reportTestMetadata();
    }

    public static function entry(int $id, string $type, string $direction, string $amount, string $date, string $recorded,
        ?string $category = null, ?int $reverses = null, ?int $replaces = null, ?int $operation = null): array
    {
        $token = (string) ($operation ?? $id);
        return ['id' => (string) $id, 'cashbook_id' => '1', 'entry_type' => $type, 'expense_category' => $category,
            'direction' => $direction, 'amount' => $amount, 'business_date' => $date, 'recorded_at_utc' => $recorded,
            'description' => $reverses === null ? 'Fixture <entry>' : 'Correction reason',
            'reference' => $reverses === null ? 'FICTIONAL-REF' : null, 'recorded_by' => '1',
            'recorded_by_username' => 'Fixture Admin', 'reverses_entry_id' => $reverses === null ? null : (string) $reverses,
            'replaces_entry_id' => $replaces === null ? null : (string) $replaces, 'operation_id' => hash('sha256', $token),
            'operation_part' => $replaces === null ? '1' : '2', 'request_hash' => hash('sha256', 'intent-' . $token)];
    }

    public static function payment(int $id, mixed $amount, mixed $paid, string $currency = 'USD',
        string $method = 'cash_on_delivery'): array
    {
        return ['id' => $id, 'amount' => $amount, 'paid_at' => $paid, 'currency' => $currency, 'payment_method' => $method,
            'receipt_reference' => 'FIX-RECEIPT-' . $id, 'order_id' => $id + 100, 'order_reference' => 'FIX-ORDER-' . $id,
            'recorded_by' => '1', 'username' => 'Current Fixture Admin'];
    }

    public static function refund(int $id, array $payment, string $payout): array
    {
        return [
            'id' => $id, 'payment_id' => $payment['id'], 'operation_id' => hash('sha256', 'refund-' . $id),
            'reason' => 'Returned order', 'paid_out_at_utc' => $payout,
            'payment_amount' => $payment['amount'], 'payment_currency' => $payment['currency'],
        ] + $payment;
    }

    public function run(array $filters = [], mixed $actor = '1', array $config = self::ENABLED, array $deployment = self::APPROVED): array
    {
        $report = (new CashbookReportingService(fn (): PDO => new ReportTestPdo($this), $config, $deployment))->report($actor, $filters);
        reportTestSame([], $this->unexpected);
        return $report;
    }
}

final class ReportTestPdo extends PDO
{
    private bool $active;
    private bool $isolationSet = false;
    private array $headers;
    private array $entries;
    private array $payments;
    private array $refunds;

    public function __construct(private readonly ReportTestFixture $fixture)
    {
        $this->active = $fixture->alreadyInTransaction;
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql', PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT, PDO::ATTR_EMULATE_PREPARES => false,
            default => $this->unexpected('PDO attribute ' . $attribute),
        };
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function exec(string $statement): int|false
    {
        $this->fixture->log[] = $statement;
        if ($statement === ReportTestFixture::ISOLATION && !$this->active) {
            $this->isolationSet = true;
            return 0;
        }
        if ($statement === ReportTestFixture::BEGIN && !$this->active && $this->isolationSet) {
            if ($this->fixture->failStart) {
                return false;
            }
            $this->active = true;
            $this->headers = $this->fixture->headers;
            $this->entries = $this->fixture->entries;
            $this->payments = $this->fixture->payments;
            $this->refunds = $this->fixture->refunds;
            return 0;
        }
        if ($statement === ReportTestFixture::END && $this->active) {
            if ($this->fixture->failRollback) {
                return false;
            }
            $this->active = false;
            return 0;
        }
        $this->unexpected($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $statement = new ReportTestStatement($this, $query, false);
        $statement->execute();
        return $statement;
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new ReportTestStatement($this, $query, true);
    }

    public function dispatch(string $sql, array $parameters, bool $prepared): array
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        $this->fixture->log[] = $sql;
        if (preg_match('/\A(?:SELECT|SHOW) /', $sql) !== 1 || preg_match('/\b(?:FOR UPDATE|LOCK IN SHARE MODE|order_items)\b/i', $sql) === 1) {
            $this->unexpected($sql);
        }
        if (str_starts_with($sql, 'SELECT VERSION() AS version')) {
            return [$this->fixture->session + ['version' => '10.4.32-MariaDB', 'db_name' => 'report_fixture',
                'account' => 'report_fixture@localhost', 'time_zone' => '+00:00', 'client_charset' => 'utf8mb4',
                'tx_isolation' => 'REPEATABLE-READ', 'foreign_key_checks' => '1', 'check_constraint_checks' => '1',
                'sql_mode' => 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE']];
        }
        if (str_starts_with($sql, 'SELECT @@SESSION.autocommit')) {
            return [['autocommit' => '1', 'connection_charset' => 'utf8mb4', 'result_charset' => 'utf8mb4']];
        }
        if (!$this->active) {
            $this->unexpected($sql);
        }
        foreach ($this->fixture->denied as $part) {
            if (str_contains($sql, $part)) {
                throw reportTestError('42000', 1142);
            }
        }
        if ($sql === 'SELECT UTC_TIMESTAMP(0)') {
            ($this->fixture->afterClock ?? static function (): void {})();
            return [[$this->fixture->utc]];
        }
        if ($prepared && $sql === 'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1') {
            if (in_array('users', $this->fixture->missing, true)) {
                throw reportTestError('42S02', 1146);
            }
            $id = $parameters['id'];
            return $id >= 4 ? [] : [['id' => (string) $id, 'role' => $id === 2 ? 'customer' : 'admin', 'is_active' => $id === 3 ? '0' : '1']];
        }
        if (preg_match('/\ASELECT \* FROM `([a-z_]+)` LIMIT 0\z/', $sql, $matches) === 1) {
            if (in_array($matches[1], $this->fixture->missing, true)) {
                throw reportTestError('42S02', 1146);
            }
            return [];
        }
        if (preg_match('/\bFROM information_schema\.([A-Z_]+)/', $sql, $matches) === 1) {
            return array_values(array_filter($this->fixture->metadata[$matches[1]] ?? [],
                fn (array $row): bool => !in_array($row['TABLE_NAME'], $this->fixture->missing, true)));
        }
        if ($sql === 'SELECT * FROM cashbooks LIMIT 2') {
            return array_slice($this->headers, 0, 2);
        }
        if ($sql === 'SELECT 1 FROM cashbook_entries LIMIT 1') {
            return $this->entries === [] ? [] : [[1]];
        }
        if ($sql === 'SELECT * FROM cashbook_entries ORDER BY id') {
            return $this->entries;
        }
        if ($sql === 'SELECT id, receipt_reference, paid_at, amount, currency, payment_method FROM order_payments ORDER BY id') {
            return $this->payments;
        }
        if (str_contains($sql, 'FROM order_refunds r LEFT JOIN order_payments p')) {
            if (in_array('order_refunds', $this->fixture->missing, true)) {
                throw reportTestError('42S02', 1146);
            }
            return $this->refunds;
        }
        if ($prepared && str_starts_with($sql, 'SELECT COALESCE(SUM(CAST(amount AS DECIMAL(32,2)))')) {
            reportTestSame(['before_utc', 'first_utc', 'end_utc', 'book_utc', 'as_of_utc'], array_keys($parameters));
            reportTestSame($this->fixture->utc, $parameters['as_of_utc']);
            reportTestSame($this->headers[0]['start_at_utc'], $parameters['book_utc']);
            $sums = ['lifetime' => 0, 'earlier' => 0, 'period' => 0];
            foreach ($this->payments as $payment) {
                $time = $payment['paid_at'];
                if ($time < $parameters['book_utc'] || $time > $parameters['as_of_utc']) {
                    continue;
                }
                $cents = cashbook_parse_entry_amount($payment['amount'], true);
                $sums['lifetime'] += $cents;
                if ($time < $parameters['before_utc']) {
                    $sums['earlier'] += $cents;
                }
                if ($time >= $parameters['first_utc'] && $time < $parameters['end_utc']) {
                    $sums['period'] += $cents;
                }
            }
            return [$this->fixture->aggregateOverride + array_map(cashbook_cents_to_decimal(...), $sums)];
        }
        if ($prepared && str_starts_with($sql, 'SELECT h.*, p.amount,')) {
            return $this->history($sql, $parameters);
        }
        $this->unexpected($sql);
    }

    private function history(string $sql, array $parameters): array
    {
        reportTestSame(true, str_contains($sql, 'LIMIT :page_limit OFFSET :page_offset'));
        reportTestSame(true, $parameters['page_limit'] >= 2 && $parameters['page_limit'] <= 101 && $parameters['page_offset'] >= 0);
        $rows = [];
        $movement = isset($parameters['manual_first']);
        if ($movement || str_contains($sql, "entry_type = 'opening_balance'")) {
            foreach ($this->entries as $entry) {
                $date = $entry['business_date'];
                if (($entry['entry_type'] === 'opening_balance') === $movement
                    || ($movement && ($date < $parameters['manual_first'] || $date > $parameters['manual_last']))
                    || (isset($parameters['entry_type']) && $parameters['entry_type'] !== $entry['entry_type'])
                    || (isset($parameters['expense_category']) && $parameters['expense_category'] !== $entry['expense_category'])) {
                    continue;
                }
                $rows[] = ['source_kind' => 'cashbook_entry', 'source_id' => $entry['id']] + $entry;
            }
        }
        if (isset($parameters['history_first'])) {
            reportTestSame(23400, $parameters['business_offset']);
            reportTestSame($this->fixture->utc, $parameters['history_as_of']);
            if ($movement) {
                reportTestSame(true, str_contains($sql, 'UNION ALL'));
            }
            foreach ($this->payments as $payment) {
                $time = $payment['paid_at'];
                if ($time >= $parameters['history_first'] && $time < $parameters['history_end'] && $time <= $parameters['history_as_of']) {
                    $rows[] = ['source_kind' => 'cod_payment', 'source_id' => $payment['id'], 'recorded_at_utc' => $time,
                        'business_date' => cashbook_business_date_from_instant(cashbook_read_utc_instant($time))] + $payment;
                }
            }
        }
        if (isset($parameters['refund_first'])) {
            reportTestSame(23400, $parameters['refund_offset']);
            reportTestSame($this->fixture->utc, $parameters['refund_as_of']);
            foreach ($this->refunds as $refund) {
                $time = $refund['paid_out_at_utc'];
                if ($time >= $parameters['refund_first'] && $time < $parameters['refund_end'] && $time <= $parameters['refund_as_of']) {
                    $rows[] = ['source_kind' => 'refund', 'source_id' => $refund['id'], 'recorded_at_utc' => $time,
                        'business_date' => cashbook_business_date_from_instant(cashbook_read_utc_instant($time))];
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['business_date'] <=> $a['business_date']
            ?: $b['recorded_at_utc'] <=> $a['recorded_at_utc'] ?: $a['source_kind'] <=> $b['source_kind']
            ?: (int) $b['source_id'] <=> (int) $a['source_id']);
        return array_slice($rows, $parameters['page_offset'], $parameters['page_limit']);
    }

    private function unexpected(string $sql): never
    {
        $this->fixture->unexpected[] = $sql;
        throw new LogicException('Unexpected reporting SQL or PDO operation');
    }
}

final class ReportTestStatement extends PDOStatement
{
    private array $rows = [];
    private array $bound = [];
    private int $offset = 0;

    public function __construct(private readonly ReportTestPdo $pdo, private readonly string $sql, private readonly bool $prepared)
    {
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        reportTestSame(is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR, $type);
        $this->bound[ltrim((string) $param, ':')] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $parameters = $params ?? $this->bound;
        preg_match_all('/(?<!:):([a-z_]+)/', $this->sql, $placeholders);
        $expected = $placeholders[1];
        $bound = array_keys($parameters);
        sort($expected);
        sort($bound);
        reportTestSame($expected, $bound);
        $this->rows = $this->pdo->dispatch($this->sql, $parameters, $this->prepared);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->offset++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = array_slice($this->rows, $this->offset);
        $this->offset = count($this->rows);
        return $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        return $row === false ? false : array_values($row)[$column];
    }

    public function closeCursor(): bool
    {
        $this->offset = count($this->rows);
        return true;
    }
}

function reportTestReady(array $report): array
{
    reportTestSame('ready', $report['state'] === 'ready' ? 'ready' : ($report['reason'] ?? $report['detail']));
    return $report;
}

function reportTestUnavailable(array $report, string $reason): void
{
    reportTestSame(['unavailable', $reason], [$report['state'], $report['reason'] ?? $report['detail']]);
    reportTestSame([], array_intersect(['lifetime', 'period', 'history', 'opening'], array_keys($report)));
}

$passed = $failed = 0;
$test = static function (string $name, Closure $check) use (&$passed, &$failed): void {
    try {
        $check(new ReportTestFixture());
        $passed++;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n");
    }
};

$test('All lifetime equations, exact precision, directional totals and negative balance', static function (ReportTestFixture $fixture): void {
    $report = reportTestReady($fixture->run(['range' => 'all']));
    $lifetime = $report['lifetime'];
    reportTestSame([8000, 2123, 1234, 2000, 3000, 10000, 3734, 17500, -3643], array_map(static fn (string $key): int => $lifetime[$key], [
        'opening_balance_cents', 'cod_received_cents', 'net_owner_contributions_cents', 'net_operating_expenses_cents',
        'net_inventory_purchase_payments_cents', 'net_owner_withdrawals_cents', 'gross_manual_in_cents', 'gross_manual_out_cents',
        'recorded_balance_cents',
    ]));
    reportTestSame('-36.43', cashbook_cents_to_decimal($lifetime['recorded_balance_cents']));
    reportTestSame(-3643, cashbook_recorded_balance_from_gross(8000, $lifetime));
    reportTestSame(0, $lifetime['customer_refunds_cents']);
    reportTestSame(0, $report['period']['customer_refunds_cents']);
    reportTestSame([8000, -11643, -3643], array_values(array_intersect_key($report['period'],
        array_flip(['brought_forward_cents', 'movement_cents', 'closing_balance_cents']))));
});

$test('Full refunds project once by payout date and leave gross COD, expense and withdrawal totals intact', static function (ReportTestFixture $fixture): void {
    $fixture->payments[0]['currency'] = 'USD';
    $fixture->refunds = [
        ReportTestFixture::refund(1, $fixture->payments[0], '2026-11-17 17:30:00'),
        ReportTestFixture::refund(2, $fixture->payments[1], '2026-11-30 17:30:00'),
        ReportTestFixture::refund(3, ReportTestFixture::payment(6, '25.00', '2026-11-17 16:00:00'), '2026-11-17 17:29:59'),
    ];
    $fixture->payments[] = ReportTestFixture::payment(6, '25.00', '2026-11-17 16:00:00');
    $current = reportTestReady($fixture->run());
    $previous = reportTestReady($fixture->run(ReportTestFixture::NOVEMBER));
    $all = reportTestReady($fixture->run(['range' => 'all', 'entry_type' => 'customer_refund']));
    $lifetime = $all['lifetime'];
    reportTestSame([2123, 5000, 2000, 10000, 17500, -8643], array_map(static fn (string $key): int => $lifetime[$key], [
        'cod_received_cents', 'customer_refunds_cents', 'net_operating_expenses_cents', 'net_owner_withdrawals_cents',
        'gross_manual_out_cents', 'recorded_balance_cents',
    ]));
    reportTestSame(-8643, cashbook_recorded_balance_from_gross(8000, $lifetime));
    $periodKeys = ['customer_refunds_cents', 'brought_forward_cents', 'movement_cents', 'closing_balance_cents'];
    reportTestSame([1000, 1734, -10377, -8643], array_map(static fn (string $key): int => $current['period'][$key], $periodKeys));
    reportTestSame([4000, 8000, -6266, 1734], array_map(static fn (string $key): int => $previous['period'][$key], $periodKeys));
    reportTestSame(['refund:2', 'refund:1'], array_column($all['history']['rows'], 'source_key'));
    reportTestSame(['2026-12-01', '2026-11-18'], array_column($all['history']['rows'], 'business_date'));
    reportTestSame(['10.00', '40.00'], array_column($all['history']['rows'], 'cash_out'));
    reportTestSame(['0.00', '0.00'], array_column($all['history']['rows'], 'cash_in'));
    reportTestSame('FIX-RECEIPT-1', $all['history']['rows'][1]['order']['receipt_reference']);
    $unfiltered = reportTestReady($fixture->run(['range' => 'all']));
    reportTestSame($all['period'], $unfiltered['period']);
    reportTestSame(2, count(array_filter($unfiltered['history']['rows'], static fn (array $row): bool => $row['source_kind'] === 'refund')));
});

$test('Missing, unreadable and inconsistent refund sources suppress complete balances', static function (ReportTestFixture $fixture): void {
    $fixture->missing = ['order_refunds'];
    reportTestUnavailable($fixture->run(), 'refund_source_unavailable');
    $fixture->missing = [];
    $fixture->denied = ['FROM order_refunds'];
    reportTestUnavailable($fixture->run(), 'refund_source_unavailable');
    $fixture->denied = [];
    $valid = ReportTestFixture::refund(1, $fixture->payments[1], '2026-11-17 17:30:00');
    foreach ([
        ['amount' => '9.99'], ['currency' => 'EUR'], ['paid_at' => null], ['recorded_by' => null],
        ['paid_out_at_utc' => '2026-12-01 17:30:01'], ['paid_out_at_utc' => '2026-11-17 17:29:59'],
    ] as $invalid) {
        $fixture->refunds = [$invalid + $valid];
        reportTestUnavailable($fixture->run(), 'refund_source_unavailable');
    }
    $fixture->refunds = [$valid, ['id' => 2, 'operation_id' => str_repeat('a', 64)] + $valid];
    reportTestUnavailable($fixture->run(), 'refund_source_unavailable');
    $fixture->headers = $fixture->entries = [];
    $fixture->missing = ['order_refunds'];
    reportTestUnavailable($fixture->run(), 'refund_source_unavailable');
});

$test('Opening correction restates the baseline and returns a separate immutable history', static function (ReportTestFixture $fixture): void {
    $report = reportTestReady($fixture->run(['history_view' => 'opening', ...ReportTestFixture::NOVEMBER]));
    reportTestSame([1, 8, 10000, 8000, true], array_values($report['opening']));
    reportTestSame([8, 7, 1], array_column($report['history']['rows'], 'source_id'));
    reportTestSame('100.00', $report['history']['rows'][1]['cash_out']);
    reportTestSame(['reverses_entry_id' => null, 'replaces_entry_id' => null,
        'reversed_by_entry_id' => 7, 'replaced_by_entry_id' => 8], $report['history']['rows'][2]['correction']);
    reportTestSame(5734, $report['period']['closing_balance_cents']);
});

$test('Expense corrections keep type and category, including a negative period category net', static function (ReportTestFixture $fixture): void {
    $report = reportTestReady($fixture->run());
    reportTestSame(['delivery_transport' => 0, 'rent' => 0, 'utilities' => 0, 'supplies' => 2000,
        'marketing' => 0, 'other' => 0], $report['lifetime']['expense_category_net_cents']);
    reportTestSame(-2500, $report['period']['expense_category_net_cents']['delivery_transport']);
    reportTestSame(-500, $report['period']['net_operating_expenses_cents']);
    reportTestSame(0, $report['period']['net_owner_contributions_cents']);
});

$test('Standalone reversals and replacement type changes affect their own net totals', static function (ReportTestFixture $fixture): void {
    $date = '2026-12-02';
    $utc = ReportTestFixture::UTC;
    $fixture->entries[5]['entry_type'] = 'inventory_purchase';
    $fixture->entries[5]['expense_category'] = null;
    $fixture->entries[] = ReportTestFixture::entry(10, 'owner_contribution', 'out', '12.34', $date, $utc, reverses: 4);
    $fixture->entries[] = ReportTestFixture::entry(11, 'inventory_purchase', 'in', '20.00', $date, $utc, reverses: 6);
    $report = reportTestReady($fixture->run(['range' => 'all']));
    reportTestSame(0, $report['lifetime']['net_owner_contributions_cents']);
    reportTestSame(0, $report['lifetime']['net_operating_expenses_cents']);
    reportTestSame(3000, $report['lifetime']['net_inventory_purchase_payments_cents']);
    reportTestSame(-2877, $report['lifetime']['recorded_balance_cents']);
});

$test('A subsequent opening correction can restate a positive baseline to a deficit', static function (ReportTestFixture $fixture): void {
    $start = $fixture->headers[0]['start_date'];
    $fixture->entries[] = ReportTestFixture::entry(10, 'opening_balance', 'out', '80.00', $start, ReportTestFixture::UTC, reverses: 8);
    $fixture->entries[] = ReportTestFixture::entry(11, 'opening_balance', 'out', '0.01', $start, ReportTestFixture::UTC, replaces: 8, operation: 10);
    $report = reportTestReady($fixture->run(['history_view' => 'opening'] + ReportTestFixture::NOVEMBER));
    reportTestSame([1, 11, 10000, -1, true], array_values($report['opening']));
    reportTestSame([11, 10, 8, 7, 1], array_column($report['history']['rows'], 'source_id'));
    reportTestSame(-2267, $report['period']['closing_balance_cents']);
});

$test('Current month and historical month use Yangon dates and brought-forward balance', static function (ReportTestFixture $fixture): void {
    $current = reportTestReady($fixture->run())['period'];
    $previous = reportTestReady($fixture->run(ReportTestFixture::NOVEMBER))['period'];
    reportTestSame(['2026-12-01', '2026-12-02', 123, 5734, -9377, -3643],
        [$current['from'], $current['to'], $current['cod_received_cents'], $current['brought_forward_cents'], $current['movement_cents'], $current['closing_balance_cents']]);
    reportTestSame(['2026-11-18', '2026-11-30', 2000, 8000, -2266, 5734],
        [$previous['from'], $previous['to'], $previous['cod_received_cents'], $previous['brought_forward_cents'], $previous['movement_cents'], $previous['closing_balance_cents']]);
});

$test('Current month clips to an opening within that month', static function (ReportTestFixture $fixture): void {
    $fixture->entries = array_slice($fixture->entries, 0, 4);
    $fixture->payments = array_slice($fixture->payments, 0, 3);
    $fixture->utc = '2026-11-20 00:00:00';
    $period = reportTestReady($fixture->run())['period'];
    reportTestSame(['2026-11-18', '2026-11-20'], [$period['from'], $period['to']]);
});

$test('Custom single day includes midnight and equal payments, excludes pre-opening and later dates', static function (ReportTestFixture $fixture): void {
    $report = reportTestReady($fixture->run(['range' => 'custom', 'from' => '2026-11-18', 'to' => '2026-11-18', 'entry_type' => 'cod_payment']));
    reportTestSame([3, 2], array_column($report['history']['rows'], 'source_id'));
    reportTestSame(['2026-11-18', '2026-11-18'], array_column($report['history']['rows'], 'business_date'));
    reportTestSame(['10.00', '10.00'], array_column($report['history']['rows'], 'cash_in'));
    reportTestSame(2000, $report['period']['cod_received_cents']);
    reportTestSame(['id' => 103, 'reference' => 'FIX-ORDER-3', 'receipt_reference' => 'FIX-RECEIPT-3'], $report['history']['rows'][0]['order']);
    reportTestSame(['id' => 1, 'username' => 'Current Fixture Admin', 'name_kind' => 'current'], $report['history']['rows'][0]['administrator']);
});

$test('No-movement period preserves its brought-forward closing balance', static function (ReportTestFixture $fixture): void {
    $report = reportTestReady($fixture->run(['range' => 'daily', 'date' => '2026-11-24']));
    reportTestSame([], $report['history']['rows']);
    reportTestSame([5734, 0, 5734], array_values(array_intersect_key($report['period'],
        array_flip(['brought_forward_cents', 'movement_cents', 'closing_balance_cents']))));
});

$test('Calendar periods share the opening and the Yangon day boundary for totals and history', static function (ReportTestFixture $fixture): void {
    $fixture->refunds = [ReportTestFixture::refund(1, $fixture->payments[1], '2026-11-18 17:30:00')];
    $openingDay = reportTestReady($fixture->run(['range' => 'daily', 'date' => '2026-11-18']));
    $nextDay = reportTestReady($fixture->run(['range' => 'daily', 'date' => '2026-11-19']));
    $week = reportTestReady($fixture->run(['range' => 'weekly', 'date' => '2026-11-22']));
    reportTestSame([8000, -2266, 5734, 2000, 0], array_map(
        static fn (string $key) => $openingDay['period'][$key],
        ['brought_forward_cents', 'movement_cents', 'closing_balance_cents', 'cod_received_cents', 'customer_refunds_cents']
    ));
    reportTestSame([5734, -1000, 4734], array_map(
        static fn (string $key) => $nextDay['period'][$key],
        ['brought_forward_cents', 'movement_cents', 'closing_balance_cents']
    ));
    reportTestSame(['refund:1'], array_column($nextDay['history']['rows'], 'source_key'));
    reportTestSame(['0.00', '10.00'], [$nextDay['history']['rows'][0]['cash_in'], $nextDay['history']['rows'][0]['cash_out']]);
    reportTestSame(['2026-11-16', '2026-11-22', '2026-11-18', 4734], array_map(
        static fn (string $key) => $week['period'][$key],
        ['requested_from', 'requested_to', 'from', 'closing_balance_cents']
    ));
    reportTestSame($week['period'], reportTestReady($fixture->run([
        'range' => 'weekly', 'date' => '2026-11-22', 'entry_type' => 'customer_refund',
    ]))['period']);
    reportTestSame($week['period'], reportTestReady($fixture->run([
        'range' => 'weekly', 'date' => '2026-11-22', 'expense_category' => 'delivery_transport',
    ]))['period']);
});

$test('Calendar periods distinguish pre-opening, partial, future, leap and cross-year dates', static function (ReportTestFixture $fixture): void {
    foreach ([
        ['range' => 'daily', 'date' => '2026-11-17'],
        ['range' => 'weekly', 'date' => '2026-11-15'],
        ['range' => 'month', 'month' => '2026-10'],
        ['range' => 'yearly', 'year' => '2025'],
    ] as $filters) {
        $report = reportTestReady($fixture->run($filters));
        reportTestSame('before_opening', $report['period']['status']);
        reportTestSame(false, isset($report['period']['closing_balance_cents']));
        reportTestSame([], $report['history']['rows']);
        reportTestSame(-3643, $report['lifetime']['recorded_balance_cents']);
    }
    $annual = reportTestReady($fixture->run(['range' => 'yearly', 'year' => '2026']))['period'];
    reportTestSame(['2026-01-01', '2026-12-31', '2026-11-18', '2026-12-02', -3643], array_map(
        static fn (string $key) => $annual[$key],
        ['requested_from', 'requested_to', 'from', 'to', 'closing_balance_cents']
    ));
    reportTestSame(reportTestReady($fixture->run())['period'], reportTestReady($fixture->run(['range' => 'current_month']))['period']);
    foreach ([
        [['range' => 'weekly', 'date' => '2027-01-01'], '2026-12-28', '2027-01-03'],
        [['range' => 'month', 'month' => '2028-02'], '2028-02-01', '2028-02-29'],
        [['range' => 'month', 'month' => '2027-01'], '2027-01-01', '2027-01-31'],
    ] as [$filters, $first, $last]) {
        $report = reportTestReady($fixture->run($filters));
        $period = $report['period'];
        reportTestSame(['future', $first, $last, -3643, 0, -3643], array_map(
            static fn (string $key) => $period[$key],
            ['status', 'requested_from', 'requested_to', 'brought_forward_cents', 'movement_cents', 'closing_balance_cents']
        ));
        reportTestSame([], $report['history']['rows']);
    }
});

$test('Categories and type narrow history only and use the original categories on reversals', static function (ReportTestFixture $fixture): void {
    $baseline = reportTestReady($fixture->run(['range' => 'all']));
    $delivery = reportTestReady($fixture->run(['range' => 'all', 'expense_category' => 'delivery_transport']));
    $supplies = reportTestReady($fixture->run(['range' => 'all', 'entry_type' => 'operating_expense', 'expense_category' => 'supplies']));
    reportTestSame([5, 2], array_column($delivery['history']['rows'], 'source_id'));
    reportTestSame([6], array_column($supplies['history']['rows'], 'source_id'));
    $reversal = $delivery['history']['rows'][0];
    reportTestSame(['Correction reason', null, '25.00', '0.00', 2, 'snapshot'], [$reversal['description'], $reversal['reference'],
        $reversal['cash_in'], $reversal['cash_out'], $reversal['correction']['reverses_entry_id'], $reversal['administrator']['name_kind']]);
    reportTestSame('Fixture <entry>', $supplies['history']['rows'][0]['description']);
    reportTestSame([$baseline['lifetime'], $baseline['period']], [$delivery['lifetime'], $delivery['period']]);
    reportTestSame([$baseline['lifetime'], $baseline['period']], [$supplies['lifetime'], $supplies['period']]);
});

$test('Combined pages have stable date, time, kind and numeric ID tie-breakers', static function (ReportTestFixture $fixture): void {
    $keys = [];
    foreach ([1, 2, 3, 4] as $page) {
        $report = reportTestReady($fixture->run(['range' => 'all', 'page_size' => '3', 'page' => (string) $page]));
        $history = $report['history'];
        reportTestSame($page < 4, $history['has_next']);
        $keys = [...$keys, ...array_column($history['rows'], 'source_key')];
    }
    reportTestSame(['cashbook_entry:9', 'cashbook_entry:6', 'cashbook_entry:5', 'cod_payment:4', 'cod_payment:5',
        'cashbook_entry:4', 'cashbook_entry:3', 'cashbook_entry:2', 'cod_payment:3', 'cod_payment:2'], $keys);
    reportTestSame(25, reportTestReady($fixture->run())['history']['page_size']);
});

foreach ([
    'pre-opening' => ['range' => 'custom', 'from' => '2026-11-17', 'to' => '2026-11-19'],
    'future' => ['range' => 'custom', 'from' => '2026-12-02', 'to' => '2026-12-03'],
    'impossible' => ['range' => 'custom', 'from' => '2026-11-31', 'to' => '2026-12-01'],
    'reversed' => ['range' => 'custom', 'from' => '2026-11-21', 'to' => '2026-11-20'],
    'missing date' => ['range' => 'custom', 'from' => '2026-11-21'],
    'impossible month' => ['range' => 'month', 'month' => '2026-13'],
    'impossible daily date' => ['range' => 'daily', 'date' => '2027-02-29'],
    'missing weekly date' => ['range' => 'weekly'],
    'array weekly date' => ['range' => 'weekly', 'date' => ['2026-11-19']],
    'invalid year' => ['range' => 'yearly', 'year' => '26'],
    'array range' => ['range' => ['daily']],
    'contradictory type/category' => ['expense_category' => 'rent', 'entry_type' => 'cod_payment'],
    'invalid category' => ['expense_category' => 'bogus'],
    'unknown input' => ['sort' => 'DROP'],
    'invalid page' => ['page' => '0'],
    'oversized page' => ['page_size' => '101'],
    'non-integer page' => ['page' => 2.0],
    'opening with a movement' => ['history_view' => 'opening', 'expense_category' => 'rent'],
] as $name => $input) {
    $test("Rejects $name filter", static fn (ReportTestFixture $fixture) => reportTestUnavailable($fixture->run($input), 'invalid_filters'));
}

foreach ([
    'zero' => ['0000-00-00 00:00:00', '1.00', 'USD', 'cash_on_delivery', 'invalid_timestamp'],
    'part zero' => ['2026-00-18 00:00:00', '1.00', 'USD', 'cash_on_delivery', 'invalid_timestamp'],
    'malformed' => ['2026-11-18T00:00:00Z', '1.00', 'USD', 'cash_on_delivery', 'invalid_timestamp'],
    'impossible' => ['2026-11-31 00:00:00', '1.00', 'USD', 'cash_on_delivery', 'invalid_timestamp'],
    'out-of-range' => ['2038-01-19 03:14:08', '1.00', 'USD', 'cash_on_delivery', 'invalid_timestamp'],
    'one second future' => ['2026-12-01 17:30:01', '1.00', 'USD', 'cash_on_delivery', 'future_timestamp'],
    'mixed currency' => ['2026-12-01 17:00:00', '1.00', 'usd', 'cash_on_delivery', 'invalid_currency'],
    'invalid method' => ['2026-12-01 17:00:00', '1.00', 'USD', '', 'invalid_method'],
    'negative amount' => ['2026-12-01 17:00:00', '-0.01', 'USD', 'cash_on_delivery', 'invalid_amount'],
    'oversized amount' => ['2026-12-01 17:00:00', '10000000000.00', 'USD', 'cash_on_delivery', 'invalid_amount'],
    'float amount' => ['2026-12-01 17:00:00', 1.01, 'USD', 'cash_on_delivery', 'invalid_amount'],
] as $name => [$date, $amount, $currency, $method, $reason]) {
    $test("Whole-source gate rejects $name even with historical filters", static function (ReportTestFixture $fixture) use ($date, $amount, $currency, $method, $reason): void {
        $fixture->payments[] = ReportTestFixture::payment(6, $amount, $date, $currency, $method);
        $report = $fixture->run(ReportTestFixture::NOVEMBER + ['expense_category' => 'rent']);
        reportTestUnavailable($report, 'invalid_payment_source');
        reportTestSame(ReportTestFixture::UTC, $report['as_of_utc']);
        reportTestSame([1, false, 6, 'FIX-RECEIPT-6', $reason, $date], [$report['payment_diagnostics']['count'],
            $report['payment_diagnostics']['truncated'], $report['payment_diagnostics']['samples'][0]['payment_id'],
            $report['payment_diagnostics']['samples'][0]['receipt_reference'], $report['payment_diagnostics']['samples'][0]['reason'],
            $report['payment_diagnostics']['samples'][0]['raw_paid_at']]);
    });
}

$test('Diagnostic samples are bounded while the count includes every invalid receipt', static function (ReportTestFixture $fixture): void {
    for ($id = 6; $id <= 20; $id++) {
        $fixture->payments[] = ReportTestFixture::payment($id, '1.00', null);
    }
    $result = $fixture->run();
    reportTestUnavailable($result, 'invalid_payment_source');
    $diagnostics = $result['payment_diagnostics'];
    reportTestSame([15, 10, true], [$diagnostics['count'], count($diagnostics['samples']), $diagnostics['truncated']]);
});

$test('Unsupported scale and DECIMAL aggregate overflow are unavailable', static function (ReportTestFixture $fixture): void {
    $fixture->aggregateOverride = ['lifetime' => '90000000000000.01'];
    reportTestUnavailable($fixture->run(), 'money_overflow');
    $fixture->aggregateOverride = ['lifetime' => '2123.0'];
    reportTestUnavailable($fixture->run(), 'payment_aggregation_failed');
});

$test('Equal maximum-sized payments produce an exact aggregate above the single-payment cap', static function (ReportTestFixture $fixture): void {
    $fixture->payments = [ReportTestFixture::payment(1, '9999999999.99', ReportTestFixture::UTC),
        ReportTestFixture::payment(2, '9999999999.99', ReportTestFixture::UTC)];
    $report = reportTestReady($fixture->run());
    reportTestSame(1999999999998, $report['lifetime']['cod_received_cents']);
    reportTestSame(['9999999999.99', '9999999999.99'], array_column(array_filter($report['history']['rows'],
        static fn (array $entry): bool => $entry['source_kind'] === 'cod_payment'), 'cash_in'));
});

$test('A valid source aggregate can still overflow a checked balance', static function (ReportTestFixture $fixture): void {
    $fixture->entries = [$fixture->entries[0]];
    $fixture->aggregateOverride = ['lifetime' => '90000000000000.00'];
    reportTestUnavailable($fixture->run(), 'money_overflow');
});

$test('Negative and zero opening assertions remain exact', static function (ReportTestFixture $fixture): void {
    $fixture->entries = [$fixture->entries[0]];
    $fixture->payments = [];
    $fixture->entries[0]['amount'] = '0.01';
    $fixture->entries[0]['direction'] = 'out';
    reportTestSame(-1, reportTestReady($fixture->run())['lifetime']['recorded_balance_cents']);
    $fixture->entries[0]['amount'] = '0.00';
    $fixture->entries[0]['direction'] = 'in';
    reportTestSame(0, reportTestReady($fixture->run())['lifetime']['recorded_balance_cents']);
});

$test('Empty compatible tables are uninitialized; missing and partial tables are distinct', static function (ReportTestFixture $fixture): void {
    $fixture->headers = $fixture->entries = [];
    reportTestSame('uninitialized', $fixture->run()['state']);
    $fixture->missing = ['cashbook_entries'];
    reportTestSame('partial', $fixture->run()['state']);
    $fixture->missing[] = 'cashbooks';
    reportTestSame('missing', $fixture->run()['state']);
});

$test('Uninitialized tables still require a valid all-row payment timestamp scan', static function (ReportTestFixture $fixture): void {
    $fixture->headers = $fixture->entries = [];
    $fixture->payments[0]['paid_at'] = '0000-00-00 00:00:00';
    reportTestUnavailable($fixture->run(), 'invalid_payment_source');
});

$test('Missing dependencies and mismatched columns are incompatible', static function (ReportTestFixture $fixture): void {
    foreach (['order_payments', 'users'] as $table) {
        $fixture->missing = [$table];
        reportTestSame('incompatible', $fixture->run()['state']);
    }
    $fixture->missing = [];
    $fixture->metadata['COLUMNS'][0]['COLUMN_TYPE'] = 'int(11)';
    reportTestSame('incompatible', $fixture->run()['state']);
});

$test('Denied metadata and denied source scan expose different safe failure reasons', static function (ReportTestFixture $fixture): void {
    $fixture->denied = ['information_schema.REFERENTIAL_CONSTRAINTS'];
    reportTestUnavailable($fixture->run(), 'metadata_unavailable');
    $fixture->denied = ['FROM order_payments ORDER BY id'];
    $report = $fixture->run();
    reportTestUnavailable($report, 'payment_inspection_failed');
    reportTestSame(false, isset($report['payment_diagnostics']));
});

$test('Missing opening chain and mismatched boundary yield no financial output', static function (ReportTestFixture $fixture): void {
    $fixture->entries = [];
    reportTestUnavailable($fixture->run(), 'opening_invalid');
    $fixture->entries = (new ReportTestFixture())->entries;
    $fixture->headers[0]['start_at_utc'] = '2026-11-17 17:29:59';
    reportTestUnavailable($fixture->run(), 'opening_invalid');
});

foreach ([
    'reversal category' => [4, 'expense_category', 'rent'],
    'reversal amount' => [4, 'amount', '24.00'],
    'reversal target' => [4, 'reverses_entry_id', '6'],
    'reversal date' => [4, 'business_date', '2026-12-01'],
    'reversal reference' => [4, 'reference', 'wrong'],
    'unpaired replacement' => [5, 'operation_id', str_repeat('a', 64)],
    'replacement hash' => [5, 'request_hash', str_repeat('b', 64)],
    'replacement attribution' => [5, 'recorded_by', '2'],
    'manual future recording' => [8, 'recorded_at_utc', '2026-12-01 17:30:01'],
] as $name => [$index, $field, $value]) {
    $test("Invalid $name makes combined data unavailable", static function (ReportTestFixture $fixture) use ($index, $field, $value): void {
        $fixture->entries[$index][$field] = $value;
        reportTestUnavailable($fixture->run(), 'manual_source_invalid');
    });
}

$test('Activation and clearance are strict booleans and short-circuit before connection', static function (ReportTestFixture $fixture): void {
    reportTestUnavailable($fixture->run(config: []), 'disabled');
    reportTestUnavailable($fixture->run(config: ['CASHBOOK_ENABLED' => 'true']), 'disabled');
    reportTestUnavailable($fixture->run(deployment: ['approved' => 'true', 'reviewed_restricted_profile' => true]), 'deployment_clearance_required');
    reportTestUnavailable($fixture->run(deployment: ['approved' => true]), 'deployment_clearance_required');
    reportTestSame([], $fixture->log);
});

$test('Current active administrator gate denies invalid, missing, inactive and customer sessions', static function (ReportTestFixture $fixture): void {
    foreach ([null, 2, 3, 4, 4294967296] as $actor) {
        reportTestUnavailable($fixture->run(actor: $actor), 'admin_required');
    }
    reportTestSame([], array_filter($fixture->log, static fn (string $sql): bool => str_contains($sql, 'information_schema.')));
});

$test('UTC, repeatable-read and exclusive connection properties are required', static function (ReportTestFixture $fixture): void {
    foreach ([['time_zone' => 'SYSTEM'], ['tx_isolation' => 'READ-COMMITTED'], ['db_name' => 'other']] as $session) {
        $fixture->session = $session;
        reportTestUnavailable($fixture->run(), 'connection_unverified');
    }
    $fixture->session = [];
    $fixture->alreadyInTransaction = true;
    reportTestUnavailable($fixture->run(), 'connection_unverified');
    reportTestSame(false, in_array(ReportTestFixture::BEGIN, $fixture->log, true));
    reportTestSame(false, in_array(ReportTestFixture::END, $fixture->log, true));
});

$test('Read-only transaction takes one first-statement clock and rolls back without writes', static function (ReportTestFixture $fixture): void {
    $before = [$fixture->headers, $fixture->entries, $fixture->payments];
    reportTestReady($fixture->run());
    $start = array_search(ReportTestFixture::BEGIN, $fixture->log, true);
    reportTestSame(ReportTestFixture::ISOLATION, $fixture->log[$start - 1]);
    reportTestSame('SELECT UTC_TIMESTAMP(0)', $fixture->log[$start + 1]);
    reportTestSame(1, count(array_keys($fixture->log, 'SELECT UTC_TIMESTAMP(0)', true)));
    reportTestSame(ReportTestFixture::END, end($fixture->log));
    reportTestSame($before, [$fixture->headers, $fixture->entries, $fixture->payments]);
});

$test('Snapshot model hides later COD and manual commits from all cards and history', static function (ReportTestFixture $fixture): void {
    $fixture->afterClock = static function () use ($fixture): void {
        $fixture->payments[] = ReportTestFixture::payment(6, '2.00', ReportTestFixture::UTC);
        $fixture->entries[] = ReportTestFixture::entry(10, 'owner_contribution', 'in', '3.00', '2026-12-02', ReportTestFixture::UTC);
        $fixture->afterClock = null;
    };
    $before = reportTestReady($fixture->run());
    $after = reportTestReady($fixture->run());
    reportTestSame([-3643, -3143], [$before['lifetime']['recorded_balance_cents'], $after['lifetime']['recorded_balance_cents']]);
    reportTestSame([5, 7], [count($before['history']['rows']), count($after['history']['rows'])]);
});

$test('Snapshot start, invalid clock and rollback failures withhold results', static function (ReportTestFixture $fixture): void {
    $fixture->failStart = true;
    reportTestUnavailable($fixture->run(), 'snapshot_failed');
    $fixture->failStart = false;
    $fixture->utc = '0000-00-00 00:00:00';
    reportTestUnavailable($fixture->run(), 'snapshot_failed');
    reportTestSame(ReportTestFixture::END, end($fixture->log));
    $fixture->utc = ReportTestFixture::UTC;
    $fixture->failRollback = true;
    reportTestUnavailable($fixture->run(), 'snapshot_failed');
});

fwrite(STDOUT, "Cashbook reporting offline: $passed passed, $failed failed. No MariaDB connection.\n");
exit($failed === 0 ? 0 : 1);
