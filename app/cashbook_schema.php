<?php

declare(strict_types=1);

require_once __DIR__ . '/schema_compat.php';
require_once __DIR__ . '/cashbook_intent.php';

const CASHBOOK_TABLES = ['cashbooks', 'cashbook_entries'];
const CASHBOOK_SCHEMA_DEPENDENCIES = ['users', 'orders', 'order_payments'];
const CASHBOOK_TRIGGER_BODY = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable'";

function cashbook_schema_contract(): array
{
    $existing = schema_contract();
    $contracts = array_intersect_key($existing, array_flip(CASHBOOK_SCHEMA_DEPENDENCIES));
    $text = static fn (string $type, int $length, bool $nullable = false, ?string $default = null,
        string $collation = 'utf8mb4_general_ci'): array => schema_column(
            "$type($length)", $nullable, $default, '', ['length' => $length, 'collation' => $collation]
        );
    $enum = static fn (array $values, bool $nullable = false): array => schema_column(
        "enum('" . implode("','", $values) . "')", $nullable, null, '', ['collation' => 'utf8mb4_general_ci']
    );
    $fk = static fn (string $column, string $parent): array => [[$column], $parent, ['id']];
    $contracts['users']['columns']['username'] = schema_column('varchar(100)', false, null, '', ['length' => 100]);
    $contracts['cashbooks'] = [
        'exhaustive' => true,
        'collation' => 'utf8mb4_general_ci',
        'columns' => [
            'id' => schema_column('tinyint unsigned', false, '1'),
            'name' => $text('varchar', 80, false, 'Operating Cash'),
            'currency' => $text('char', 3, false, 'USD', 'utf8mb4_bin'),
            'business_timezone' => $text('varchar', 64, false, null, 'utf8mb4_bin'),
            'start_date' => schema_column('date'),
            'start_at_utc' => schema_column('datetime'),
            'created_by' => schema_column('int unsigned'),
            'created_by_username' => $text('varchar', 100),
            'created_at_utc' => schema_column('datetime'),
        ],
        'primary' => ['id'],
        'unique' => [],
        'indexes' => ['idx_cashbooks_created_by' => ['created_by']],
        'foreign_keys' => ['fk_cashbooks_created_by' => $fk('created_by', 'users')],
        'checks' => [
            'ck_cashbooks_singleton' => 'id = 1',
            'ck_cashbooks_currency' => "currency = 'USD'",
            'ck_cashbooks_name' => 'char_length(trim(name)) between 1 and 80',
            'ck_cashbooks_timezone' => 'char_length(trim(business_timezone)) between 1 and 64',
            'ck_cashbooks_creator_name' => 'char_length(trim(created_by_username)) between 1 and 100',
        ],
    ];
    $contracts['cashbook_entries'] = [
        'exhaustive' => true,
        'collation' => 'utf8mb4_general_ci',
        'columns' => [
            'id' => schema_column('int unsigned', false, null, 'auto_increment'),
            'cashbook_id' => schema_column('tinyint unsigned'),
            'entry_type' => $enum(['opening_balance', ...CASHBOOK_ORDINARY_ENTRY_TYPES]),
            'expense_category' => $enum(CASHBOOK_EXPENSE_CATEGORIES, true),
            'direction' => $enum(['in', 'out']),
            'amount' => schema_column('decimal(12,2)'),
            'business_date' => schema_column('date'),
            'description' => $text('varchar', 255),
            'reference' => $text('varchar', 100, true),
            'recorded_by' => schema_column('int unsigned'),
            'recorded_by_username' => $text('varchar', 100),
            'recorded_at_utc' => schema_column('datetime'),
            'reverses_entry_id' => schema_column('int unsigned', true),
            'replaces_entry_id' => schema_column('int unsigned', true),
            'operation_id' => $text('char', 64, false, null, 'utf8mb4_bin'),
            'operation_part' => schema_column('tinyint unsigned', false, '1'),
            'request_hash' => $text('char', 64, false, null, 'utf8mb4_bin'),
            'opening_root_key' => schema_column('tinyint unsigned', true, null, 'stored generated'),
        ],
        'generated' => [
            'opening_root_key' => "case when entry_type = 'opening_balance' and reverses_entry_id is null
                and replaces_entry_id is null then cashbook_id else null end",
        ],
        'primary' => ['id'],
        'unique' => [
            'uq_cashbook_entries_operation' => ['operation_id', 'operation_part'],
            'uq_cashbook_entries_reversal' => ['reverses_entry_id'],
            'uq_cashbook_entries_replacement' => ['replaces_entry_id'],
            'uq_cashbook_entries_opening_root' => ['opening_root_key'],
        ],
        'indexes' => [
            'idx_cashbook_entries_book_date' => ['cashbook_id', 'business_date', 'id'],
            'idx_cashbook_entries_recorded_by' => ['recorded_by'],
        ],
        'foreign_keys' => [
            'fk_cashbook_entries_book' => $fk('cashbook_id', 'cashbooks'),
            'fk_cashbook_entries_admin' => $fk('recorded_by', 'users'),
            'fk_cashbook_entries_reversal' => $fk('reverses_entry_id', 'cashbook_entries'),
            'fk_cashbook_entries_replacement' => $fk('replaces_entry_id', 'cashbook_entries'),
        ],
        'checks' => [
            'ck_cashbook_entries_amount' => "amount between 0 and 9999999999.99 and (entry_type = 'opening_balance' or amount > 0)",
            'ck_cashbook_entries_expense_category' =>
                "(entry_type = 'operating_expense' and expense_category is not null
                  and expense_category in ('" . implode("','", CASHBOOK_EXPENSE_CATEGORIES) . "'))
                 or (entry_type <> 'operating_expense' and expense_category is null)",
            'ck_cashbook_entries_description' => 'char_length(trim(description)) between 1 and 255',
            'ck_cashbook_entries_reference' => 'reference is null or char_length(trim(reference)) between 1 and 100',
            'ck_cashbook_entries_admin_name' => 'char_length(trim(recorded_by_username)) between 1 and 100',
            'ck_cashbook_entries_links' => 'reverses_entry_id is null or replaces_entry_id is null',
            'ck_cashbook_entries_part' => '(operation_part = 1 and replaces_entry_id is null)
                or (operation_part = 2 and replaces_entry_id is not null and reverses_entry_id is null)',
            'ck_cashbook_entries_direction' => "case
                when entry_type = 'opening_balance' then direction in ('in','out')
                when entry_type = 'owner_contribution' then direction = case when reverses_entry_id is null then 'in' else 'out' end
                when entry_type in ('operating_expense','inventory_purchase','owner_withdrawal')
                    then direction = case when reverses_entry_id is null then 'out' else 'in' end
                else 0 end",
            'ck_cashbook_entries_operation' =>
                "char_length(operation_id) = 64 and operation_id = lower(operation_id) and operation_id regexp '^[0-9a-f]{64}$'",
            'ck_cashbook_entries_hash' =>
                "char_length(request_hash) = 64 and request_hash = lower(request_hash) and request_hash regexp '^[0-9a-f]{64}$'",
        ],
    ];

    return $contracts;
}

function cashbook_required_triggers(): array
{
    return [
        'cashbooks_no_update' => ['cashbooks', 'UPDATE'],
        'cashbooks_no_delete' => ['cashbooks', 'DELETE'],
        'cashbook_entries_no_update' => ['cashbook_entries', 'UPDATE'],
        'cashbook_entries_no_delete' => ['cashbook_entries', 'DELETE'],
    ];
}

/** Normalize tokens outside literals and unwrap only parentheses surrounding the whole expression. */
function cashbook_sql_tokens(string $sql): string
{
    preg_match_all("/'(?:''|[^'])*'|`[a-zA-Z0-9_]+`|[a-zA-Z0-9_]+|<>|>=|<=|[^\s]/", $sql, $matches);
    $tokens = array_map(
        static fn (string $token): string => $token[0] === "'" ? $token : strtolower(trim($token, '`')),
        $matches[0]
    );
    while (($tokens[0] ?? null) === '(' && end($tokens) === ')') {
        $depth = 0;
        foreach ($tokens as $position => $token) {
            $depth += (int) ($token === '(') - (int) ($token === ')');
            if ($depth === 0) {
                break;
            }
        }
        if ($position !== count($tokens) - 1) {
            break;
        }
        $tokens = array_slice($tokens, 1, -1);
    }

    return implode(' ', $tokens);
}

function cashbook_check_matches(string $name, string $actual, string $expected): bool
{
    $actual = cashbook_sql_tokens($actual);
    $expected = cashbook_sql_tokens($expected);
    if ($actual === $expected) {
        return true;
    }

    // MariaDB 10.4.32 omits parentheses on these AND branches of OR and renders LOWER as LCASE.
    $rendered = match ($name) {
        'ck_cashbook_entries_expense_category', 'ck_cashbook_entries_part' =>
            preg_replace('/\A\( (.+) \) or \( (.+) \)\z/', '$1 or $2', $expected),
        'ck_cashbook_entries_operation', 'ck_cashbook_entries_hash' =>
            str_replace(' = lower ( ', ' = lcase ( ', $expected),
        default => $expected,
    };

    return $actual === $rendered;
}

function cashbook_sql_modes(string $modes): array
{
    $modes = $modes === '' ? [] : explode(',', $modes);
    sort($modes);

    return $modes;
}

function cashbook_session_compatible(array $session): bool
{
    $modes = cashbook_sql_modes((string) ($session['sql_mode'] ?? ''));
    return PHP_INT_SIZE >= 8
        && preg_match('/\A(?:5\.5\.5-)?10\.4\.32-MariaDB\b/i', (string) ($session['version'] ?? '')) === 1
        && ($session['time_zone'] ?? null) === '+00:00'
        && (string) ($session['foreign_key_checks'] ?? '') === '1'
        && (string) ($session['check_constraint_checks'] ?? '') === '1'
        && (in_array('STRICT_TRANS_TABLES', $modes, true) || in_array('STRICT_ALL_TABLES', $modes, true))
        && in_array('NO_ZERO_DATE', $modes, true)
        && in_array('NO_ZERO_IN_DATE', $modes, true)
        && !in_array('ALLOW_INVALID_DATES', $modes, true);
}

function cashbook_read_session(PDO $pdo): array
{
    return $pdo->query(
        'SELECT VERSION() AS version, DATABASE() AS db_name, CURRENT_USER() AS account,
                @@SESSION.time_zone AS time_zone, @@SESSION.sql_mode AS sql_mode,
                @@SESSION.character_set_client AS client_charset, @@SESSION.collation_connection AS connection_collation,
                @@SESSION.collation_database AS database_collation,
                @@SESSION.foreign_key_checks AS foreign_key_checks,
                @@SESSION.check_constraint_checks AS check_constraint_checks,
                @@SESSION.tx_isolation AS tx_isolation'
    )->fetch(PDO::FETCH_ASSOC);
}

function cashbook_probe_table(PDO $pdo, string $table): string
{
    try {
        $pdo->query("SELECT * FROM `$table` LIMIT 0")->closeCursor();
        return 'visible';
    } catch (PDOException $exception) {
        return (int) ($exception->errorInfo[1] ?? 0) === 1146 && ($exception->errorInfo[0] ?? null) === '42S02'
            ? 'absent' : 'unavailable';
    }
}

/** All identifier interpolation is from the fixed Cashbook and dependency lists. */
function cashbook_read_schema_metadata(PDO $pdo, bool $restricted = false): array
{
    $tables = [...CASHBOOK_SCHEMA_DEPENDENCIES, ...CASHBOOK_TABLES];
    $list = "'" . implode("','", $tables) . "'";
    $bookList = "'" . implode("','", CASHBOOK_TABLES) . "'";
    $triggerList = "'" . implode("','", array_keys(cashbook_required_triggers())) . "'";
    $meta = ['probes' => [], 'tables' => [], 'columns' => [], 'indexes' => [], 'checks' => [],
        'check_clauses' => [], 'fk_columns' => [], 'fk_actions' => [], 'triggers' => []];
    foreach ($tables as $table) {
        $meta['probes'][$table] = cashbook_probe_table($pdo, $table);
    }
    $queries = [
        'tables' => ["TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($list)", 'TABLE_NAME'],
        'columns' => ["TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
            NUMERIC_PRECISION, NUMERIC_SCALE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME,
            IS_GENERATED, GENERATION_EXPRESSION FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($list)", 'COLUMN_NAME'],
        'indexes' => ["TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($list)", null],
        'checks' => ["TABLE_NAME, CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ($list) AND CONSTRAINT_TYPE = 'CHECK'", 'CONSTRAINT_NAME'],
        'fk_columns' => ["TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION, POSITION_IN_UNIQUE_CONSTRAINT,
            REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ($list) AND REFERENCED_TABLE_NAME IS NOT NULL", null],
        'fk_actions' => ["TABLE_NAME, CONSTRAINT_NAME, UNIQUE_CONSTRAINT_SCHEMA, UNIQUE_CONSTRAINT_NAME,
            REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ($list)", 'CONSTRAINT_NAME'],
        'triggers' => ["EVENT_OBJECT_TABLE AS TABLE_NAME, TRIGGER_NAME, TRIGGER_SCHEMA, EVENT_OBJECT_SCHEMA,
            EVENT_MANIPULATION, ACTION_TIMING, ACTION_ORIENTATION, ACTION_STATEMENT, DEFINER,
            SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION
            FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE()
            AND (EVENT_OBJECT_TABLE IN ($bookList) OR TRIGGER_NAME IN ($triggerList))", 'TRIGGER_NAME'],
    ];
    foreach ($queries as $kind => [$query, $key]) {
        $rows = $pdo->query('SELECT ' . $query);
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $table = $row['TABLE_NAME'];
            if ($kind === 'tables') {
                $meta[$kind][$table] = $row;
            } elseif ($key !== null) {
                $meta[$kind][$table][$row[$key]] = $row;
            } elseif ($kind === 'indexes') {
                $index = &$meta[$kind][$table][$row['INDEX_NAME']];
                $index['non_unique'][] = (int) $row['NON_UNIQUE'];
                $index['types'][] = strtoupper($row['INDEX_TYPE']);
                $index['parts'][(int) $row['SEQ_IN_INDEX']] = [$row['COLUMN_NAME'], $row['SUB_PART']];
                unset($index);
            } else {
                $meta[$kind][$table][$row['CONSTRAINT_NAME']][] = $row;
            }
        }
    }

    // Older CHECK_CONSTRAINTS layouts can omit TABLE_NAME. Ambiguous same-name clauses fail safely.
    $rows = $pdo->query("SELECT * FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND CONSTRAINT_NAME IN (SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ($bookList) AND CONSTRAINT_TYPE = 'CHECK')");
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $meta['check_clauses'][$row['CONSTRAINT_NAME']][] = [$row['TABLE_NAME'] ?? null, $row['CHECK_CLAUSE']];
    }

    // On MariaDB 10.4.32 table-level runtime grants expose CHECK names and SHOW CREATE,
    // while CHECK_CONSTRAINTS may return no rows for the same tables.
    if ($restricted && $meta['check_clauses'] === []) {
        foreach (CASHBOOK_TABLES as $table) {
            if (($meta['checks'][$table] ?? []) === [] || $meta['probes'][$table] !== 'visible') {
                continue;
            }
            $row = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_ASSOC);
            $definitions = cashbook_show_definitions($row['Create Table'] ?? '');
            foreach (array_intersect_key($definitions, $meta['checks'][$table]) as $name => $definition) {
                if (str_starts_with($definition, 'check (')) {
                    $meta['check_clauses'][$name][] = [$table, substr($definition, 6)];
                }
            }
        }
    }

    return $meta;
}

function cashbook_object_visibility(array $meta, string $table): string
{
    $probe = $meta['probes'][$table] ?? 'unavailable';
    $object = $meta['tables'][$table] ?? null;
    if ($object !== null && $object['TABLE_TYPE'] !== 'BASE TABLE') {
        return 'incompatible';
    }
    if ($probe === 'absent' && $object === null) {
        return 'missing';
    }

    return $probe === 'visible' && $object !== null ? 'visible' : 'unavailable';
}

/** FK mapping metadata and action metadata are validated independently. */
function cashbook_fk_state(array $mappings, array $actions, array $expected, string $schema,
    bool $restricted, string $table, array &$hidden): string
{
    if (array_diff_key($mappings, $expected) !== [] || array_diff_key($actions, $expected) !== []) {
        return 'incompatible';
    }

    $state = 'compatible';
    $restrictiveActions = in_array($table, CASHBOOK_TABLES, true) ? ['RESTRICT'] : ['RESTRICT', 'NO ACTION'];
    foreach ($expected as $name => [$child, $parent, $columns]) {
        $mapping = $mappings[$name] ?? [];
        $action = $actions[$name] ?? null;
        $maskedParent = $restricted && in_array($parent, CASHBOOK_SCHEMA_DEPENDENCIES, true);
        if ($action !== null) {
            foreach (['UPDATE_RULE', 'DELETE_RULE'] as $rule) {
                if ($action[$rule] === null) {
                    $state = 'unavailable';
                } elseif (!in_array($action[$rule], $restrictiveActions, true)) {
                    return 'incompatible';
                }
            }
            if (($action['REFERENCED_TABLE_NAME'] !== null && $action['REFERENCED_TABLE_NAME'] !== $parent)
                || ($action['UNIQUE_CONSTRAINT_SCHEMA'] !== null && $action['UNIQUE_CONSTRAINT_SCHEMA'] !== $schema)
                || ($action['UNIQUE_CONSTRAINT_NAME'] !== null && $action['UNIQUE_CONSTRAINT_NAME'] !== 'PRIMARY')) {
                return 'incompatible';
            }
            if ($action['UNIQUE_CONSTRAINT_SCHEMA'] === null) {
                $state = 'unavailable';
            }
            if ($action['REFERENCED_TABLE_NAME'] === null) {
                if (!$maskedParent) {
                    $state = 'unavailable';
                } else {
                    $hidden[] = "$table.$name referenced table in action metadata";
                }
            }
        }

        if ($mapping === []) {
            if (!$restricted) {
                return 'incompatible';
            }
            $state = 'unavailable';
        } else {
            usort($mapping, static fn (array $a, array $b): int => $a['ORDINAL_POSITION'] <=> $b['ORDINAL_POSITION']);
            foreach ($mapping as $position => $part) {
                if ((int) $part['ORDINAL_POSITION'] !== $position + 1
                    || (int) $part['POSITION_IN_UNIQUE_CONSTRAINT'] !== $position + 1
                    || $part['COLUMN_NAME'] !== ($child[$position] ?? null)
                    || $part['REFERENCED_COLUMN_NAME'] !== ($columns[$position] ?? null)
                    || $part['REFERENCED_TABLE_NAME'] !== $parent
                    || $part['REFERENCED_TABLE_SCHEMA'] !== $schema) {
                    return 'incompatible';
                }
            }
            if (count($mapping) !== count($child)) {
                return 'incompatible';
            }
        }

        if ($action === null) {
            if ($restricted && in_array($table, CASHBOOK_SCHEMA_DEPENDENCIES, true)) {
                $hidden[] = "$table.$name update and delete actions";
            } else {
                $state = 'unavailable';
            }
        }
    }

    return $state;
}

/** Check definitions visible to the current account before inspecting any financial rows. */
function cashbook_table_state(array $meta, string $schema, string $table, array $spec, bool $restricted, array &$hidden): string
{
    $object = $meta['tables'][$table];
    if (strcasecmp((string) $object['ENGINE'], 'InnoDB') !== 0
        || (isset($spec['collation']) && $object['TABLE_COLLATION'] !== $spec['collation'])) {
        return 'incompatible';
    }

    $columns = $meta['columns'][$table] ?? [];
    $indexes = $meta['indexes'][$table] ?? [];
    if ($columns === [] || $indexes === []) {
        return 'unavailable';
    }
    $cashbookTable = in_array($table, CASHBOOK_TABLES, true);
    $generated = $spec['generated'] ?? [];
    foreach ($spec['columns'] as $name => $expected) {
        if (!isset($columns[$name])) {
            return 'incompatible';
        }
        $column = $columns[$name];
        if (!schema_column_matches($column, $expected)
            || ($column['IS_GENERATED'] ?? null) !== (isset($generated[$name]) ? 'ALWAYS' : 'NEVER')) {
            return 'incompatible';
        }
        if (isset($generated[$name])) {
            $expression = $column['GENERATION_EXPRESSION'] ?? null;
            if (!is_string($expression) || $expression === '') {
                return 'unavailable';
            }
            if (cashbook_sql_tokens($expression) !== cashbook_sql_tokens($generated[$name])) {
                return 'incompatible';
            }
        }
    }
    foreach (array_diff_key($columns, $spec['columns']) as $column) {
        if ($cashbookTable || ($spec['exhaustive'] && !schema_extra_column_is_harmless($column))) {
            return 'incompatible';
        }
    }

    $unique = ['PRIMARY' => $spec['primary']] + $spec['unique'];
    foreach ($unique as $name => $parts) {
        if (!schema_index_matches($indexes[$name] ?? null, $parts, true)) {
            return 'incompatible';
        }
    }
    foreach ($spec['indexes'] as $name => $parts) {
        if (!schema_index_matches($indexes[$name] ?? null, $parts, false)) {
            return 'incompatible';
        }
    }
    foreach (array_diff_key($indexes, $unique, $spec['indexes']) as $index) {
        if ($cashbookTable || ($spec['exhaustive'] && in_array(0, $index['non_unique'], true))) {
            return 'incompatible';
        }
    }

    if ($spec['exhaustive']) {
        $checks = $meta['checks'][$table] ?? [];
        $expectedChecks = $spec['checks'] ?? [];
        if (array_diff_key($checks, $expectedChecks) !== [] || array_diff_key($expectedChecks, $checks) !== []) {
            return 'incompatible';
        }
        foreach ($expectedChecks as $name => $expected) {
            $clauses = array_values(array_filter($meta['check_clauses'][$name] ?? [],
                static fn (array $row): bool => $row[0] === null || $row[0] === $table));
            if (count($clauses) !== 1 || !is_string($clauses[0][1]) || trim($clauses[0][1]) === '') {
                return 'unavailable';
            }
            if (!cashbook_check_matches($name, $clauses[0][1], $expected)) {
                return 'incompatible';
            }
        }
    }

    // The required primary, unique and ordinary keys above also cover every required FK.
    return cashbook_fk_state($meta['fk_columns'][$table] ?? [], $meta['fk_actions'][$table] ?? [],
        $spec['foreign_keys'], $schema, $restricted, $table, $hidden);
}

function cashbook_trigger_context_matches(array $row, array $reviewed): bool
{
    return ($row['DEFINER'] ?? null) === $reviewed['definer']
        && isset($row['SQL_MODE'])
        && cashbook_sql_modes($row['SQL_MODE']) === cashbook_sql_modes($reviewed['sql_mode'])
        && ($row['CHARACTER_SET_CLIENT'] ?? null) === $reviewed['client_charset']
        && ($row['COLLATION_CONNECTION'] ?? null) === $reviewed['connection_collation']
        && ($row['DATABASE_COLLATION'] ?? null) === $reviewed['database_collation'];
}

function cashbook_trigger_state(array $rows, string $schema, array $tables, ?array $reviewed, array &$hidden): string
{
    $expected = cashbook_required_triggers();
    foreach ($rows as $table => $triggers) {
        foreach ($triggers as $name => $row) {
            if (($expected[$name] ?? null) !== [$table, $row['EVENT_MANIPULATION']]
                || !in_array($table, $tables, true)
                || $row['TRIGGER_SCHEMA'] !== $schema || $row['EVENT_OBJECT_SCHEMA'] !== $schema
                || $row['ACTION_TIMING'] !== 'BEFORE' || $row['ACTION_ORIENTATION'] !== 'ROW'
                || ($row['ACTION_STATEMENT'] !== null
                    && cashbook_sql_tokens($row['ACTION_STATEMENT']) !== cashbook_sql_tokens(CASHBOOK_TRIGGER_BODY))) {
                return 'incompatible';
            }
            if ($reviewed !== null) {
                if ($row['ACTION_STATEMENT'] === null || $row['DEFINER'] === null) {
                    return 'unavailable';
                }
                if (!cashbook_trigger_context_matches($row, $reviewed)) {
                    return 'incompatible';
                }
            } elseif ($row['ACTION_STATEMENT'] === null) {
                $hidden[] = "$name trigger body";
            }
        }
    }
    foreach ($expected as $name => [$table]) {
        if (in_array($table, $tables, true) && !isset($rows[$table][$name])) {
            if ($reviewed !== null) {
                return 'incompatible';
            }
            $hidden[] = "$name trigger";
        }
    }

    return 'compatible';
}

function cashbook_schema_result(string $state, string $detail, array $hidden = []): array
{
    return ['state' => $state, 'detail' => $detail, 'not_verified_by_runtime' => $hidden];
}

/** A null trigger context denotes the reviewed SELECT/INSERT restricted-account profile. */
function cashbook_classify_schema(array $meta, string $schema, ?array $reviewedTriggers): array
{
    $restricted = $reviewedTriggers === null;
    $hidden = [];
    $present = [];
    foreach (CASHBOOK_TABLES as $table) {
        $visibility = cashbook_object_visibility($meta, $table);
        if ($visibility === 'visible') {
            $present[] = $table;
        } elseif ($visibility !== 'missing') {
            return cashbook_schema_result($visibility, "Could not verify $table as an accessible base table.");
        }
    }
    if (count($present) === 1) {
        return cashbook_schema_result('partial', "Only {$present[0]} is present.");
    }

    $contracts = cashbook_schema_contract();
    foreach ([...CASHBOOK_SCHEMA_DEPENDENCIES, ...$present] as $table) {
        $visibility = cashbook_object_visibility($meta, $table);
        if ($visibility !== 'visible') {
            return cashbook_schema_result($visibility === 'missing' ? 'incompatible' : $visibility,
                "Required table $table is $visibility.", $hidden);
        }
        $state = cashbook_table_state($meta, $schema, $table, $contracts[$table], $restricted, $hidden);
        if ($state !== 'compatible') {
            return cashbook_schema_result($state, "Could not verify the $table schema contract.", $hidden);
        }
    }

    $state = cashbook_trigger_state($meta['triggers'], $schema, $present, $reviewedTriggers, $hidden);
    if ($state !== 'compatible') {
        return cashbook_schema_result($state, 'Could not verify the required Cashbook triggers.', $hidden);
    }

    return $present === []
        ? cashbook_schema_result('missing', 'Both Cashbook tables are confirmed absent and dependencies passed.', $hidden)
        : cashbook_schema_result('compatible', 'The observable Cashbook schema passed.', $hidden);
}

function cashbook_show_definitions(string $sql): array
{
    $definitions = [];
    foreach (explode("\n", $sql) as $line) {
        $line = rtrim(trim($line), ',');
        $tokens = cashbook_sql_tokens($line);
        if (preg_match('/\Aconstraint ([a-z_]+) (.+)\z/', $tokens, $constraint) === 1) {
            $definitions[$constraint[1]] = $constraint[2];
        } elseif (preg_match('/\A([a-z_]+) tinyint(?: \( [0-9]+ \))? unsigned generated always as (.+) (?:stored|persistent)\z/',
            $tokens, $generated) === 1) {
            $definitions[$generated[1]] = cashbook_sql_tokens($generated[2]);
        }
    }

    return $definitions;
}

function cashbook_show_table_matches(string $sql, array $spec, string $schema): bool
{
    $definitions = cashbook_show_definitions($sql);
    foreach ($spec['foreign_keys'] as $name => [$child, $parent, $columns]) {
        $clause = cashbook_sql_tokens('foreign key (' . implode(',', $child) . ') references');
        $qualifier = preg_quote(cashbook_sql_tokens($schema . '.'), '/');
        $target = cashbook_sql_tokens("$parent (" . implode(',', $columns) . ')');
        $prefix = preg_quote($clause, '/') . " (?:$qualifier )?" . preg_quote($target, '/');
        $action = '(?:restrict|no action)';
        $delete = " on delete $action";
        $update = " on update $action";
        $actions = "(?:$delete(?:$update)?|$update(?:$delete)?)?";
        if (preg_match('/\A' . $prefix . $actions . '\z/', $definitions[$name] ?? '') !== 1) {
            return false;
        }
    }
    foreach ($spec['checks'] ?? [] as $name => $check) {
        if (!str_starts_with($definitions[$name] ?? '', 'check (')
            || !cashbook_check_matches($name, substr($definitions[$name], 6), $check)) {
            return false;
        }
    }
    foreach ($spec['generated'] ?? [] as $name => $expression) {
        if (($definitions[$name] ?? null) !== cashbook_sql_tokens($expression)) {
            return false;
        }
    }

    return true;
}

/** Complement structured deployment checks with SHOW CREATE, using reviewed deployment credentials. */
function cashbook_show_create_state(PDO $pdo, string $schema, bool $installed): string
{
    $contracts = cashbook_schema_contract();
    $tables = $installed ? [...CASHBOOK_SCHEMA_DEPENDENCIES, ...CASHBOOK_TABLES] : CASHBOOK_SCHEMA_DEPENDENCIES;
    foreach ($tables as $table) {
        $row = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_ASSOC);
        if (!is_string($row['Create Table'] ?? null)) {
            return 'unavailable';
        }
        if (!cashbook_show_table_matches($row['Create Table'], $contracts[$table], $schema)) {
            return 'incompatible';
        }
    }
    if ($installed) {
        foreach (cashbook_required_triggers() as $name => [$table, $event]) {
            $row = $pdo->query("SHOW CREATE TRIGGER `$name`")->fetch(PDO::FETCH_ASSOC);
            if (!is_string($row['SQL Original Statement'] ?? null)) {
                return 'unavailable';
            }
            $trigger = cashbook_sql_tokens("trigger $name before $event on $table for each row " . CASHBOOK_TRIGGER_BODY);
            if (!str_ends_with(cashbook_sql_tokens($row['SQL Original Statement']), $trigger)) {
                return 'incompatible';
            }
        }
    }

    return 'compatible';
}

/** Deployment inspection is structural. Enforcement probes and operator approval belong to the release gate. */
function cashbook_deployment_schema(PDO $pdo, array $session, array $reviewedTriggers): array
{
    try {
        if (!cashbook_session_compatible($session) || !is_string($session['db_name'] ?? null)) {
            return cashbook_schema_result('unavailable', 'MariaDB version, session settings or PHP integer size did not pass.');
        }
        $result = cashbook_classify_schema(cashbook_read_schema_metadata($pdo), $session['db_name'], $reviewedTriggers);
        if (in_array($result['state'], ['compatible', 'missing'], true)) {
            $show = cashbook_show_create_state($pdo, $session['db_name'], $result['state'] === 'compatible');
            if ($show !== 'compatible') {
                return cashbook_schema_result($show, 'Could not verify the deployment SHOW CREATE definitions.');
            }
        }

        return $result;
    } catch (PDOException $exception) {
        return cashbook_schema_result('unavailable', 'Required deployment inspection was denied or failed.');
    }
}

function cashbook_payment_row_valid(array $row, DateTimeImmutable $asOf, ?DateTimeImmutable $start): bool
{
    try {
        $paid = cashbook_read_utc_instant($row['paid_at']);
        if ($paid > $asOf || $paid->getTimestamp() < 1 || $paid->getTimestamp() > 2147483647) {
            return false;
        }
        if ($start === null || $paid < $start) {
            return true;
        }
        if ($row['currency'] !== 'USD' || $row['payment_method'] !== 'cash_on_delivery'
            || !is_string($row['amount']) || preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/', $row['amount']) !== 1) {
            return false;
        }
        cashbook_parse_entry_amount($row['amount'], true);

        return true;
    } catch (InvalidArgumentException $exception) {
        return false;
    }
}

function cashbook_validate_opening_chain(array $header, array $rows, DateTimeImmutable $asOf): DateTimeImmutable
{
    $start = cashbook_setup_start_utc($header['start_date']);
    $created = cashbook_read_utc_instant($header['created_at_utc']);
    if ((string) $header['id'] !== '1' || $header['currency'] !== 'USD'
        || $header['business_timezone'] !== CASHBOOK_BUSINESS_TIMEZONE
        || $start->format('Y-m-d H:i:s') !== $header['start_at_utc'] || $start > $created || $created > $asOf) {
        throw new InvalidArgumentException('Invalid Cashbook opening header.');
    }
    $operations = [];
    foreach ($rows as $row) {
        $recorded = cashbook_read_utc_instant($row['recorded_at_utc']);
        $part = (int) $row['operation_part'];
        if ($row['entry_type'] !== 'opening_balance' || (string) $row['cashbook_id'] !== '1'
            || $row['business_date'] !== $header['start_date'] || !in_array($part, [1, 2], true)
            || isset($operations[$row['operation_id']][$part])
            || $row['expense_category'] !== null || $recorded < $created || $recorded > $asOf
            || !in_array($row['direction'], ['in', 'out'], true)
            || !is_string($row['amount']) || preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/', $row['amount']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $row['operation_id']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $row['request_hash']) !== 1) {
            throw new InvalidArgumentException('Invalid Cashbook opening row.');
        }
        $operations[$row['operation_id']][$part] = $row;
    }

    $current = null;
    // The caller supplies rows ordered by ID, so linked operations must advance through committed originals.
    foreach ($operations as $parts) {
        $first = $parts[1] ?? null;
        $replacement = $parts[2] ?? null;
        if ($first === null || $first['replaces_entry_id'] !== null) {
            throw new InvalidArgumentException('Incomplete Cashbook opening operation.');
        }
        if ($current === null) {
            if ($first['reverses_entry_id'] !== null || $replacement !== null
                || (string) $first['recorded_by'] !== (string) $header['created_by']
                || $first['recorded_by_username'] !== $header['created_by_username']
                || $first['recorded_at_utc'] !== $header['created_at_utc']
                || ($first['amount'] === '0.00' && $first['direction'] !== 'in')) {
                throw new InvalidArgumentException('Invalid Cashbook opening root.');
            }
            $current = $first;
            continue;
        }
        if ($replacement === null || $first['reverses_entry_id'] !== $current['id']
            || $replacement['replaces_entry_id'] !== $current['id'] || $replacement['reverses_entry_id'] !== null
            || (int) $current['id'] >= (int) $first['id'] || (int) $first['id'] >= (int) $replacement['id']
            || $first['recorded_at_utc'] < $current['recorded_at_utc']
            || $first['amount'] !== $current['amount'] || $first['direction'] === $current['direction']
            || $first['reference'] !== null || ($replacement['amount'] === '0.00' && $replacement['direction'] !== 'in')) {
            throw new InvalidArgumentException('Invalid Cashbook opening correction.');
        }
        foreach (['recorded_at_utc', 'recorded_by', 'recorded_by_username', 'request_hash'] as $key) {
            if ($first[$key] !== $replacement[$key]) {
                throw new InvalidArgumentException('Mismatched Cashbook opening correction parts.');
            }
        }
        $current = $replacement;
    }
    if ($current === null) {
        throw new InvalidArgumentException('Cashbook opening assertion is absent.');
    }

    return $start;
}

/**
 * Use a dedicated exception-mode PDO in a caller-owned, read-only REPEATABLE READ consistent snapshot.
 * The caller captures UTC_TIMESTAMP(0) as its first statement in the snapshot and reuses it.
 * The reviewed grant profile and deployment release approval are operator evidence under P13B.4 §4.6.
 */
function cashbook_runtime_state(PDO $pdo, string $snapshotUtc, bool $reviewedRestrictedProfile,
    ?string $proposedStartDate = null): array
{
    try {
        $session = cashbook_read_session($pdo);
        if (!$reviewedRestrictedProfile || !$pdo->inTransaction() || !cashbook_session_compatible($session)
            || $session['tx_isolation'] !== 'REPEATABLE-READ' || !is_string($session['db_name'])) {
            return cashbook_schema_result('unavailable', 'Reviewed restricted privileges and a compatible UTC snapshot are required.');
        }
        $result = cashbook_classify_schema(cashbook_read_schema_metadata($pdo, true), $session['db_name'], null);
        if ($result['state'] !== 'compatible') {
            return $result;
        }
        $hidden = $result['not_verified_by_runtime'];
        $asOf = cashbook_read_utc_instant($snapshotUtc);
        $headers = $pdo->query('SELECT * FROM cashbooks LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
        if ($headers === []) {
            if ($pdo->query('SELECT 1 FROM cashbook_entries LIMIT 1')->fetchColumn() !== false) {
                return cashbook_schema_result('unavailable', 'Cashbook entries exist without opening setup.', $hidden);
            }
            $start = $proposedStartDate === null ? null : cashbook_setup_start_utc($proposedStartDate);
            if ($start !== null && $start > $asOf) {
                return cashbook_schema_result('unavailable', 'The proposed opening starts in the future.', $hidden);
            }
        } elseif (count($headers) === 1) {
            $opening = $pdo->query("SELECT e.* FROM cashbook_entries e WHERE e.operation_id IN (
                SELECT root.operation_id FROM cashbook_entries root WHERE root.entry_type = 'opening_balance'
            ) ORDER BY e.id");
            $start = cashbook_validate_opening_chain($headers[0], $opening->fetchAll(PDO::FETCH_ASSOC), $asOf);
        } else {
            return cashbook_schema_result('unavailable', 'Cashbook has multiple setup records.', $hidden);
        }

        $payments = $pdo->query('SELECT id, paid_at, amount, currency, payment_method FROM order_payments');
        while ($row = $payments->fetch(PDO::FETCH_ASSOC)) {
            if (!cashbook_payment_row_valid($row, $asOf, $start)) {
                $payments->closeCursor();
                return cashbook_schema_result('unavailable', 'Invalid COD source data at payment ID ' . (int) $row['id'] . '.', $hidden);
            }
        }
        if ($headers === []) {
            return cashbook_schema_result('uninitialized', 'Both Cashbook tables are empty.', $hidden)
                + ['setup_source_verified' => $start !== null];
        }

        return cashbook_schema_result('ready', 'Opening and COD source checks passed for this snapshot.', $hidden);
    } catch (InvalidArgumentException | PDOException $exception) {
        return cashbook_schema_result('unavailable', 'Cashbook metadata, opening data or COD source could not be validated.', $hidden ?? []);
    }
}

/**
 * Future service integration: review privileged enforcement evidence and obtain operator approval
 * before passing deploymentApproved. Retain that evidence in the operator release record.
 * Call per request, alongside Admin authorization and the current write/read protocol.
 */
function cashbook_activation_allowed(array $config, bool $deploymentApproved, array $readiness, string $action): bool
{
    if (($config['CASHBOOK_ENABLED'] ?? false) !== true || !$deploymentApproved) {
        return false;
    }

    return match ($action) {
        'setup' => ($readiness['state'] ?? null) === 'uninitialized' && ($readiness['setup_source_verified'] ?? false) === true,
        'post_entry', 'reverse_entry', 'replace_entry', 'correct_opening', 'replay', 'complete_read' =>
            ($readiness['state'] ?? null) === 'ready',
        default => false,
    };
}
