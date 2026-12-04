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

const LIVE_HOST = '127.0.0.1';
const LIVE_PORT = 3306;
const LIVE_DB = 'furnishme_cashbook_test_p13e_live';
const LIVE_SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
const LIVE_START = '2026-11-01';
const LIVE_BOUNDARY = '2026-10-31 17:30:00';
const LIVE_SETUP = [
    'action' => 'setup', 'name' => 'Fictional Operating Cash', 'currency' => 'USD',
    'business_timezone' => 'Asia/Yangon', 'start_date' => LIVE_START, 'amount' => '0.00',
    'description' => 'Fictional opening assertion', 'reference' => 'FIX/OPEN',
];
const LIVE_APPROVAL = [
    'approved' => true, 'reviewed_restricted_profile' => true,
    'approved_start_date' => LIVE_START, 'approved_opening_amount' => '0.00',
];

function liveRequire(bool $condition, string $detail = 'Unexpected result'): void
{
    if (!$condition) {
        throw new LogicException($detail);
    }
}

function liveOutcome(array $result, string $status, ?string $reason = null): void
{
    $actualStatus = $result['status'] ?? 'missing';
    $actualReason = $result['reason'] ?? null;
    liveRequire($actualStatus === $status && $actualReason === $reason,
        "Expected $status/$reason, got $actualStatus/$actualReason");
}

/** These hooks leave transaction control and statements on real, nonpersistent PDO connections. */
final class LiveCashbookPdo extends PDO
{
    public ?Closure $beforeCommit = null;
    public ?Closure $observeRollback = null;
    public bool $loseCommitReply = false;
    public bool $faultOpeningInsert = false;
    public bool $nativeCommit = false;
    public bool $nativeRollback = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->faultOpeningInsert && str_starts_with($query, 'INSERT INTO cashbook_entries')) {
            // MariaDB rejects invalid operation part 8 after the service inserts the header.
            $query = str_replace(':operation_part', '(:operation_part + 7)', $query);
        }
        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        if ($this->beforeCommit !== null) {
            ($this->beforeCommit)();
        }
        $this->nativeCommit = parent::commit();
        if ($this->loseCommitReply && $this->nativeCommit) {
            throw new PDOException('Test withheld the successful COMMIT acknowledgment.');
        }
        return $this->nativeCommit;
    }

    public function rollBack(): bool
    {
        try {
            if ($this->observeRollback !== null) {
                ($this->observeRollback)($this);
            }
        } finally {
            $this->nativeRollback = parent::rollBack();
        }
        return $this->nativeRollback;
    }
}

function liveConnect(string $user, string $password, bool $selectFixture = true, bool $instrument = false): PDO
{
    $dsn = 'mysql:host=' . LIVE_HOST . ';port=' . LIVE_PORT . ';charset=utf8mb4';
    if ($selectFixture) {
        $dsn .= ';dbname=' . LIVE_DB;
    }
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        (defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false];
    $pdo = $instrument ? new LiveCashbookPdo($dsn, $user, $password, $options) : new PDO($dsn, $user, $password, $options);
    liveRequire($pdo->query('SELECT DATABASE()')->fetchColumn() === ($selectFixture ? LIVE_DB : null), 'Wrong selected schema');
    if ($selectFixture) {
        $pdo->exec("SET SESSION sql_mode = '" . LIVE_SQL_MODE . "', SESSION time_zone = '+00:00',
            SESSION tx_isolation = 'REPEATABLE-READ'");
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
    }
    return $pdo;
}

function liveCounts(PDO $pdo): array
{
    return [(int) $pdo->query('SELECT COUNT(*) FROM cashbooks')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM cashbook_entries')->fetchColumn()];
}

function liveRows(PDO $pdo, string $id): array
{
    $statement = $pdo->prepare('SELECT * FROM cashbook_entries WHERE operation_id = ? ORDER BY operation_part');
    $statement->execute([$id]);
    return $statement->fetchAll();
}

function liveSessionToken(int $actor, string $action): array
{
    $session = [];
    $token = (new CashbookPendingTokens($session))->issue($actor, $action);
    return [$session, $token];
}

function liveSubmit(CashbookPostingService $service, array $intent, int $actor = 1): array
{
    [$session, $token] = liveSessionToken($actor, $intent['action']);
    return $service->submit($intent, $token, $actor, new CashbookPendingTokens($session));
}

function livePost(string $type = 'owner_contribution', string $amount = '12.34', array $fields = []): array
{
    return $fields + ['action' => 'post_entry', 'entry_type' => $type, 'amount' => $amount,
        'business_date' => LIVE_START, 'description' => 'Fictional manual entry', 'reference' => ' FIX/MANUAL '];
}

function liveError(PDO $pdo, string $sql, string $state, int $code, ?string $message = null): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $exception) {
        $error = $exception->errorInfo;
        liveRequire(($error[0] ?? null) === $state && (int) ($error[1] ?? 0) === $code,
            'Unexpected MariaDB error state/code ' . ($error[0] ?? '-') . '/' . ($error[1] ?? '-'));
        liveRequire($message === null || str_contains((string) ($error[2] ?? ''), $message), 'Wrong MariaDB constraint');
        return;
    }
    throw new LogicException('MariaDB unexpectedly accepted the statement');
}

function liveFixtures(PDO $owner): void
{
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    liveRequire(is_string($schema), 'Could not read the fixture table definitions');
    // Reuse only the dependency DDL and the tables required for the stock invariance check.
    foreach (['users', 'categories', 'products', 'orders', 'order_payments', 'stock_movements'] as $table) {
        liveRequire(preg_match('/^CREATE TABLE `' . $table . '` \([\s\S]*?;/m', $schema, $definition) === 1,
            "Missing fixture table definition $table");
        $owner->exec($definition[0]);
    }
    $owner->exec("INSERT INTO users (id, username, email, password_hash, role, is_active) VALUES
        (1, 'Fixture Admin A', 'admin-a@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (2, 'Fixture Admin B', 'admin-b@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (3, 'Fixture Inactive', 'inactive@example.invalid', 'fixture-login-disabled', 'admin', 0),
        (4, 'Fixture Demotion', 'demotion@example.invalid', 'fixture-login-disabled', 'admin', 1),
        (5, 'Fixture Buyer', 'buyer@example.invalid', 'fixture-login-disabled', 'customer', 1)");
    $owner->exec("INSERT INTO categories (id, name, slug) VALUES (1, 'Fixture Desk', 'fixture-desk')");
    $owner->exec("INSERT INTO products (id, category_id, sku, name, slug, price, stock_quantity)
        VALUES (1, 1, 'FIX-DESK', 'Fixture Product', 'fixture-product', 10.00, 7)");
    stock_fixture_insert_manual_movement($owner, ['product_id' => 1, 'actor_user_id' => 1, 'product_name' => 'Fixture Product',
        'sku' => 'FIX-DESK', 'actor_username' => 'Fixture Admin A', 'delta' => 2, 'quantity_before' => 5, 'quantity_after' => 7,
        'reason' => 'Fictional stock fixture', 'operation_id' => hash('sha256', 'fictional stock operation'),
        'request_hash' => hash('sha256', 'fictional stock intent')]);
    $owner->exec("INSERT INTO orders (id, order_reference, user_id, recipient_name, phone_number, delivery_address,
        order_total, checkout_token) VALUES
        (1, 'FIX-ORDER-1', 5, 'Fixture Recipient', '000', 'Fictional address', 4.50, SHA2('fictional order 1', 256)),
        (2, 'FIX-ORDER-2', 5, 'Fixture Recipient', '000', 'Fictional address', 10.00, SHA2('fictional order 2', 256))");
    $owner->exec("INSERT INTO order_payments (order_id, receipt_reference, amount, recorded_by, paid_at) VALUES
        (1, 'FIX-COD-1', 4.50, 1, '2026-10-31 17:29:59'), (2, 'FIX-COD-2', 10.00, 1, '" . LIVE_BOUNDARY . "')");
}

function liveSources(PDO $pdo): array
{
    $rows = [];
    foreach (['products', 'stock_movements', 'orders', 'order_payments'] as $table) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll();
    }
    return $rows;
}

function liveMigration(string $user, string $password): void
{
    $context = [
        'CASHBOOK_MIGRATION_PASSWORD' => $password, 'CASHBOOK_TRIGGER_DEFINER' => "$user@127.0.0.1",
        'CASHBOOK_TRIGGER_SQL_MODE' => LIVE_SQL_MODE, 'CASHBOOK_TRIGGER_CLIENT_CHARSET' => 'utf8mb4',
        'CASHBOOK_TRIGGER_CONNECTION_COLLATION' => 'utf8mb4_general_ci',
        'CASHBOOK_TRIGGER_DATABASE_COLLATION' => 'utf8mb4_general_ci',
    ];
    $target = ['--host', LIVE_HOST, '--port', (string) LIVE_PORT, '--database', LIVE_DB, '--user', $user];
    $ack = 'APPLY-CASHBOOK-DDL:' . LIVE_HOST . ':' . LIVE_PORT . ':' . LIVE_DB;
    foreach ($context as $key => $value) {
        $previous[$key] = getenv($key);
        putenv("$key=$value");
    }
    try {
        liveRequire(cashbook_migration_main(['check', ...$target]) === 0, 'Pre-apply migration check failed');
        liveRequire(cashbook_migration_main(['apply', ...$target, '--ack', $ack]) === 0, 'Migration apply failed');
        liveRequire(cashbook_migration_main(['check', ...$target]) === 0, 'Post-apply migration check failed');
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
    }
}

function liveEntry(PDO $pdo, array $intent, int $actor, array $result, string $amount, string $direction,
    string $earliestUtc, string $latestUtc): array
{
    $id = $result['operation_id'];
    liveRequire(cashbook_operation_id_valid($id) && isset($result['entry_id']), 'Invalid result identity');
    $rows = liveRows($pdo, $id);
    liveRequire(count($rows) === 1, 'Expected exactly one persisted operation row');
    $row = $rows[0];
    $isOpening = $intent['action'] === 'setup';
    $expected = [
        'id' => $result['entry_id'], 'cashbook_id' => 1, 'entry_type' => $isOpening ? 'opening_balance' : $intent['entry_type'],
        'expense_category' => $intent['expense_category'] ?? null, 'direction' => $direction, 'amount' => $amount,
        'business_date' => $isOpening ? LIVE_START : $intent['business_date'], 'description' => trim($intent['description']),
        'reference' => trim($intent['reference'] ?? '') ?: null, 'recorded_by' => $actor,
        'recorded_by_username' => [1 => 'Fixture Admin A', 2 => 'Fixture Admin B'][$actor],
        'reverses_entry_id' => null, 'replaces_entry_id' => null, 'operation_part' => 1,
        'operation_id' => $id, 'request_hash' => cashbook_intent_hash(cashbook_normalize_intent($intent, $actor)),
        'opening_root_key' => $isOpening ? 1 : null,
    ];
    foreach ($expected as $field => $value) {
        liveRequire($row[$field] === $value, "Persisted $field differs from the expected value");
    }
    $recorded = cashbook_read_utc_instant($row['recorded_at_utc']);
    liveRequire($recorded >= cashbook_read_utc_instant($earliestUtc)
        && $recorded <= cashbook_read_utc_instant($latestUtc), 'Recorded time falls outside the MariaDB UTC interval');
    return $row;
}

function liveSend($stream, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR) . "\n";
    liveRequire(fwrite($stream, $json) === strlen($json), 'Could not send worker data');
    fflush($stream);
}

function liveReceive($stream): array
{
    $line = fgets($stream);
    liveRequire(is_string($line), 'Worker stream ended before its message');
    return json_decode($line, true, 16, JSON_THROW_ON_ERROR);
}

function liveWorker(): void
{
    $job = liveReceive(STDIN);
    $pdo = liveConnect($job['user'], $job['password'], instrument: true);
    $connectionId = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    liveSend(STDOUT, ['connection_id' => $connectionId]);
    if ($job['pause_commit']) {
        $pdo->beforeCommit = static function (): void {
            liveSend(STDOUT, ['ready_to_commit' => true]);
            liveRequire(liveReceive(STDIN) === ['commit' => true], 'Worker commit gate closed');
        };
    }
    $opened = false;
    $factory = static function () use (&$opened, $pdo, $job): PDO {
        if (!$opened) {
            $opened = true;
            return $pdo;
        }
        return liveConnect($job['user'], $job['password']);
    };
    $service = new CashbookPostingService($factory, ['CASHBOOK_ENABLED' => true, 'DB_NAME' => LIVE_DB], LIVE_APPROVAL);
    $result = $service->submit($job['intent'], $job['token'], $job['actor'], new CashbookPendingTokens($job['session']));
    liveSend(STDOUT, $result);
}

final class LiveCashbookWorker
{
    private TestWorkerProcess $worker;
    public readonly int $connectionId;

    public function __construct(array $job)
    {
        $this->worker = new TestWorkerProcess([PHP_BINARY, '-d', 'error_reporting=-1',
            '-d', 'display_errors=stderr', '-d', 'zend.exception_ignore_args=1', __FILE__, '--worker']);
        $this->worker->send($job);
        $this->connectionId = $this->receive()['connection_id'];
    }

    public function receive(bool $final = false): array
    {
        return $this->worker->receive($final);
    }

    public function commit(): void
    {
        $this->worker->send(['commit' => true]);
    }
}

function liveWaits(PDO $monitor, array $workers, int $blocker): void
{
    $expected = array_map(static fn (LiveCashbookWorker $worker): int => $worker->connectionId, $workers);
    sort($expected);
    $ids = implode(',', $expected);
    $statement = $monitor->prepare("SELECT DISTINCT waiting.trx_mysql_thread_id AS connection_id
        FROM information_schema.INNODB_LOCK_WAITS AS locks
        JOIN information_schema.INNODB_TRX AS waiting ON waiting.trx_id = locks.requesting_trx_id
        JOIN information_schema.INNODB_TRX AS blocking ON blocking.trx_id = locks.blocking_trx_id
        WHERE waiting.trx_mysql_thread_id IN ($ids) AND blocking.trx_mysql_thread_id = ? ORDER BY connection_id");
    $deadline = microtime(true) + 8;
    do {
        $statement->execute([$blocker]);
        if (array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)) === $expected) {
            return;
        }
        usleep(125_000);
    } while (microtime(true) < $deadline);
    throw new LogicException('MariaDB did not show all workers waiting on the intended connection');
}

function liveRuntimeGrants(PDO $runtime): void
{
    $grants = $runtime->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    $actual = [];
    foreach ($grants as $grant) {
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ') && !str_contains($grant, 'WITH GRANT OPTION')) {
            continue;
        }
        liveRequire(preg_match('/\AGRANT ([A-Z, ]+) ON `' . LIVE_DB . '`\.`([a-z_]+)` TO [^\r\n]+\z/', $grant, $parts) === 1
            && !str_contains($grant, 'WITH GRANT OPTION'), 'Unexpected non-fixture, admin, or role grant');
        $actual[$parts[2]] = $parts[1];
    }
    ksort($actual);
    liveRequire($actual === ['cashbook_entries' => 'SELECT, INSERT', 'cashbooks' => 'SELECT, INSERT',
        'order_payments' => 'SELECT', 'orders' => 'SELECT', 'users' => 'SELECT'], 'Runtime grant profile differs');
}

function liveSetupRollback(Closure $runtime, PDO $observer, callable $service): void
{
    $pdo = $runtime(true);
    $pdo->faultOpeningInsert = true;
    $during = [];
    $pdo->observeRollback = static function (PDO $transaction) use (&$during, $observer): void {
        // Read MariaDB diagnostics before issuing any other statement on this connection.
        $error = $transaction->query("SHOW ERRORS LIMIT 1")->fetch();
        $during = [(int) ($error['Code'] ?? 0), str_contains($error['Message'] ?? '', 'ck_cashbook_entries_part'),
            liveCounts($transaction), liveCounts($observer)];
    };
    $operation = liveSubmit($service(factory: static fn (): PDO => $pdo), LIVE_SETUP);
    liveOutcome($operation, 'retryable', 'database_error');
    liveRequire($during === [4025, true, [1, 0], [0, 0]], 'Missing evidence of a real CHECK failure after header INSERT');
    liveRequire($pdo->nativeRollback && !$pdo->nativeCommit && liveCounts($observer) === [0, 0], 'Setup leaked a partial record');
}

function liveSetupRace(PDO $owner, array $account, callable $service): void
{
    $before = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    $jobs = [];
    $owner->beginTransaction();
    try {
        $owner->query('SELECT id FROM users WHERE id IN (1, 2) FOR UPDATE')->closeCursor();
        foreach ([1, 2] as $actor) {
            [$session, $token] = liveSessionToken($actor, 'setup');
            $jobs[$actor] = compact('actor', 'session', 'token') + ['intent' => LIVE_SETUP, 'pause_commit' => false] + $account;
            $workers[$actor] = new LiveCashbookWorker($jobs[$actor]);
        }
        liveWaits($owner, $workers, (int) $owner->query('SELECT CONNECTION_ID()')->fetchColumn());
        $owner->commit();
    } finally {
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
    }
    $winner = null;
    $loser = null;
    foreach ($workers as $actor => $worker) {
        $result = $worker->receive(final: true);
        if (($result['status'] ?? '') === 'committed') {
            liveRequire($winner === null && $result['replayed'] === false, 'More than one setup committed or unexpected replay');
            $winner = $actor;
            $opening = $result;
            continue;
        }
        liveRequire($loser === null && in_array([$result['status'], $result['reason']],
            [['retryable', 'deadlock'], ['retryable', 'lock_timeout'], ['rejected', 'already_initialized']], true),
            'Unexpected outcome for competing setup');
        $loser = $actor;
        fwrite(STDOUT, "Observed setup contender {$result['status']}/{$result['reason']}.\n");
    }
    liveRequire($winner !== null && $loser !== null && liveCounts($owner) === [1, 1], 'Expected one winning opening root');
    $after = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    $entry = liveEntry($owner, LIVE_SETUP, $winner, $opening, '0.00', 'in', $before, $after);
    $header = $owner->query('SELECT * FROM cashbooks')->fetch();
    liveRequire($header === ['id' => 1, 'name' => LIVE_SETUP['name'], 'currency' => 'USD',
        'business_timezone' => 'Asia/Yangon', 'start_date' => LIVE_START, 'start_at_utc' => LIVE_BOUNDARY,
        'created_by' => $winner, 'created_by_username' => $entry['recorded_by_username'],
        'created_at_utc' => $entry['recorded_at_utc']], 'Persisted header fields or Yangon boundary differ');
    liveRequire($opening['header'] === $header, 'Setup result differs from the persisted header');
    $replay = $service()->submit(LIVE_SETUP, $jobs[$winner]['token'], $winner);
    liveOutcome($replay, 'committed');
    liveRequire($replay['replayed'] && $replay['header'] === $header && $replay['entry'] === $opening['entry'], 'Setup replay differs');
    liveOutcome($service()->submit(LIVE_SETUP, $jobs[$loser]['token'], $loser,
        new CashbookPendingTokens($jobs[$loser]['session'])), 'rejected', 'already_initialized');
    liveOutcome($service()->submit(array_replace(LIVE_SETUP, ['name' => 'Different setup']),
        $jobs[$winner]['token'], $winner), 'rejected', 'operation_conflict');
    liveOutcome(liveSubmit($service(), array_replace(LIVE_SETUP, ['name' => 'Another setup'])), 'rejected', 'already_initialized');
    liveRequire(liveCounts($owner) === [1, 1], 'A setup replay or conflict added a row');
}

function liveManualPostings(PDO $owner, CashbookPostingService $service): void
{
    $cases = [];
    foreach (['delivery_transport', 'rent', 'utilities', 'supplies', 'marketing', 'other'] as $index => $category) {
        $amount = '10.0' . ($index + 1);
        $cases[] = [livePost('operating_expense', $amount, ['expense_category' => $category]), 1, $amount, 'out'];
    }
    $cases[] = [livePost('inventory_purchase', '00025.5'), 2, '25.50', 'out'];
    $cases[] = [livePost('owner_contribution', '9999999999.99'), 1, '9999999999.99', 'in'];
    $cases[] = [livePost('owner_withdrawal', '0.01', ['reference' => '   ']), 2, '0.01', 'out'];
    foreach ($cases as [$intent, $actor, $amount, $direction]) {
        $before = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
        $result = liveSubmit($service, $intent, $actor);
        liveOutcome($result, 'committed');
        liveRequire($result['replayed'] === false, 'New manual entry was reported as a replay');
        $after = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
        liveEntry($owner, $intent, $actor, $result, $amount, $direction, $before, $after);
    }
    liveRequire(liveCounts($owner) === [1, 10], 'Wrong count after manual posting matrix');
}

function liveRejections(PDO $owner, CashbookPostingService $service): void
{
    $counts = liveCounts($owner);
    foreach (['0', '-1.00', '1.001', '10000000000.00', '1e2'] as $amount) {
        liveOutcome(liveSubmit($service, livePost(amount: $amount)), 'rejected', 'invalid_intent');
    }
    foreach (['2026-02-30', '2026-00-01'] as $date) {
        liveOutcome(liveSubmit($service, livePost(fields: ['business_date' => $date])), 'rejected', 'invalid_intent');
    }
    foreach (['2026-10-31', '9999-01-01'] as $date) {
        liveOutcome(liveSubmit($service, livePost(fields: ['business_date' => $date])), 'rejected', 'business_date_out_of_range');
    }
    foreach ([livePost('operating_expense'), livePost('operating_expense', fields: ['expense_category' => 'unknown']),
        livePost(fields: ['expense_category' => 'rent'])] as $intent) {
        liveOutcome(liveSubmit($service, $intent), 'rejected', 'invalid_intent');
    }
    liveOutcome(liveSubmit($service, livePost(), 3), 'rejected', 'admin_required');
    [$session, $token] = liveSessionToken(4, 'post_entry');
    $owner->exec("UPDATE users SET role = 'customer' WHERE id = 4");
    liveOutcome($service->submit(livePost(), $token, 4, new CashbookPendingTokens($session)), 'rejected', 'admin_required');
    [$session, $token] = liveSessionToken(1, 'post_entry');
    $session['cashbook_pending_operations'][$token]['expires_at'] = time() - 1;
    liveOutcome($service->submit(livePost(), $token, 1, new CashbookPendingTokens($session)), 'rejected', 'pending_token_required');
    liveRequire(liveRows($owner, $token) === [] && liveCounts($owner) === $counts, 'A rejected request left records');
}

function livePostingRace(PDO $owner, array $account, CashbookPostingService $service): void
{
    $before = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    $intent = livePost(fields: ['description' => 'Fictional concurrent posting']);
    [$session, $token] = liveSessionToken(1, 'post_entry');
    [$distinctSession, $distinctToken] = liveSessionToken(1, 'post_entry');
    $job = compact('intent', 'session', 'token') + ['actor' => 1] + $account;
    $first = new LiveCashbookWorker(['pause_commit' => true] + $job);
    liveRequire($first->receive() === ['ready_to_commit' => true], 'First poster did not reach COMMIT');
    try {
        $same = new LiveCashbookWorker(['pause_commit' => false] + $job);
        $conflict = new LiveCashbookWorker(['pause_commit' => false, 'intent' => array_replace($intent, ['amount' => '12.35'])] + $job);
        $distinct = new LiveCashbookWorker(['pause_commit' => false, 'session' => $distinctSession, 'token' => $distinctToken] + $job);
        liveWaits($owner, [$same, $conflict, $distinct], $first->connectionId);
        liveRequire(liveRows($owner, $token) === [] && liveRows($owner, $distinctToken) === [], 'Uncommitted entry was externally visible');
    } finally {
        $first->commit();
    }
    $original = $first->receive(final: true);
    $replay = $same->receive(final: true);
    $other = $distinct->receive(final: true);
    liveOutcome($original, 'committed');
    liveOutcome($replay, 'committed');
    liveOutcome($conflict->receive(final: true), 'rejected', 'operation_conflict');
    liveOutcome($other, 'committed');
    liveRequire(!$original['replayed'] && $replay['replayed'] && $replay['entry'] === $original['entry']
        && !$other['replayed'] && $original['entry_id'] !== $other['entry_id'], 'Concurrent operation identity mismatch');
    $after = $owner->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
    liveEntry($owner, $intent, 1, $original, '12.34', 'in', $before, $after);
    liveEntry($owner, $intent, 1, $other, '12.34', 'in', $before, $after);
    $session['cashbook_pending_operations'][$token]['expires_at'] = time() - 1;
    $expired = $service->submit($intent, $token, 1, new CashbookPendingTokens($session));
    foreach ([$expired, $service->resolve($intent, $token, 1)] as $resolved) {
        liveOutcome($resolved, 'committed');
        liveRequire($resolved['replayed'] && $resolved['entry'] === $original['entry'], 'Expired or replacement-session replay differs');
    }
    liveOutcome($service->submit($intent, $token, 2), 'rejected', 'operation_conflict');
    liveRequire(liveCounts($owner) === [1, 12], 'Concurrency or replay added an unexpected operation');
}

function liveLockTimeout(PDO $owner, Closure $runtime, callable $service): void
{
    $intent = livePost(fields: ['description' => 'Fictional lock retry']);
    [$session, $token] = liveSessionToken(1, 'post_entry');
    $pending = new CashbookPendingTokens($session);
    $contender = $runtime(true);
    $contender->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $owner->beginTransaction();
    try {
        $owner->query('SELECT id FROM cashbooks WHERE id = 1 FOR UPDATE')->closeCursor();
        $result = $service(factory: static fn (): PDO => $contender)->submit($intent, $token, 1, $pending);
        liveOutcome($result, 'retryable', 'lock_timeout');
        liveRequire($contender->nativeRollback && !$contender->nativeCommit && liveRows($owner, $token) === [],
            'Lock timeout must roll back the attempted operation');
    } finally {
        $owner->rollBack();
    }
    $retry = $service()->submit($intent, $token, 1, $pending);
    liveOutcome($retry, 'committed');
    liveRequire(!$retry['replayed'] && count(liveRows($owner, $token)) === 1, 'Same-token lock retry did not commit exactly once');
}

function liveCommitRecovery(PDO $owner, Closure $runtime, callable $service, bool $delayLookup): void
{
    $intent = livePost(fields: ['description' => $delayLookup ? 'Fictional deferred recovery' : 'Fictional immediate recovery']);
    [$session, $token] = liveSessionToken(1, 'post_entry');
    $pending = new CashbookPendingTokens($session);
    $original = $runtime(true);
    $original->loseCommitReply = true;
    $originalId = $original->query('SELECT CONNECTION_ID()')->fetchColumn();
    $attempt = 0;
    $freshId = null;
    $factory = static function () use ($original, $runtime, $delayLookup, &$attempt, &$freshId): PDO {
        ++$attempt;
        if ($attempt === 1) {
            return $original;
        }
        if ($attempt === 2 && $delayLookup) {
            throw new RuntimeException('Test withheld the automatic recovery connection.');
        }
        $fresh = $runtime();
        $freshId = $fresh->query('SELECT CONNECTION_ID()')->fetchColumn();
        return $fresh;
    };
    $faulted = $service(factory: $factory);
    $result = $faulted->submit($intent, $token, 1, $pending);
    liveRequire($original->nativeCommit && !$original->nativeRollback && $attempt === 2, 'Native COMMIT or automatic recovery was not exercised');
    if ($delayLookup) {
        liveOutcome($result, 'unknown_pending', 'commit_unresolved');
        $session['cashbook_pending_operations'][$token]['expires_at'] = time() - 1;
        liveRequire($pending->unresolvedHash($token, 1, 'post_entry') === cashbook_intent_hash(cashbook_normalize_intent($intent, 1)),
            'Unknown COMMIT did not retain its original intent');
        liveOutcome($faulted->resolve(array_replace($intent, ['amount' => '12.35']), $token, 1), 'rejected', 'operation_conflict');
        $result = $faulted->resolve($intent, $token, 1, $pending);
    }
    liveOutcome($result, 'committed');
    liveRequire($result['replayed'] && $freshId !== null && $freshId !== $originalId
        && !isset($session['cashbook_pending_operations'][$token]) && count(liveRows($owner, $token)) === 1,
        'COMMIT recovery did not return the original row on a fresh session');
}

function liveIntegrity(PDO $runtime, PDO $probe, PDO $owner): void
{
    $counts = liveCounts($owner);
    foreach (['cashbooks', 'cashbook_entries'] as $table) {
        $firstId = (int) $owner->query("SELECT MIN(id) FROM `$table`")->fetchColumn();
        liveRequire($firstId > 0, 'Missing row for immutable-trigger probe');
        foreach (["UPDATE `$table` SET id = id", "DELETE FROM `$table`"] as $statement) {
            // The deliberately exempt probe principal is isolated to these fixture tables.
            foreach ([[$runtime, '42000', 1142, null], [$probe, '45000', 1644, 'Cashbook records are immutable']]
                as [$pdo, $state, $code, $message]) {
                $pdo->beginTransaction();
                try {
                    liveError($pdo, "$statement WHERE id = $firstId", $state, $code, $message);
                } finally {
                    $pdo->rollBack();
                }
            }
        }
    }

    // Copy a real committed row while varying only the field under test. All probes run inside an explicit rollback.
    $columns = ['cashbook_id', 'entry_type', 'expense_category', 'direction', 'amount', 'business_date', 'description', 'reference',
        'recorded_by', 'recorded_by_username', 'recorded_at_utc', 'reverses_entry_id', 'replaces_entry_id', 'operation_id',
        'operation_part', 'request_hash'];
    $copyEntry = static function (array $overrides, bool $opening = false) use ($columns): string {
        $source = $opening ? 'opening_root_key = 1' : "entry_type = 'owner_contribution'";
        $values = $overrides + ['operation_id' => "SHA2('fictional integrity probe', 256)"];
        $selection = array_map(static fn (string $column): string => $values[$column] ?? "`$column`", $columns);
        return 'INSERT INTO cashbook_entries (`' . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $selection)
            . " FROM cashbook_entries WHERE $source ORDER BY id LIMIT 1";
    };
    $checks = [
        [['amount' => '0.00'], '23000', 4025, 'ck_cashbook_entries_amount'],
        [['expense_category' => "'rent'"], '23000', 4025, 'ck_cashbook_entries_expense_category'],
        [['direction' => "'out'"], '23000', 4025, 'ck_cashbook_entries_direction'],
        [['operation_part' => '8'], '23000', 4025, 'ck_cashbook_entries_part'],
        [['operation_id' => "REPEAT('A', 64)"], '23000', 4025, 'ck_cashbook_entries_operation'],
        [['request_hash' => "REPEAT('g', 64)"], '23000', 4025, 'ck_cashbook_entries_hash'],
        [['recorded_by' => '999'], '23000', 1452, 'fk_cashbook_entries_admin'],
        [['cashbook_id' => '2'], '23000', 1452, 'fk_cashbook_entries_book'],
        [['reverses_entry_id' => '999', 'direction' => "'out'"], '23000', 1452, 'fk_cashbook_entries_reversal'],
        [['operation_part' => '2', 'replaces_entry_id' => '999'], '23000', 1452, 'fk_cashbook_entries_replacement'],
        [['operation_id' => '`operation_id`'], '23000', 1062, 'uq_cashbook_entries_operation'],
        [['business_date' => "'0000-00-00'"], '22007', 1292, null],
        [['amount' => '10000000000.00'], '22003', 1264, null],
    ];
    $runtime->beginTransaction();
    try {
        foreach ($checks as [$changes, $state, $code, $message]) {
            liveError($runtime, $copyEntry($changes), $state, $code, $message);
        }
        liveError($runtime, $copyEntry([], opening: true), '23000', 1062, 'uq_cashbook_entries_opening_root');
        liveError($runtime, 'INSERT INTO cashbooks (id, business_timezone, start_date, start_at_utc, created_by,
            created_by_username, created_at_utc) SELECT 2, business_timezone, start_date, start_at_utc, created_by,
            created_by_username, created_at_utc FROM cashbooks WHERE id = 1', '23000', 4025, 'ck_cashbooks_singleton');
        liveRequire(liveCounts($runtime) === $counts, 'A rejected SQL probe changed visible row counts');
    } finally {
        $runtime->rollBack();
    }
    liveRequire(liveCounts($owner) === $counts, 'Integrity probes changed persisted row counts');
}

function liveRun(string $password): void
{
    $passed = 0;
    $test = static function (string $name, Closure $check) use (&$passed): void {
        fwrite(STDOUT, "RUN $name\n");
        $check();
        ++$passed;
        fwrite(STDOUT, "PASS $name\n");
    };

    liveRequire(PHP_INT_SIZE >= 8 && extension_loaded('pdo_mysql') && function_exists('proc_open'),
        'Requires 64-bit PHP, PDO MySQL and proc_open');
    $server = liveConnect('root', $password, selectFixture: false);
    $identity = $server->query('SELECT VERSION() AS version, @@port AS port, CURRENT_USER() AS account')->fetch();
    liveRequire(preg_match('/\A(?:5\.5\.5-)?10\.4\.32-MariaDB\b/', $identity['version']) === 1
        && (int) $identity['port'] === LIVE_PORT && str_starts_with($identity['account'], 'root@'),
        'Expected the local MariaDB 10.4.32 provisioning session');
    $name = LIVE_DB;
    $checkName = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE LOWER(SCHEMA_NAME) = ?');
    $checkName->execute([$name]);
    liveRequire((int) $checkName->fetchColumn() === 0, 'Disposable schema already exists. No changes made.');
    // CREATE without IF NOT EXISTS also refuses to reuse a schema created during preflight.
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    fwrite(STDOUT, 'Created ' . LIVE_HOST . ':' . LIVE_PORT . "/$name on {$identity['version']}, PHP " . PHP_VERSION . " x64.\n");

    $owner = liveConnect('root', $password);
    $suffix = bin2hex(random_bytes(5));
    foreach (['migration', 'runtime', 'probe'] as $purpose) {
        $user = 'cb_live_' . $purpose . '_' . $suffix;
        $secret = bin2hex(random_bytes(32));
        $accounts[$purpose] = ['user' => $user, 'password' => $secret];
        $principals[$purpose] = "'$user'@'127.0.0.1'";
        $owner->exec("CREATE USER {$principals[$purpose]} IDENTIFIED BY '$secret'");
    }

    $test('Fictional dependencies and reviewed migration check/apply/check', static function () use ($owner, $name, $accounts, $principals): void {
        liveFixtures($owner);
        $owner->exec("GRANT SELECT, INSERT, CREATE, REFERENCES, TRIGGER ON `$name`.* TO {$principals['migration']}");
        liveMigration(...$accounts['migration']);
        foreach (['users', 'orders', 'order_payments'] as $table) {
            $owner->exec("GRANT SELECT ON `$name`.`$table` TO {$principals['runtime']}");
        }
        foreach (CASHBOOK_TABLES as $table) {
            $owner->exec("GRANT SELECT, INSERT ON `$name`.`$table` TO {$principals['runtime']}");
            $owner->exec("GRANT SELECT, UPDATE, DELETE ON `$name`.`$table` TO {$principals['probe']}");
        }
    });
    $runtime = static fn (bool $instrument = false): PDO => liveConnect(...$accounts['runtime'] + ['instrument' => $instrument]);
    $restricted = $runtime();
    $probe = liveConnect(...$accounts['probe']);
    $service = static fn (array $config = ['CASHBOOK_ENABLED' => true], array $approval = LIVE_APPROVAL,
        ?Closure $factory = null): CashbookPostingService => new CashbookPostingService($factory ?? $runtime,
            $config + ['DB_NAME' => LIVE_DB], $approval);
    $sources = liveSources($owner);

    $test('Exact restricted grants, UTC and strict settings, uninitialized Cashbook', static function () use ($restricted): void {
        liveRuntimeGrants($restricted);
        $session = cashbook_read_session($restricted);
        liveRequire(cashbook_session_compatible($session) && $session['tx_isolation'] === 'REPEATABLE-READ'
            && $session['db_name'] === LIVE_DB && $session['client_charset'] === 'utf8mb4', 'Restricted session settings differ');
        $restricted->beginTransaction();
        try {
            $utc = $restricted->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
            $state = cashbook_runtime_state($restricted, $utc, true, LIVE_START);
            liveRequire($state['state'] === 'uninitialized' && $state['setup_source_verified'] === true
                && liveCounts($restricted) === [0, 0], 'Restricted readiness differs. ' . $state['detail']);
            $hidden = $state['not_verified_by_runtime'];
            foreach (array_keys(cashbook_required_triggers()) as $name) {
                liveRequire(in_array("$name trigger", $hidden, true), 'Runtime unexpectedly sees a trigger definition');
            }
            fwrite(STDOUT, 'Restricted inspection reported ' . count($hidden) . " privilege-hidden trigger/FK details.\n");
        } finally {
            $restricted->rollBack();
        }
    });
    $test('Default-off flag, missing clearance/profile and missing or mismatched opening approval', static function () use ($service, $owner): void {
        $opens = 0;
        $disabledFactory = static function () use (&$opens): never {
            ++$opens;
            throw new LogicException('An activation denial tried to connect');
        };
        foreach ([['CASHBOOK_ENABLED' => false, 'approved' => true, 'reviewed_restricted_profile' => true],
            ['CASHBOOK_ENABLED' => true, 'approved' => false, 'reviewed_restricted_profile' => true],
            ['CASHBOOK_ENABLED' => true, 'approved' => true, 'reviewed_restricted_profile' => false]] as $case) {
            $config = array_intersect_key($case, ['CASHBOOK_ENABLED' => true]);
            $approval = array_diff_key($case, $config) + LIVE_APPROVAL;
            liveOutcome(liveSubmit($service($config, $approval, $disabledFactory), LIVE_SETUP), 'rejected', 'activation_required');
        }
        liveOutcome(liveSubmit($service(approval: ['approved' => true, 'reviewed_restricted_profile' => true]), LIVE_SETUP),
            'rejected', 'opening_approval_required');
        liveOutcome(liveSubmit($service(), array_replace(LIVE_SETUP, ['amount' => '1.00'])), 'rejected', 'opening_approval_required');
        liveOutcome(liveSubmit($service(), livePost()), 'rejected', 'cashbook_uninitialized');
        liveRequire($opens === 0 && liveCounts($owner) === [0, 0], 'A setup gate opened a connection or left records');
    });
    $test('Opening INSERT constraint failure rolls back the already inserted header',
        static fn () => liveSetupRollback($runtime, $owner, $service));
    $test('Two concurrent setups, one zero opening, Yangon boundary, same-token replay and second-setup rejection',
        static fn () => liveSetupRace($owner, $accounts['runtime'], $service));
    $test('All four manual entry types and six expense categories with exact persisted values and UTC attribution',
        static fn () => liveManualPostings($owner, $service()));
    $test('Invalid amounts, dates and categories, inactive or demoted Admin, and expired unused token',
        static fn () => liveRejections($owner, $service()));
    $test('Concurrent same-token replay, changed intent rejection, distinct token commit, and expired replay',
        static fn () => livePostingRace($owner, $accounts['runtime'], $service()));
    $test('MariaDB lock timeout, explicit rollback and same-token retry', static fn () => liveLockTimeout($owner, $runtime, $service));
    $test('Native COMMIT followed by injected acknowledgment loss resolves via a fresh connection',
        static fn () => liveCommitRecovery($owner, $runtime, $service, false));
    $test('Native COMMIT with unavailable recovery stays pending, then resolves the original after expiry',
        static fn () => liveCommitRecovery($owner, $runtime, $service, true));
    $test('Runtime DML denial, four immutable triggers, CHECKs, FKs, unique keys and strict storage',
        static fn () => liveIntegrity($restricted, $probe, $owner));
    $test('Dependency rows unchanged and final Cashbook counts', static function () use ($owner, $sources): void {
        liveRequire(liveSources($owner) === $sources, 'Cashbook modified fixture stock, orders or payments');
        liveRequire(liveCounts($owner) === [1, 15], 'Final counts differ');
        $types = $owner->query('SELECT entry_type, COUNT(*) FROM cashbook_entries GROUP BY entry_type ORDER BY entry_type')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        liveRequire($types === ['opening_balance' => 1, 'operating_expense' => 6, 'inventory_purchase' => 1,
            'owner_contribution' => 6, 'owner_withdrawal' => 1], 'Final entry types differ');
        fwrite(STDOUT, "Preserved 1 Cashbook, 1 opening root, 14 ordinary entries, 2 orders, 2 COD rows, 1 product and 1 stock movement.\n");
    });
    fwrite(STDOUT, "$passed passed, 0 failed, 0 skipped (live suites).\n");
}

try {
    $arguments = array_slice($argv, 1);
    if ($arguments === ['--worker']) {
        liveWorker();
        exit(0);
    }
    if ($arguments !== ['--fresh-local'] && $arguments !== ['--fresh-local', '--empty-root-password']) {
        fwrite(STDERR, "Usage: php tests/test-cashbook-live.php --fresh-local [--empty-root-password]\n"
            . "Use CASHBOOK_LIVE_PROVISION_PASSWORD for a nonempty local root password. Existing fixture schemas are refused.\n");
        exit(2);
    }
    $password = $arguments === ['--fresh-local', '--empty-root-password'] ? '' : getenv('CASHBOOK_LIVE_PROVISION_PASSWORD');
    liveRequire(is_string($password), 'Supply an explicit provisioning password or use the explicit empty-password option');
    liveRun($password);
} catch (Throwable $exception) {
    // PDO errors, JSON and stack traces can include private connection or operation data.
    $detail = match (true) {
        $exception instanceof LogicException => $exception->getMessage(),
        $exception instanceof PDOException => 'MariaDB SQLSTATE/code ' . ($exception->errorInfo[0] ?? '-')
            . '/' . ($exception->errorInfo[1] ?? '-'),
        default => 'Unexpected ' . $exception::class,
    };
    fwrite(STDERR, "FAIL $detail\n");
    exit(1);
}
