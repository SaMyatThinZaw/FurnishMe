<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/cart.php';
require_once dirname(__DIR__) . '/app/orders.php';

function deliveryTestConfig(): array
{
    $config = require dirname(__DIR__) . '/config/config.local.php';
    if (!in_array($config['DB_HOST'], ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('Delivery tests require a local MariaDB server.');
    }
    return $config;
}

function deliveryTestConnect(array $config, string $name): PDO
{
    if (preg_match('/\Afurnishme_delivery_test_[0-9a-f]{16}\z/', $name) !== 1 || $name === $config['DB_NAME']) {
        throw new RuntimeException('Delivery tests require a separate disposable schema.');
    }
    $pdo = createDatabaseConnection(array_replace($config, ['DB_NAME' => $name]));
    $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', @@sql_mode, 'ONLY_FULL_GROUP_BY')");
    return $pdo;
}

function deliveryTestFixtures(PDO $pdo, string $passwordHash): void
{
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
    $user = $pdo->prepare('INSERT INTO users (id, username, email, password_hash, role) VALUES (?, ?, ?, ?, ?)');
    $user->execute([1, 'Fixture Buyer', 'buyer@example.invalid', $passwordHash, 'customer']);
    $user->execute([2, 'Fixture Other Buyer', 'other@example.invalid', $passwordHash, 'customer']);
    $user->execute([3, 'Fixture Admin', 'admin@example.invalid', $passwordHash, 'admin']);
    $pdo->exec("INSERT INTO categories (id, name, slug) VALUES (1, 'Fixture Furniture', 'fixture-furniture')");

    $insert = $pdo->prepare(
        'INSERT INTO orders (id, order_reference, user_id, recipient_name, phone_number,
            delivery_address, delivery_notes, order_total, status, checkout_token)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statuses = [1 => 'pending', 2 => 'processing', 3 => 'completed', 4 => 'cancelled', 5 => 'pending',
        6 => 'completed', 7 => 'completed', 8 => 'processing', 9 => 'pending', 10 => 'pending',
        11 => 'pending', 12 => 'pending'];
    foreach ($statuses as $id => $status) {
        $insert->execute([$id, sprintf('FM-FIXTURE-ORDER-%012d', $id), $id === 12 ? 2 : 1, 'Saved Fixture Recipient',
            '+95 (9) 555-0101', "Saved Fixture Address\nSecond Line", 'Saved Fixture Notes',
            $id === 11 ? '400.00' : '10.00', $status, hash('sha256', 'fixture-order-' . $id)]);
    }
    $product = $pdo->prepare('INSERT INTO products (id, category_id, sku, name, slug, price, stock_quantity) VALUES (?, 1, ?, ?, ?, 10, 7)');
    $item = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, sku, unit_price, quantity, line_total) VALUES (?, ?, ?, ?, 10, 1, 10)');
    for ($id = 1; $id <= 40; $id++) {
        $product->execute([$id, 'FIX-' . $id, 'Fixture Product ' . $id, 'fixture-product-' . $id]);
        $item->execute([11, $id, 'Fixture Product ' . $id, 'FIX-' . $id]);
    }
    foreach (array_diff(array_keys($statuses), [11]) as $id) {
        $item->execute([$id, 1, 'Fixture Product 1', 'FIX-1']);
    }
    foreach ([5, 6, 7, 8] as $id) {
        deliveryTestSame('recorded', record_full_cod_payment($pdo, $id, 3));
    }
    deliveryTestSame('refund_recorded', record_full_cod_refund($pdo, 7, 3, hash('sha256', 'fixture-refund'), 'Fixture payout')['status']);
}

function deliveryTestSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Mismatch at test line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

function deliveryTestOrder(PDO $pdo, int $id): array
{
    $statement = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $statement->execute([$id]);
    return $statement->fetch();
}

function deliveryTestDraft(array $order): array
{
    return [
        'recipient_name' => ' မောင်မောင် ', 'phone_number' => ' +95 (9) 555-0123 ',
        'delivery_address' => " ရန်ကုန်\nFixture Second Line ", 'delivery_notes' => ' Door <B> & bell ',
        'delivery_version' => order_delivery_version($order),
    ];
}

function deliveryTestSnapshot(PDO $pdo): array
{
    $snapshot = [];
    foreach (['users', 'products', 'order_items', 'order_payments', 'order_refunds', 'stock_movements', 'cashbooks', 'cashbook_entries'] as $table) {
        $snapshot[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll();
    }
    $snapshot['orders'] = $pdo->query('SELECT id, order_reference, user_id, currency, order_total, payment_method, status, checkout_token, created_at FROM orders ORDER BY id')->fetchAll();
    return $snapshot;
}

final class DeliveryTestAdminConnection extends PDO
{
    public ?Closure $beforeCommit = null;
    public ?string $failure = null;

    public function beginTransaction(): bool
    {
        return $this->failure === 'begin_false' ? false : parent::beginTransaction();
    }

    public function commit(): bool
    {
        if ($this->failure === 'commit_false') {
            return false;
        }
        if ($this->beforeCommit !== null) {
            ($this->beforeCommit)();
        }
        $committed = parent::commit();
        if ($this->failure === 'lost_ack' && $committed) {
            throw new PDOException('Fixture discarded the successful commit acknowledgement.');
        }
        return $committed;
    }
}

function deliveryTestAdmin(PDO $observer, array $config, string $name): DeliveryTestAdminConnection
{
    $admin = new DeliveryTestAdminConnection(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['DB_HOST'], $config['DB_PORT'], $name),
        $config['DB_USER'], $config['DB_PASSWORD'], database_connection_options()
    );
    configure_database_session($admin);
    $admin->exec("SET SESSION sql_mode = CONCAT_WS(',', @@sql_mode, 'ONLY_FULL_GROUP_BY')");
    $sessionSql = 'SELECT @@SESSION.sql_mode, @@SESSION.time_zone';
    deliveryTestSame($observer->query($sessionSql)->fetch(), $admin->query($sessionSql)->fetch());
    deliveryTestSame('+06:30', $admin->query('SELECT @@SESSION.time_zone')->fetchColumn());
    return $admin;
}

/** Run the real Admin operation and confirm the real delivery writer waits for its row lock. */
function deliveryTestRace(PDO $observer, array $config, string $name, int $id, bool $payment): void
{
    $admin = deliveryTestAdmin($observer, $config, $name);
    $before = deliveryTestOrder($observer, $id);
    $blocker = (int) $admin->query('SELECT CONNECTION_ID()')->fetchColumn();
    $worker = null;
    $pipes = [];
    $admin->beforeCommit = static function () use ($observer, $name, $id, $blocker, &$worker, &$pipes): void {
        $worker = proc_open([PHP_BINARY, __FILE__, '--worker', $name, (string) $id],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($worker)) {
            throw new RuntimeException('Could not start the delivery worker.');
        }
        fclose($pipes[0]);
        $wait = $observer->prepare('SELECT 1 FROM information_schema.INNODB_LOCK_WAITS w
            JOIN information_schema.INNODB_TRX t ON t.trx_id = w.blocking_trx_id
            WHERE t.trx_mysql_thread_id = ?');
        $deadline = microtime(true) + 5;
        do {
            $wait->execute([$blocker]);
            if ($wait->fetchColumn() !== false) {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('MariaDB did not observe the expected row-lock wait.');
    };
    try {
        if ($payment) {
            deliveryTestSame('recorded', record_full_cod_payment($admin, $id, 3));
        } else {
            deliveryTestSame('updated', update_order_status($admin, $id, 'processing'));
        }
        deliveryTestSame($payment ? 'payment_changed' : 'processing', trim(stream_get_contents($pipes[1])));
        deliveryTestSame(order_delivery_values($before), order_delivery_values(deliveryTestOrder($observer, $id)));
        deliveryTestSame($payment ? 'paid' : 'unpaid', orders_payment_states($observer, [$before])[$id]);
    } finally {
        if (is_resource($worker)) {
            foreach (array_slice($pipes, 1) as $pipe) {
                fclose($pipe);
            }
            proc_close($worker);
        }
    }
}

function deliveryTestRun(PDO $pdo, array $config, string $name): void
{
    $original = deliveryTestOrder($pdo, 1);
    $draft = deliveryTestDraft($original);
    $snapshot = deliveryTestSnapshot($pdo);
    $tests = [
        'Save, trim, Unicode and repeat submission' => static function () use ($pdo, $draft): void {
            deliveryTestSame('saved', update_order_delivery($pdo, 1, 1, $draft)['state']);
            deliveryTestSame(['recipient_name' => 'မောင်မောင်', 'phone_number' => '+95 (9) 555-0123',
                'delivery_address' => "ရန်ကုန်\nFixture Second Line", 'delivery_notes' => 'Door <B> & bell'],
                order_delivery_values(deliveryTestOrder($pdo, 1)));
            deliveryTestSame('saved', update_order_delivery($pdo, 1, 1, $draft)['state']);
        },
        'Stale forms retain newer delivery details' => static function () use ($pdo, $draft): void {
            $previous = deliveryTestOrder($pdo, 1);
            deliveryTestSame('stale', update_order_delivery($pdo, 1, 1, ['recipient_name' => 'Another Name'] + $draft)['state']);
            deliveryTestSame($previous, deliveryTestOrder($pdo, 1));
        },
        'Invalid fields are atomic and invalid UTF-8 is rejected' => static function () use ($pdo, $draft): void {
            $previous = deliveryTestOrder($pdo, 1);
            $invalid = ['delivery_version' => order_delivery_version($previous), 'recipient_name' => '  ',
                'phone_number' => str_repeat('5', 51), 'delivery_address' => "\xff", 'delivery_notes' => ['invalid']];
            $result = update_order_delivery($pdo, 1, 1, $invalid + $draft);
            deliveryTestSame('invalid', $result['state']);
            deliveryTestSame(array_keys(ORDER_DELIVERY_FIELDS), array_keys($result['errors']));
            deliveryTestSame($previous, deliveryTestOrder($pdo, 1));
        },
        'Delivery limits count Unicode characters' => static function (): void {
            $fields = ['recipient_name' => str_repeat('က', 180), 'phone_number' => str_repeat('5', 50),
                'delivery_address' => str_repeat('က', 4000), 'delivery_notes' => str_repeat('က', 4000)];
            deliveryTestSame([$fields, []], validate_order_delivery($fields));
            [, $errors] = validate_order_delivery(array_map(static fn (string $value): string => $value . 'က', $fields));
            deliveryTestSame(array_keys($fields), array_keys($errors));
        },
        'Optional notes clear to NULL' => static function () use ($pdo, $draft): void {
            $update = ['delivery_version' => order_delivery_version(deliveryTestOrder($pdo, 1)), 'delivery_notes' => ''] + $draft;
            deliveryTestSame('saved', update_order_delivery($pdo, 1, 1, $update)['state']);
            deliveryTestSame(null, deliveryTestOrder($pdo, 1)['delivery_notes']);
        },
        'Ownership and missing orders' => static function () use ($pdo, $draft): void {
            $previous = deliveryTestOrder($pdo, 12);
            foreach ([12, 999] as $id) {
                deliveryTestSame('not_found', update_order_delivery($pdo, $id, 1, $draft)['state']);
            }
            deliveryTestSame($previous, deliveryTestOrder($pdo, 12));
        },
        'Fulfilment and payment eligibility matrix' => static function () use ($pdo, $draft): void {
            foreach ([2 => 'processing', 3 => 'locked', 4 => 'locked', 5 => 'payment_changed',
                6 => 'locked', 7 => 'locked', 8 => 'processing'] as $id => $state) {
                $previous = deliveryTestOrder($pdo, $id);
                deliveryTestSame($state, update_order_delivery($pdo, $id, 1, $draft)['state']);
                deliveryTestSame($previous, deliveryTestOrder($pdo, $id));
            }
            deliveryTestSame(false, order_delivery_can_edit('unknown', 'unpaid'));
            deliveryTestSame(false, order_delivery_can_edit('pending', 'unknown'));
        },
        'SQL failure rolls back the delivery update' => static function () use ($pdo, $draft): void {
            $previous = deliveryTestOrder($pdo, 1);
            $pdo->exec("CREATE TRIGGER delivery_test_fail AFTER UPDATE ON orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture update failure'");
            try {
                $update = ['delivery_version' => order_delivery_version($previous), 'delivery_notes' => 'Changed'] + $draft;
                deliveryTestSame('failed', update_order_delivery($pdo, 1, 1, $update)['state']);
                deliveryTestSame($previous, deliveryTestOrder($pdo, 1));
                deliveryTestSame(false, $pdo->inTransaction());
            } finally {
                $pdo->exec('DROP TRIGGER delivery_test_fail');
            }
        },
        'Delivery distinguishes a confirmed rollback from a committed write with a lost acknowledgement' => static function () use ($pdo, $config, $name): void {
            $connection = deliveryTestAdmin($pdo, $config, $name);
            $previous = deliveryTestOrder($pdo, 1);
            $update = ['delivery_notes' => 'Fixture acknowledgement test'] + deliveryTestDraft($previous);
            $connection->failure = 'commit_false';
            deliveryTestSame('failed', update_order_delivery($connection, 1, 1, $update)['state']);
            deliveryTestSame(false, $connection->inTransaction());
            deliveryTestSame($previous, deliveryTestOrder($pdo, 1));

            $connection->failure = 'lost_ack';
            deliveryTestSame('unconfirmed', update_order_delivery($connection, 1, 1, $update)['state']);
            deliveryTestSame(false, $connection->inTransaction());
            deliveryTestSame($update['delivery_notes'], deliveryTestOrder($pdo, 1)['delivery_notes']);

            $connection->failure = null;
            deliveryTestSame('saved', update_order_delivery($connection, 1, 1, $update)['state']);
        },
        'Missing refund metadata denies saving' => static function () use ($pdo, $draft): void {
            $previous = deliveryTestOrder($pdo, 1);
            $pdo->exec('RENAME TABLE order_refunds TO delivery_test_refunds');
            try {
                deliveryTestSame('payment_unavailable', update_order_delivery($pdo, 1, 1, $draft)['state']);
                deliveryTestSame([], orders_payment_states($pdo, [$previous]));
                deliveryTestSame(['available' => false, 'states' => []], orders_payment_lookup($pdo, []));
                deliveryTestSame($previous, deliveryTestOrder($pdo, 1));
            } finally {
                $pdo->exec('RENAME TABLE delivery_test_refunds TO order_refunds');
            }
            deliveryTestSame(['available' => true, 'states' => []], orders_payment_lookup($pdo, []));
        },
        'Delivery changes preserve order identity, accounts, payments, refunds, cash and stock' => static function () use ($pdo, $snapshot): void {
            deliveryTestSame($snapshot, deliveryTestSnapshot($pdo));
        },
        'Concurrent Admin fulfilment change wins and locks delivery' => static fn () => deliveryTestRace($pdo, $config, $name, 9, false),
        'Concurrent Admin COD commit is visible before the waiting delivery write' => static fn () => deliveryTestRace($pdo, $config, $name, 10, true),
        'False transaction start prevents status and COD writes' => static function () use ($pdo, $config, $name): void {
            $admin = deliveryTestAdmin($pdo, $config, $name);
            $admin->failure = 'begin_false';
            deliveryTestSame('failed', update_order_status($admin, 11, 'processing'));
            deliveryTestSame('pending', deliveryTestOrder($pdo, 11)['status']);
            deliveryTestSame('failed', record_full_cod_payment($admin, 11, 3));
            deliveryTestSame('unpaid', order_payment_state($pdo, 11)['state']);
        },
        'False commit produces an unconfirmed outcome and releases the transaction' => static function () use ($pdo, $config, $name): void {
            $admin = deliveryTestAdmin($pdo, $config, $name);
            $admin->failure = 'commit_false';
            deliveryTestSame('unconfirmed', update_order_status($admin, 11, 'processing'));
            deliveryTestSame('unconfirmed', record_full_cod_payment($admin, 11, 3));
            deliveryTestSame(false, $admin->inTransaction());
            deliveryTestSame('pending', deliveryTestOrder($pdo, 11)['status']);
            deliveryTestSame('unpaid', order_payment_state($pdo, 11)['state']);
        },
        'Injected lost acknowledgements leave one confirmed status and exact COD receipt' => static function () use ($pdo, $config, $name): void {
            $admin = deliveryTestAdmin($pdo, $config, $name);
            $admin->failure = 'lost_ack';
            deliveryTestSame('unconfirmed', update_order_status($admin, 11, 'processing'));
            deliveryTestSame('processing', deliveryTestOrder($pdo, 11)['status']);
            deliveryTestSame('unconfirmed', record_full_cod_payment($admin, 11, 3));
            deliveryTestSame('already_paid', record_full_cod_payment($pdo, 11, 3));
            deliveryTestSame('400.00', order_payment_state($pdo, 11)['payment']['amount']);
            deliveryTestSame(1, (int) $pdo->query('SELECT COUNT(*) FROM order_payments WHERE order_id = 11')->fetchColumn());
        },
    ];

    foreach ($tests as $label => $test) {
        $test();
        echo "PASS $label\n";
    }
    echo count($tests) . " passed against isolated MariaDB.\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $mode = $argv[1] ?? '';
        if ($mode === '--worker') {
            $pdo = deliveryTestConnect(deliveryTestConfig(), $argv[2]);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 8');
            $id = (int) $argv[3];
            echo update_order_delivery($pdo, $id, 1, deliveryTestDraft(deliveryTestOrder($pdo, $id)))['state'];
            exit;
        }
        if ($mode !== '--isolated') {
            exit("Use php tests/test-order-delivery.php --isolated from a disposable clone to create and remove a test schema.\n");
        }
        $config = deliveryTestConfig();
        $server = createDatabaseConnection(array_replace($config, ['DB_NAME' => 'information_schema']));
        do {
            $name = 'furnishme_delivery_test_' . bin2hex(random_bytes(8));
        } while ($name === $config['DB_NAME']);
        $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
        try {
            $pdo = deliveryTestConnect($config, $name);
            deliveryTestFixtures($pdo, 'fixture-login-disabled');
            deliveryTestRun($pdo, $config, $name);
        } finally {
            $server->exec("DROP DATABASE `$name`");
        }
    } catch (Throwable $exception) {
        $message = $exception instanceof PDOException ? 'Isolated MariaDB operation failed.' : $exception->getMessage();
        fwrite(STDERR, "FAIL $message\n");
        exit(1);
    }
}
