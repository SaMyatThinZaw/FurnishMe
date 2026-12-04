<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/orders.php';

final class RefundFixturePdo extends PDO
{
    public array $order = ['id' => 1, 'status' => 'processing', 'order_reference' => 'FIX-ORDER'];
    public array $payment = [
        'id' => 11, 'order_id' => 1, 'amount' => '134.57', 'currency' => 'USD', 'payment_method' => 'cash_on_delivery',
        'receipt_reference' => 'FIX-RECEIPT', 'paid_epoch' => 1795017600, 'now_epoch' => 1795017601,
    ];
    public array $refunds = [];
    public array $log = [];
    public bool $legacy = false;
    public bool $failReadAfterInsert = false;
    public string $commitOutcome = 'confirmed';
    private bool $active = false;
    private array $staged = [];

    public function __construct()
    {
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        $this->log[] = 'BEGIN';
        $this->staged = $this->refunds;
        return $this->active = true;
    }

    public function rollBack(): bool
    {
        $this->log[] = 'ROLLBACK';
        $this->staged = [];
        $this->active = false;
        return true;
    }

    public function commit(): bool
    {
        $this->log[] = 'COMMIT';
        if ($this->commitOutcome === 'unconfirmed_rollback') {
            return false;
        }
        $this->refunds = $this->staged;
        $this->active = false;
        if ($this->commitOutcome === 'lost_response') {
            throw new PDOException('Simulated lost COMMIT response');
        }
        return true;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement
    {
        $statement = $this->prepare($query);
        $statement->execute();
        return $statement;
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new RefundFixtureStatement($this, preg_replace('/\s+/', ' ', trim($query)));
    }

    public function executeSql(string $sql, array $params): array
    {
        $this->log[] = $sql;
        if (str_contains($sql, 'order_refunds') && $this->legacy) {
            $exception = new PDOException('Simulated missing refund table');
            $exception->errorInfo = ['42S02', 1146];
            throw $exception;
        }
        $rows = $this->active ? $this->staged : $this->refunds;
        if (str_starts_with($sql, 'SELECT id, status') && str_ends_with($sql, 'FOR UPDATE')) {
            return $params['id'] === ($this->order['id'] ?? null) ? [$this->order] : [];
        }
        if (str_starts_with($sql, 'SELECT id FROM users') && str_ends_with($sql, 'LOCK IN SHARE MODE')) {
            return in_array($params['id'], [7, 8], true) ? [[$params['id']]] : [];
        }
        if (str_starts_with($sql, 'SELECT 1 FROM information_schema.TABLES') && str_contains($sql, "'order_payments'")) {
            return [[1]];
        }
        if (str_starts_with($sql, 'SELECT id, receipt_reference') || str_starts_with($sql, 'SELECT id, order_id, receipt_reference')) {
            return $params['order_id'] === ($this->payment['order_id'] ?? null) ? [$this->payment] : [];
        }
        if (str_contains($sql, 'WHERE r.operation_id = :operation_id')) {
            if ($this->failReadAfterInsert && $rows !== $this->refunds) {
                throw new PDOException('Simulated read failure after insert');
            }
            return isset($rows[$params['operation_id']]) ? [$rows[$params['operation_id']]] : [];
        }
        if (str_contains($sql, 'WHERE r.payment_id = :payment_id') || str_starts_with($sql, 'SELECT id FROM order_refunds')) {
            return array_values(array_filter($rows, static fn (array $row): bool => $row['payment_id'] === $params['payment_id']));
        }
        if (str_starts_with($sql, 'INSERT INTO order_refunds ') && str_contains($sql, 'UTC_TIMESTAMP()') && $this->active) {
            $this->staged[$params['operation_id']] = $params + [
                'id' => 21, 'order_id' => $this->payment['order_id'], 'paid_out_at_utc' => '2026-11-18 16:00:01',
                'username' => 'Fixture Admin',
            ];
            return [];
        }
        throw new LogicException('Unexpected fixture SQL: ' . $sql);
    }
}

final class RefundFixtureStatement extends PDOStatement
{
    private array $rows = [];

    public function __construct(private readonly RefundFixturePdo $pdo, private readonly string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        preg_match_all('/(?<!:):([a-z_]+)/', $this->sql, $placeholders);
        refundTestSame($placeholders[1], array_keys($params ?? []));
        $this->rows = $this->pdo->executeSql($this->sql, $params ?? []);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        return array_shift($this->rows) ?? false;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        return $row === false ? false : array_values($row)[$column];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

function refundTestSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

// Use the application's CSRF functions with an in-process session and no session files.
session_set_save_handler(new class implements SessionHandlerInterface {
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $max_lifetime): int { return 0; }
});
session_start();
$token = csrf_token();
$operation = str_repeat('a', 64);
$otherOperation = str_repeat('b', 64);
$post = ['csrf_token' => $token, 'payout_confirmed' => 'yes', 'refund_operation' => $operation,
    'refund_reason' => ' Product returned ', 'amount' => '1.00', 'currency' => 'EUR', 'recorded_by' => '8',
    'paid_out_at_utc' => '2000-01-01 00:00:00'];
$passed = $failed = 0;
$test = static function (string $name, Closure $check) use (&$passed, &$failed): void {
    try {
        $check(new RefundFixturePdo());
        $passed++;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $exception) {
        $failed++;
        fwrite(STDERR, "FAIL $name: {$exception->getMessage()}\n");
    }
};

$test('Valid confirmed POST uses exact receipt data, session actor and database UTC clock', static function (RefundFixturePdo $pdo) use ($post, $operation): void {
    refundTestSame(['status' => 'refund_recorded'], submit_order_refund($pdo, 1, '7', $post, []));
    $refund = $pdo->refunds[$operation];
    refundTestSame([11, '134.57', 'USD', 7, 'Product returned', '2026-11-18 16:00:01'],
        array_map(static fn (string $key): mixed => $refund[$key],
            ['payment_id', 'amount', 'currency', 'recorded_by', 'reason', 'paid_out_at_utc']));
    refundTestSame('refunded', order_refund_state($pdo, 11)['state']);
    refundTestSame([true, true], [
        str_starts_with($pdo->log[1], 'SELECT id, status') && str_ends_with($pdo->log[1], 'FOR UPDATE'),
        str_contains($pdo->log[3], 'order_payments') && str_ends_with($pdo->log[3], 'FOR UPDATE'),
    ]);
});

$test('Invalid CSRF or missing physical confirmation dispatches zero SQL', static function (RefundFixturePdo $pdo) use ($post): void {
    refundTestSame(null, submit_order_refund($pdo, 1, '7', ['csrf_token' => 'forged'] + $post, []));
    refundTestSame(['status' => 'refund_invalid'], submit_order_refund($pdo, 1, '7', ['payout_confirmed' => 'no'] + $post, []));
    refundTestSame(['status' => 'refund_invalid'], submit_order_refund($pdo, 1, '7', ['refund_reason' => '  '] + $post, []));
    refundTestSame([], $pdo->log);
});

$test('Unauthorized actors cannot record even with a forged Admin POST field', static function (RefundFixturePdo $pdo) use ($post): void {
    foreach ([null, 'customer', 9, 10] as $actor) {
        refundTestSame(['status' => 'refund_admin_required'], submit_order_refund($pdo, 1, $actor, $post, []));
    }
    refundTestSame([], $pdo->refunds);
    refundTestSame(false, $pdo->inTransaction());
});

$test('Missing orders, unpaid orders, cancelled orders and invalid receipts are ineligible', static function (RefundFixturePdo $pdo) use ($operation): void {
    $attempt = static fn (int $orderId = 1): string => record_full_cod_refund($pdo, $orderId, 7, $operation, 'Returned')['status'];
    refundTestSame('refund_ineligible', $attempt(2));
    $payment = $pdo->payment;
    $pdo->payment = [];
    refundTestSame('refund_ineligible', $attempt());
    foreach ([['amount' => '0.00'], ['amount' => 1.25], ['currency' => 'usd'], ['paid_epoch' => null],
        ['paid_epoch' => 1795017602], ['payment_method' => 'card'], ['receipt_reference' => ' ']] as $invalid) {
        $pdo->payment = $invalid + $payment;
        refundTestSame('refund_ineligible', $attempt());
    }
    $pdo->payment = $payment;
    $pdo->order['status'] = 'cancelled';
    refundTestSame('refund_ineligible', $attempt());
    refundTestSame([], $pdo->refunds);
});

$test('Same intent replays, different token cannot refund the same payment, changed intent conflicts', static function (RefundFixturePdo $pdo) use ($operation, $otherOperation): void {
    $recorded = record_full_cod_refund($pdo, 1, 7, $operation, 'Returned');
    refundTestSame('refund_recorded', $recorded['status']);
    refundTestSame(['status' => 'refund_replayed', 'refund' => $recorded['refund']],
        record_full_cod_refund($pdo, 1, 7, $operation, ' Returned '));
    refundTestSame('refund_duplicate', record_full_cod_refund($pdo, 1, 7, $otherOperation, 'Returned')['status']);
    refundTestSame('refund_conflict', record_full_cod_refund($pdo, 1, 7, $operation, 'Different reason')['status']);
    refundTestSame('refund_conflict', record_full_cod_refund($pdo, 1, 8, $operation, 'Returned')['status']);
    $pdo->order['id'] = $pdo->payment['order_id'] = 2;
    refundTestSame('refund_conflict', record_full_cod_refund($pdo, 2, 7, $operation, 'Returned')['status']);
    refundTestSame(1, count($pdo->refunds));
});

$test('A failure after insertion rolls back the new refund and permits the same retry', static function (RefundFixturePdo $pdo) use ($operation): void {
    $pdo->failReadAfterInsert = true;
    refundTestSame('refund_failed', record_full_cod_refund($pdo, 1, 7, $operation, 'Returned')['status']);
    refundTestSame([], $pdo->refunds);
    refundTestSame('ROLLBACK', end($pdo->log));
    $pdo->failReadAfterInsert = false;
    refundTestSame('refund_recorded', record_full_cod_refund($pdo, 1, 7, $operation, 'Returned')['status']);
});

$test('Lost COMMIT response retains the same intent and its retry resolves without another insert', static function (RefundFixturePdo $pdo) use ($operation, $otherOperation, $post): void {
    $pdo->commitOutcome = 'lost_response';
    $attempt = submit_order_refund($pdo, 1, '7', $post, []);
    refundTestSame(['status' => 'refund_uncertain', 'operation' => $operation, 'reason' => 'Product returned'], $attempt);
    refundTestSame(1, count($pdo->refunds));
    $pdo->commitOutcome = 'confirmed';
    $before = $pdo->log;
    refundTestSame($attempt, submit_order_refund($pdo, 1, '7', ['refund_operation' => $otherOperation] + $post, $attempt));
    refundTestSame($before, $pdo->log);
    refundTestSame(['status' => 'refund_replayed'], submit_order_refund($pdo, 1, '7', $post, $attempt));
    refundTestSame(1, count(array_filter($pdo->log, static fn (string $sql): bool => str_starts_with($sql, 'INSERT '))));
});

$test('An unconfirmed COMMIT with no saved row never reports success and same retry can save once', static function (RefundFixturePdo $pdo) use ($post): void {
    $pdo->commitOutcome = 'unconfirmed_rollback';
    $attempt = submit_order_refund($pdo, 1, 7, $post, []);
    refundTestSame('refund_uncertain', $attempt['status']);
    refundTestSame([], $pdo->refunds);
    $pdo->commitOutcome = 'confirmed';
    refundTestSame(['status' => 'refund_recorded'], submit_order_refund($pdo, 1, 7, $post, $attempt));
    refundTestSame(1, count($pdo->refunds));
});

$test('Refund does not touch stock, payment or fulfilment and paid cancellation is still blocked', static function (RefundFixturePdo $pdo) use ($operation): void {
    $before = [$pdo->order, $pdo->payment];
    refundTestSame('refund_recorded', record_full_cod_refund($pdo, 1, 7, $operation, 'Returned')['status']);
    refundTestSame('order_paid', cancel_order_and_restore_stock($pdo, 1, 7, true));
    refundTestSame($before, [$pdo->order, $pdo->payment]);
    refundTestSame([], array_values(array_filter($pdo->log, static fn (string $sql): bool =>
        preg_match('/\b(?:order_items|products|stock_movements|UPDATE orders|UPDATE order_payments)\b/', $sql) === 1)));
});

$test('Unmigrated order views and writes return unavailable and preserve the COD receipt', static function (RefundFixturePdo $pdo) use ($operation): void {
    $pdo->legacy = true;
    refundTestSame(['state' => 'unavailable', 'refund' => null], order_refund_state($pdo, 11));
    refundTestSame('refund_unavailable', record_full_cod_refund($pdo, 1, 7, $operation, 'Returned')['status']);
    refundTestSame('paid', order_payment_state($pdo, 1)['state']);
    refundTestSame([], $pdo->refunds);
});

fwrite(STDOUT, "Order refunds offline: $passed passed, $failed failed. No MariaDB connection.\n");
exit($failed === 0 ? 0 : 1);
