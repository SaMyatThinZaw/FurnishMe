<?php

declare(strict_types=1);

$fixtureRoot = getenv('FURNISHME_CASHBOOK_UI_FIXTURE');
if (PHP_SAPI !== 'cli-server' || $fixtureRoot === false
    || realpath($fixtureRoot) !== realpath($_SERVER['DOCUMENT_ROOT'])) {
    http_response_code(404);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/__cash_activity_layout') {
    $dashboardWidth = filter_input(INPUT_GET, 'dashboard_width', FILTER_VALIDATE_INT);
    ?>
    <!doctype html><html lang="en"><title>Cash Activity layout fixture</title>
    <p id="result">Waiting</p>
    <script>
        const check = (ok, message) => { if (!ok) throw new Error(message); };
        const open = (path, width) => new Promise((resolve) => {
            const frame = document.createElement('iframe');
            frame.style.width = width + 'px';
            frame.style.height = '740px';
            frame.onload = () => resolve(frame);
            frame.src = path;
            document.body.append(frame);
        });
        async function run() {
            const width = <?= (int) $dashboardWidth ?>;
            if (width) {
                const frame = await open('/admin/index.php', width);
                const doc = frame.contentDocument;
                const view = frame.contentWindow;
                const main = doc.querySelector('.admin-dashboard');
                const cards = [...doc.querySelectorAll('.admin-attention-card')];
                const orders = doc.querySelector('.admin-recent-orders');
                const summary = doc.querySelector('.admin-cash-summary');
                const recent = doc.querySelector('.admin-cash-recent');
                const net = doc.querySelector('.admin-cash-value');
                const gross = doc.querySelector('.admin-cash-summary-overall div:last-child dd');
                const top = (element) => element.getBoundingClientRect().top;
                const right = (element) => element.getBoundingClientRect().right;
                const styles = view.getComputedStyle(main);
                const contentWidth = main.clientWidth - parseFloat(styles.paddingLeft) - parseFloat(styles.paddingRight);
                const wideNavigation = width > 900;
                const wideSummary = contentWidth >= 860;
                check(cards.length === 4 && (top(cards[0]) === top(cards[3])) === (contentWidth >= 660),
                    'Attention grid at ' + width + ' (viewport ' + view.innerWidth + ', main ' + main.clientWidth + ')');
                check(top(cards[0]) < top(orders) && top(recent) > Math.max(top(orders), top(summary)),
                    'Operational hierarchy at ' + width);
                check(wideSummary ? top(orders) === top(summary) && orders.offsetWidth > summary.offsetWidth
                    : top(orders) < top(summary), 'Orders and cash placement at ' + width);
                const netSize = parseFloat(view.getComputedStyle(net).fontSize);
                const grossSize = parseFloat(view.getComputedStyle(gross).fontSize);
                check(netSize > grossSize, 'Net should be the largest cash amount at ' + width + ': ' + netSize + ' vs ' + grossSize);
                check(recent.querySelectorAll('li').length === 3, 'Three recent cash events');

                const reference = doc.querySelector('.admin-recent-reference');
                const cashRef = recent.querySelector('li a');
                const orderTotal = doc.querySelector('.admin-recent-total');
                reference.textContent = cashRef.textContent = 'FM-20261122-' + '0123456789'.repeat(6);
                net.textContent = gross.textContent = 'USD 123,456,789,012,345.67';
                orderTotal.textContent = '$123,456,789,012.34';
                for (const element of [main, doc.body, doc.documentElement, reference, cashRef, orderTotal, net, gross]) {
                    check(element.scrollWidth <= element.clientWidth + 1 && right(element) <= width,
                        'Dashboard content overflows at ' + width + ' in ' + (element.className || element.tagName));
                }

                const active = doc.querySelector('.admin-sidebar-nav [aria-current="page"]');
                const shell = doc.querySelector('.admin-shell');
                const menu = doc.querySelector('.admin-sidebar-menu');
                const toggle = doc.querySelector('.admin-sidebar-toggle');
                check(active.textContent.includes('Dashboard') &&
                    view.getComputedStyle(active).backgroundColor !== 'rgba(0, 0, 0, 0)', 'Active Dashboard style');
                view.focus();
                cards[0].focus();
                check(doc.activeElement === cards[0], 'Attention focus at ' + width);
                if (wideNavigation) {
                    const collapsed = shell.classList.contains('admin-sidebar-collapsed');
                    toggle.click();
                    check(shell.classList.contains('admin-sidebar-collapsed') !== collapsed, 'Desktop sidebar toggle');
                    toggle.click();
                } else {
                    menu.focus();
                    menu.click();
                    check(menu.getAttribute('aria-expanded') === 'true' && main.inert && doc.activeElement === toggle,
                        'Mobile sidebar opens and receives focus');
                    doc.dispatchEvent(new view.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
                    check(menu.getAttribute('aria-expanded') === 'false' && !main.inert && doc.activeElement === menu,
                        'Mobile sidebar closes and restores focus');
                }
                document.getElementById('result').textContent = 'PASS Dashboard responsive layout and navigation';
                return;
            }
            for (const width of [1440, 1024, 768, 425, 390, 320]) {
                for (const path of ['/admin/orders/index.php', '/admin/cashbook/history.php?page=2']) {
                    const frame = await open(path, width);
                    const doc = frame.contentDocument;
                    const view = frame.contentWindow;
                    const table = doc.querySelector('.orders-desktop');
                    const cards = doc.querySelector('.responsive-list-cards');
                    check(doc.documentElement.scrollWidth <= width, path + ' page overflows at ' + width);
                    check((view.getComputedStyle(cards).display !== 'none') === (width <= 1100), 'Card breakpoint ' + path + ' at ' + width);
                    check((view.getComputedStyle(table).display !== 'none') === (width > 1100), 'Table breakpoint ' + path + ' at ' + width);
                    if (width <= 1100) {
                        cards.querySelector('.list-reference').textContent = 'FM-20261122-' + '0123456789'.repeat(6);
                        for (const element of cards.querySelectorAll('li, .list-action, .list-reference, .list-money')) {
                            check(element.getBoundingClientRect().right <= width && element.scrollWidth <= element.clientWidth + 1,
                                path + ' card content overflows at ' + width + ' in ' + element.className);
                        }
                        const action = cards.querySelector('.list-action');
                        check(action.getBoundingClientRect().height >= 44, 'Touch target at ' + width);
                        action.focus();
                        check(doc.activeElement === action, 'Card action focus at ' + width);
                    } else {
                        check(table.scrollWidth <= table.clientWidth + 1, path + ' table overflows at ' + width);
                    }
                    if (path.includes('cashbook')) {
                        const selected = new Promise(resolve => { frame.onload = resolve; });
                        const filter = doc.querySelector('#history-type');
                        filter.value = 'customer_refund';
                        filter.dispatchEvent(new view.Event('change', {bubbles: true}));
                        await selected;
                        check(frame.contentWindow.location.search === '?entry_type=customer_refund', 'Filter submits and resets pagination');
                        check(frame.contentDocument.querySelectorAll('tbody tr').length === 2, 'Refund filter rows');
                    }
                }
            }
            document.getElementById('result').textContent = 'PASS Cash Activity responsive layout and automatic filters';
        }
        run().catch(error => { document.getElementById('result').textContent = error.message; });
    </script></html>
    <?php
    return true;
}

session_start();
$actor = $_SERVER['HTTP_X_FIXTURE_ACTOR'] ?? '7';
$_SESSION['user_id'] = $actor === 'guest' ? null : $actor;
$_SESSION['role'] = 'admin'; // The real guard must still consult the current user.
$_SESSION['username'] = 'Fixture';
if ($path === '/__cash_activity_state') {
    header('Content-Type: application/json');
    echo json_encode($_SESSION['cash_activity_fixture'] ?? null, JSON_THROW_ON_ERROR);
    return true;
}

function createDatabaseConnection(array $config): PDO
{
    return new CashbookUiPdo();
}

final class CashbookUiPdo extends PDO
{
    private const NOW = '2026-11-22 12:00:00';
    private const START = '2026-11-18 17:30:00';
    private const ADMIN = ['id' => 7, 'role' => 'admin', 'is_active' => 1];
    private array $data;
    private ?array $before = null;

    public function __construct()
    {
        $this->data = $_SESSION['cash_activity_fixture'] ?? self::seed();
    }

    private static function seed(): array
    {
        $orders = $payments = [];
        for ($id = 1; $id <= 13; $id++) {
            $amount = match ($id) { 1 => '100.00', 13 => '91.27', default => '123.45' };
            $status = match ($id) { 12 => 'pending', 11 => 'completed', 10 => 'cancelled', default => 'processing' };
            $orders[$id] = ['id' => $id, 'user_id' => 8, 'order_reference' => 'FIX-ORDER-<' . $id . '>',
                'order_total' => $amount, 'status' => $status, 'payment_method' => 'cash_on_delivery',
                'currency' => 'USD', 'username' => 'Fixture Customer', 'email' => 'fixture@example.test',
                'recipient_name' => 'Fixture Customer', 'phone_number' => '123456', 'delivery_address' => 'Fixture address',
                'delivery_notes' => '', 'created_at' => '2026-11-18 10:00:00'];
            if ($id < 13) {
                $epoch = strtotime(self::START . ' UTC') + $id - 2;
                $payments[$id] = ['id' => $id, 'order_id' => $id, 'receipt_reference' => 'FIX-RECEIPT-' . $id,
                    'amount' => $amount, 'currency' => 'USD', 'payment_method' => 'cash_on_delivery', 'recorded_by' => 7,
                    'paid_epoch' => $epoch, 'paid_at' => gmdate('Y-m-d H:i:s', $epoch)];
            }
        }
        return ['orders' => $orders, 'payments' => $payments, 'refunds' => [
            ['id' => 1, 'payment_id' => 1, 'order_id' => 1, 'amount' => '100.00', 'currency' => 'USD',
                'paid_out_at_utc' => '2026-11-18 17:30:06', 'reason' => 'Fixture <refund>', 'recorded_by' => 7, 'username' => 'Fixture Admin'],
            ['id' => 2, 'payment_id' => 2, 'order_id' => 2, 'amount' => '123.45', 'currency' => 'USD',
                'paid_out_at_utc' => '2026-11-19 01:00:00', 'reason' => 'Fixture return', 'recorded_by' => 7, 'username' => 'Fixture Admin'],
        ], 'manual' => [['amount' => '9999.99', 'entry_type' => 'owner_contribution']]];
    }

    public function inTransaction(): bool
    {
        return $this->before !== null;
    }

    public function beginTransaction(): bool
    {
        $this->before = $this->data;
        return true;
    }

    public function rollBack(): bool
    {
        $this->data = $this->before;
        $this->before = null;
        return true;
    }

    public function commit(): bool
    {
        $_SESSION['cash_activity_fixture'] = $this->data;
        $this->before = null;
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
        $sql = preg_replace('/\s+/', ' ', trim($query));
        return new CashbookUiStatement(fn (array $params): array => $this->rows($sql, $params));
    }

    private function rows(string $sql, array $params): array
    {
        $profile = $_SERVER['HTTP_X_FIXTURE_PROFILE'] ?? 'ready';
        ['orders' => $orders, 'payments' => $payments, 'refunds' => $refunds] = $this->data;
        $id = $params['id'] ?? $params['order_id'] ?? 0;
        if (str_starts_with($profile, 'customer-order')) {
            foreach ([1 => 'pending', 2 => 'completed', 3 => 'completed', 4 => 'cancelled',
                5 => 'processing', 6 => 'completed', 7 => 'processing', 8 => 'completed'] as $orderId => $status) {
                $orders[$orderId]['status'] = $status;
                $orders[$orderId]['order_total'] = '123.45';
                if (isset($payments[$orderId])) {
                    $payments[$orderId]['amount'] = '123.45';
                }
            }
            foreach ([1, 4, 5, 6] as $unpaidId) {
                unset($payments[$unpaidId]);
            }
            $refunds = [array_replace($refunds[0], ['payment_id' => 3, 'order_id' => 3, 'amount' => '123.45'])];
        }
        if ($sql === 'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1'
            || $sql === 'SELECT id, role, is_active FROM users WHERE id = :id LOCK IN SHARE MODE') {
            if (str_ends_with($sql, 'LOCK IN SHARE MODE') && isset($_SERVER['HTTP_X_FIXTURE_LOCK_ACTOR'])) {
                // Model a change after the route guard while retaining the queried account ID.
                return match ($_SERVER['HTTP_X_FIXTURE_LOCK_ACTOR']) {
                    '8' => [['id' => $id, 'role' => 'customer', 'is_active' => 1]],
                    '9' => [['id' => $id, 'role' => 'admin', 'is_active' => 0]],
                    '999' => [],
                    default => throw new LogicException('Unknown locked actor fixture.'),
                };
            }
            return match ($id) {
                7 => [self::ADMIN],
                8, 10 => [['id' => $id, 'role' => 'customer', 'is_active' => 1]],
                9 => [['id' => 9, 'role' => 'admin', 'is_active' => 0]],
                default => [],
            };
        }
        if (str_starts_with($sql, 'SELECT id FROM users') && str_ends_with($sql, 'LOCK IN SHARE MODE')) {
            return $id === 7 ? [[7]] : [];
        }
        if (str_contains($sql, 'FROM cashbooks LIMIT 2')) {
            return match ($profile) {
                'start-error' => throw new PDOException('Private fixture tracking diagnostic'),
                'fresh' => [],
                default => [['id' => 1, 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'as_of_utc' => self::NOW,
                    'start_date' => '2026-11-19', 'start_at_utc' => $profile === 'invalid-start' ? '2026-11-18 17:31:00' : self::START]],
            };
        }
        if (str_contains($sql, 'UNION ALL') && str_contains($sql, "SELECT 'customer_refund'")) {
            if (in_array($profile, ['payment-error', 'refund-error'], true)) {
                throw new PDOException('Private fixture ' . $profile);
            }
            return $this->events($profile);
        }
        if ($sql === 'SELECT DATABASE()') {
            return [['route_fixture']];
        }
        if (preg_match('/\bFROM information_schema\.([A-Z_]+).*TABLE_NAME IN \(([^)]+)\)/', $sql, $match) === 1) {
            return self::metadata($match[1], explode("', '", trim($match[2], "'")));
        }
        if (str_starts_with($sql, 'SELECT 1 FROM information_schema.TABLES')) {
            if (str_contains($sql, "'order_payments'") && $profile === 'admin-payment-unavailable') {
                return [];
            }
            return str_contains($sql, "'contact_messages'") && $profile !== 'inbox-ready' ? [] : [[1]];
        }
        if ($sql === 'SELECT COUNT(*) FROM contact_messages WHERE status = :status') {
            return [[(int) ($params['status'] === 'new')]];
        }
        if (str_starts_with($sql, 'SELECT id, sender_name, sender_email') && $params['status'] === 'new') {
            return [['id' => 1, 'sender_name' => 'Fixture Customer', 'sender_email' => 'fixture@example.test',
                'phone_number' => null, 'subject' => 'Fixture delivery question', 'message_body' => 'Is delivery available?',
                'status' => 'new', 'created_at' => self::NOW, 'updated_at' => self::NOW]];
        }
        if (str_starts_with($sql, 'SELECT COUNT(*) AS total_orders')) {
            $counts = array_count_values(array_column($orders, 'status'));
            return [['total_orders' => count($orders), 'pending_orders' => $counts['pending'] ?? 0,
                'processing_orders' => $counts['processing'] ?? 0, 'completed_orders' => $counts['completed'] ?? 0]];
        }
        if (str_starts_with($sql, 'SELECT COUNT(*) AS order_count')) {
            $unpaid = array_diff_key($orders, $payments);
            return [['order_count' => count($unpaid), 'amount' => self::sum($unpaid, 'order_total')]];
        }
        if (str_starts_with($sql, 'SELECT COUNT(*) AS payment_count')) {
            if ($profile === 'payment-error') {
                throw new PDOException('Private fixture payment diagnostic');
            }
            return [['payment_count' => count($payments), 'amount' => self::sum($payments, 'amount')]];
        }
        if (str_starts_with($sql, 'SELECT COALESCE(SUM(is_active')) {
            return [['active_products' => 3, 'out_of_stock' => 1]];
        }
        if (str_starts_with($sql, 'SELECT o.id, o.order_reference, o.order_total')) {
            if (str_contains($sql, 'u.email')) {
                if ($profile === 'pagination') {
                    for ($extra = 14; $extra <= 25; $extra++) {
                        $orders[$extra] = array_replace($orders[13], ['id' => $extra, 'order_reference' => 'FIX-ORDER-<' . $extra . '>']);
                    }
                }
                return array_values(array_filter(array_reverse($orders), static fn (array $order): bool =>
                    $order['status'] === ($params['status'] ?? $order['status'])));
            }
            return array_slice(array_reverse($orders), 0, $params['limit']);
        }
        if (str_starts_with($sql, 'SELECT p.order_id, ')) {
            return array_values(array_map(static function (array $payment) use ($refunds): array {
                $match = array_search($payment['id'], array_column($refunds, 'payment_id'), true);
                return ['order_id' => $payment['order_id'], 'refund_id' => $match === false ? null : $refunds[$match]['id']];
            }, array_intersect_key($payments, array_flip($params))));
        }
        if (str_contains($sql, 'FROM orders AS o INNER JOIN users AS u') || str_contains($sql, 'FROM orders WHERE id = :id')) {
            return isset($orders[$id]) && (!isset($params['user_id']) || $orders[$id]['user_id'] === $params['user_id'])
                ? [$orders[$id]] : [];
        }
        if (str_contains($sql, 'FROM orders WHERE user_id = :user_id')) {
            $matching = array_values(array_filter(array_reverse($orders), static fn (array $order): bool => $order['user_id'] === $params['user_id']));
            return str_starts_with($sql, 'SELECT COUNT(*)') ? [[count($matching)]] : array_slice($matching, $params['offset'], $params['limit']);
        }
        if (str_contains($sql, 'FROM order_items WHERE order_id')) {
            if (!str_starts_with($profile, 'customer-order')) {
                return [];
            }
            $count = $id === 8 ? 3 : ($profile === 'customer-order-many' ? 70 : 1);
            return array_map(static function (int $index) use ($count): array {
                $price = match ($count) { 1 => '123.45', 3 => '41.15', default => $index === $count ? '54.45' : '1.00' };
                return ['product_name' => 'Historical furniture <snapshot> with a long product name ' . $index,
                    'sku' => 'FIX-SNAPSHOT-' . str_repeat('1234567890', 5), 'unit_price' => $price,
                    'quantity' => 1, 'line_total' => $price];
            }, range(1, $count));
        }
        if (str_contains($sql, 'FROM order_payments WHERE order_id')) {
            if ($profile === 'customer-order-payment-error') {
                throw new PDOException('Private fixture payment lookup failed');
            }
            return isset($payments[$id]) ? [$payments[$id] + ['now_epoch' => strtotime(self::NOW . ' UTC')]] : [];
        }
        if (str_contains($sql, 'WHERE r.operation_id = :operation_id')) {
            return array_values(array_filter($refunds, static fn (array $row): bool =>
                ($row['operation_id'] ?? null) === $params['operation_id']));
        }
        if (str_contains($sql, 'WHERE r.payment_id = :payment_id') || str_contains($sql, 'FROM order_refunds WHERE payment_id')) {
            if ($profile === 'customer-order-refund-error') {
                throw new PDOException('Private fixture refund lookup failed');
            }
            return array_values(array_filter($refunds, static fn (array $row): bool => $row['payment_id'] === $params['payment_id']));
        }
        if ($this->inTransaction() && str_starts_with($sql, 'INSERT INTO order_payments ')) {
            $this->data['payments'][$id] = $params + ['id' => $id, 'paid_at' => self::NOW, 'paid_epoch' => strtotime(self::NOW . ' UTC')];
            return [];
        }
        if ($this->inTransaction() && str_starts_with($sql, 'INSERT INTO order_refunds ')) {
            $this->data['refunds'][] = $params + ['id' => count($refunds) + 1, 'order_id' => $params['payment_id'],
                'paid_out_at_utc' => self::NOW, 'username' => 'Fixture Admin'];
            return [];
        }
        throw new LogicException('Unexpected fixture query: ' . $sql);
    }

    private static function sum(array $rows, string $key): string
    {
        return cashbook_cents_to_decimal(array_sum(array_map(money_to_cents(...), array_column($rows, $key))));
    }

    private function events(string $profile): array
    {
        $events = [];
        $paymentRow = function (array $payment): array {
            return [
                'entry_type' => 'cod_payment', 'event_id' => $payment['id'], 'event_epoch' => $payment['paid_epoch'],
                'paid_epoch' => $payment['paid_epoch'], 'now_epoch' => strtotime(self::NOW . ' UTC'),
                'order_id' => $payment['order_id'], 'order_reference' => $this->data['orders'][$payment['order_id']]['order_reference'],
                'amount' => $payment['amount'], 'currency' => $payment['currency'], 'payment_method' => $payment['payment_method'],
                'payment_amount' => $payment['amount'], 'payment_currency' => $payment['currency'],
                'payout_utc' => null, 'description' => null,
            ];
        };
        foreach ($this->data['payments'] as $payment) {
            $events[] = $paymentRow($payment);
        }
        foreach ($this->data['refunds'] as $refund) {
            $events[] = array_replace($paymentRow($this->data['payments'][$refund['payment_id']]), [
                'entry_type' => 'customer_refund', 'event_id' => $refund['id'],
                'event_epoch' => strtotime($refund['paid_out_at_utc'] . ' UTC'),
                'amount' => $profile === 'invalid-refund' ? '0.01' : $refund['amount'],
                'payout_utc' => $refund['paid_out_at_utc'], 'description' => $refund['reason'],
            ]);
        }
        usort($events, static fn (array $a, array $b): int => [$b['event_epoch'], $b['entry_type'], $b['event_id']]
            <=> [$a['event_epoch'], $a['entry_type'], $a['event_id']]);
        return $events;
    }

    private static function metadata(string $view, array $tables): array
    {
        $rows = [];
        foreach (array_intersect_key(schema_contract(), array_flip($tables)) as $name => $spec) {
            $table = ['TABLE_NAME' => $name];
            if ($view === 'TABLES') {
                $rows[] = $table + ['TABLE_TYPE' => 'BASE TABLE', 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_general_ci'];
            } elseif ($view === 'COLUMNS') {
                foreach ($spec['columns'] as $name => $column) {
                    preg_match('/\A[a-z]+/', $column['type'], $type);
                    preg_match('/\Adecimal\((\d+),(\d+)\)\z/', $column['type'], $numeric);
                    $rows[] = $table + ['COLUMN_NAME' => $name, 'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'],
                        'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $column['default'], 'EXTRA' => $column['extra'],
                        'NUMERIC_PRECISION' => $numeric[1] ?? null, 'NUMERIC_SCALE' => $numeric[2] ?? null,
                        'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4', 'COLLATION_NAME' => $column['collation']];
                }
            } elseif ($view === 'STATISTICS') {
                foreach (['PRIMARY' => $spec['primary']] + $spec['unique'] + $spec['indexes'] as $index => $columns) {
                    foreach ($columns as $i => $column) {
                        $rows[] = $table + ['INDEX_NAME' => $index, 'NON_UNIQUE' => (int) isset($spec['indexes'][$index]),
                            'SEQ_IN_INDEX' => $i + 1, 'COLUMN_NAME' => $column, 'SUB_PART' => null, 'INDEX_TYPE' => 'BTREE'];
                    }
                }
            } elseif ($view === 'KEY_COLUMN_USAGE' || $view === 'REFERENTIAL_CONSTRAINTS') {
                foreach ($spec['foreign_keys'] as $key => [$columns, $target, $references]) {
                    $base = $table + ['CONSTRAINT_NAME' => $key, 'REFERENCED_TABLE_NAME' => $target];
                    if ($view === 'REFERENTIAL_CONSTRAINTS') {
                        $rows[] = $base + ['UNIQUE_CONSTRAINT_SCHEMA' => 'route_fixture', 'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT'];
                    } else {
                        foreach ($columns as $i => $column) {
                            $rows[] = $base + ['COLUMN_NAME' => $column, 'ORDINAL_POSITION' => $i + 1,
                                'REFERENCED_TABLE_SCHEMA' => 'route_fixture', 'REFERENCED_COLUMN_NAME' => $references[$i]];
                        }
                    }
                }
            }
        }
        return $rows;
    }
}

final class CashbookUiStatement extends PDOStatement
{
    private array $bound = [];
    private array $rows = [];
    private int $offset = 0;

    public function __construct(private readonly Closure $read)
    {
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[ltrim((string) $param, ':')] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->rows = ($this->read)($params ?? $this->bound);
        $this->offset = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->offset++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return array_slice($this->rows, $this->offset);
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

return false;
