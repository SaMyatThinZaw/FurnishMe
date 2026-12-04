<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require_once __DIR__ . '/../app/cashbook_posting.php';
require_once __DIR__ . '/../scripts/migrate-cashbook.php';
require_once __DIR__ . '/fixtures/stock-movement-fixture.php';
require_once __DIR__ . '/fixtures/worker-process.php';

const CORR_HOST = '127.0.0.1';
const CORR_PORT = 3306;
const CORR_DB = 'furnishme_cashbook_test_p13e2_corr';
const CORR_SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
const CORR_START = '2026-11-01';
const CORR_APPROVAL = [
    'approved' => true, 'reviewed_restricted_profile' => true,
    'approved_start_date' => CORR_START, 'approved_opening_amount' => '0.00',
];

function corrRequire(bool $ok, string $detail): void
{
    if (!$ok) {
        throw new LogicException($detail);
    }
}

function corrOutcome(array $result, string $status, ?string $reason = null): void
{
    $actual = $result['status'] ?? 'missing';
    $actualReason = $result['reason'] ?? null;
    corrRequire($actual === $status && $actualReason === $reason, "Expected $status/$reason, got $actual/$actualReason");
}

/** Transaction instrumentation uses native PDO, with all fault settings confined to this session. */
final class CorrectionTestPdo extends PDO
{
    public ?Closure $beforeCommit = null;
    public ?Closure $beforeRollback = null;
    public bool $faultSecondInsert = false;
    public bool $loseCommitReply = false;
    public bool $nativeCommit = false;
    public bool $nativeRollback = false;
    public int $entryInserts = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'INSERT INTO cashbook_entries') && ++$this->entryInserts === 2 && $this->faultSecondInsert) {
            // Part 2 becomes 8 and the existing MariaDB CHECK rejects the insert.
            $query = str_replace(':operation_part', '(:operation_part + 6)', $query);
        }
        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        if ($this->beforeCommit !== null) {
            ($this->beforeCommit)();
        }
        $this->nativeCommit = parent::commit();
        if ($this->nativeCommit && $this->loseCommitReply) {
            throw new PDOException('Test withheld the native COMMIT reply.');
        }
        return $this->nativeCommit;
    }

    public function rollBack(): bool
    {
        try {
            if ($this->beforeRollback !== null) {
                ($this->beforeRollback)($this);
            }
        } finally {
            $this->nativeRollback = parent::rollBack();
        }
        return $this->nativeRollback;
    }
}

function corrConnect(array $account, bool $fixture = true, bool $instrument = false): PDO
{
    $dsn = 'mysql:host=' . CORR_HOST . ';port=' . CORR_PORT . ';charset=utf8mb4' . ($fixture ? ';dbname=' . CORR_DB : '');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, (defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false];
    $class = $instrument ? CorrectionTestPdo::class : PDO::class;
    $pdo = new $class($dsn, $account['user'], $account['password'], $options);
    corrRequire($pdo->query('SELECT DATABASE()')->fetchColumn() === ($fixture ? CORR_DB : null), 'Wrong selected schema');
    if ($fixture) {
        $pdo->exec("SET SESSION sql_mode = '" . CORR_SQL_MODE . "', SESSION time_zone = '+00:00', SESSION tx_isolation = 'REPEATABLE-READ'");
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
    }
    return $pdo;
}

// Adapt the P13E.1B fictional dependencies and restricted migration setup to the dedicated correction fixture.
function corrFixtures(PDO $pdo): void
{
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    corrRequire(is_string($schema), 'Could not read fixture definitions');
    foreach (['users', 'categories', 'products', 'orders', 'order_items', 'order_payments', 'stock_movements'] as $table) {
        corrRequire(preg_match('/^CREATE TABLE `' . $table . '` \([\s\S]*?;/m', $schema, $definition) === 1,
            "Missing fixture definition for $table");
        $pdo->exec($definition[0]);
    }
    $pdo->exec("INSERT INTO users (id, username, email, password_hash, role, is_active) VALUES
        (1, 'Fixture Admin A', 'admin-a@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (2, 'Fixture Admin B', 'admin-b@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (3, 'Fixture Inactive', 'inactive@example.invalid', 'fixture-login-disabled', 'admin', 0),
        (4, 'Fixture Buyer', 'buyer@example.invalid', 'fixture-login-disabled', 'customer', 1)");
    $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (1, 'Fixture Desk', 'fixture-desk')");
    $pdo->exec("INSERT INTO products (id, category_id, sku, name, slug, price, stock_quantity)
        VALUES (1, 1, 'FIX-DESK', 'Fixture Product', 'fixture-product', 10.00, 7)");
    stock_fixture_insert_manual_movement($pdo, ['product_id' => 1, 'actor_user_id' => 1, 'product_name' => 'Fixture Product',
        'sku' => 'FIX-DESK', 'actor_username' => 'Fixture Admin A', 'delta' => 2, 'quantity_before' => 5, 'quantity_after' => 7,
        'reason' => 'Fictional stock fixture', 'operation_id' => hash('sha256', 'stock fixture operation'),
        'request_hash' => hash('sha256', 'stock fixture intent')]);
    $pdo->exec("INSERT INTO orders (id, order_reference, user_id, recipient_name, phone_number, delivery_address,
        order_total, checkout_token) VALUES
        (1, 'FIX-ORDER-1', 4, 'Fixture Recipient', '000', 'Fictional address', 10.00, SHA2('fictional order 1', 256)),
        (2, 'FIX-ORDER-2', 4, 'Fixture Recipient', '000', 'Fictional address', 20.00, SHA2('fictional order 2', 256))");
    $pdo->exec("INSERT INTO order_items (order_id, product_id, product_name, sku, unit_price, quantity, line_total) VALUES
        (1, 1, 'Fixture Product', 'FIX-DESK', 10.00, 1, 10.00), (2, 1, 'Fixture Product', 'FIX-DESK', 10.00, 2, 20.00)");
    $pdo->exec("INSERT INTO order_payments (order_id, receipt_reference, amount, recorded_by, paid_at) VALUES
        (1, 'FIX-COD-1', 10.00, 1, '2026-10-31 17:29:59'), (2, 'FIX-COD-2', 20.00, 1, '2026-10-31 17:30:00')");
}

function corrMigrate(array $account): void
{
    $context = [
        'CASHBOOK_MIGRATION_PASSWORD' => $account['password'], 'CASHBOOK_TRIGGER_DEFINER' => $account['user'] . '@127.0.0.1',
        'CASHBOOK_TRIGGER_SQL_MODE' => CORR_SQL_MODE, 'CASHBOOK_TRIGGER_CLIENT_CHARSET' => 'utf8mb4',
        'CASHBOOK_TRIGGER_CONNECTION_COLLATION' => 'utf8mb4_general_ci', 'CASHBOOK_TRIGGER_DATABASE_COLLATION' => 'utf8mb4_general_ci',
    ];
    $target = ['--host', CORR_HOST, '--port', (string) CORR_PORT, '--database', CORR_DB, '--user', $account['user']];
    foreach ($context as $key => $value) {
        $previous[$key] = getenv($key);
        putenv("$key=$value");
    }
    try {
        corrRequire(cashbook_migration_main(['check', ...$target]) === 0, 'Pre-apply migration check failed');
        corrRequire(cashbook_migration_main(['apply', ...$target, '--ack', 'APPLY-CASHBOOK-DDL:' . CORR_HOST . ':' . CORR_PORT . ':' . CORR_DB]) === 0,
            'Migration apply failed');
        corrRequire(cashbook_migration_main(['check', ...$target]) === 0, 'Post-apply migration check failed');
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
    }
}

function corrProvision(string $password): array
{
    $root = ['user' => 'root', 'password' => $password];
    $server = corrConnect($root, fixture: false);
    $identity = $server->query('SELECT VERSION() AS version, @@port AS port, CURRENT_USER() AS account')->fetch();
    corrRequire(preg_match('/\A(?:5\.5\.5-)?10\.4\.32-MariaDB\b/', $identity['version']) === 1
        && (int) $identity['port'] === CORR_PORT && str_starts_with($identity['account'], 'root@'),
        'Expected local MariaDB 10.4.32 and the authorized root provisioner');
    $name = CORR_DB;
    $check = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE LOWER(SCHEMA_NAME) = ?');
    $check->execute([$name]);
    corrRequire((int) $check->fetchColumn() === 0, 'Disposable schema already exists. Provisioning stopped before any changes.');
    // No IF NOT EXISTS. A concurrent CREATE also stops this run.
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    fwrite(STDOUT, 'Verified absence and created ' . CORR_HOST . ':' . CORR_PORT . "/$name on {$identity['version']}, PHP " . PHP_VERSION . " x64.\n");
    $provisioner = corrConnect($root);
    corrFixtures($provisioner);

    $suffix = bin2hex(random_bytes(5));
    foreach (['migration', 'runtime', 'probe'] as $purpose) {
        $user = 'cb_p13e2_' . $purpose . '_' . $suffix;
        $secret = bin2hex(random_bytes(32));
        $accounts[$purpose] = ['user' => $user, 'password' => $secret];
        $principals[$purpose] = "'$user'@'127.0.0.1'";
        $authHash = '*' . strtoupper(sha1(sha1($secret, true)));
        // The plaintext secret never enters an SQL statement, file, or command line.
        $provisioner->exec("CREATE USER {$principals[$purpose]} IDENTIFIED BY PASSWORD '$authHash'");
    }
    $provisioner->exec("GRANT SELECT, INSERT, CREATE, REFERENCES, TRIGGER ON `$name`.* TO {$principals['migration']}");
    corrMigrate($accounts['migration']);
    foreach (['users', 'orders', 'order_payments'] as $table) {
        $provisioner->exec("GRANT SELECT ON `$name`.`$table` TO {$principals['runtime']}");
    }
    $provisioner->exec("GRANT SELECT ON `$name`.* TO {$principals['probe']}");
    foreach (CASHBOOK_TABLES as $table) {
        $provisioner->exec("GRANT SELECT, INSERT ON `$name`.`$table` TO {$principals['runtime']}");
        $provisioner->exec("GRANT UPDATE, DELETE ON `$name`.`$table` TO {$principals['probe']}");
    }
    // Both privileged connections are out of scope before posting or observing the fixture.
    return [$accounts['runtime'], $accounts['probe']];
}

function corrRuntimeGrants(PDO $pdo): void
{
    $actual = [];
    foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ') && !str_contains($grant, 'WITH GRANT OPTION')) {
            continue;
        }
        corrRequire(preg_match('/\AGRANT ([A-Z, ]+) ON `' . CORR_DB . '`\.`([a-z_]+)` TO [^\r\n]+\z/', $grant, $parts) === 1
            && !str_contains($grant, 'WITH GRANT OPTION'), 'Unexpected runtime grant');
        $actual[$parts[2]] = $parts[1];
    }
    ksort($actual);
    corrRequire($actual === ['cashbook_entries' => 'SELECT, INSERT', 'cashbooks' => 'SELECT, INSERT', 'order_payments' => 'SELECT',
        'orders' => 'SELECT', 'users' => 'SELECT'], 'Runtime grants differ from the reviewed profile');
}

function corrService(Closure $factory): CashbookPostingService
{
    return new CashbookPostingService($factory, ['CASHBOOK_ENABLED' => true, 'DB_NAME' => CORR_DB], CORR_APPROVAL);
}

function corrToken(string $action, int $actor): array
{
    $session = [];
    $token = (new CashbookPendingTokens($session))->issue($actor, $action);
    return [$session, $token];
}

function corrSubmit(CashbookPostingService $service, array $intent, int $actor = 1): array
{
    [$session, $token] = corrToken($intent['action'], $actor);
    return $service->submit($intent, $token, $actor, new CashbookPendingTokens($session));
}

function corrExpense(CashbookPostingService $service, string $amount, string $category): array
{
    $result = corrSubmit($service, ['action' => 'post_entry', 'entry_type' => 'operating_expense', 'expense_category' => $category,
        'amount' => $amount, 'business_date' => CORR_START, 'description' => 'Fictional expense', 'reference' => 'FIX/ORIGINAL']);
    corrOutcome($result, 'committed');
    return $result;
}

function corrIntent(string $action, int $targetId, array $fields = []): array
{
    return $fields + ['action' => $action, 'target_entry_id' => (string) $targetId, 'correction_reason' => 'Fictional count correction'];
}

function corrReplacement(int $targetId): array
{
    return corrIntent('replace_entry', $targetId, ['entry_type' => 'operating_expense', 'expense_category' => 'supplies',
        'amount' => '7.25', 'description' => 'Fictional supplies', 'reference' => 'FIX/SUPPLIES']);
}

function corrRows(PDO $pdo, string $token): array
{
    $statement = $pdo->prepare('SELECT * FROM cashbook_entries WHERE operation_id = ? ORDER BY operation_part');
    $statement->execute([$token]);
    return $statement->fetchAll();
}

function corrSources(PDO $pdo): array
{
    $rows = [];
    foreach (['users', 'categories', 'products', 'stock_movements', 'orders', 'order_items', 'order_payments'] as $table) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll();
    }
    return $rows;
}

function corrCash(PDO $pdo): array
{
    $rows = $pdo->query('SELECT entry_type, expense_category, direction, amount FROM cashbook_entries ORDER BY id')->fetchAll();
    $opening = [];
    $manual = [];
    foreach ($rows as $row) {
        $amount = cashbook_parse_entry_amount($row['amount'], $row['entry_type'] === 'opening_balance');
        if ($row['entry_type'] === 'opening_balance') {
            $opening[] = $row['direction'] === 'in' ? $amount : -$amount;
        } else {
            $manual[] = $row + ['amount_cents' => $amount];
        }
    }
    $cod = $pdo->query("SELECT amount FROM order_payments WHERE paid_at >= '2026-10-31 17:30:00' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    return [cashbook_opening_balance($opening), cashbook_movement_totals(array_map('cashbook_parse_aggregate_amount', $cod), $manual)];
}

function corrVerifyRows(PDO $pdo, array $result, array $intent, int $actor, string $before): array
{
    corrOutcome($result, 'committed');
    $rows = corrRows($pdo, $result['operation_id']);
    $hash = cashbook_intent_hash(cashbook_normalize_intent($intent, $actor));
    corrRequire(count($rows) === ($intent['action'] === 'reverse_entry' ? 1 : 2), 'Unexpected correction row count');
    $until = $pdo->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    $utc = $rows[0]['recorded_at_utc'];
    $date = $intent['action'] === 'correct_opening' ? CORR_START : cashbook_business_date_from_instant(cashbook_read_utc_instant($utc));
    corrRequire($utc >= $before && $utc <= $until && $result['entry_id'] === $rows[0]['id'], 'Unexpected correction instant or ID');
    foreach ($rows as $index => $row) {
        corrRequire($row['request_hash'] === $hash && $row['recorded_by'] === $actor && $row['cashbook_id'] === 1
            && $row['recorded_by_username'] === ($actor === 1 ? 'Fixture Admin A' : 'Fixture Admin B')
            && $row['recorded_at_utc'] === $utc && $row['business_date'] === $date && $row['operation_part'] === $index + 1
            && $row['opening_root_key'] === null && array_intersect_key($row, $result['entries'][$index]) == $result['entries'][$index],
            'Correction persisted different values from its verified result');
    }
    return $rows;
}

function corrSend($stream, array $message): void
{
    $line = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    corrRequire(fwrite($stream, $line) === strlen($line), 'Could not send worker message');
    fflush($stream);
}

function corrReceive($stream): array
{
    $line = fgets($stream);
    corrRequire(is_string($line), 'Worker closed its output unexpectedly');
    return json_decode($line, true, 16, JSON_THROW_ON_ERROR);
}

function corrWorker(): void
{
    $job = corrReceive(STDIN);
    $account = $job['account'];
    corrRequire(preg_match('/\Acb_p13e2_runtime_[0-9a-f]{10}\z/', $account['user']) === 1, 'Worker requires its disposable runtime account');
    $pdo = corrConnect($account, instrument: true);
    corrSend(STDOUT, ['id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn()]);
    if ($job['pause']) {
        $pdo->beforeCommit = static function (): void {
            corrSend(STDOUT, ['at_commit' => true]);
            corrRequire(corrReceive(STDIN) === ['commit' => true], 'Worker commit gate closed');
        };
    }
    corrSend(STDOUT, corrService(static fn (): PDO => $pdo)->submit($job['intent'], $job['token'], $job['actor'],
        new CashbookPendingTokens($job['session'])));
}

final class CorrectionTestWorker
{
    private TestWorkerProcess $worker;
    public readonly int $id;

    public function __construct(array $job)
    {
        $this->worker = new TestWorkerProcess([PHP_BINARY, '-d', 'error_reporting=-1',
            '-d', 'display_errors=stderr', '-d', 'zend.exception_ignore_args=1', __FILE__, '--worker']);
        $this->worker->send($job);
        $this->id = $this->receive()['id'];
    }

    public function receive(bool $final = false): array
    {
        return $this->worker->receive($final);
    }

    public function release(): void
    {
        $this->worker->send(['commit' => true]);
    }
}

function corrWaitAtBookLock(PDO $runtime, int $id): void
{
    // A same-account session can see its own worker threads without global PROCESS privileges.
    $query = $runtime->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = ? AND DB = ?');
    $deadline = microtime(true) + 8;
    $observed = 0;
    do {
        $query->execute([$id, CORR_DB]);
        if ($query->fetchColumn() === 'SELECT * FROM cashbooks WHERE id = 1 FOR UPDATE') {
            ++$observed;
            if ($observed === 2) {
                return;
            }
        } else {
            $observed = 0;
        }
        $query->closeCursor();
        usleep(125_000);
    } while (microtime(true) < $deadline);
    throw new LogicException('Contender did not appear at the held Cashbook row lock');
}

function corrRace(PDO $observer, PDO $runtime, array $account, CashbookPostingService $service): void
{
    $target = corrExpense($service, '15.00', 'marketing')['entry_id'];
    $replacement = corrReplacement($target);
    $reversal = corrIntent('reverse_entry', $target);
    [$sessionA, $tokenA] = corrToken('replace_entry', 1);
    [$sessionB, $tokenB] = corrToken('reverse_entry', 2);
    $winner = new CorrectionTestWorker(['account' => $account, 'intent' => $replacement, 'token' => $tokenA,
        'actor' => 1, 'session' => $sessionA, 'pause' => true]);
    corrRequire($winner->receive() === ['at_commit' => true], 'First Admin did not reach its commit gate');
    try {
        $contender = new CorrectionTestWorker(['account' => $account, 'intent' => $reversal, 'token' => $tokenB,
            'actor' => 2, 'session' => $sessionB, 'pause' => false]);
        corrRequire($winner->id !== $contender->id, 'Workers shared a MariaDB connection');
        corrWaitAtBookLock($runtime, $contender->id);
        corrRequire(corrRows($observer, $tokenA) === [] && corrRows($observer, $tokenB) === [], 'A correction was visible before commit');
    } finally {
        $winner->release();
    }
    corrOutcome($winner->receive(final: true), 'committed');
    corrOutcome($contender->receive(final: true), 'rejected', 'target_already_reversed');
    $linked = $observer->prepare('SELECT COUNT(*) FROM cashbook_entries WHERE reverses_entry_id = ?');
    $linked->execute([$target]);
    corrRequire((int) $linked->fetchColumn() === 1 && count(corrRows($observer, $tokenA)) === 2 && corrRows($observer, $tokenB) === [],
        'Concurrent Admins left an unexpected reversal or operation part');
}

function corrRollback(PDO $observer, Closure $factory, CashbookPostingService $service): void
{
    $target = corrExpense($service, '9.00', 'other')['entry_id'];
    $intent = corrReplacement($target);
    [$session, $token] = corrToken('replace_entry', 2);
    $pending = new CashbookPendingTokens($session);
    $faulted = $factory(true);
    $faulted->faultSecondInsert = true;
    $visibleBeforeRollback = null;
    $faulted->beforeRollback = static function (PDO $pdo) use (&$visibleBeforeRollback, $observer, $token): void {
        $visibleBeforeRollback = [array_column(corrRows($pdo, $token), 'operation_part'), corrRows($observer, $token)];
    };
    $before = $observer->query('SELECT * FROM cashbook_entries ORDER BY id')->fetchAll();
    corrOutcome(corrService(static fn (): PDO => $faulted)->submit($intent, $token, 2, $pending), 'retryable', 'database_error');
    corrRequire($faulted->entryInserts === 2 && $faulted->nativeRollback && !$faulted->nativeCommit
        && $visibleBeforeRollback === [[1], []] && $observer->query('SELECT * FROM cashbook_entries ORDER BY id')->fetchAll() === $before,
        'Failed part 2 did not roll back the complete transaction');
    $retry = $service->submit($intent, $token, 2, $pending);
    corrOutcome($retry, 'committed');
    corrRequire(!$retry['replayed'] && count(corrRows($observer, $token)) === 2, 'Same-token retry did not commit both parts');
}

function corrCommitRecovery(PDO $observer, Closure $factory, CashbookPostingService $service): void
{
    $target = corrExpense($service, '11.00', 'utilities')['entry_id'];
    $intent = corrReplacement($target);
    [$session, $token] = corrToken('replace_entry', 2);
    $pending = new CashbookPendingTokens($session);
    $first = $factory(true);
    $first->loseCommitReply = true;
    $firstId = (int) $first->query('SELECT CONNECTION_ID()')->fetchColumn();
    $opens = 0;
    $freshId = null;
    $faulted = corrService(static function () use (&$opens, &$freshId, $first, $factory): PDO {
        ++$opens;
        if ($opens === 1) {
            return $first;
        }
        if ($opens === 2) {
            throw new RuntimeException('Test withheld the recovery connection.');
        }
        $fresh = $factory();
        $freshId = (int) $fresh->query('SELECT CONNECTION_ID()')->fetchColumn();
        return $fresh;
    });
    corrOutcome($faulted->submit($intent, $token, 2, $pending), 'unknown_pending', 'commit_unresolved');
    corrRequire($opens === 2 && $first->nativeCommit && !$first->nativeRollback && count(corrRows($observer, $token)) === 2
        && $pending->unresolvedHash($token, 2, 'replace_entry') === cashbook_intent_hash(cashbook_normalize_intent($intent, 2)),
        'Uncertain COMMIT did not retain the original operation');
    $session['cashbook_pending_operations'][$token]['expires_at'] = time() - 1;
    corrOutcome($service->resolve(['amount' => '7.26'] + $intent, $token, 2), 'rejected', 'operation_conflict');
    $result = $faulted->resolve($intent, $token, 2, $pending);
    corrOutcome($result, 'committed');
    corrRequire($result['replayed'] && $freshId !== null && $freshId !== $firstId && count(corrRows($observer, $token)) === 2
        && $pending->unresolvedHash($token, 2, 'replace_entry') === null, 'Recovery did not replay both original rows on a fresh session');
}

function corrSqlError(PDO $pdo, string $sql, string $state, int $code, ?string $message = null): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $error) {
        $info = $error->errorInfo;
        corrRequire(($info[0] ?? null) === $state && (int) ($info[1] ?? 0) === $code
            && ($message === null || str_contains((string) ($info[2] ?? ''), $message)),
            "Unexpected SQLSTATE/code under $state/$code check " . ($info[0] ?? '-') . '/' . ($info[1] ?? '-'));
        return;
    }
    throw new LogicException('MariaDB accepted a forbidden integrity probe');
}

function corrIntegrity(PDO $runtime, PDO $probe, int $root, int $original, int $reversal, int $replacement): void
{
    foreach (['cashbooks' => 1, 'cashbook_entries' => $root] as $table => $id) {
        foreach (["UPDATE `$table` SET id = id WHERE id = $id", "DELETE FROM `$table` WHERE id = $id"] as $sql) {
            foreach ([[$runtime, '42000', 1142, null], [$probe, '45000', 1644, 'Cashbook records are immutable']]
                as [$pdo, $state, $code, $message]) {
                $pdo->beginTransaction();
                try {
                    corrSqlError($pdo, $sql, $state, $code, $message);
                } finally {
                    $pdo->rollBack();
                }
            }
        }
    }
    $columns = ['cashbook_id', 'entry_type', 'expense_category', 'direction', 'amount', 'business_date', 'description', 'reference',
        'recorded_by', 'recorded_by_username', 'recorded_at_utc', 'reverses_entry_id', 'replaces_entry_id', 'operation_id',
        'operation_part', 'request_hash'];
    $copy = static function (int $id, array $changes) use ($columns): string {
        $values = $changes + ['operation_id' => "SHA2('fictional correction integrity probe', 256)"];
        $select = array_map(static fn (string $column): string => $values[$column] ?? "`$column`", $columns);
        return 'INSERT INTO cashbook_entries (`' . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $select)
            . " FROM cashbook_entries WHERE id = $id";
    };
    $before = $runtime->query('SELECT COUNT(*) FROM cashbook_entries')->fetchColumn();
    $runtime->beginTransaction();
    try {
        foreach ([[$root, [], 1062, 'uq_cashbook_entries_opening_root'],
            [$original, ['operation_id' => '`operation_id`'], 1062, 'uq_cashbook_entries_operation'],
            [$reversal, [], 1062, 'uq_cashbook_entries_reversal'], [$replacement, [], 1062, 'uq_cashbook_entries_replacement'],
            [$reversal, ['reverses_entry_id' => '4294967295'], 1452, 'fk_cashbook_entries_reversal'],
            [$replacement, ['replaces_entry_id' => '4294967295'], 1452, 'fk_cashbook_entries_replacement'],
            [$original, ['recorded_by' => '4294967295'], 1452, 'fk_cashbook_entries_admin'],
            [$original, ['cashbook_id' => '2'], 1452, 'fk_cashbook_entries_book'],
            [$replacement, ['operation_part' => '8'], 4025, 'ck_cashbook_entries_part']] as [$id, $changes, $code, $name]) {
            corrSqlError($runtime, $copy($id, $changes), '23000', $code, $name);
        }
        corrRequire($runtime->query('SELECT COUNT(*) FROM cashbook_entries')->fetchColumn() === $before, 'Integrity probes produced rows');
    } finally {
        $runtime->rollBack();
    }
}

function corrRun(string $password, Closure $test): void
{
    [$runtimeAccount, $probeAccount] = $test('Fresh scoped provisioning and reviewed migration check/apply/check',
        static fn (): array => corrProvision($password));
    $factory = static fn (bool $instrument = false): PDO => corrConnect($runtimeAccount, instrument: $instrument);
    $runtime = $factory();
    $observer = corrConnect($probeAccount);
    $service = corrService($factory);
    $sources = corrSources($observer);

    $setup = $test('Restricted runtime and one fictional zero opening', static function () use ($runtime, $service, $observer): array {
        corrRuntimeGrants($runtime);
        $session = cashbook_read_session($runtime);
        corrRequire($session['db_name'] === CORR_DB && $session['tx_isolation'] === 'REPEATABLE-READ'
            && cashbook_session_compatible($session), 'Restricted runtime session is incompatible');
        $setup = corrSubmit($service, ['action' => 'setup', 'name' => 'Fictional operating cash', 'amount' => '0.00',
            'description' => 'Reflected zero opening', 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'start_date' => CORR_START]);
        corrOutcome($setup, 'committed');
        [$opening] = corrRows($observer, $setup['operation_id']);
        corrRequire($opening['opening_root_key'] === 1 && $opening['direction'] === 'in' && $opening['amount'] === '0.00',
            'Setup did not create a unique zero opening');
        return $setup;
    });

    $test('Full operating expense reversal nets to zero and replays the preserved correction', static function () use ($observer, $service): void {
        $original = corrExpense($service, '25.00', 'delivery_transport');
        $originalRows = corrRows($observer, $original['operation_id']);
        [, $beforeTotals] = corrCash($observer);
        corrRequire($beforeTotals['net_operating_expenses_cents'] === 2500, 'Expense did not enter the expected net total');
        $intent = corrIntent('reverse_entry', $original['entry_id']);
        $before = $observer->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
        $result = corrSubmit($service, $intent, 2);
        [$row] = corrVerifyRows($observer, $result, $intent, 2, $before);
        corrRequire($row['reverses_entry_id'] === $original['entry_id'] && $row['replaces_entry_id'] === null
            && $row['entry_type'] === 'operating_expense' && $row['expense_category'] === 'delivery_transport'
            && $row['amount'] === '25.00' && $row['direction'] === 'in' && $row['reference'] === null
            && $row['description'] === $intent['correction_reason'] && corrRows($observer, $original['operation_id']) === $originalRows,
            'Full reversal or preserved original differs');
        [, $after] = corrCash($observer);
        corrRequire($after['net_operating_expenses_cents'] === 0 && $after['expense_category_net_cents']['delivery_transport'] === 0,
            'Full reversal did not zero the expense and its category');
        $replay = $service->resolve($intent, $result['operation_id'], 2);
        corrOutcome($replay, 'committed');
        corrRequire($replay['replayed'] && $replay['entries'] === $result['entries'], 'Reversal replay returned a different row');
    });

    [$manualOriginal, $manualReversal, $manualReplacement] = $test('Replacement changes amount and category, then replays after a later correction',
        static function () use ($observer, $service, $factory): array {
            $original = corrExpense($service, '12.50', 'rent');
            $originalRows = corrRows($observer, $original['operation_id']);
            $intent = corrReplacement($original['entry_id']);
            $before = $observer->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
            [$session, $token] = corrToken('replace_entry', 1);
            $pending = new CashbookPendingTokens($session);
            $result = $service->submit($intent, $token, 1, $pending);
            [$reversal, $replacement] = corrVerifyRows($observer, $result, $intent, 1, $before);
            corrRequire($reversal['reverses_entry_id'] === $original['entry_id'] && $replacement['replaces_entry_id'] === $original['entry_id']
                && $reversal['replaces_entry_id'] === null && $replacement['reverses_entry_id'] === null
                && $reversal['expense_category'] === 'rent' && $reversal['amount'] === '12.50' && $reversal['direction'] === 'in'
                && $reversal['description'] === $intent['correction_reason'] && $reversal['reference'] === null
                && $replacement['expense_category'] === 'supplies' && $replacement['amount'] === '7.25' && $replacement['direction'] === 'out'
                && $replacement['description'] === $intent['description'] && $replacement['reference'] === $intent['reference']
                && corrRows($observer, $original['operation_id']) === $originalRows, 'Replacement history differs');
            [, $totals] = corrCash($observer);
            corrRequire($totals['net_operating_expenses_cents'] === 725 && $totals['expense_category_net_cents']['rent'] === 0
                && $totals['expense_category_net_cents']['supplies'] === 725, 'Replacement bucket totals differ');
            corrOutcome(corrSubmit($service, corrIntent('reverse_entry', $replacement['id']), 2), 'committed');
            corrOutcome($service->resolve(['expense_category' => 'other'] + $intent, $token, 1), 'rejected', 'operation_conflict');
            $session['cashbook_pending_operations'][$token] = ['actor_id' => 1, 'action' => 'replace_entry', 'expires_at' => time() - 1];
            // Exercise the later date on a dedicated session. The database server clock is unchanged.
            $recorded = cashbook_read_utc_instant($reversal['recorded_at_utc']);
            $afterMidnight = corrService(static function () use ($factory, $recorded): PDO {
                $pdo = $factory();
                $tomorrow = $recorded->modify('+1 day');
                $pdo->exec('SET SESSION timestamp = ' . $tomorrow->getTimestamp());
                corrRequire($pdo->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn() === $tomorrow->format('Y-m-d H:i:s'),
                    'Could not advance the isolated replay session clock');
                return $pdo;
            });
            $replay = $afterMidnight->submit($intent, $token, 1, $pending);
            corrOutcome($replay, 'committed');
            corrRequire($replay['replayed'] && $replay['entries'] === $result['entries'], 'Expired next-day replay changed after later correction');
            return [$original['entry_id'], $reversal['id'], $replacement['id']];
        });

    $test('Opening chain restates from zero to positive, zero, and negative without changing period movement',
        static function () use ($observer, $service, $setup): void {
            $rootRows = corrRows($observer, $setup['operation_id']);
            $root = $target = $setup['entry_id'];
            [, $beforeMovements] = corrCash($observer);
            $history = [];
            foreach ([['42.50', 4250, 'out', 'in'], ['-0.00', 0, 'out', 'in'], ['-5.75', -575, 'out', 'out']]
                as [$amount, $net, $reversalDirection, $replacementDirection]) {
                $intent = corrIntent('correct_opening', $target, ['amount' => $amount, 'description' => 'Fictional counted opening']);
                $before = $observer->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
                $result = corrSubmit($service, $intent, 2);
                [$reversal, $replacement] = corrVerifyRows($observer, $result, $intent, 2, $before);
                corrRequire($reversal['direction'] === $reversalDirection && $replacement['direction'] === $replacementDirection
                    && $reversal['entry_type'] === 'opening_balance' && $replacement['entry_type'] === 'opening_balance'
                    && $reversal['reverses_entry_id'] === $target && $replacement['replaces_entry_id'] === $target
                    && $result['opening_restatement'] === ['root_entry_id' => $root, 'original_cents' => 0, 'restated_cents' => $net],
                    'Opening correction history differs');
                [$calculated, $movement] = corrCash($observer);
                corrRequire($calculated === $net && $movement === $beforeMovements
                    && cashbook_period_movement($movement) === cashbook_period_movement($beforeMovements), 'Opening correction changed movement or netted incorrectly');
                $history[] = [$intent, $result];
                $target = $replacement['id'];
            }
            foreach ($history as [$intent, $original]) {
                $replay = $service->resolve($intent, $original['operation_id'], 2);
                corrOutcome($replay, 'committed');
                corrRequire($replay['replayed'] && $replay['entries'] === $original['entries']
                    && $replay['opening_restatement'] === $original['opening_restatement'], 'Historical opening replay changed');
            }
            corrRequire(corrRows($observer, $setup['operation_id']) === $rootRows
                && (int) $observer->query('SELECT COUNT(*) FROM cashbook_entries WHERE opening_root_key = 1')->fetchColumn() === 1,
                'Opening root changed or was duplicated');
        });

    $test('Independent Admin sessions overlap at the locked book and only one correction commits',
        static fn () => corrRace($observer, $runtime, $runtimeAccount, $service));
    $test('Native part 2 CHECK failure rolls back the visible part 1 and permits a same-token retry',
        static fn () => corrRollback($observer, $factory, $service));
    $test('Native COMMIT with a withheld reply stays pending, then resolves both parts after token expiry',
        static fn () => corrCommitRecovery($observer, $factory, $service));
    $test('Unique indexes, correction FKs, part CHECK and four immutability triggers reject prohibited writes',
        static fn () => corrIntegrity($runtime, $observer, $setup['entry_id'], $manualOriginal, $manualReversal, $manualReplacement));

    $test('Fictional orders, items, COD, products, stock and user rows unchanged with exact final Cashbook totals',
        static function () use ($observer, $sources): void {
            corrRequire(corrSources($observer) === $sources, 'Correction changed a dependency fixture');
            $counts = $observer->query("SELECT COUNT(*) AS entry_count, SUM(entry_type = 'opening_balance') AS opening_rows,
                COUNT(opening_root_key) AS roots, COUNT(reverses_entry_id) AS reversals, COUNT(replaces_entry_id) AS replacements
                FROM cashbook_entries")->fetch();
            corrRequire(array_map('intval', $counts) === [
                'entry_count' => 22, 'opening_rows' => 7, 'roots' => 1, 'reversals' => 9, 'replacements' => 7,
            ] && (int) $observer->query('SELECT COUNT(*) FROM cashbooks')->fetchColumn() === 1, 'Unexpected persisted fixture entry counts');
            [$opening, $totals] = corrCash($observer);
            corrRequire($opening === -575 && $totals['net_operating_expenses_cents'] === 2175 && $totals['cod_received_cents'] === 2000,
                'Unexpected final opening or movement totals');
            fwrite(STDOUT, "Preserved 1 book, 22 entries (1 opening root, 9 reversals, 7 replacements), and unchanged dependency fixtures.\n");
        });
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $args = array_slice($argv, 1);
    $suiteCount = 10;
    $passed = 0;
    $suite = 'startup';
    $test = static function (string $name, Closure $check) use (&$suite, &$passed): mixed {
        $suite = $name;
        fwrite(STDOUT, "RUN $name\n");
        $result = $check();
        ++$passed;
        fwrite(STDOUT, "PASS $name\n");
        return $result;
    };
    try {
        if ($args === ['--worker']) {
            corrWorker();
            exit(0);
        }
        if ($args !== ['--fresh-local'] && $args !== ['--fresh-local', '--empty-root-password']) {
            fwrite(STDERR, "Usage: php tests/test-cashbook-corrections-live.php --fresh-local [--empty-root-password]\n"
                . "For a nonempty authorized provisioning password, supply CASHBOOK_LIVE_PROVISION_PASSWORD in the environment.\n");
            exit(2);
        }
        $password = count($args) === 2 ? '' : getenv('CASHBOOK_LIVE_PROVISION_PASSWORD');
        corrRequire(is_string($password), 'Supply the explicit provisioner credential or explicit empty-password option');
        corrRequire(PHP_INT_SIZE >= 8 && extension_loaded('pdo_mysql') && function_exists('proc_open'), 'Requires x64 PHP, PDO MySQL and proc_open');
        corrRun($password, $test);
        fwrite(STDOUT, "$passed passed, 0 failed, 0 skipped (live suites).\n");
    } catch (Throwable $error) {
        // Avoid printing credentials, SQL or traces from the server or worker transport.
        $detail = match (true) {
            $error instanceof LogicException => $error->getMessage(),
            $error instanceof PDOException => 'MariaDB SQLSTATE/code ' . ($error->errorInfo[0] ?? '-') . '/' . ($error->errorInfo[1] ?? '-'),
            default => 'Unexpected ' . $error::class,
        };
        fwrite(STDERR, "FAIL $suite. $detail\n");
        if ($args !== ['--worker']) {
            $failed = $suite === 'startup' ? 0 : 1;
            $skipped = $suiteCount - $passed - $failed;
            fwrite(STDERR, "$passed passed, $failed failed, $skipped skipped (live suites).\n");
        }
        exit(1);
    }
}
