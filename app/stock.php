<?php

const STOCK_MOVEMENT_ORIGINS = [
    'manual_adjustment' => 'Manual Adjustment',
    'checkout' => 'Order Checkout',
    'cancellation' => 'Order Cancellation',
    'admin_stock_edit' => 'Admin Stock Edit',
    'product_create' => 'Product Creation',
];

function stock_automatic_tracking_enabled(array $config): bool
{
    return ($config['STOCK_AUTO_MOVEMENTS_ENABLED'] ?? false) === true;
}

function stock_id_value($value): ?string
{
    if (!is_string($value) || strlen($value) > 10 || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1) {
        return null;
    }
    if (strlen($value) === 10 && strcmp($value, '4294967295') > 0) {
        return null;
    }

    return $value;
}

function stock_quantity_value($value): ?string
{
    if (!is_string($value) || strlen($value) > 10 || preg_match('/\A[0-9]{1,10}\z/', $value) !== 1) {
        return null;
    }

    $quantity = ltrim($value, '0');
    if ($quantity === '' || (strlen($quantity) === 10 && strcmp($quantity, '4294967295') > 0)) {
        return null;
    }

    return $quantity;
}

function stock_text_field($value, bool $required): array
{
    if (!is_string($value)) {
        return ['value' => null, 'error' => 'Must be a string.'];
    }
    if (strlen($value) > 4096) {
        return ['value' => null, 'error' => 'Must be no more than 4,096 bytes before trimming.'];
    }
    if (preg_match('//u', $value) !== 1) {
        return ['value' => null, 'error' => 'Must contain valid UTF-8 text.'];
    }
    if (preg_match('/\p{Cc}/u', $value) === 1) {
        return ['value' => null, 'error' => 'Must not contain control characters.'];
    }

    $value = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $value);
    $length = preg_match_all('/./us', $value);
    if ($length > 255) {
        return ['value' => null, 'error' => 'Must be no more than 255 Unicode code points after trimming.'];
    }
    if ($value === '') {
        return ['value' => null, 'error' => $required ? 'This field is required.' : null];
    }

    return ['value' => $value, 'error' => null];
}

function validate_stock_adjustment_fields(array $input): array
{
    $values = [
        'product_id' => stock_id_value($input['product_id'] ?? null),
        'operation' => null,
        'quantity' => stock_quantity_value($input['quantity'] ?? null),
        'reason' => null,
        'reference' => null,
        'operation_id' => null,
    ];
    $errors = [];

    if ($values['product_id'] === null) {
        $errors['product_id'] = 'Product ID must be a canonical decimal string between 1 and 4,294,967,295, without leading zeros.';
    }

    $operation = $input['operation'] ?? null;
    if (!is_string($operation) || !in_array($operation, ['add', 'reduce'], true)) {
        $errors['operation'] = 'Operation must be exactly add or reduce.';
    } else {
        $values['operation'] = $operation;
    }

    if ($values['quantity'] === null) {
        $errors['quantity'] = 'Quantity must be a string of 1 to 10 ASCII digits with a value between 1 and 4,294,967,295.';
    }

    foreach (['reason', 'reference'] as $field) {
        $raw = array_key_exists($field, $input) ? $input[$field] : ($field === 'reference' ? '' : null);
        $result = stock_text_field($raw, $field === 'reason');
        $values[$field] = $result['value'];
        if ($result['error'] !== null) {
            $errors[$field] = $result['error'];
        }
    }

    $operationId = $input['operation_id'] ?? null;
    if (!stock_operation_id_is_valid($operationId)) {
        $errors['operation_id'] = 'Operation ID must be exactly 64 lowercase hexadecimal characters.';
    } else {
        $values['operation_id'] = $operationId;
    }

    return ['values' => $values, 'errors' => $errors];
}

function stock_generate_operation_id(): string
{
    return bin2hex(random_bytes(32));
}

function stock_operation_id_is_valid($value): bool
{
    return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
}

function stock_automatic_operation_id(string $origin, int $scopeId, string|int $operation): string
{
    return hash('sha256', 'stock-automatic-v1:' . $origin . ':' . $scopeId . ':' . $operation);
}

function stock_adjustment_request_json($authenticatedAdminId, array $input): string
{
    // The caller must supply the authenticated server identity, never a request field.
    $adminId = stock_id_value(is_int($authenticatedAdminId) ? (string) $authenticatedAdminId : $authenticatedAdminId);
    if ($adminId === null) {
        throw new InvalidArgumentException('Authenticated admin ID must be a positive canonical ID between 1 and 4,294,967,295.');
    }

    $result = validate_stock_adjustment_fields($input);
    if ($result['errors'] !== []) {
        throw new InvalidArgumentException('Cannot fingerprint an invalid stock adjustment request.');
    }
    $values = $result['values'];
    $tuple = [
        'stock-adjustment-v1',
        $adminId,
        $values['product_id'],
        $values['operation'],
        $values['quantity'],
        $values['reason'],
        $values['reference'],
    ];

    return json_encode($tuple, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function stock_adjustment_fingerprint($authenticatedAdminId, array $input): string
{
    return hash('sha256', stock_adjustment_request_json($authenticatedAdminId, $input));
}

class StockAdjustmentException extends RuntimeException
{
}

function stock_schema_state(PDO $pdo): string
{
    require_once __DIR__ . '/schema_compat.php';

    try {
        if (
            PHP_INT_SIZE < 8 ||
            $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' ||
            $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION ||
            $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)
        ) {
            return 'unsupported_runtime';
        }
        $runtime = $pdo->query(
            'SELECT VERSION() AS version, @@SESSION.foreign_key_checks AS foreign_key_checks,
                    @@SESSION.check_constraint_checks AS check_constraint_checks,
                    @@SESSION.autocommit AS autocommit'
        )->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($runtime) ||
            preg_match('/\A(?:5\.5\.5-)?(\d+\.\d+\.\d+)-MariaDB\b/i', (string) ($runtime['version'] ?? ''), $version) !== 1 ||
            !version_compare($version[1], '10.4.0', '>=') ||
            (string) ($runtime['foreign_key_checks'] ?? '') !== '1' ||
            (string) ($runtime['check_constraint_checks'] ?? '') !== '1' ||
            (string) ($runtime['autocommit'] ?? '') !== '1'
        ) {
            return 'unsupported_runtime';
        }
        $meta = schema_metadata($pdo, ['users', 'products', 'stock_movements']);
        return schema_stock_movement_state($pdo, $meta);
    } catch (Throwable $exception) {
        return 'unavailable';
    }
}

function stock_require_provenance(PDO $pdo): void
{
    if (stock_schema_state($pdo) !== 'ready') {
        throw new StockAdjustmentException('stock_provenance_unavailable');
    }
}

function stock_manual_schema_ready(string $state): bool
{
    return in_array($state, ['ready', 'legacy'], true);
}

// The ID comes from an authenticated session. Read the snapshot and current role under a lock.
function stock_lock_actor(PDO $pdo, int|string $actorId, string $role): array
{
    $statement = $pdo->prepare('SELECT id, username, role, is_active FROM users WHERE id = :id LOCK IN SHARE MODE');
    $statement->execute(['id' => $actorId]);
    $actor = $statement->fetch(PDO::FETCH_ASSOC);
    if ($actor === false || (string) $actor['role'] !== $role || (int) $actor['is_active'] !== 1) {
        throw new StockAdjustmentException($role === 'admin' ? 'invalid_admin' : 'invalid_customer');
    }

    return $actor;
}

function stock_insert_movement(PDO $pdo, array $movement, bool $legacy = false): void
{
    if (!$pdo->inTransaction()) {
        throw new StockAdjustmentException('movement_requires_transaction');
    }
    $actorIdColumn = $legacy ? 'admin_id' : 'actor_user_id';
    $actorUsernameColumn = $legacy ? 'admin_username' : 'actor_username';
    $originColumn = $legacy ? '' : ', origin';
    $originParameter = $legacy ? '' : ', :origin';
    if ($legacy) {
        if ($movement['origin'] !== 'manual_adjustment') {
            throw new StockAdjustmentException('stock_provenance_unavailable');
        }
        unset($movement['origin']);
    }

    $insert = $pdo->prepare(
        "INSERT INTO stock_movements (
            product_id, {$actorIdColumn}, product_name, sku, {$actorUsernameColumn}, delta,
            quantity_before, quantity_after, reason, reference, operation_id, request_hash{$originColumn}
         ) VALUES (
            :product_id, :actor_user_id, :product_name, :sku, :actor_username, :delta,
            :quantity_before, :quantity_after, :reason, :reference, :operation_id, :request_hash{$originParameter}
         )"
    );
    if (!$insert->execute($movement) || $insert->rowCount() !== 1) {
        throw new StockAdjustmentException('movement_record_failed');
    }
}

function stock_record_automatic_movement(
    PDO $pdo,
    array $actor,
    array $product,
    int $before,
    int $after,
    string $origin,
    string $operationId,
    ?string $reference = null
): void {
    stock_insert_movement($pdo, [
        'product_id' => $product['id'],
        'actor_user_id' => $actor['id'],
        'product_name' => $product['name'],
        'sku' => $product['sku'],
        'actor_username' => $actor['username'],
        'delta' => $after - $before,
        'quantity_before' => $before,
        'quantity_after' => $after,
        'reason' => STOCK_MOVEMENT_ORIGINS[$origin],
        'reference' => $reference,
        'operation_id' => $operationId,
        'request_hash' => hash('sha256', json_encode([
            'stock-automatic-v1', $origin, $operationId, (string) $actor['id'], (string) $product['id'],
            $before, $after, $reference,
        ], JSON_THROW_ON_ERROR)),
        'origin' => $origin,
    ]);
}

function stock_adjustment_outcome(string $status, ?string $operationId, ?array $movement = null): array
{
    return [
        'status' => $status,
        'operation_id' => $operationId,
        'movement' => $movement,
        'lookup_required' => in_array($status, ['outcome_unknown', 'rollback_unconfirmed', 'lookup_unavailable'], true),
        'discard_connection' => in_array($status, ['outcome_unknown', 'rollback_unconfirmed', 'lookup_unavailable'], true),
    ];
}

function stock_database_error(Throwable $exception): string
{
    if (!$exception instanceof PDOException) {
        return 'database_error';
    }
    $info = $exception->errorInfo ?? [];
    $state = (string) ($info[0] ?? $exception->getCode());
    $code = (int) ($info[1] ?? 0);
    if ($state === '23000' && $code === 1062) {
        return preg_match('/\bfor key [\'`](?:stock_movements\.)?uq_stock_movements_operation[\'`]\s*\z/i', (string) ($info[2] ?? '')) === 1
            ? 'duplicate_operation'
            : 'duplicate_key';
    }
    if ($state === '40001' && $code === 1213) {
        return 'deadlock';
    }
    if ($state === 'HY000' && $code === 1205) {
        return 'lock_timeout';
    }
    if (in_array($code, [1054, 1146], true)) {
        return 'schema_incompatible';
    }

    return 'database_error';
}

function stock_rollback_confirmed(PDO $pdo): bool
{
    try {
        if ($pdo->inTransaction() && !$pdo->rollBack()) {
            return false;
        }

        return !$pdo->inTransaction();
    } catch (Throwable $exception) {
        return false;
    }
}

function stock_existing_adjustment(PDO $pdo, string $adminId, string $operationId, string $requestHash, bool $legacy): array
{
    $actorColumn = $legacy ? 'admin_id' : 'actor_user_id';
    $origin = $legacy ? "'manual_adjustment' AS origin" : 'origin';
    $statement = $pdo->prepare(
        "SELECT id, product_id, {$actorColumn} AS actor_user_id, {$origin},
                delta, quantity_before, quantity_after, created_at, request_hash
         FROM stock_movements WHERE operation_id = :operation_id FOR UPDATE"
    );
    $statement->execute(['operation_id' => $operationId]);
    $movement = $statement->fetch(PDO::FETCH_ASSOC);
    if ($movement === false) {
        return stock_adjustment_outcome('not_found', $operationId);
    }
    if ($movement['origin'] !== 'manual_adjustment' || (string) $movement['actor_user_id'] !== $adminId ||
        !hash_equals((string) $movement['request_hash'], $requestHash)) {
        return stock_adjustment_outcome('operation_conflict', $operationId);
    }

    return stock_adjustment_outcome('replayed', $operationId, [
        'id' => (string) $movement['id'],
        'product_id' => (string) $movement['product_id'],
        'admin_id' => (string) $movement['actor_user_id'],
        'delta' => (string) $movement['delta'],
        'quantity_before' => (string) $movement['quantity_before'],
        'quantity_after' => (string) $movement['quantity_after'],
        'created_at' => (string) $movement['created_at'],
    ]);
}

function stock_execute_adjustment(PDO $pdo, $authenticatedAdminId, array $input, bool $apply): array
{
    $validation = validate_stock_adjustment_fields($input);
    $values = $validation['values'];
    $operationId = $values['operation_id'];
    try {
        if ($pdo->inTransaction()) {
            return stock_adjustment_outcome('nested_transaction', $operationId);
        }
    } catch (Throwable $exception) {
        return stock_adjustment_outcome('lookup_unavailable', $operationId);
    }
    $adminId = stock_id_value(is_int($authenticatedAdminId) ? (string) $authenticatedAdminId : $authenticatedAdminId);
    if ($adminId === null) {
        return stock_adjustment_outcome('invalid_admin', $operationId);
    }
    if ($validation['errors'] !== []) {
        return stock_adjustment_outcome('invalid_request', $operationId);
    }
    // Fingerprint the original input: B1's canonical optional reference is null, but submitted null is invalid.
    $requestHash = stock_adjustment_fingerprint($adminId, $input);
    $schemaState = stock_schema_state($pdo);
    if (!stock_manual_schema_ready($schemaState)) {
        return stock_adjustment_outcome('schema_' . $schemaState, $operationId);
    }
    $legacy = $schemaState === 'legacy';

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $phase = 'begin';
        try {
            if (!$pdo->beginTransaction()) {
                throw new StockAdjustmentException('database_error');
            }
            $phase = 'read';
            $admin = stock_lock_actor($pdo, $adminId, 'admin');

            $productStatement = $pdo->prepare(
                'SELECT id, name, sku, stock_quantity FROM products WHERE id = :id FOR UPDATE'
            );
            $productStatement->execute(['id' => $values['product_id']]);
            $product = $productStatement->fetch(PDO::FETCH_ASSOC);
            $existing = stock_existing_adjustment($pdo, $adminId, $operationId, $requestHash, $legacy);
            if ($existing['status'] !== 'not_found' || !$apply) {
                if (!stock_rollback_confirmed($pdo)) {
                    return stock_adjustment_outcome('rollback_unconfirmed', $operationId);
                }

                return $existing;
            }
            if ($product === false) {
                throw new StockAdjustmentException('product_not_found');
            }

            $before = (int) $product['stock_quantity'];
            $quantity = (int) $values['quantity'];
            if ($values['operation'] === 'reduce' && $quantity > $before) {
                throw new StockAdjustmentException('insufficient_stock');
            }
            if ($values['operation'] === 'add' && $quantity > 4294967295 - $before) {
                throw new StockAdjustmentException('stock_overflow');
            }
            $delta = $values['operation'] === 'add' ? $quantity : -$quantity;
            $after = $before + $delta;
            $phase = 'update';
            $update = $pdo->prepare(
                'UPDATE products SET stock_quantity = :quantity_after
                 WHERE id = :product_id AND stock_quantity = :quantity_before'
            );
            $update->execute([
                'quantity_after' => $after,
                'product_id' => $values['product_id'],
                'quantity_before' => $before,
            ]);
            if ($update->rowCount() !== 1) {
                throw new StockAdjustmentException('stock_update_failed');
            }

            $phase = 'insert';
            stock_insert_movement($pdo, [
                'product_id' => $values['product_id'],
                'actor_user_id' => $adminId,
                'product_name' => (string) $product['name'],
                'sku' => (string) $product['sku'],
                'actor_username' => (string) $admin['username'],
                'delta' => $delta,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reason' => $values['reason'],
                'reference' => $values['reference'],
                'operation_id' => $operationId,
                'request_hash' => $requestHash,
                'origin' => 'manual_adjustment',
            ], $legacy);
            $phase = 'result';
            $result = stock_existing_adjustment($pdo, $adminId, $operationId, $requestHash, $legacy);
            if ($result['status'] !== 'replayed') {
                throw new StockAdjustmentException('movement_record_failed');
            }
            $phase = 'commit';
            if (!$pdo->commit()) {
                throw new StockAdjustmentException('outcome_unknown');
            }
            $result['status'] = 'applied';

            return $result;
        } catch (Throwable $exception) {
            $rolledBack = stock_rollback_confirmed($pdo);
            // A rollback acknowledgement cannot undo a COMMIT the server may already have accepted.
            if ($phase === 'commit') {
                return stock_adjustment_outcome('outcome_unknown', $operationId);
            }
            if (!$rolledBack) {
                return stock_adjustment_outcome('rollback_unconfirmed', $operationId);
            }
            $error = $exception instanceof StockAdjustmentException ? $exception->getMessage() : stock_database_error($exception);
            if ($phase === 'insert' && $error === 'duplicate_operation') {
                $resolved = lookup_stock_adjustment($pdo, $adminId, $input);
                if (in_array($resolved['status'], ['replayed', 'operation_conflict'], true)) {
                    return $resolved;
                }

                return stock_adjustment_outcome($resolved['status'] === 'not_found' ? 'duplicate_operation' : 'lookup_unavailable', $operationId);
            }
            if (in_array($error, ['deadlock', 'lock_timeout'], true) && $attempt < 3) {
                usleep(25000 * $attempt);
                continue;
            }

            return stock_adjustment_outcome($error, $operationId);
        }
    }

    return stock_adjustment_outcome('database_error', $operationId);
}

// The identity argument must come from server-side authentication, never submitted fields.
function apply_manual_stock_adjustment(PDO $pdo, $authenticatedAdminId, array $input): array
{
    return stock_execute_adjustment($pdo, $authenticatedAdminId, $input, true);
}

// After outcome_unknown, supply a fresh primary connection and the unchanged identity/payload; not_found is not proof of failure.
function lookup_stock_adjustment(PDO $pdo, $authenticatedAdminId, array $input): array
{
    return stock_execute_adjustment($pdo, $authenticatedAdminId, $input, false);
}
