<?php

declare(strict_types=1);

// The HTTP server serves an isolated copy of the routes with this in-memory PDO fixture.
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/fixtures/stock-commerce.php';

final class StockUiStatement extends PDOStatement
{
    private array $rows = [];
    private int $affected = 0;

    public function __construct(private StockUiPdo $pdo, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        [$this->rows, $this->affected] = $this->pdo->run($this->sql, $params ?? []);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        return array_shift($this->rows) ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return isset($this->rows[0]) ? array_values($this->rows[0])[$column] : false;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class StockUiPdo extends PDO
{
    private ?array $transaction = null;
    private int $lastId = 0;
    private int $movementInserts = 0;

    public function __construct()
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql',
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        };
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new StockUiStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $statement = $this->prepare($query);
        $statement->execute();
        return $statement;
    }

    public function beginTransaction(): bool
    {
        $this->transaction = $_SESSION['fixture'];
        $this->movementInserts = 0;
        return true;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->lastId;
    }

    public function exec(string $statement): int|false
    {
        $fixture = &$_SESSION['fixture'];
        // The loopback router is copied into the fixture root.
        $root = PHP_SAPI === 'cli-server' ? __DIR__ : dirname(__DIR__);
        $upgrade = stock_provenance_statements($root . '/database/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE);
        if ($statement === $upgrade[0] && $fixture['schema'] === 'legacy') {
            foreach ($fixture['movements'] as &$row) {
                $row['actor_user_id'] = $row['admin_id'];
                $row['actor_username'] = $row['admin_username'];
                unset($row['admin_id'], $row['admin_username']);
                $row['origin'] = 'manual_adjustment';
            }
            unset($row);
            $fixture['schema'] = 'provenance_pending';
        } elseif ($statement === $upgrade[1] && $fixture['schema'] === 'provenance_pending') {
            $fixture['schema'] = 'ready';
        } else {
            throw new LogicException('Unexpected fixture DDL.');
        }
        return 0;
    }

    public function inTransaction(): bool
    {
        return $this->transaction !== null;
    }

    public function rollBack(): bool
    {
        $_SESSION['fixture'] = $this->transaction;
        $this->transaction = null;
        return true;
    }

    public function commit(): bool
    {
        if ($_SESSION['fixture']['commit'] === 'unconfirmed') {
            $this->rollBack();
            $_SESSION['fixture']['commit'] = 'ok';
            throw new PDOException('Fixture commit acknowledgement was lost.');
        }
        $this->transaction = null;
        if (in_array($_SESSION['fixture']['commit'], ['ambiguous', 'ambiguous_lookup_failure'], true)) {
            if ($_SESSION['fixture']['commit'] === 'ambiguous_lookup_failure') {
                $_SESSION['fixture']['fail_reconciliation_once'] = true;
            }
            $_SESSION['fixture']['commit'] = 'ok';
            throw new PDOException('Fixture commit acknowledgement was lost.');
        }
        return true;
    }

    public function run(string $query, array $params): array
    {
        $sql = preg_replace('/\s+/', ' ', trim($query));
        $fixture = &$_SESSION['fixture'];
        if (str_starts_with($sql, 'SELECT VERSION()')) {
            return [[['version' => '10.4.32-MariaDB', 'foreign_key_checks' => 1, 'check_constraint_checks' => 1, 'autocommit' => 1]], 0];
        }
        if ($sql === 'SELECT DATABASE()') {
            return [[['fixture']], 0];
        }
        if (preg_match('/FROM information_schema\.([A-Z_]+).*TABLE_NAME IN \(([^)]+)\)/', $sql, $match) === 1 &&
            !str_starts_with($sql, 'SELECT 1 ')) {
            preg_match_all("/'([a-z_]+)'/", $match[2], $tables);
            return [stock_ui_metadata($match[1], $fixture['schema'], $tables[1]), 0];
        }
        if (str_starts_with($sql, 'SELECT * FROM information_schema.CHECK_CONSTRAINTS')) {
            return [stock_ui_metadata('CHECK_CONSTRAINTS', $fixture['schema'], ['stock_movements']), 0];
        }
        if ($sql === 'SELECT 1 FROM stock_movements LIMIT 0') {
            if (in_array($fixture['schema'], ['missing', 'hidden_table'], true)) {
                $exception = new PDOException('Fixture-only detail must not reach the page.');
                $exception->errorInfo = $fixture['schema'] === 'missing' ? ['42S02', 1146] : ['42000', 1142];
                throw $exception;
            }
            return [[], 0];
        }
        if (str_starts_with($sql, 'SELECT m.id FROM stock_movements AS m')) {
            foreach ($fixture['movements'] as $row) {
                $actor = $row[$fixture['schema'] === 'legacy' ? 'admin_id' : 'actor_user_id'];
                if (!isset($fixture['accounts'][$actor], $fixture['products'][$row['product_id']]) ||
                    $row['delta'] === 0 || $row['quantity_after'] !== $row['quantity_before'] + $row['delta'] ||
                    !stock_operation_id_is_valid($row['operation_id']) || !stock_operation_id_is_valid($row['request_hash']) ||
                    trim($row['reason']) === '' || ($row['origin'] ?? 'manual_adjustment') !== 'manual_adjustment') {
                    return [[[$row['id']]], 0];
                }
            }
            return [[], 0];
        }
        if (str_contains($sql, 'FROM users WHERE id = :id')) {
            $account = $fixture['accounts'][$params['id']] ?? null;
            return [$account === null ? [] : [$account], 0];
        }
        if (str_contains($sql, 'FROM products WHERE id = :id')) {
            $product = $fixture['products'][$params['id']] ?? null;
            return [$product === null ? [] : [$product], 0];
        }
        if (str_contains($sql, 'FROM products p LEFT JOIN categories') || $sql === 'SELECT id, name, sku FROM products ORDER BY name, id') {
            $products = array_values($fixture['products']);
            if (str_contains($sql, 'p.stock_quantity > 0')) {
                $products = array_filter($products, static fn(array $row): bool => $row['stock_quantity'] > 0);
            }
            if (str_contains($sql, 'p.stock_quantity = 0')) {
                $products = array_filter($products, static fn(array $row): bool => $row['stock_quantity'] === 0);
            }
            if (isset($params['name'])) {
                $term = strtr(substr($params['name'], 1, -1), ['!!' => '!', '!%' => '%', '!_' => '_']);
                $products = array_filter($products, static fn(array $row): bool => stripos($row['name'], $term) !== false || stripos($row['sku'], $term) !== false);
            }
            return [array_values($products), 0];
        }
        if (str_contains($sql, 'FROM stock_movements WHERE operation_id = :operation_id FOR UPDATE')) {
            $movement = $fixture['movements'][$params['operation_id']] ?? null;
            if ($movement !== null && $fixture['schema'] === 'legacy') {
                $movement += ['actor_user_id' => $movement['admin_id'], 'origin' => 'manual_adjustment'];
            }
            return [$movement === null ? [] : [$movement], 0];
        }
        if (str_starts_with($sql, 'UPDATE products SET stock_quantity = :quantity_after')) {
            $product = &$fixture['products'][$params['product_id']];
            if ($product['stock_quantity'] !== $params['quantity_before']) {
                return [[], 0];
            }
            $product['stock_quantity'] = $params['quantity_after'];
            return [[], 1];
        }
        if (str_starts_with($sql, 'INSERT INTO stock_movements (')) {
            $this->movementInserts++;
            if ($fixture['commit'] === 'insert_denied') {
                $error = new PDOException('Fixture INSERT privilege denied.');
                $error->errorInfo = ['42000', 1142];
                throw $error;
            }
            if ($fixture['commit'] === 'insert_failure' || ($fixture['commit'] === 'fail_second_insert' && $this->movementInserts === 2)) {
                throw new PDOException('Fixture insert failed after the stock update.');
            }
            if (isset($fixture['movements'][$params['operation_id']])) {
                $error = new PDOException('Duplicate movement.');
                $error->errorInfo = ['23000', 1062, "Duplicate entry for key 'uq_stock_movements_operation'"];
                throw $error;
            }
            if (!$this->inTransaction() || (array_key_exists('origin', $params) !== ($fixture['schema'] !== 'legacy'))) {
                throw new LogicException('Unexpected stock movement insert contract.');
            }
            if ($fixture['schema'] === 'legacy') {
                $params['admin_id'] = $params['actor_user_id'];
                $params['admin_username'] = $params['actor_username'];
                unset($params['actor_user_id'], $params['actor_username']);
            }
            $fixture['movements'][$params['operation_id']] = $params + ['id' => count($fixture['movements']) + 1, 'created_at' => '2026-11-19 09:00:00'];
            return [[], 1];
        }
        if (str_contains($sql, 'FROM stock_movements')) {
            $rows = array_filter($fixture['movements'], static function (array $row) use ($params): bool {
                return (!isset($params['movement_id']) || (string) $row['id'] === $params['movement_id'])
                    && (!isset($params['product_id']) || (string) $row['product_id'] === $params['product_id'])
                    && (!isset($params['from']) || $row['created_at'] >= $params['from'])
                    && (!isset($params['to']) || $row['created_at'] <= $params['to']);
            });
            if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                return [[[count($rows)]], 0];
            }
            if (preg_match('/ORDER BY created_at DESC, id DESC LIMIT (\d+) OFFSET (\d+)$/', $sql, $page) === 1) {
                if ($fixture['schema'] === 'legacy') {
                    $rows = array_map(static fn(array $row): array => $row + [
                        'actor_user_id' => $row['admin_id'], 'actor_username' => $row['admin_username'], 'origin' => 'manual_adjustment',
                    ], $rows);
                }
                usort($rows, static fn(array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);
                return [array_slice($rows, (int) $page[2], (int) $page[1]), 0];
            }
        }
        $commerce = stock_commerce_fixture_query($sql, $params, $this->lastId);
        if ($commerce !== null) {
            return $commerce;
        }
        throw new LogicException('Unhandled fixture query: ' . $sql);
    }
}

function stock_ui_metadata(string $view, string $state, array $tables): array
{
    $rows = [];
    $contract = schema_contract(match ($state) {
        'legacy' => 'legacy',
        'provenance_pending' => 'pending',
        default => 'final',
    });
    $contract['users']['columns']['username'] = schema_column('varchar(100)', false, null, '', ['length' => 100]);
    foreach ($tables as $table) {
        if ($table === 'stock_movements' && in_array($state, ['missing', 'hidden_table', 'hidden_readable'], true)) {
            continue;
        }
        $spec = $contract[$table];
        $base = ['TABLE_NAME' => $table];
        if ($view === 'TABLES') {
            $rows[] = $base + [
                'TABLE_TYPE' => 'BASE TABLE',
                'ENGINE' => $table === 'stock_movements' && $state === 'incompatible' ? 'MyISAM' : 'InnoDB',
                'TABLE_COLLATION' => 'utf8mb4_general_ci',
            ];
        } elseif ($view === 'COLUMNS') {
            foreach ($spec['columns'] as $name => $column) {
                preg_match('/\A[a-z]+/', $column['type'], $type);
                preg_match('/\Adecimal\((\d+),(\d+)\)\z/', $column['type'], $numeric);
                $rows[] = $base + [
                    'COLUMN_NAME' => $name, 'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'],
                    'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $column['default'],
                    'EXTRA' => $column['extra'], 'NUMERIC_PRECISION' => $numeric[1] ?? null, 'NUMERIC_SCALE' => $numeric[2] ?? null,
                    'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4', 'COLLATION_NAME' => $column['collation'],
                ];
            }
        } elseif ($view === 'STATISTICS') {
            foreach (['PRIMARY' => $spec['primary']] + $spec['unique'] + $spec['indexes'] as $name => $columns) {
                foreach ($columns as $i => $column) {
                    $rows[] = $base + [
                        'INDEX_NAME' => $name, 'NON_UNIQUE' => (int) isset($spec['indexes'][$name]),
                        'SEQ_IN_INDEX' => $i + 1, 'COLUMN_NAME' => $column, 'SUB_PART' => null, 'INDEX_TYPE' => 'BTREE',
                    ];
                }
            }
        } elseif ($view === 'KEY_COLUMN_USAGE' || $view === 'REFERENTIAL_CONSTRAINTS') {
            foreach ($spec['foreign_keys'] as $name => [$columns, $target, $references]) {
                $key = $base + ['CONSTRAINT_NAME' => $name];
                if ($view === 'REFERENTIAL_CONSTRAINTS') {
                    $rows[] = $key + [
                        'UNIQUE_CONSTRAINT_SCHEMA' => 'fixture', 'REFERENCED_TABLE_NAME' => $state === 'hidden_fk' ? null : $target,
                        'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => $state === 'unsafe_fk' ? 'CASCADE' : 'RESTRICT',
                    ];
                } else {
                    foreach ($columns as $i => $column) {
                        $rows[] = $key + [
                            'COLUMN_NAME' => $column, 'ORDINAL_POSITION' => $i + 1, 'REFERENCED_TABLE_SCHEMA' => 'fixture',
                            'REFERENCED_TABLE_NAME' => $target, 'REFERENCED_COLUMN_NAME' => $references[$i],
                        ];
                    }
                }
            }
        } else {
            foreach ($spec['checks'] ?? [] as $name => $clause) {
                if ($view === 'CHECK_CONSTRAINTS' && $state === 'hidden_check') {
                    continue;
                }
                if ($name === 'ck_stock_movements_balance' && $state === 'unsafe_balance') {
                    $clause = 'quantity_after >= 0';
                }
                if ($name === 'ck_stock_movements_origin') {
                    $clause = match ($state) {
                        'unsafe_origin' => str_replace('checkout', 'Checkout', $clause),
                        default => preg_replace("/'([a-z_]+)'/", "_utf8mb4'$1'", $clause),
                    };
                }
                $rows[] = $base + ['CONSTRAINT_NAME' => $name, 'CHECK_CLAUSE' => $clause];
            }
        }
    }
    return $rows;
}

function stock_ui_server(): bool
{
    if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/__stock_fixture') {
        return false;
    }
    session_start();
    if (isset($_GET['role'])) {
        $_SESSION = [];
        $_SESSION['role'] = 'admin'; // Deliberately stale for the customer fixture.
        $_SESSION['user_id'] = ['admin' => 7, 'customer' => 8, 'inactive' => 9][$_GET['role']] ?? null;
        $productDefaults = ['category_id' => 1, 'category_active' => 1, 'price' => '10.25', 'description' => '', 'image_path' => null, 'is_featured' => 0];
        $_SESSION['fixture'] = [
            'accounts' => [
                7 => ['id' => 7, 'username' => 'Admin <Owner>', 'role' => 'admin', 'is_active' => 1],
                8 => ['id' => 8, 'username' => 'Customer', 'role' => 'customer', 'is_active' => 1],
                9 => ['id' => 9, 'username' => 'Former Admin', 'role' => 'admin', 'is_active' => 0],
            ],
            'products' => [
                1 => ['id' => 1, 'name' => 'Sofa <Oak>', 'sku' => 'FM%1', 'slug' => 'sofa-oak', 'stock_quantity' => 10, 'is_active' => 1, 'category_name' => 'Living & Dining'] + $productDefaults,
                2 => ['id' => 2, 'name' => 'Office Chair', 'sku' => 'FM_2', 'slug' => 'office-chair', 'stock_quantity' => 0, 'is_active' => 0, 'category_name' => 'Office'] + $productDefaults,
            ],
            'movements' => [],
            'schema' => 'ready',
            'commit' => 'ok',
            'track' => false,
            'orders' => [],
            'items' => [],
            'payment' => 'unpaid',
        ];
    }
    $fixture = &$_SESSION['fixture'];
    foreach (['schema', 'commit', 'payment'] as $setting) {
        if (isset($_GET[$setting])) {
            $fixture[$setting] = $_GET[$setting];
        }
    }
    if (isset($_GET['track'])) {
        $fixture['track'] = $_GET['track'] === '1';
    }
    if (($_GET['actor'] ?? '') === 'admin') {
        $_SESSION['user_id'] = 7;
    }
    if (isset($_GET['cart'])) {
        $_SESSION['cart'] = [1 => 2];
        if ($_GET['cart'] === 'two') {
            $_SESSION['cart'][2] = 3;
            $fixture['products'][2]['stock_quantity'] = 6;
            $fixture['products'][2]['is_active'] = 1;
        }
    }
    if (isset($_GET['split_items'])) {
        $fixture['items'][0]['quantity'] = 1;
        $fixture['items'][] = $fixture['items'][0];
    }
    if (isset($_GET['upgrade_fixture'])) {
        require_once __DIR__ . '/app/schema_compat.php';
        require_once __DIR__ . '/scripts/migrate-stock-movements.php';
        $database = new StockUiPdo();
        foreach (stock_provenance_statements(__DIR__ . '/database/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE) as $statement) {
            $database->exec($statement);
        }
    }
    if (isset($_GET['quantity'])) {
        $fixture['products'][1]['stock_quantity'] = (int) $_GET['quantity'];
    }
    if (isset($_GET['delete'])) {
        unset($fixture['products'][1]);
    }
    if (isset($_GET['seed'])) {
        for ($i = 1; $i <= 21; $i++) {
            $fixture['movements']['seed-' . $i] = [
                'id' => $i, 'product_id' => $i === 1 ? 2 : 1, 'product_name' => 'Historical <sofa>', 'sku' => 'OLD-SKU',
                'actor_username' => 'Admin <Snapshot>', 'actor_user_id' => 7, 'origin' => 'manual_adjustment',
                'delta' => -1, 'quantity_before' => 4, 'quantity_after' => 3,
                'reason' => 'Fixture reason ' . $i, 'reference' => str_repeat('R', 255), 'created_at' => '2026-11-18 15:00:00',
            ];
        }
    }
    if (isset($_GET['session_state'])) {
        header('Content-Type: application/json');
        echo json_encode(['cart' => $_SESSION['cart'] ?? [], 'intent' => $_SESSION['checkout_intent'] ?? null], JSON_THROW_ON_ERROR);
    } elseif (isset($_GET['mobile'])) {
        stock_ui_mobile_page();
    } else {
        header('Content-Type: application/json');
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    }
    return true;
}

function stock_ui_mobile_page(): void
{
    ?>
<!DOCTYPE html><html lang="en"><meta charset="UTF-8"><title>Stock layout fixture</title>
<p id="result">Waiting for stock pages</p>
<div id="frames"></div>
<script>
const expected = [
    ['index.php', 360, true], ['history.php', 360, true], ['adjust.php?product_id=1', 360, false],
    ['index.php', 1280, true], ['history.php', 1280, true], ['adjust.php?product_id=1', 1280, false]
];
const loaded = expected.map(([path, width, hasTable]) => new Promise((resolve) => {
    const frame = document.createElement('iframe');
    frame.width = width;
    frame.height = 780;
    frame.addEventListener('load', () => {
        const doc = frame.contentDocument;
        const main = doc.querySelector('.admin-stock');
        const table = doc.querySelector('.admin-table-wrap');
        const pageFits = main && main.getBoundingClientRect().right <= width
            && doc.documentElement.scrollWidth <= width && doc.body.scrollWidth <= width;
        let layoutFits;
        if (hasTable) {
            const record = table?.querySelector('tbody tr');
            const label = record?.querySelector('.admin-record-label');
            const view = frame.contentWindow;
            layoutFits = record && label && table.scrollWidth <= table.clientWidth + 1
                && view.getComputedStyle(record).display === (width === 360 ? 'grid' : 'table-row')
                && view.getComputedStyle(label).display === (width === 360 ? 'block' : 'none');
        } else {
            const columns = frame.contentWindow.getComputedStyle(doc.querySelector('.admin-product-form')).gridTemplateColumns;
            layoutFits = columns.split(' ').length === (width === 360 ? 1 : 2);
        }
        resolve(pageFits && layoutFits ? '' : path + ' at ' + width + 'px');
    }, {once: true});
    frame.src = '/admin/stock/' + path;
    document.getElementById('frames').append(frame);
}));
Promise.all(loaded).then((outcomes) => {
    const errors = outcomes.filter(Boolean);
    document.getElementById('result').textContent = errors.length ? 'FAIL ' + errors.join(', ') : 'PASS stock responsive layout';
});
</script></html>
    <?php
}

if (PHP_SAPI === 'cli-server') {
    return stock_ui_server();
}

function stock_ui_require(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class StockUiHttp
{
    private array $cookies = [];

    public function __construct(private string $origin)
    {
    }

    public function request(string $path, ?array $form = null, string $extraCookie = ''): array
    {
        $request = curl_init($this->origin . $path);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => '',
            CURLOPT_COOKIE => implode('; ', $this->cookies) . $extraCookie,
            CURLOPT_HEADERFUNCTION => function ($request, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', trim($line), 2);
                    $headers[strtolower($name)] = trim($value);
                    if (strtolower($name) === 'set-cookie') {
                        $cookie = explode(';', trim($value), 2)[0];
                        $this->cookies[explode('=', $cookie, 2)[0]] = $cookie;
                    }
                }
                return strlen($line);
            },
        ]);
        if ($form !== null) {
            if (str_starts_with($path, '/admin/products/')) {
                $boundary = 'StockFixture' . bin2hex(random_bytes(8));
                $parts = [];
                foreach ($form as $name => $value) {
                    $parts[] = "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
                }
                $parts[] = "--{$boundary}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"\"\r\n\r\n\r\n--{$boundary}--\r\n";
                curl_setopt($request, CURLOPT_HTTPHEADER, ['Content-Type: multipart/form-data; boundary=' . $boundary]);
                curl_setopt($request, CURLOPT_POSTFIELDS, implode('', $parts));
            } else {
                curl_setopt($request, CURLOPT_POSTFIELDS, http_build_query($form));
            }
        }
        $body = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        unset($request);
        stock_ui_require(is_string($body), 'No HTTP response from fixture server.');
        return [$status, $body, $headers ?? []];
    }

    public function check(string $path, int $status, array $includes = [], array $excludes = [], ?array $form = null): array
    {
        [$actual, $body, $headers] = $this->request($path, $form);
        $errors = '';
        if ($actual !== $status && preg_match('/<ul class="admin-product-errors">(.*?)<\/ul>/s', $body, $match) === 1) {
            $errors = ' ' . trim(preg_replace('/\s+/', ' ', strip_tags($match[1])));
        }
        stock_ui_require($actual === $status, "$path expected HTTP $status, received $actual.$errors");
        foreach ($includes as $text) {
            stock_ui_require(str_contains($body, $text), "$path response is missing $text.");
        }
        foreach ($excludes as $text) {
            stock_ui_require(!str_contains($body, $text), "$path response unexpectedly contains $text.");
        }
        return [$body, $headers];
    }

    public function fixture(string $query = ''): array
    {
        [$body] = $this->check('/__stock_fixture' . $query, 200);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}

function stock_ui_fields(string $html): array
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $xpath = new DOMXPath($document);
    $fields = [];
    foreach ($xpath->query('//main//form//input[@type="hidden"]') as $input) {
        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }
    return $fields;
}

function stock_ui_copy(string $source, string $target): void
{
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0700, true);
    }
    stock_ui_require(copy($source, $target), 'Could not copy fixture file.');
}

function stock_ui_cleanup(string $root): void
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
}

function stock_ui_http_tests(StockUiHttp $http): void
{
    $base = '/admin/stock/';
    $index = $base . 'index.php';
    $adjust = $base . 'adjust.php?product_id=1';
    $action = $base . 'action.php';
    $history = $base . 'history.php';
    $routes = [$index, $adjust, $history, $action];

    foreach (['anonymous' => 302, 'customer' => 403, 'inactive' => 302] as $role => $status) {
        $http->fixture('?role=' . $role);
        foreach ($routes as $path) {
            $http->check($path, $status, [], ['Sofa &lt;Oak&gt;']);
            $http->check($path, $status, [], ['Sofa &lt;Oak&gt;'], ['step' => 'apply']);
        }
    }

    $http->fixture('?role=admin');
    [, $headers] = $http->check($action, 405, ['Open a stock adjustment form']);
    stock_ui_require(($headers['allow'] ?? '') === 'POST', 'Method rejection must advertise POST.');
    $http->check($action, 403, ['form security check failed'], [], ['csrf_token' => ['invalid']]);
    $http->check($action, 403, ['form security check failed'], [], ['step' => 'review']);
    $http->check($index, 200, ['aria-current="page"', 'Sofa &lt;Oak&gt;', 'Living &amp; Dining', 'Current Stock', '>10</td>', 'Office Chair', 'Inactive product'], ['Sofa <Oak>']);
    $http->check($index . '?search=%25&status=in', 200, ['Sofa &lt;Oak&gt;'], ['Office Chair']);
    $http->check($index . '?status=out', 200, ['Office Chair', 'Out of stock'], ['Sofa &lt;Oak&gt;']);
    $http->check($index . '?search=missing', 200, ['No products match these filters.']);
    $http->check($base . 'adjust.php', 200, ['Choose a product to adjust'], ['Review adjustment']);
    $http->check($base . 'adjust.php?product_id=44', 404, ['This product could not be found']);
    [$body] = $http->check($adjust, 200, ['id="current-stock" value="10" readonly', 'Sofa &lt;Oak&gt;'], ['name="current_quantity"', 'name="admin_id"']);
    $form = stock_ui_fields($body) + [
        'step' => 'review', 'operation' => 'add', 'quantity' => '5', 'reason' => 'Count <corrected> & verified', 'reference' => 'REF "<5>"',
        'admin_id' => '8', 'current_quantity' => '999', 'quantity_after' => '1004', 'created_at' => '1900-01-01',
    ];
    $http->check($history, 200, ['No stock movements have been recorded yet.', 'Only manual adjustments are recorded while it is off.']);
    foreach (['0', '-1', '1.5', '1e3', '4294967296', ['5']] as $invalidQuantity) {
        $http->check($action, 422, ['Enter a positive whole number'], [], array_replace($form, ['quantity' => $invalidQuantity]));
    }
    $http->check($action, 422, ['This field is required.'], [], array_replace($form, ['reason' => ' ']));
    $http->check($action, 422, ['Select Add stock or Reduce stock.'], [], array_replace($form, ['operation' => 'subtract']));
    $http->check($action, 422, ['Select a valid product'], [], array_replace($form, ['product_id' => '01']));
    $http->check($action, 409, ['does not match the reviewed adjustment'], [], array_replace($form, ['step' => 'apply']));
    $http->check($action, 200, ['There is not enough stock for this reduction.', 'Edit adjustment'], ['Record adjustment'],
        array_replace($form, ['operation' => 'reduce', 'quantity' => '11']));
    [$body] = $http->check($action, 200, ['Expected resulting stock</dt><dd>15', 'Add stock (+5)', 'Count &lt;corrected&gt; &amp; verified'],
        ['1004', 'Count <corrected>', 'name="admin_id"'], $form);
    $reviewed = stock_ui_fields($body);
    stock_ui_require($http->fixture()['movements'] === [], 'Review or rejected requests must not post.');
    $http->check($action, 409, ['does not match the reviewed adjustment'], [],
        array_replace($reviewed, ['step' => 'apply', 'quantity' => '6']));
    $http->fixture('?quantity=12'); // A separate writer changed stock between review and confirmation.
    $apply = $reviewed + ['step' => 'apply', 'admin_id' => '8', 'quantity_after' => '1004', 'created_at' => '1900-01-01'];
    [, $success] = $http->check($action, 303, [], [], $apply);
    stock_ui_require(($success['location'] ?? '') === $history . '?movement_id=1', 'Confirmation must redirect to the resulting movement.');
    $http->check($success['location'], 200, ['Manual Adjustment</td>', '>12</td>', '>17</td>', '>+5</td>', 'Count &lt;corrected&gt; &amp; verified',
        'REF &quot;&lt;5&gt;&quot;', 'Admin &lt;Owner&gt;'], ['1004', '1900-01-01', 'Admin <Owner>']);
    $http->check($success['location'], 200, ['Manual Adjustment</td>']);
    [, $replay] = $http->check($action, 303, [], [], $apply);
    stock_ui_require($replay['location'] === $success['location'], 'Replay must return the same movement.');
    $state = $http->fixture();
    stock_ui_require(count($state['movements']) === 1 && $state['products'][1]['stock_quantity'] === 17, 'Refresh or replay changed stock twice.');
    $movement = reset($state['movements']);
    stock_ui_require($movement['actor_user_id'] === '7' && $movement['created_at'] === '2026-11-19 09:00:00', 'Attribution or timestamp came from the browser.');
    [$body] = $http->check($action, 200, ['Add stock (+6)'], [], array_replace($form, ['quantity' => '6']));
    $http->check($action, 409, ['already used for a different adjustment'], [], stock_ui_fields($body) + ['step' => 'apply']);

    [$body] = $http->check($adjust, 200, ['id="current-stock" value="17" readonly']);
    $reduce = stock_ui_fields($body) + ['step' => 'review', 'operation' => 'reduce', 'quantity' => '3', 'reason' => 'Damaged items'];
    [$body] = $http->check($action, 200, ['Expected resulting stock</dt><dd>14', 'Reduce stock (-3)'], [], $reduce);
    $confirmReduce = stock_ui_fields($body) + ['step' => 'apply'];
    $http->fixture('?quantity=2');
    $http->check($action, 422, ['There is not enough current stock', 'id="current-stock" value="2" readonly'], [], $confirmReduce);
    $state = $http->fixture();
    stock_ui_require(count($state['movements']) === 1 && $state['products'][1]['stock_quantity'] === 2, 'Insufficient stock must not post.');
    $http->fixture('?quantity=17&commit=ambiguous');
    [, $success] = $http->check($action, 303, [], [], $confirmReduce);
    $http->check($success['location'], 200, ['>17</td>', '>14</td>', '>Stock Out</td>', '>-3</td>', 'Damaged items']);
    $http->check($history . '?product_id=1&from=2026-11-19&to=2026-11-19', 200, ['Damaged items', 'Count &lt;corrected&gt;']);
    $http->check($history . '?product_id=2', 200, ['No stock movements match this view.'], ['Damaged items']);
    $http->check($history . '?from=2026-11-20&to=2026-11-19', 200, ['Choose a valid product and date range.'], ['Damaged items']);

    $http->fixture('?role=admin&seed=1');
    $http->check($history, 200, ['Page 1 of 2', 'Fixture reason 21', 'Historical &lt;sofa&gt;', 'Admin &lt;Snapshot&gt;', 'role="table"', 'aria-label="Stock movement history"'],
        ['>Fixture reason 1</td>']);
    $http->check($history . '?from=2026-11-18&to=2026-11-18&page=2', 200, ['Page 2 of 2', '>Fixture reason 1</td>', 'from=2026-11-18&amp;to=2026-11-18&amp;page=1'],
        ['Fixture reason 21']);
    $http->check($history . '?product_id=1', 200, ['Fixture reason 21'], ['Page 1 of 2', '>Fixture reason 1</td>']);

    $http->fixture('?role=admin');
    [$body] = $http->check($adjust, 200, ['Review adjustment']);
    $form = stock_ui_fields($body) + ['step' => 'review', 'operation' => 'add', 'quantity' => '5', 'reason' => 'Physical count'];
    [$body] = $http->check($action, 200, ['Record adjustment'], [], $form);
    $confirm = stock_ui_fields($body) + ['step' => 'apply'];
    $http->fixture('?commit=insert_failure');
    $http->check($action, 503, ['The adjustment could not be recorded'], ['Fixture insert failed'], $confirm);
    $state = $http->fixture();
    stock_ui_require($state['movements'] === [] && $state['products'][1]['stock_quantity'] === 10, 'A failed movement insert must roll back the product update.');
    $http->fixture('?commit=unconfirmed');
    [$body] = $http->check($action, 503, ['Check this adjustment', 'has not confirmed this adjustment'], ['Record adjustment'], $confirm);
    $lookup = stock_ui_fields($body) + ['step' => 'lookup'];
    stock_ui_require($lookup['operation_id'] === $confirm['operation_id'], 'Unknown outcomes must preserve the operation ID.');
    $http->check($action, 503, ['Check this adjustment'], ['Record adjustment'], $lookup);
    $state = $http->fixture();
    stock_ui_require($state['movements'] === [] && $state['products'][1]['stock_quantity'] === 10, 'Lookup must never apply an adjustment.');
    foreach (['missing' => 'table is missing', 'hidden_table' => 'protections could not be verified', 'hidden_readable' => 'protections could not be verified',
        'hidden_fk' => 'protections could not be verified', 'hidden_check' => 'protections could not be verified',
        'unsafe_fk' => 'schema is incompatible', 'unsafe_origin' => 'schema is incompatible', 'unsafe_balance' => 'schema is incompatible',
        'incompatible' => 'schema is incompatible', 'provenance_pending' => 'upgrade is incomplete'] as $mode => $message) {
        $http->fixture('?schema=' . $mode);
        $http->check($index, 200, [$message, '>10</td>'], ['Adjust stock for', 'Fixture-only detail']);
        $http->check($adjust, 200, [$message], ['Review adjustment']);
        $http->check($history, 200, [$message], ['No stock movements have been recorded yet.']);
        $http->check($action, 503, [$message], ['Record adjustment'], $form);
        $http->check($action, 503, [$message], ['Record adjustment'], $confirm);
    }
    $http->fixture('?schema=ready&delete=1');
    $http->check($action, 404, ['This product could not be found'], [], $confirm);
    stock_ui_require($http->fixture()['movements'] === [], 'A deleted product or unavailable schema must not post.');
    [$status, $body] = $http->request($index, null, '; stock_fixture_db_down=1');
    stock_ui_require($status === 503 && str_contains($body, 'Service Unavailable') && !str_contains($body, 'Fixture connection failure'),
        'Bootstrap database failure must produce a controlled 503.');

    $http->fixture('?role=admin&schema=legacy');
    [$page] = $http->check($adjust, 200, ['Review adjustment']);
    $legacyRequest = stock_ui_fields($page) + ['step' => 'review', 'operation' => 'add', 'quantity' => '1', 'reason' => 'Legacy count'];
    [$page] = $http->check($action, 200, ['Record adjustment'], [], $legacyRequest);
    $legacyApply = stock_ui_fields($page) + ['step' => 'apply'];
    [, $headers] = $http->check($action, 303, [], [], $legacyApply);
    $http->check($headers['location'], 200, ['Manual Adjustment</td>', 'Legacy count']);
    $before = $http->fixture();
    $http->fixture('?upgrade_fixture=1');
    [, $replay] = $http->check($action, 303, [], [], $legacyApply);
    $after = $http->fixture();
    $expected = $before['movements'][$legacyApply['operation_id']];
    $expected['actor_user_id'] = $expected['admin_id'];
    $expected['actor_username'] = $expected['admin_username'];
    unset($expected['admin_id'], $expected['admin_username']);
    $expected['origin'] = 'manual_adjustment';
    stock_ui_require($replay['location'] === $headers['location'] && $after['movements'] === [$legacyApply['operation_id'] => $expected] &&
        $after['products'] === $before['products'] && $after['accounts'] === $before['accounts'] && $after['orders'] === [],
        'A migrated legacy movement must preserve its identity, fingerprint, quantity and actor and replay without side effects.');
}

function stock_ui_migration_tests(): void
{
    $database = new StockUiPdo();
    $operation = str_repeat('a', 64);
    $movement = [
        'id' => 42, 'admin_id' => 7, 'admin_username' => 'Historical admin', 'product_id' => 1,
        'quantity_before' => 8, 'quantity_after' => 10, 'delta' => 2, 'reason' => 'Physical count', 'reference' => null,
        'operation_id' => $operation, 'request_hash' => str_repeat('b', 64), 'created_at' => '2026-11-17 08:00:00',
    ];
    $_SESSION['fixture'] = ['schema' => 'legacy', 'movements' => [$operation => $movement],
        'accounts' => [7 => ['id' => 7, 'username' => 'Renamed admin']], 'products' => [1 => ['id' => 1, 'stock_quantity' => 10]]];
    $legacy = $_SESSION['fixture'];
    stock_ui_require(stock_migration_state($database) === 'legacy' && stock_provenance_rows_valid($database, 'legacy'),
        'A valid legacy movement must pass upgrade preflight.');
    foreach (['quantity_after' => 9, 'admin_id' => 99, 'product_id' => 99, 'delta' => 0, 'reason' => ' ', 'request_hash' => 'invalid'] as $field => $bad) {
        $_SESSION['fixture']['movements'][$operation][$field] = $bad;
        stock_ui_require(!stock_provenance_rows_valid($database, 'legacy'), 'Migration preflight should refuse invalid ' . $field);
        $_SESSION['fixture'] = $legacy;
    }
    stock_ui_require(stock_provenance_migrate($database, 'legacy', false) === 0 && $_SESSION['fixture'] === $legacy,
        'The upgrade check must leave its input unchanged.');
    $upgrade = stock_provenance_statements(dirname(__DIR__) . '/database/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE);
    $database->exec($upgrade[0]); // Model the state after interruption between the ALTER statements.
    stock_ui_require(stock_migration_state($database) === 'provenance_pending' && stock_schema_state($database) === 'provenance_pending',
        'The temporary origin default must prevent runtime readiness.');
    stock_ui_require(stock_provenance_migrate($database, 'provenance_pending', true) === 0 && stock_migration_state($database) === 'ready',
        'A verified interrupted upgrade must be able to resume at default removal.');
    $final = $_SESSION['fixture'];
    $expected = $movement;
    unset($expected['admin_id'], $expected['admin_username']);
    $expected += ['actor_user_id' => 7, 'actor_username' => 'Historical admin', 'origin' => 'manual_adjustment'];
    stock_ui_require($final['movements'] === [$operation => $expected] && $final['products'] === $legacy['products'] &&
        $final['accounts'] === $legacy['accounts'], 'Offline migration model must preserve the original movement and parents.');
    stock_ui_require(stock_provenance_migrate($database, 'ready', true) === 0 && $_SESSION['fixture'] === $final,
        'Re-running the provenance upgrade on the final schema must be a no-op.');

    // The fixture PDO throws on any unexpected DDL, so an unchanged fixture proves no ALTER was attempted.
    foreach (['missing' => 'missing', 'hidden_table' => 'unverified', 'incompatible' => 'incompatible',
        'unsafe_origin' => 'incompatible', 'unsafe_fk' => 'incompatible', 'unsafe_balance' => 'incompatible'] as $schema => $state) {
        $_SESSION['fixture'] = ['schema' => $schema] + $legacy;
        $snapshot = $_SESSION['fixture'];
        stock_ui_require(stock_migration_state($database) === $state, "Fixture schema $schema must inspect as $state.");
        foreach ([false, true] as $apply) {
            stock_ui_require(stock_provenance_migrate($database, $state, $apply) === 1 && $_SESSION['fixture'] === $snapshot,
                "The provenance upgrade must refuse $schema without changes.");
        }
    }
    foreach (['unsupported_runtime', 'incompatible_parents', 'unverified'] as $state) {
        $_SESSION['fixture'] = $legacy;
        stock_ui_require(stock_provenance_migrate($database, $state, true) === 1 && $_SESSION['fixture'] === $legacy,
            "The provenance upgrade must refuse $state without changes.");
    }
    $_SESSION['fixture'] = $legacy;
    $_SESSION['fixture']['movements'][$operation]['quantity_after'] = 9;
    $snapshot = $_SESSION['fixture'];
    stock_ui_require(stock_provenance_migrate($database, 'legacy', true) === 1 && $_SESSION['fixture'] === $snapshot,
        'Apply must refuse invalid legacy rows before any ALTER.');
    foreach (['origin' => 'checkout', 'actor_user_id' => 99] as $field => $bad) {
        $_SESSION['fixture'] = array_replace($final, ['schema' => 'provenance_pending']);
        $_SESSION['fixture']['movements'][$operation][$field] = $bad;
        $snapshot = $_SESSION['fixture'];
        stock_ui_require(stock_migration_state($database) === 'provenance_pending' &&
            stock_provenance_migrate($database, 'provenance_pending', true) === 1 && $_SESSION['fixture'] === $snapshot,
            "Resuming a staged upgrade must refuse rows with an invalid $field and keep the temporary default.");
    }
    // Model a schema change between inspection and DDL: the ALTER fails and nothing is repaired automatically.
    $_SESSION['fixture'] = array_replace($legacy, ['schema' => 'incompatible', 'movements' => []]);
    $snapshot = $_SESSION['fixture'];
    stock_ui_require(stock_provenance_migrate($database, 'legacy', true) === 1 && $_SESSION['fixture'] === $snapshot,
        'A failed ALTER must report an incomplete upgrade without further DDL.');
    unset($_SESSION['fixture']);
}

function stock_ui_main(array $arguments): void
{
    $source = dirname(__DIR__);
    require_once $source . '/app/stock.php';
    require_once $source . '/app/schema_compat.php';
    require_once __DIR__ . '/test-stock-adjustments.php';
    stock_test_schema_statements('schema');
    fwrite(STDOUT, "PASS fresh stock DDL matches the offline projection of the original migration and provenance upgrade.\n");
    stock_ui_migration_tests();
    fwrite(STDOUT, "PASS offline migration preflight, preserved rows, interrupted upgrade and repeat invocation.\n");

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'furnishme-stock-ui-' . bin2hex(random_bytes(8));
    stock_ui_require(mkdir($root, 0700), 'Could not create a temporary fixture directory.');
    $server = null;
    try {
        foreach ([
            'app/config.php', 'app/session.php', 'app/session_bootstrap.php', 'app/abuse.php', 'app/auth.php', 'app/bootstrap.php', 'app/request_size.php', 'app/csrf.php', 'app/url.php', 'app/stock.php', 'app/schema_compat.php',
            'deployment/web-errors.php',
            'app/account_identity.php', 'app/product_image.php', 'app/product_validation.php', 'app/cart.php', 'app/orders.php', 'app/contact.php',
            'app/refunds.php', 'app/cashbook_money.php',
            'components/admin_sidebar.php', 'components/favicon.php', 'components/logout_confirmation.php',
            'public/errors/403.php', 'public/css/style.css', 'public/css/admin.css', 'public/css/logout-confirmation.css',
            'components/header.php', 'components/navbar.php', 'components/footer.php', 'components/css.php', 'components/js.php',
            'public/checkout.php', 'public/admin/orders/action.php', 'public/admin/products/edit.php', 'public/admin/products/create.php',
            'scripts/migrate-stock-movements.php', 'database/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE,
            'public/js/admin-sidebar.js', 'public/js/logout-confirmation.js', 'public/js/script.js',
            'public/static/brand/furnishme-logo-walnut.png', 'public/static/brand/furnishme-mark-walnut.png',
        ] as $file) {
            stock_ui_copy($source . '/' . $file, $root . '/' . $file);
        }
        foreach (glob($source . '/public/admin/stock/*.php') as $file) {
            stock_ui_copy($file, $root . '/public/admin/stock/' . basename($file));
        }
        stock_ui_copy(__FILE__, $root . '/router.php');
        stock_ui_copy(__DIR__ . '/fixtures/stock-commerce.php', $root . '/fixtures/stock-commerce.php');
        mkdir($root . '/config', 0700);
        mkdir($root . '/sessions', 0700);
        file_put_contents($root . '/config/config.local.php', <<<'PHP'
<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
return ['APP_BASE_PATH' => '', 'STOCK_AUTO_MOVEMENTS_ENABLED' => $_SESSION['fixture']['track'] ?? false];
PHP
        );
        file_put_contents($root . '/app/database.php', <<<'PHP'
<?php
function createDatabaseConnection(array $config): PDO
{
    if (isset($_COOKIE['stock_fixture_db_down'])) {
        throw new PDOException('Fixture connection failure.');
    }
    return new StockUiPdo();
}
PHP
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        stock_ui_require(is_resource($socket), 'Could not reserve a loopback port.');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([
            PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'display_errors=0',
            '-S', $address, '-t', $root . '/public', $root . '/router.php',
        ], [0 => ['pipe', 'r'], 1 => ['file', $root . '/http.log', 'a'], 2 => ['file', $root . '/http.log', 'a']], $pipes, $root);
        stock_ui_require(is_resource($server), 'Could not start the PHP fixture server.');
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $probe = @stream_socket_client('tcp://' . $address, $code, $error, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                break;
            }
            usleep(100000);
        }
        stock_ui_require($attempt < 50, 'PHP fixture server did not start.');
        $origin = 'http://' . $address;
        stock_ui_http_tests(new StockUiHttp($origin));
        fwrite(STDOUT, "PASS offline HTTP routes, stock service integration and schema availability states.\n");
        stock_commerce_http_tests(new StockUiHttp($origin));
        fwrite(STDOUT, "PASS offline checkout, cancellation, Product Edit and Product Create provenance and rollback.\n");

        if (isset($arguments[1])) {
            $browser = proc_open([
                $arguments[1], '--headless=new', '--disable-gpu', '--no-first-run', '--no-proxy-server',
                '--disable-background-networking', '--host-resolver-rules=MAP fonts.googleapis.com ~NOTFOUND',
                '--virtual-time-budget=5000', '--dump-dom', '--user-data-dir=' . $root . '/browser',
                $origin . '/__stock_fixture?role=admin&seed=1&mobile=1',
            ], [0 => ['pipe', 'r'], 1 => ['file', $root . '/browser.html', 'w'], 2 => ['file', $root . '/browser.log', 'w']], $browserPipes, $root);
            stock_ui_require(is_resource($browser), 'Could not start the headless browser.');
            fclose($browserPipes[0]);
            $browserStatus = proc_close($browser);
            $browserDom = file_get_contents($root . '/browser.html');
            preg_match('/<p id="result">([^<]+)/', $browserDom, $result);
            stock_ui_require($browserStatus === 0 && ($result[1] ?? '') === 'PASS stock responsive layout',
                'Responsive browser fixture failed: ' . ($result[1] ?? 'no layout result'));
            fwrite(STDOUT, "PASS 360px and 1280px table containment and adjustment-form layout in Chromium.\n");
        }
    } catch (Throwable $exception) {
        $log = $root . '/http.log';
        if (is_file($log)) {
            foreach (file($log) as $line) {
                if (str_contains($line, 'PHP Fatal') || str_contains($line, 'PHP Warning') || str_contains($line, 'Product update failed')) {
                    fwrite(STDERR, $line);
                }
            }
        }
        throw $exception;
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        stock_ui_cleanup($root);
    }
}

try {
    stock_ui_main($argv);
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL ' . $exception->getMessage() . "\n");
    exit(1);
}
