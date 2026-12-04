<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// Load the actual CLI parsers without running either entry point or creating a PDO.
require_once __DIR__ . '/../scripts/migrate-cashbook.php';
require_once __DIR__ . '/../scripts/install.php';
require_once __DIR__ . '/../scripts/migrate-stock-movements.php';
require_once __DIR__ . '/test-stock-adjustments.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, mixed $expected, callable $operation) use (&$passed, &$failed): void {
    try {
        $actual = $operation();
    } catch (Throwable $exception) {
        $actual = [$exception::class];
    }
    if ($actual === $expected) {
        ++$passed;
        fwrite(STDOUT, "PASS $label\n");
        return;
    }
    ++$failed;
    fwrite(STDERR, "FAIL $label. Expected " . var_export($expected, true)
        . ', got ' . var_export($actual, true) . "\n");
};

$invalid = [InvalidArgumentException::class];
$sql = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../database/migrations/20261118_add_cashbook.sql'));
$statements = cashbook_migration_statements($sql);
$contract = cashbook_schema_contract();

$check('Split exactly two tables followed by four single-statement triggers', [
    'cashbooks', 'cashbook_entries', 'cashbooks_no_update', 'cashbooks_no_delete',
    'cashbook_entries_no_update', 'cashbook_entries_no_delete',
], static fn () => array_keys($statements));
$check('Reject additional DDL against payments', $invalid,
    static fn () => cashbook_migration_statements($sql . "\nALTER TABLE order_payments ADD COLUMN changed INT;"));
$check('Reject a swapped Cashbook target', $invalid,
    static fn () => cashbook_migration_statements(str_replace('CREATE TABLE `cashbooks`', 'CREATE TABLE `stock_movements`', $sql)));
$check('Reject a compound trigger body with internal terminators', $invalid,
    static fn () => cashbook_migration_statements(str_replace(CASHBOOK_TRIGGER_BODY, 'BEGIN ' . CASHBOOK_TRIGGER_BODY . '; END', $sql)));
$check('Reject a missing final statement terminator', $invalid,
    static fn () => cashbook_migration_statements(rtrim($sql, ";\r\n ")));
$check('DDL contains no backfill, seed, activation or existing-table mutations', 0,
    static fn () => preg_match('/\b(?:INSERT\s+INTO|ALTER\s+TABLE|DROP|TRUNCATE|UPDATE\s+`?(?:order_payments|orders|products|stock_movements))\b/i', $sql));
$check('Only users, orders and payments are inspected as dependencies', ['users', 'orders', 'order_payments'],
    static fn () => CASHBOOK_SCHEMA_DEPENDENCIES);

$databasePath = __DIR__ . '/../database';
$fresh = readSqlStatements($databasePath . '/schema.sql', 'database/schema.sql');
$normalizeLineEndings = static fn (string $statement): string => str_replace("\r\n", "\n", $statement);
$fresh = array_map($normalizeLineEndings, $fresh);
$existingTables = ['users', 'categories', 'products', 'contact_messages', 'orders', 'order_payments',
    'order_items', 'stock_movements'];
$check('The installer parses all eight existing tables before the Cashbook DDL', $existingTables,
    static fn () => array_map(static function (string $statement): ?string {
        preg_match('/\ACREATE TABLE `([a-z_]+)` \(/', $statement, $name);
        return $name[1] ?? null;
    }, array_slice($fresh, 0, count($existingTables))));
$check('The installer parses exactly the same six Cashbook statements as the migration', array_values($statements),
    static fn () => array_slice($fresh, count($existingTables), count($statements)));
$refundDdl = array_map($normalizeLineEndings,
    readSqlStatements($databasePath . '/migrations/20261119_add_order_refunds.sql', 'order refund migration'));
$check('Fresh installs use the same additive refund table and two append-only triggers', $refundDdl,
    static fn () => array_slice($fresh, count($existingTables) + count($statements)));
$check('Refund DDL contains exactly the table and two triggers', 3, static fn () => count($refundDdl));
$legacyStock = stock_migration_statement($databasePath . '/migrations/' . STOCK_LEGACY_MIGRATION_FILE);
$stockUpgrade = stock_provenance_statements($databasePath . '/migrations/' . STOCK_PROVENANCE_MIGRATION_FILE);
$check('The installer creates the final stock provenance schema', stock_test_upgraded_clauses($legacyStock, $stockUpgrade[0]),
    static fn () => stock_test_table_clauses($fresh[count($existingTables) - 1]));
$seed = readSqlStatements($databasePath . '/seed.sql', 'database/seed.sql');
$check('The installer seeds only the demo catalog tables', ['categories', 'products'],
    static fn () => array_map(static function (string $statement): ?string {
        preg_match('/\AINSERT INTO `([a-z_]+)` \(/', $statement, $name);
        return $name[1] ?? null;
    }, $seed));

foreach (CASHBOOK_TABLES as $table) {
    $statement = $statements[$table];
    $spec = $contract[$table];
    preg_match_all('/^  `([a-z_]+)` (.+)$/m', $statement, $columns, PREG_SET_ORDER);
    $check("$table contains exactly the required columns in order", array_keys($spec['columns']),
        static fn () => array_column($columns, 1));
    foreach ($columns as [, $name, $declaration]) {
        if ($name === 'opening_root_key') {
            continue;
        }
        $column = $spec['columns'][$name];
        $type = $column['type'];
        $collation = $column['collation'] === 'utf8mb4_bin' ? ' COLLATE utf8mb4_bin' : '';
        $nullable = $column['nullable'] ? ' DEFAULT NULL' : ' NOT NULL';
        $default = $column['default'] === null ? '' : ' DEFAULT '
            . (ctype_digit($column['default']) ? $column['default'] : "'" . $column['default'] . "'");
        $extra = $column['extra'] === '' ? '' : ' ' . $column['extra'];
        $check("$table.$name has the contract declaration",
            cashbook_sql_tokens("$type$collation$nullable$default$extra"),
            static fn () => cashbook_sql_tokens(rtrim($declaration, ',')));
    }

    // Simulate SHOW CREATE's one-line constraint layout without making a database call.
    $display = preg_replace('/\r?\n {4,}|\r?\n {2}(?=\)[ \t]*(?:,|STORED|$))/m', ' ', $statement);
    $display = preg_replace('/ON UPDATE RESTRICT ON DELETE RESTRICT/', 'ON DELETE RESTRICT', $display);
    $check("$table has exact CHECK and generated expressions and expected FK definitions", true,
        static fn () => cashbook_show_table_matches($display, $spec, 'furnishme_cashbook_lab'));
    foreach ($spec['foreign_keys'] as $name => [$child, $parent, $refCols]) {
        $fk = "CONSTRAINT $name FOREIGN KEY (" . implode(',', $child)
            . ") REFERENCES $parent (" . implode(',', $refCols) . ') ON UPDATE RESTRICT ON DELETE RESTRICT';
        $check("$name explicitly restricts both FK actions", true,
            static fn () => str_contains(cashbook_sql_tokens($statement), cashbook_sql_tokens($fk)));
    }
    $keyDefinitions = ['PRIMARY KEY (' . implode(',', $spec['primary']) . ')'];
    foreach ($spec['unique'] as $name => $parts) {
        $keyDefinitions[] = "UNIQUE KEY $name (" . implode(',', $parts) . ')';
    }
    foreach ($spec['indexes'] as $name => $parts) {
        $keyDefinitions[] = "KEY $name (" . implode(',', $parts) . ')';
    }
    preg_match_all('/^  ((?:PRIMARY KEY|UNIQUE KEY|KEY) .+),$/m', $statement, $keys);
    $check("$table has exact primary, unique and supporting keys",
        array_map('cashbook_sql_tokens', $keyDefinitions), static fn () => array_map('cashbook_sql_tokens', $keys[1]));
    $check("$table uses InnoDB and utf8mb4_general_ci", true,
        static fn () => str_ends_with($statement, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'));
}
$entries = cashbook_sql_tokens($statements['cashbook_entries']);
$check('All six categories and both explicit NULL rules are in the CHECK', true, static fn () => str_contains($entries, cashbook_sql_tokens(
    "CHECK ((entry_type = 'operating_expense' AND expense_category IS NOT NULL
    AND expense_category IN ('delivery_transport','rent','utilities','supplies','marketing','other'))
    OR (entry_type <> 'operating_expense' AND expense_category IS NULL))"
)));
$check('Generated stored opening key requires both links to be NULL', true, static fn () => str_contains($entries, cashbook_sql_tokens(
    "opening_root_key TINYINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'opening_balance'
     AND reverses_entry_id IS NULL AND replaces_entry_id IS NULL THEN cashbook_id ELSE NULL END) STORED"
)));
$check('Each binary operation identifier also explicitly requires lowercase hex', true, static fn () =>
    str_contains($entries, cashbook_sql_tokens("operation_id = LOWER(operation_id) AND operation_id REGEXP '^[0-9a-f]{64}$'"))
    && str_contains($entries, cashbook_sql_tokens("request_hash = LOWER(request_hash) AND request_hash REGEXP '^[0-9a-f]{64}$'"))
);
foreach (cashbook_required_triggers() as $name => [$table, $event]) {
    $check("$name uses a single BEFORE ROW rejection body",
        cashbook_sql_tokens("CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable'"),
        static fn () => cashbook_sql_tokens($statements[$name]));
}
$check('Only harmless outer wrapping and identifier quoting are normalized',
    cashbook_sql_tokens("currency = 'USD'"), static fn () => cashbook_sql_tokens("((`currency` = 'USD'))"));
$check('Changes inside literals are preserved', false,
    static fn () => cashbook_sql_tokens("currency = 'usd'") === cashbook_sql_tokens("currency = 'USD'"));
$check('Grouping changes are preserved', false,
    static fn () => cashbook_sql_tokens('a and (b or c)') === cashbook_sql_tokens('(a and b) or c'));
$mariaDbChecks = [
    'ck_cashbook_entries_expense_category' => "entry_type = 'operating_expense' and expense_category is not null
        and expense_category in ('delivery_transport','rent','utilities','supplies','marketing','other')
        or entry_type <> 'operating_expense' and expense_category is null",
    'ck_cashbook_entries_part' => 'operation_part = 1 and replaces_entry_id is null
        or operation_part = 2 and replaces_entry_id is not null and reverses_entry_id is null',
    'ck_cashbook_entries_operation' => "char_length(operation_id) = 64 and operation_id = lcase(operation_id)
        and operation_id regexp '^[0-9a-f]{64}$'",
    'ck_cashbook_entries_hash' => "char_length(request_hash) = 64 and request_hash = lcase(request_hash)
        and request_hash regexp '^[0-9a-f]{64}$'",
];
foreach ($mariaDbChecks as $name => $expression) {
    $expected = $contract['cashbook_entries']['checks'][$name];
    $check("Accept MariaDB 10.4.32 rendering for $name", true,
        static fn () => cashbook_check_matches($name, $expression, $expected));
    $check("Reject a changed MariaDB CHECK for $name", false,
        static fn () => cashbook_check_matches($name, preg_replace('/\band\b/', 'or', $expression, 1), $expected));
}

$target = ['--host', '127.0.0.1', '--port', '3310', '--database', 'furnishme_cashbook_lab', '--user', 'cashbook_deploy'];
$ack = 'APPLY-CASHBOOK-DDL:127.0.0.1:3310:furnishme_cashbook_lab';
$check('Help parses without a database configuration', ['mode' => 'help'], static fn () => cashbook_migration_options(['--help']));
$check('No implicit check target', $invalid, static fn () => cashbook_migration_options(['check']));
$check('Check accepts only an explicit target', 'check', static fn () => cashbook_migration_options(['check', ...$target])['mode']);
$check('Apply refuses missing acknowledgment', $invalid, static fn () => cashbook_migration_options(['apply', ...$target]));
$check('Apply refuses a generic confirmation', $invalid, static fn () => cashbook_migration_options(['apply', ...$target, '--ack', 'yes']));
$check('Apply refuses an acknowledgment for a different port', $invalid, static fn () => cashbook_migration_options([
    'apply', ...array_replace($target, [3 => '3306']), '--ack', $ack,
]));
$check('Apply refuses an acknowledgment for a different database', $invalid, static fn () => cashbook_migration_options([
    'apply', ...array_replace($target, [5 => 'other_schema']), '--ack', $ack,
]));
$check('Apply accepts only the matching explicit target', 'furnishme_cashbook_lab',
    static fn () => cashbook_migration_options(['apply', ...$target, '--ack', $ack])['DB_NAME']);
$check('Check refuses an apply-only argument', $invalid, static fn () => cashbook_migration_options(['check', ...$target, '--ack', $ack]));
$check('Repeated target flags are refused', $invalid,
    static fn () => cashbook_migration_options(['check', ...$target, '--database', 'other_schema']));
$check('DSN component injection is refused', $invalid, static fn () => cashbook_migration_options([
    'check', ...array_replace($target, [1 => '127.0.0.1;dbname=other_schema']),
]));
$check('A missing trigger review is refused before connection', $invalid, static fn () => cashbook_migration_trigger_context([]));

$env = [
    'CASHBOOK_TRIGGER_DEFINER' => 'cashbook_deploy@localhost',
    'CASHBOOK_TRIGGER_SQL_MODE' => 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE',
    'CASHBOOK_TRIGGER_CLIENT_CHARSET' => 'utf8mb4',
    'CASHBOOK_TRIGGER_CONNECTION_COLLATION' => 'utf8mb4_general_ci',
    'CASHBOOK_TRIGGER_DATABASE_COLLATION' => 'utf8mb4_general_ci',
];
$reviewed = cashbook_migration_trigger_context($env);
$session = [
    'version' => '10.4.32-MariaDB',
    'time_zone' => '+00:00',
    'sql_mode' => 'NO_ZERO_DATE,NO_ZERO_IN_DATE,STRICT_TRANS_TABLES',
    'foreign_key_checks' => '1',
    'check_constraint_checks' => '1',
    'account' => $reviewed['definer'],
    'client_charset' => 'utf8mb4',
    'connection_collation' => 'utf8mb4_general_ci',
    'database_collation' => 'utf8mb4_general_ci',
];
$check('UTC strict MariaDB deployment session is acceptable', true, static fn () => cashbook_session_compatible($session));
$check('Disabled FK enforcement fails', false, static fn () => cashbook_session_compatible(array_replace($session, ['foreign_key_checks' => '0'])));
$check('Disabled CHECK enforcement fails', false, static fn () => cashbook_session_compatible(array_replace($session, ['check_constraint_checks' => '0'])));
$check('An implicit server timezone fails', false, static fn () => cashbook_session_compatible(array_replace($session, ['time_zone' => 'SYSTEM'])));
$check('Permissive date SQL mode fails', false, static fn () => cashbook_session_compatible(array_replace(
    $session, ['sql_mode' => $session['sql_mode'] . ',ALLOW_INVALID_DATES']
)));
$check('Apply checks actual trigger creation settings against the review', true,
    static fn () => cashbook_migration_creation_matches($session, $reviewed));
$check('Apply refuses a different trigger definer', false, static fn () => cashbook_migration_creation_matches(
    array_replace($session, ['account' => 'different@localhost']), $reviewed
));

function cashbook_test_metadata(array $contract, string $schema, array $reviewed): array
{
    $meta = ['probes' => [], 'tables' => [], 'columns' => [], 'indexes' => [], 'checks' => [],
        'check_clauses' => [], 'fk_columns' => [], 'fk_actions' => [], 'triggers' => []];
    foreach ($contract as $table => $spec) {
        $meta['probes'][$table] = 'visible';
        $meta['tables'][$table] = ['TABLE_TYPE' => 'BASE TABLE', 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_general_ci'];
        foreach ($spec['columns'] as $name => $column) {
            preg_match('/\A[a-z]+/', $column['type'], $type);
            $generated = $spec['generated'][$name] ?? null;
            $meta['columns'][$table][$name] = [
                'DATA_TYPE' => $type[0], 'COLUMN_TYPE' => $column['type'], 'IS_NULLABLE' => $column['nullable'] ? 'YES' : 'NO',
                'COLUMN_DEFAULT' => $column['default'], 'EXTRA' => $column['extra'], 'NUMERIC_PRECISION' => 12,
                'NUMERIC_SCALE' => 2, 'CHARACTER_MAXIMUM_LENGTH' => $column['length'], 'CHARACTER_SET_NAME' => 'utf8mb4',
                'COLLATION_NAME' => $column['collation'], 'IS_GENERATED' => $generated === null ? 'NEVER' : 'ALWAYS',
                'GENERATION_EXPRESSION' => $generated,
            ];
        }
        $unique = ['PRIMARY' => $spec['primary']] + $spec['unique'];
        foreach ($unique + $spec['indexes'] as $name => $columns) {
            $index = ['non_unique' => [], 'types' => [], 'parts' => []];
            foreach ($columns as $position => $column) {
                $index['non_unique'][] = isset($unique[$name]) ? 0 : 1;
                $index['types'][] = 'BTREE';
                $index['parts'][$position + 1] = [$column, null];
            }
            $meta['indexes'][$table][$name] = $index;
        }
        foreach ($spec['foreign_keys'] as $name => [$child, $parent, $refCols]) {
            foreach ($child as $position => $column) {
                $meta['fk_columns'][$table][$name][] = [
                    'ORDINAL_POSITION' => $position + 1, 'POSITION_IN_UNIQUE_CONSTRAINT' => $position + 1,
                    'COLUMN_NAME' => $column, 'REFERENCED_COLUMN_NAME' => $refCols[$position],
                    'REFERENCED_TABLE_SCHEMA' => $schema, 'REFERENCED_TABLE_NAME' => $parent,
                ];
            }
            $meta['fk_actions'][$table][$name] = [
                'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT', 'UNIQUE_CONSTRAINT_SCHEMA' => $schema,
                'UNIQUE_CONSTRAINT_NAME' => 'PRIMARY', 'REFERENCED_TABLE_NAME' => $parent,
            ];
        }
        foreach ($spec['checks'] ?? [] as $name => $expression) {
            $meta['checks'][$table][$name] = true;
            $meta['check_clauses'][$name][] = [$table, $expression];
        }
    }
    foreach (cashbook_required_triggers() as $name => [$table, $event]) {
        $meta['triggers'][$table][$name] = [
            'TRIGGER_SCHEMA' => $schema, 'EVENT_OBJECT_SCHEMA' => $schema, 'EVENT_MANIPULATION' => $event,
            'ACTION_TIMING' => 'BEFORE', 'ACTION_ORIENTATION' => 'ROW',
            'ACTION_STATEMENT' => CASHBOOK_TRIGGER_BODY, 'DEFINER' => $reviewed['definer'], 'SQL_MODE' => $reviewed['sql_mode'],
            'CHARACTER_SET_CLIENT' => $reviewed['client_charset'], 'COLLATION_CONNECTION' => $reviewed['connection_collation'],
            'DATABASE_COLLATION' => $reviewed['database_collation'],
        ];
    }

    return $meta;
}

$schema = 'furnishme_cashbook_lab';
$full = cashbook_test_metadata($contract, $schema, $reviewed);
$classify = static fn (array $metadata, ?array $context): array => cashbook_classify_schema($metadata, $schema, $context);
$mutate = static function (array $metadata, callable $change): array {
    $change($metadata);
    return $metadata;
};
$absent = static function (array &$metadata, string $table): void {
    foreach (['tables', 'columns', 'indexes', 'checks', 'fk_actions', 'fk_columns', 'triggers'] as $kind) {
        unset($metadata[$kind][$table]);
    }
    $metadata['probes'][$table] = 'absent';
};
$check('Privileged fixture sees complete structure with no hidden claims', ['compatible', []], static function () use ($classify, $full, $reviewed): array {
    $result = $classify($full, $reviewed);
    return [$result['state'], $result['not_verified_by_runtime']];
});
$check('Both Cashbook tables confirmed absent', 'missing', static fn () => $classify($mutate($full, static function (array &$m) use ($absent): void {
    $absent($m, 'cashbooks');
    $absent($m, 'cashbook_entries');
}), $reviewed)['state']);
$check('One Cashbook table confirmed absent', 'partial', static fn () => $classify($mutate($full, static function (array &$m) use ($absent): void {
    $absent($m, 'cashbook_entries');
}), $reviewed)['state']);
$check('A missing payment table is an incompatible dependency', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m) use ($absent): void {
    $absent($m, 'order_payments');
}), $reviewed)['state']);
$check('Missing table metadata and inaccessible probe remain unavailable', 'unavailable',
    static fn () => $classify($mutate($full, static function (array &$m): void {
        unset($m['tables']['cashbook_entries']);
        $m['probes']['cashbook_entries'] = 'unavailable';
    }), $reviewed)['state']);
$check('Even a successful probe does not prove compatibility for hidden table metadata', 'unavailable',
    static fn () => $classify($mutate($full, static function (array &$m): void {
        unset($m['tables']['cashbook_entries']);
    }), $reviewed)['state']);
$check('View in a Cashbook table slot is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['tables']['cashbooks']['TABLE_TYPE'] = 'VIEW';
}), $reviewed)['state']);
$check('Required column metadata unexpectedly missing in its entirety is unavailable', 'unavailable',
    static fn () => $classify($mutate($full, static function (array &$m): void {
        unset($m['columns']['cashbook_entries']);
    }), null)['state']);
$check('An observed changed DECIMAL scale fails', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['columns']['cashbook_entries']['amount']['NUMERIC_SCALE'] = 3;
}), null)['state']);
$check('Missing or wrong payment uniqueness fails', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['indexes']['order_payments']['uq_order_payments_order_id']['non_unique'] = [1];
}), $reviewed)['state']);
$check('Unexpected extra cashbook writable column fails', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['columns']['cashbook_entries']['extra_required'] = $m['columns']['cashbook_entries']['amount'];
}), $reviewed)['state']);
$check('Missing expense CHECK name is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    unset($m['checks']['cashbook_entries']['ck_cashbook_entries_expense_category']);
}), null)['state']);
$check('Inaccessible expense CHECK expression is unavailable', 'unavailable', static fn () => $classify($mutate($full, static function (array &$m): void {
    unset($m['check_clauses']['ck_cashbook_entries_expense_category']);
}), null)['state']);
$check('Unexpected CHECK is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['checks']['cashbook_entries']['ck_unexpected'] = true;
}), null)['state']);
$check('Changed expense CHECK expression is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $clause = &$m['check_clauses']['ck_cashbook_entries_expense_category'][0][1];
    $clause = str_replace('expense_category is not null', 'expense_category is null', $clause);
}), null)['state']);
$check('Changed generated expression is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['columns']['cashbook_entries']['opening_root_key']['GENERATION_EXPRESSION'] = 'cashbook_id';
}), null)['state']);
$check('Virtual opening key is incompatible', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['columns']['cashbook_entries']['opening_root_key']['EXTRA'] = 'VIRTUAL GENERATED';
}), null)['state']);
$check('Hidden required generated expression is unavailable', 'unavailable', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['columns']['cashbook_entries']['opening_root_key']['GENERATION_EXPRESSION'] = null;
}), null)['state']);

$restricted = $full;
unset($restricted['fk_actions']['orders'], $restricted['fk_actions']['order_payments']);
$restricted['fk_actions']['cashbooks']['fk_cashbooks_created_by']['REFERENCED_TABLE_NAME'] = null;
$restricted['triggers'] = [];
$check('Restricted profile accepts only expected FK and trigger gaps and reports them', ['compatible', 8], static function () use ($classify, $restricted): array {
    $result = $classify($restricted, null);
    return [$result['state'], count($result['not_verified_by_runtime'])];
});
$check('Privileged inspection requires the hidden FK action evidence', 'unavailable',
    static fn () => $classify($restricted, $reviewed)['state']);
$check('Visible CASCADE fails even with masked parent', 'incompatible', static fn () => $classify($mutate($restricted, static function (array &$m): void {
    $m['fk_actions']['cashbooks']['fk_cashbooks_created_by']['DELETE_RULE'] = 'CASCADE';
}), null)['state']);
$check('Missing action with a visible FK row is unexpectedly unavailable', 'unavailable',
    static fn () => $classify($mutate($restricted, static function (array &$m): void {
        $m['fk_actions']['cashbooks']['fk_cashbooks_created_by']['DELETE_RULE'] = null;
    }), null)['state']);
$check('Missing insertable-child action row is unavailable', 'unavailable', static fn () => $classify($mutate($restricted, static function (array &$m): void {
    unset($m['fk_actions']['cashbooks']['fk_cashbooks_created_by']);
}), null)['state']);
$check('Masked insertable parent is unavailable', 'unavailable', static fn () => $classify($mutate($restricted, static function (array &$m): void {
    $m['fk_actions']['cashbook_entries']['fk_cashbook_entries_book']['REFERENCED_TABLE_NAME'] = null;
}), null)['state']);
$check('Visible wrong FK target mapping fails even when actions are hidden', 'incompatible',
    static fn () => $classify($mutate($restricted, static function (array &$m): void {
        $m['fk_columns']['order_payments']['fk_order_payments_order'][0]['REFERENCED_TABLE_NAME'] = 'users';
    }), null)['state']);
$check('Visible bad action under an unexpected FK name fails without mapping rows', 'incompatible',
    static fn () => $classify($mutate($restricted, static function (array &$m): void {
        $m['fk_actions']['order_payments']['fk_unexpected'] = $m['fk_actions']['cashbooks']['fk_cashbooks_created_by'];
    }), null)['state']);
$check('Unexpected missing KCU mapping is unavailable under reviewed restricted visibility', 'unavailable',
    static fn () => $classify($mutate($restricted, static function (array &$m): void {
        unset($m['fk_columns']['cashbooks']['fk_cashbooks_created_by']);
    }), null)['state']);
$check('A missing mapping under complete deployment visibility is incompatible', 'incompatible',
    static fn () => $classify($mutate($full, static function (array &$m): void {
        unset($m['fk_columns']['cashbooks']['fk_cashbooks_created_by']);
    }), $reviewed)['state']);
$check('Privileged check requires all four triggers', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    unset($m['triggers']['cashbooks']['cashbooks_no_update']);
}), $reviewed)['state']);
$check('Observable unexpected trigger fails in restricted mode', 'incompatible',
    static fn () => $classify($mutate($full, static function (array &$m): void {
        $m['triggers']['cashbooks']['unexpected_before_insert'] = $m['triggers']['cashbooks']['cashbooks_no_update'];
        $m['triggers']['cashbooks']['unexpected_before_insert']['EVENT_MANIPULATION'] = 'INSERT';
    }), null)['state']);
$check('Altered visible trigger body fails', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['triggers']['cashbooks']['cashbooks_no_update']['ACTION_STATEMENT'] = "SIGNAL SQLSTATE '45001'";
}), null)['state']);
$check('Visible trigger with a hidden body is qualified under restricted inspection', ['compatible', ['cashbooks_no_update trigger body']],
    static function () use ($classify, $mutate, $full): array {
        $result = $classify($mutate($full, static function (array &$m): void {
            $m['triggers']['cashbooks']['cashbooks_no_update']['ACTION_STATEMENT'] = null;
        }), null);
        return [$result['state'], $result['not_verified_by_runtime']];
    });
$check('Privileged trigger definer drift fails', 'incompatible', static fn () => $classify($mutate($full, static function (array &$m): void {
    $m['triggers']['cashbooks']['cashbooks_no_update']['DEFINER'] = 'other@localhost';
}), $reviewed)['state']);

$asOf = cashbook_read_utc_instant('2026-11-18 12:00:00');
$start = cashbook_setup_start_utc('2026-11-18');
$payment = ['paid_at' => '2026-11-17 17:30:00', 'amount' => '0.00', 'currency' => 'USD', 'payment_method' => 'cash_on_delivery'];
$check('COD exactly at the opening boundary may legitimately be zero', true, static fn () => cashbook_payment_row_valid($payment, $asOf, $start));
$check('Pre-opening currency does not count as qualifying', true, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['paid_at' => '2026-11-17 17:29:59', 'currency' => 'MMK']), $asOf, $start
));
$check('Qualifying non-USD receipt fails', false, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['currency' => 'MMK']), $asOf, $start
));
$check('Qualifying negative payment fails', false, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['amount' => '-0.01']), $asOf, $start
));
$check('Future receipt blocks setup before an opening is selected', false, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['paid_at' => '2026-11-18 12:00:01']), $asOf, null
));
$check('Zero timestamp fails before boundary filtering', false, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['paid_at' => '0000-00-00 00:00:00']), $asOf, $start
));
$check('Impossible timestamp fails before boundary filtering', false, static fn () => cashbook_payment_row_valid(
    array_replace($payment, ['paid_at' => '2026-02-29 00:00:00']), $asOf, $start
));

$header = [
    'id' => 1, 'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'start_date' => '2026-11-18',
    'start_at_utc' => '2026-11-17 17:30:00', 'created_at_utc' => '2026-11-18 00:00:00',
    'created_by' => 7, 'created_by_username' => 'admin',
];
$root = [
    'id' => 1, 'cashbook_id' => 1, 'operation_part' => 1, 'entry_type' => 'opening_balance', 'business_date' => '2026-11-18',
    'expense_category' => null, 'reference' => null, 'recorded_at_utc' => '2026-11-18 00:00:00', 'direction' => 'in', 'amount' => '0.00',
    'recorded_by' => 7, 'recorded_by_username' => 'admin', 'operation_id' => str_repeat('a', 64), 'request_hash' => str_repeat('b', 64),
    'replaces_entry_id' => null, 'reverses_entry_id' => null,
];
$reversal = array_replace($root, ['id' => 2, 'direction' => 'out', 'reverses_entry_id' => 1, 'operation_id' => str_repeat('c', 64)]);
$replacement = array_replace($reversal, [
    'id' => 3, 'operation_part' => 2, 'reverses_entry_id' => null, 'replaces_entry_id' => 1, 'amount' => '5.00',
]);
$check('Explicit zero and a valid replacement chain verify the original boundary', $header['start_at_utc'],
    static fn () => cashbook_validate_opening_chain($header, [$root, $reversal, $replacement], $asOf)->format('Y-m-d H:i:s'));
$check('Header without opening assertion cannot become a zero balance', $invalid,
    static fn () => cashbook_validate_opening_chain($header, [], $asOf));
$check('Opening reversal without part two fails safely', $invalid,
    static fn () => cashbook_validate_opening_chain($header, [$root, $reversal], $asOf));
$check('A different amount in an opening reversal fails', $invalid, static fn () => cashbook_validate_opening_chain(
    $header, [$root, array_replace($reversal, ['amount' => '0.01']), $replacement], $asOf
));

$enabled = ['CASHBOOK_ENABLED' => true];
$ready = ['state' => 'ready'];
$uninitialized = ['state' => 'uninitialized', 'setup_source_verified' => true];
$check('Activation is disabled by default even with approval and readiness', false,
    static fn () => cashbook_activation_allowed([], true, $ready, 'complete_read'));
$check('Only Boolean true activates', false, static fn () => cashbook_activation_allowed(['CASHBOOK_ENABLED' => 'true'], true, $ready, 'complete_read'));
$check('Enabled flag and readiness cannot bypass release approval', false,
    static fn () => cashbook_activation_allowed($enabled, false, $ready, 'complete_read'));
$check('Uninitialized does not allow posting', false, static fn () => cashbook_activation_allowed($enabled, true, $uninitialized, 'post_entry'));
$check('Setup requires source checks for the proposed opening boundary', false,
    static fn () => cashbook_activation_allowed($enabled, true, ['state' => 'uninitialized'], 'setup'));
$check('Approved, source-checked uninitialized Cashbook permits setup', true,
    static fn () => cashbook_activation_allowed($enabled, true, $uninitialized, 'setup'));
$check('Approved ready Cashbook permits complete results', true,
    static fn () => cashbook_activation_allowed($enabled, true, $ready, 'complete_read'));

fwrite(STDOUT, "\n$passed passed, $failed failed\n");
exit($failed === 0 ? 0 : 1);
