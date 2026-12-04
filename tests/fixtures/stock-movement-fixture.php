<?php

declare(strict_types=1);

const STOCK_FIXTURE_LEGACY_COLUMNS = ['id', 'product_id', 'admin_id', 'product_name', 'sku', 'admin_username',
    'delta', 'quantity_before', 'quantity_after', 'reason', 'reference', 'operation_id', 'request_hash', 'created_at'];
const STOCK_FIXTURE_PROVENANCE_COLUMNS = ['id', 'product_id', 'actor_user_id', 'product_name', 'sku', 'actor_username', 'origin',
    'delta', 'quantity_before', 'quantity_after', 'reason', 'reference', 'operation_id', 'request_hash', 'created_at'];

/** Returns 'legacy' or 'provenance'; any other column layout, including a staged upgrade, is refused. */
function stock_fixture_movement_schema(PDO $pdo): string
{
    $rows = $pdo->query("SELECT COLUMN_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
    $defaults = array_column($rows, 'COLUMN_DEFAULT', 'COLUMN_NAME');
    $columns = array_keys($defaults);
    if ($columns === STOCK_FIXTURE_LEGACY_COLUMNS) {
        return 'legacy';
    }
    // The staged upgrade still carries the temporary origin default.
    if ($columns === STOCK_FIXTURE_PROVENANCE_COLUMNS && $defaults['origin'] === null) {
        return 'provenance';
    }
    throw new RuntimeException('Fixture stock_movements is neither the legacy nor the final provenance schema; refusing the fixture insert.');
}

/** Inserts one fictional manual adjustment using the column names of the detected schema version. */
function stock_fixture_insert_manual_movement(PDO $pdo, array $movement): string
{
    $schema = stock_fixture_movement_schema($pdo);
    $legacy = $schema === 'legacy';
    $values = [
        'product_id' => $movement['product_id'],
        ($legacy ? 'admin_id' : 'actor_user_id') => $movement['actor_user_id'],
        'product_name' => $movement['product_name'],
        'sku' => $movement['sku'],
        ($legacy ? 'admin_username' : 'actor_username') => $movement['actor_username'],
    ];
    if (!$legacy) {
        $values['origin'] = 'manual_adjustment';
    }
    foreach (['delta', 'quantity_before', 'quantity_after', 'reason', 'operation_id', 'request_hash'] as $field) {
        $values[$field] = $movement[$field];
    }
    $columns = array_keys($values);
    $pdo->prepare('INSERT INTO stock_movements (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')
        ->execute($values);
    return $schema;
}
