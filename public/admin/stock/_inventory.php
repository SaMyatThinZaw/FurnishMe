<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../app/stock.php';
require_once __DIR__ . '/../../../app/schema_compat.php';

const ADMIN_STOCK_STATUSES = ['' => 'All stock', 'in' => 'In stock', 'out' => 'Out of stock'];
const ADMIN_STOCK_OPERATIONS = ['add' => 'Add stock', 'reduce' => 'Reduce stock'];
const ADMIN_STOCK_HISTORY_PAGE_SIZE = 20;

function admin_stock_schema_state(PDO $pdo, ?string $state = null): string
{
    $state ??= stock_schema_state($pdo);
    if (!in_array($state, ['incompatible', 'incompatible_parents'], true)) {
        return $state;
    }

    try {
        // Metadata may omit a table for a restricted account. Probe it without reading rows.
        $pdo->query('SELECT 1 FROM stock_movements LIMIT 0');
    } catch (PDOException $exception) {
        return ($exception->errorInfo[0] ?? '') === '42S02' && (int) ($exception->errorInfo[1] ?? 0) === 1146
            ? 'missing'
            : 'unverified';
    } catch (Throwable) {
        return 'unverified';
    }

    // This refines the notice only. The service's readiness result still governs posting.
    try {
        return admin_stock_schema_diagnostic(schema_metadata($pdo, ['users', 'products', 'stock_movements']));
    } catch (Throwable) {
        return 'unverified';
    }
}

function admin_stock_schema_diagnostic(array $meta): string
{
    $contract = schema_contract();
    $contract['users']['columns']['username'] = schema_column('varchar(100)', false, null, '', ['length' => 100]);

    foreach (['users', 'products', 'stock_movements'] as $table) {
        $spec = $contract[$table];
        $info = $meta['tables'][$table] ?? null;
        if ($info === null) {
            continue;
        }
        if ($info['type'] !== 'BASE TABLE' || strcasecmp($info['engine'], 'InnoDB') !== 0
            || (isset($spec['collation']) && $info['collation'] !== $spec['collation'])) {
            return 'incompatible';
        }
        foreach ($spec['columns'] as $name => $expected) {
            $column = $meta['columns'][$table][$name] ?? null;
            if ($column !== null && !schema_column_matches($column, $expected)) {
                return 'incompatible';
            }
        }
        foreach (['PRIMARY' => $spec['primary']] + $spec['unique'] + $spec['indexes'] as $name => $columns) {
            $index = $meta['indexes'][$table][$name] ?? null;
            if ($index !== null && !schema_index_matches($index, $columns, !isset($spec['indexes'][$name]))) {
                return 'incompatible';
            }
        }
        foreach ($spec['foreign_keys'] as $name => $expected) {
            $key = $meta['foreign_keys'][$table][$name] ?? null;
            if ($key !== null && isset($key['update_rule'], $key['delete_rule'])
                && !in_array('', array_merge($key['ref_schemas'], $key['ref_tables'], [$key['update_rule'], $key['delete_rule']]), true)
                && !schema_foreign_key_matches($key, $expected, $meta['schema'])) {
                return 'incompatible';
            }
        }
        foreach ($spec['checks'] ?? [] as $name => $expression) {
            $clauses = $meta['check_clauses'][$table][$name] ?? [];
            if (count($clauses) === 1 && is_string($clauses[0]) && $clauses[0] !== ''
                && schema_normalize_stock_check($clauses[0]) !== schema_normalize_stock_check($expression)) {
                return 'incompatible';
            }
        }
    }

    return 'unverified';
}

function admin_stock_products(PDO $pdo, string $search, string $status): array
{
    $conditions = [];
    $params = [];
    if ($search !== '') {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $conditions[] = "(p.name LIKE :name ESCAPE '!' OR p.sku LIKE :sku ESCAPE '!')";
        $params = ['name' => $like, 'sku' => $like];
    }
    if ($status === 'in') {
        $conditions[] = 'p.stock_quantity > 0';
    } elseif ($status === 'out') {
        $conditions[] = 'p.stock_quantity = 0';
    }
    $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    $statement = $pdo->prepare(
        'SELECT p.id, p.name, p.sku, p.stock_quantity, p.is_active, c.name AS category_name
         FROM products p LEFT JOIN categories c ON c.id = p.category_id'
        . $where . ' ORDER BY p.name, p.id'
    );
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function admin_stock_product(PDO $pdo, string $productId): ?array
{
    $statement = $pdo->prepare('SELECT id, name, sku, stock_quantity FROM products WHERE id = :id');
    $statement->execute(['id' => $productId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function admin_stock_date($value): ?string
{
    if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
        return null;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $value));

    return checkdate($month, $day, $year) ? $value : null;
}

function admin_stock_history(PDO $pdo, array $filters, int $requestedPage, bool $legacy = false): array
{
    $conditions = [];
    $params = [];
    foreach ([
        'movement_id' => 'id = :movement_id',
        'product_id' => 'product_id = :product_id',
        'from' => 'created_at >= :from',
        'to' => 'created_at <= :to',
    ] as $field => $condition) {
        if (isset($filters[$field])) {
            $conditions[] = $condition;
            $params[$field] = $filters[$field] . (['from' => ' 00:00:00', 'to' => ' 23:59:59'][$field] ?? '');
        }
    }
    $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    $count = $pdo->prepare('SELECT COUNT(*) FROM stock_movements' . $where);
    $count->execute($params);
    $pages = max(1, (int) ceil((int) $count->fetchColumn() / ADMIN_STOCK_HISTORY_PAGE_SIZE));
    $page = min($requestedPage, $pages);

    $attribution = $legacy
        ? "admin_id AS actor_user_id, admin_username AS actor_username, 'manual_adjustment' AS origin"
        : 'actor_user_id, actor_username, origin';
    $statement = $pdo->prepare(
        "SELECT id, product_name, sku, {$attribution}, delta, quantity_before, quantity_after, reason, reference, created_at
         FROM stock_movements" . $where . ' ORDER BY created_at DESC, id DESC'
        . ' LIMIT ' . ADMIN_STOCK_HISTORY_PAGE_SIZE . ' OFFSET ' . (($page - 1) * ADMIN_STOCK_HISTORY_PAGE_SIZE)
    );
    $statement->execute($params);

    return ['rows' => $statement->fetchAll(PDO::FETCH_ASSOC), 'page' => $page, 'pages' => $pages];
}

function admin_stock_form_input(array $post): array
{
    return array_intersect_key($post, array_flip(['product_id', 'operation', 'quantity', 'reason', 'reference', 'operation_id']))
        + ['reference' => ''];
}

function admin_stock_review_token(int $adminId, array $input): string
{
    $_SESSION['stock_review_key'] ??= stock_generate_operation_id();

    return hash_hmac(
        'sha256',
        $input['operation_id'] . ':' . stock_adjustment_fingerprint($adminId, $input),
        $_SESSION['stock_review_key']
    );
}
