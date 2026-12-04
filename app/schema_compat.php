<?php

/** Compatibility checks of live information_schema metadata against the tracked SQL contract. */

function schema_column(string $type, bool $nullable = false, ?string $default = null, string $extra = '', array $options = []): array
{
    return [
        'type' => $type,
        'nullable' => $nullable,
        'default' => $default,
        'extra' => $extra,
        'length' => $options['length'] ?? null,
        'collation' => $options['collation'] ?? null,
    ];
}

/** Mirrors the tracked SQL; parent tables only list the columns commerce and auth queries rely on. */
function schema_contract(string $stockVersion = 'final'): array
{
    $id = schema_column('int unsigned', false, null, 'auto_increment');
    $uint = schema_column('int unsigned');
    $flag = schema_column('tinyint', false, '1');
    $createdAt = schema_column('timestamp', false, 'current_timestamp');
    $updatedAt = schema_column('timestamp', false, 'current_timestamp', 'on update current_timestamp');
    $uniqueText = ['collation' => 'utf8mb4_general_ci'];
    $parent = static function (array $columns): array {
        return [
            'exhaustive' => false,
            'columns' => $columns,
            'primary' => ['id'],
            'unique' => [],
            'indexes' => [],
            'foreign_keys' => [],
        ];
    };

    $legacyStock = $stockVersion === 'legacy';
    $actorId = $legacyStock ? 'admin_id' : 'actor_user_id';
    $actorUsername = $legacyStock ? 'admin_username' : 'actor_username';
    $contract = [
        'users' => $parent([
            'id' => $id,
            'role' => schema_column("enum('admin','customer')", false, 'customer'),
            'is_active' => $flag,
        ]),
        'categories' => $parent([
            'id' => $id,
            'name' => schema_column('varchar(120)'),
            'is_active' => $flag,
        ]),
        'products' => $parent([
            'id' => $id,
            'category_id' => $uint,
            'sku' => schema_column('varchar(50)'),
            'name' => schema_column('varchar(180)'),
            'slug' => schema_column('varchar(200)'),
            'price' => schema_column('decimal(10,2)'),
            'image_path' => schema_column('varchar(255)', true),
            'stock_quantity' => schema_column('int unsigned', false, '0'),
            'is_active' => $flag,
        ]),
        'orders' => [
            'exhaustive' => true,
            'columns' => [
                'id' => $id,
                'order_reference' => schema_column('varchar(40)', false, null, '', $uniqueText),
                'user_id' => $uint,
                'recipient_name' => schema_column('varchar(180)'),
                'phone_number' => schema_column('varchar(50)'),
                'delivery_address' => schema_column('text'),
                'delivery_notes' => schema_column('text', true),
                'currency' => schema_column('char(3)', false, 'USD'),
                'order_total' => schema_column('decimal(12,2)'),
                'payment_method' => schema_column("enum('cash_on_delivery')", false, 'cash_on_delivery'),
                'status' => schema_column("enum('pending','processing','completed','cancelled')", false, 'pending'),
                'checkout_token' => schema_column('char(64)', false, null, '', $uniqueText),
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ],
            'primary' => ['id'],
            'unique' => [
                'uq_orders_reference' => ['order_reference'],
                'uq_orders_checkout_token' => ['checkout_token'],
            ],
            'indexes' => [
                'idx_orders_user_created' => ['user_id', 'created_at'],
                'idx_orders_status_created' => ['status', 'created_at'],
            ],
            'foreign_keys' => [
                'fk_orders_user' => [['user_id'], 'users', ['id']],
            ],
        ],
        'order_items' => [
            'exhaustive' => true,
            'columns' => [
                'id' => $id,
                'order_id' => $uint,
                'product_id' => $uint,
                'product_name' => schema_column('varchar(180)'),
                'sku' => schema_column('varchar(50)'),
                'unit_price' => schema_column('decimal(10,2)'),
                'quantity' => $uint,
                'line_total' => schema_column('decimal(12,2)'),
                'created_at' => $createdAt,
            ],
            'primary' => ['id'],
            'unique' => [
                'uq_order_items_order_product' => ['order_id', 'product_id'],
            ],
            'indexes' => [
                'idx_order_items_order_id' => ['order_id'],
                'idx_order_items_product_id' => ['product_id'],
            ],
            'foreign_keys' => [
                'fk_order_items_order' => [['order_id'], 'orders', ['id']],
                'fk_order_items_product' => [['product_id'], 'products', ['id']],
            ],
        ],
        'order_payments' => [
            'exhaustive' => true,
            'columns' => [
                'id' => $id,
                'order_id' => $uint,
                'receipt_reference' => schema_column('varchar(40)', false, null, '', $uniqueText),
                'amount' => schema_column('decimal(12,2)'),
                'currency' => schema_column('char(3)', false, 'USD'),
                'payment_method' => schema_column("enum('cash_on_delivery')", false, 'cash_on_delivery'),
                'recorded_by' => $uint,
                'paid_at' => $createdAt,
            ],
            'primary' => ['id'],
            'unique' => [
                'uq_order_payments_order_id' => ['order_id'],
                'uq_order_payments_receipt_reference' => ['receipt_reference'],
            ],
            'indexes' => [
                'idx_order_payments_order_paid_at' => ['order_id', 'paid_at'],
            ],
            'foreign_keys' => [
                'fk_order_payments_order' => [['order_id'], 'orders', ['id']],
                'fk_order_payments_recorded_by' => [['recorded_by'], 'users', ['id']],
            ],
        ],
        'stock_movements' => [
            'exhaustive' => true,
            'collation' => 'utf8mb4_general_ci',
            'columns' => [
                'id' => $id,
                'product_id' => $uint,
                $actorId => $uint,
                'product_name' => schema_column('varchar(180)', false, null, '', ['length' => 180]),
                'sku' => schema_column('varchar(50)', false, null, '', ['length' => 50]),
                $actorUsername => schema_column('varchar(100)', false, null, '', ['length' => 100]),
                'delta' => schema_column('bigint'),
                'quantity_before' => $uint,
                'quantity_after' => $uint,
                'reason' => schema_column('varchar(255)', false, null, '', ['length' => 255]),
                'reference' => schema_column('varchar(255)', true, null, '', ['length' => 255]),
                'operation_id' => schema_column('char(64)', false, null, '', ['length' => 64, 'collation' => 'utf8mb4_bin']),
                'request_hash' => schema_column('char(64)', false, null, '', ['length' => 64, 'collation' => 'utf8mb4_bin']),
                'created_at' => $createdAt,
            ],
            'primary' => ['id'],
            'unique' => [
                'uq_stock_movements_operation' => ['operation_id'],
            ],
            'indexes' => [
                'idx_stock_movements_product_id' => ['product_id', 'id'],
                'idx_stock_movements_' . $actorId => [$actorId],
            ],
            'foreign_keys' => [
                'fk_stock_movements_product' => [['product_id'], 'products', ['id']],
                ($legacyStock ? 'fk_stock_movements_admin' : 'fk_stock_movements_actor_user') => [[$actorId], 'users', ['id']],
            ],
            'checks' => [
                'ck_stock_movements_delta' => 'delta BETWEEN -4294967295 AND 4294967295 AND delta <> 0',
                'ck_stock_movements_balance' => 'CAST(quantity_after AS SIGNED) = CAST(quantity_before AS SIGNED) + delta',
                'ck_stock_movements_reason' => 'CHAR_LENGTH(TRIM(reason)) BETWEEN 1 AND 255',
            ],
        ],
        'contact_messages' => [
            'exhaustive' => true,
            'columns' => [
                'id' => $id,
                'sender_name' => schema_column('varchar(100)', false, null, '', ['length' => 100]),
                'sender_email' => schema_column('varchar(190)', false, null, '', ['length' => 190]),
                'phone_number' => schema_column('varchar(32)', true, null, '', ['length' => 32]),
                'subject' => schema_column('varchar(180)', false, null, '', ['length' => 180]),
                // MariaDB 10.4 reports TEXT as 65535 and an ENUM as its longest member length.
                'message_body' => schema_column('text', false, null, '', ['length' => 65535]),
                'status' => schema_column("enum('new','read','archived')", false, 'new', '', ['length' => 8]),
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ],
            'primary' => ['id'],
            'unique' => [],
            'indexes' => [
                'idx_contact_messages_status_created' => ['status', 'created_at'],
                'idx_contact_messages_email' => ['sender_email'],
                'idx_contact_messages_subject' => ['subject'],
            ],
            'foreign_keys' => [],
        ],
    ];
    if (!$legacyStock) {
        $contract['stock_movements']['columns']['origin'] = schema_column(
            'varchar(20)',
            false,
            $stockVersion === 'pending' ? 'manual_adjustment' : null,
            '',
            ['length' => 20, 'collation' => 'utf8mb4_nopad_bin']
        );
        $contract['stock_movements']['checks']['ck_stock_movements_origin'] =
            "origin IN ('manual_adjustment','checkout','cancellation','admin_stock_edit','product_create')";
    }

    return $contract;
}

/** Reads fresh metadata on every call; results must not be cached across requests. */
function schema_metadata(PDO $pdo, array $tables): array
{
    foreach ($tables as $table) {
        if (!is_string($table) || preg_match('/\A[a-z_]+\z/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid table name for schema inspection.');
        }
    }
    $list = "'" . implode("', '", $tables) . "'";

    $meta = [
        'schema' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'tables' => [],
        'columns' => [],
        'indexes' => [],
        'foreign_keys' => [],
        'checks' => [],
    ];

    $rows = $pdo->query(
        "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $meta['tables'][$row['TABLE_NAME']] = [
            'type' => (string) $row['TABLE_TYPE'],
            'engine' => (string) ($row['ENGINE'] ?? ''),
            'collation' => (string) ($row['TABLE_COLLATION'] ?? ''),
        ];
    }

    $rows = $pdo->query(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
                NUMERIC_PRECISION, NUMERIC_SCALE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $meta['columns'][$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
    }

    $rows = $pdo->query(
        "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $index = &$meta['indexes'][$row['TABLE_NAME']][$row['INDEX_NAME']];
        $index['non_unique'][] = (int) $row['NON_UNIQUE'];
        $index['types'][] = strtoupper((string) $row['INDEX_TYPE']);
        $index['parts'][(int) $row['SEQ_IN_INDEX']] = [$row['COLUMN_NAME'], $row['SUB_PART']];
        unset($index);
    }

    $rows = $pdo->query(
        "SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION,
                REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})
           AND REFERENCED_TABLE_NAME IS NOT NULL"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $foreignKey = &$meta['foreign_keys'][$row['TABLE_NAME']][$row['CONSTRAINT_NAME']];
        $position = (int) $row['ORDINAL_POSITION'];
        $foreignKey['columns'][$position] = $row['COLUMN_NAME'];
        $foreignKey['ref_columns'][$position] = $row['REFERENCED_COLUMN_NAME'];
        $foreignKey['ref_schemas'][] = (string) $row['REFERENCED_TABLE_SCHEMA'];
        $foreignKey['ref_tables'][] = (string) $row['REFERENCED_TABLE_NAME'];
        unset($foreignKey);
    }

    $rows = $pdo->query(
        "SELECT TABLE_NAME, CONSTRAINT_NAME, UNIQUE_CONSTRAINT_SCHEMA, REFERENCED_TABLE_NAME,
                UPDATE_RULE, DELETE_RULE
         FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $table = $row['TABLE_NAME'];
        if (!isset($meta['foreign_keys'][$table][$row['CONSTRAINT_NAME']])) {
            continue;
        }
        $foreignKey = &$meta['foreign_keys'][$table][$row['CONSTRAINT_NAME']];
        $foreignKey['ref_schemas'][] = (string) $row['UNIQUE_CONSTRAINT_SCHEMA'];
        $foreignKey['ref_tables'][] = (string) $row['REFERENCED_TABLE_NAME'];
        $foreignKey['update_rule'] = strtoupper(trim((string) $row['UPDATE_RULE']));
        $foreignKey['delete_rule'] = strtoupper(trim((string) $row['DELETE_RULE']));
        unset($foreignKey);
    }

    $rows = $pdo->query(
        "SELECT TABLE_NAME, CONSTRAINT_NAME
         FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ({$list})
           AND CONSTRAINT_TYPE = 'CHECK'"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $meta['checks'][$row['TABLE_NAME']][] = $row['CONSTRAINT_NAME'];
    }

    if (in_array('stock_movements', $tables, true) && ($meta['checks']['stock_movements'] ?? []) !== []) {
        $rows = $pdo->query(
            "SELECT * FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME IN (
                 SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements'
                   AND CONSTRAINT_TYPE = 'CHECK'
             )"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            // Some MariaDB versions omit TABLE_NAME; duplicate names then remain ambiguous and fail closed.
            if (isset($row['TABLE_NAME']) && $row['TABLE_NAME'] !== 'stock_movements') {
                continue;
            }
            $meta['check_clauses']['stock_movements'][$row['CONSTRAINT_NAME']][] = $row['CHECK_CLAUSE'];
        }
    }

    return $meta;
}

function schema_normalize_type(string $type): string
{
    $type = trim($type);
    if (strncasecmp($type, 'enum(', 5) === 0) {
        return 'enum' . substr($type, 4);
    }
    $type = strtolower($type);
    $normalized = preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type);

    return $normalized === null ? $type : $normalized;
}

function schema_normalize_default($default): ?string
{
    if ($default === null) {
        return null;
    }
    $default = trim((string) $default);
    if (strcasecmp($default, 'NULL') === 0) {
        return null;
    }
    if (preg_match("/\A'(.*)'\z/s", $default, $match) === 1) {
        return str_replace("''", "'", $match[1]);
    }
    if (preg_match('/\Acurrent_timestamp(\(\))?\z/i', $default) === 1) {
        return 'current_timestamp';
    }

    return $default;
}

function schema_normalize_extra($extra): string
{
    $extra = strtolower((string) $extra);
    $extra = str_replace(['current_timestamp()', 'default_generated'], ['current_timestamp', ''], $extra);

    return trim((string) preg_replace('/\s+/', ' ', $extra));
}

function schema_column_matches(array $actual, array $expected): bool
{
    preg_match('/\A[a-z]+/', $expected['type'], $type);
    if (
        strtolower((string) $actual['DATA_TYPE']) !== $type[0] ||
        schema_normalize_type((string) $actual['COLUMN_TYPE']) !== $expected['type'] ||
        $actual['IS_NULLABLE'] !== ($expected['nullable'] ? 'YES' : 'NO') ||
        schema_normalize_default($actual['COLUMN_DEFAULT']) !== $expected['default'] ||
        schema_normalize_extra($actual['EXTRA']) !== $expected['extra']
    ) {
        return false;
    }
    if (preg_match('/\Adecimal\((\d+),(\d+)\)\z/', $expected['type'], $decimal) === 1 && (
        (int) ($actual['NUMERIC_PRECISION'] ?? -1) !== (int) $decimal[1] ||
        (int) ($actual['NUMERIC_SCALE'] ?? -1) !== (int) $decimal[2]
    )) {
        return false;
    }
    if ($expected['length'] !== null && (int) ($actual['CHARACTER_MAXIMUM_LENGTH'] ?? -1) !== $expected['length']) {
        return false;
    }
    if (preg_match('/\A(char|varchar|text|enum)\b/', $expected['type']) === 1 && ($actual['CHARACTER_SET_NAME'] ?? null) !== 'utf8mb4') {
        return false;
    }

    return $expected['collation'] === null || ($actual['COLLATION_NAME'] ?? null) === $expected['collation'];
}

/** An unexpected column is tolerated only if application INSERTs can omit it. */
function schema_extra_column_is_harmless(array $column): bool
{
    $extra = schema_normalize_extra($column['EXTRA']);

    return $column['IS_NULLABLE'] === 'YES'
        || schema_normalize_default($column['COLUMN_DEFAULT']) !== null
        || strpos($extra, 'generated') !== false;
}

function schema_index_matches(?array $index, array $columns, bool $unique): bool
{
    if ($index === null) {
        return false;
    }
    foreach ($index['non_unique'] as $nonUnique) {
        if ($nonUnique !== ($unique ? 0 : 1)) {
            return false;
        }
    }
    foreach ($index['types'] as $type) {
        if ($type !== 'BTREE') {
            return false;
        }
    }
    $parts = $index['parts'];
    ksort($parts);
    if (array_keys($parts) !== range(1, count($parts))) {
        return false;
    }
    $actual = [];
    foreach ($parts as [$column, $subPart]) {
        if ($subPart !== null) {
            return false;
        }
        $actual[] = $column;
    }

    return $actual === $columns;
}

function schema_foreign_key_matches(?array $foreignKey, array $expected, string $schema): bool
{
    if ($foreignKey === null || !isset($foreignKey['update_rule'], $foreignKey['delete_rule'])) {
        return false;
    }
    [$columns, $refTable, $refColumns] = $expected;
    $actualColumns = $foreignKey['columns'];
    $actualRefColumns = $foreignKey['ref_columns'];
    ksort($actualColumns);
    ksort($actualRefColumns);
    $restrictive = ['RESTRICT', 'NO ACTION'];

    return array_keys($actualColumns) === range(1, count($columns))
        && array_keys($actualRefColumns) === range(1, count($refColumns))
        && array_values($actualColumns) === $columns
        && array_values($actualRefColumns) === $refColumns
        && array_unique($foreignKey['ref_schemas']) === [$schema]
        && array_unique($foreignKey['ref_tables']) === [$refTable]
        && in_array($foreignKey['update_rule'], $restrictive, true)
        && in_array($foreignKey['delete_rule'], $restrictive, true);
}

function schema_normalize_stock_check(string $clause): string
{
    if (preg_match('/\borigin\b/i', $clause) === 1) {
        // MariaDB may add charset introducers. Keep the binary literals exact.
        if (preg_match('/\A\s*(\(*)\s*(?:`origin`|origin)\s+in\s*\(([^()]*)\)\s*(\)*)\s*\z/i', $clause, $match) !== 1 ||
            strlen($match[1]) !== strlen($match[3])) {
            return $clause;
        }
        $values = [];
        foreach (explode(',', $match[2]) as $literal) {
            if (preg_match("/\\A\\s*(?:_utf8mb[34])?'([a-z_]+)'\\s*\\z/i", $literal, $value) !== 1) {
                return $clause;
            }
            $values[] = $value[1];
        }
        return "origin IN ('" . implode("','", $values) . "')";
    }
    $clause = strtolower(trim($clause));
    $clause = (string) preg_replace('/`([a-z_]+)`/', '$1', $clause);
    $clause = (string) preg_replace('/\bsigned\s+integer\b/', 'signed', $clause);
    $clause = str_replace('!=', '<>', $clause);
    $clause = (string) preg_replace('/([()+<>=-])/', ' $1 ', $clause);
    $clause = trim((string) preg_replace('/\s+/', ' ', $clause));

    // Only these known subexpressions may lose redundant grouping; other grouping stays significant.
    foreach ([
        'delta between - 4294967295 and 4294967295',
        'delta < > 0',
        'cast ( quantity_before as signed ) + delta',
    ] as $part) {
        while (strpos($clause, '( ' . $part . ' )') !== false) {
            $clause = str_replace('( ' . $part . ' )', $part, $clause);
        }
    }
    while (substr($clause, 0, 1) === '(' && substr($clause, -1) === ')') {
        $depth = 0;
        $last = strlen($clause) - 1;
        for ($i = 0; $i < $last; $i++) {
            if ($clause[$i] === '(') {
                $depth++;
            } elseif ($clause[$i] === ')') {
                $depth--;
            }
            if ($depth === 0) {
                return $clause;
            }
        }
        if ($depth !== 1) {
            return $clause;
        }
        $clause = trim(substr($clause, 1, -1));
    }

    return $clause;
}

function schema_stock_checks_match(array $meta, array $expected): bool
{
    $names = $meta['checks']['stock_movements'] ?? [];
    $expectedNames = array_keys($expected);
    sort($names);
    sort($expectedNames);
    if ($names !== $expectedNames) {
        return false;
    }
    $clauses = $meta['check_clauses']['stock_movements'] ?? [];
    foreach ($expected as $name => $expression) {
        if (
            !isset($clauses[$name]) || count($clauses[$name]) !== 1 || !is_string($clauses[$name][0]) ||
            schema_normalize_stock_check($clauses[$name][0]) !== schema_normalize_stock_check($expression)
        ) {
            return false;
        }
    }

    return true;
}

function schema_stock_parents_match(array $meta): bool
{
    return schema_table_matches($meta, 'products')
        && schema_table_matches($meta, 'users')
        && isset($meta['columns']['users']['username'])
        && schema_column_matches(
            $meta['columns']['users']['username'],
            schema_column('varchar(100)', false, null, '', ['length' => 100])
        );
}

function schema_stock_movement_state(PDO $pdo, array $meta): string
{
    if (!schema_stock_parents_match($meta)) {
        return 'incompatible_parents';
    }
    if (!isset($meta['tables']['stock_movements'])) {
        // Restricted metadata alone cannot establish absence.
        try {
            $pdo->query('SELECT 1 FROM stock_movements LIMIT 0');
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? '') === '42S02' && (int) ($exception->errorInfo[1] ?? 0) === 1146) {
                return 'missing';
            }
        }

        return 'unverified';
    }
    if (schema_table_matches($meta, 'stock_movements')) {
        return 'ready';
    }
    if (schema_table_matches($meta, 'stock_movements', 'legacy')) {
        return 'legacy';
    }
    if (schema_table_matches($meta, 'stock_movements', 'pending')) {
        return 'provenance_pending';
    }

    return 'incompatible';
}

function schema_table_matches(array $meta, string $table, string $stockVersion = 'final'): bool
{
    $spec = schema_contract($stockVersion)[$table];
    $info = $meta['tables'][$table] ?? null;
    if ($info === null || $info['type'] !== 'BASE TABLE' || strcasecmp($info['engine'], 'InnoDB') !== 0) {
        return false;
    }
    if (isset($spec['collation']) && ($info['collation'] ?? null) !== $spec['collation']) {
        return false;
    }

    $columns = $meta['columns'][$table] ?? [];
    foreach ($spec['columns'] as $name => $expected) {
        if (!isset($columns[$name]) || !schema_column_matches($columns[$name], $expected)) {
            return false;
        }
    }

    $indexes = $meta['indexes'][$table] ?? [];
    if (!schema_index_matches($indexes['PRIMARY'] ?? null, $spec['primary'], true)) {
        return false;
    }
    foreach ($spec['unique'] as $name => $indexColumns) {
        if (!schema_index_matches($indexes[$name] ?? null, $indexColumns, true)) {
            return false;
        }
    }
    foreach ($spec['indexes'] as $name => $indexColumns) {
        if (!schema_index_matches($indexes[$name] ?? null, $indexColumns, false)) {
            return false;
        }
    }

    $foreignKeys = $meta['foreign_keys'][$table] ?? [];
    foreach ($spec['foreign_keys'] as $name => $expected) {
        if (!schema_foreign_key_matches($foreignKeys[$name] ?? null, $expected, $meta['schema'])) {
            return false;
        }
        $indexed = false;
        foreach ($indexes as $index) {
            ksort($index['parts']);
            $index['parts'] = array_slice($index['parts'], 0, count($expected[0]), true);
            if (schema_index_matches($index, $expected[0], $index['non_unique'][0] === 0)) {
                $indexed = true;
                break;
            }
        }
        if (!$indexed) {
            return false;
        }
    }

    if (!$spec['exhaustive']) {
        return true;
    }
    if ($table === 'stock_movements') {
        if (!schema_stock_checks_match($meta, $spec['checks'])) {
            return false;
        }
    } elseif (($meta['checks'][$table] ?? []) !== []) {
        return false;
    }
    foreach ($columns as $name => $column) {
        if (!isset($spec['columns'][$name]) && !schema_extra_column_is_harmless($column)) {
            return false;
        }
    }
    // Extra unique keys or foreign keys would add write constraints the workflow does not expect.
    foreach ($indexes as $name => $index) {
        if (in_array(0, $index['non_unique'], true) && $name !== 'PRIMARY' && !isset($spec['unique'][$name])) {
            return false;
        }
    }
    foreach (array_keys($foreignKeys) as $name) {
        if (!isset($spec['foreign_keys'][$name])) {
            return false;
        }
    }

    return true;
}

function schema_tables_compatible(PDO $pdo, array $tables): bool
{
    $meta = schema_metadata($pdo, $tables);
    foreach ($tables as $table) {
        if (!schema_table_matches($meta, $table)) {
            return false;
        }
    }

    return true;
}
