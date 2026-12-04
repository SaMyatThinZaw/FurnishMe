<?php

/** Shared order-schema checks and transactional order operations. */

require_once __DIR__ . '/schema_compat.php';
require_once __DIR__ . '/stock.php';
require_once __DIR__ . '/refunds.php';

class OrderPlacementException extends RuntimeException
{
}

function commerce_schema_state(PDO $pdo): string
{
    $meta = schema_metadata($pdo, ['orders', 'order_items', 'users', 'categories', 'products']);

    $present = array_intersect(['orders', 'order_items'], array_keys($meta['tables']));
    if ($present === []) {
        return 'missing';
    }
    if (count($present) !== 2) {
        return 'partial';
    }

    foreach (['users', 'categories', 'products', 'orders', 'order_items'] as $table) {
        if (!schema_table_matches($meta, $table)) {
            return 'incompatible';
        }
    }

    return 'ready';
}

function commerce_schema_message(string $state, bool $isAdministrator = false): string
{
    if ($state === 'missing') {
        return $isAdministrator
            ? 'Order management has not been activated. Run "php scripts/migrate-orders.php check" and then the explicit apply command from the project root.'
            : 'Ordering is not available while the store is being set up. Your cart has been kept.';
    }

    return $isAdministrator
        ? 'The order-management database setup is incomplete or incompatible. Please inspect it before using order management.'
        : 'Ordering is temporarily unavailable. Your cart has been kept.';
}

function checkout_token(int $userId): string
{
    // Legacy tokens were never bound to a cart and cannot authorize session cleanup.
    unset($_SESSION['checkout_token']);
    $intent = $_SESSION['checkout_intent'] ?? null;
    if (($intent['user_id'] ?? null) !== $userId) {
        $intent = ['user_id' => $userId, 'token' => bin2hex(random_bytes(32))];
        $_SESSION['checkout_intent'] = $intent;
    }

    return $intent['token'];
}

function checkout_intent_matches(int $userId, string $token): bool
{
    $intent = $_SESSION['checkout_intent'] ?? null;
    return ($intent['user_id'] ?? null) === $userId && ($intent['token'] ?? null) === $token;
}

function reconcile_committed_checkout(int $userId, string $token): void
{
    // PHP holds the session lock through checkout. Each cart change invalidates this intent.
    if (checkout_intent_matches($userId, $token)) {
        cart_clear();
        unset($_SESSION['checkout_intent']);
    }
}

function order_status_label(string $status): string
{
    $labels = [
        'pending' => 'Pending',
        'processing' => 'Processing',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    return $labels[$status] ?? 'Unknown';
}

function order_status_transition_allowed(string $current, string $target): bool
{
    $allowed = [
        'pending' => ['processing', 'cancelled'],
        'processing' => ['completed', 'cancelled'],
    ];

    return in_array($target, $allowed[$current] ?? [], true);
}

function order_payments_table_available(PDO $pdo): bool
{
    $statement = $pdo->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_payments' AND TABLE_TYPE = 'BASE TABLE' LIMIT 1"
    );

    return $statement !== false && $statement->fetchColumn() !== false;
}

function order_payment_state(PDO $pdo, int $orderId): array
{
    if (!order_payments_table_available($pdo)) {
        return ['state' => 'unavailable', 'payment' => null];
    }

    $statement = $pdo->prepare(
        'SELECT id, order_id, receipt_reference, amount, currency, payment_method, recorded_by, paid_at,
                UNIX_TIMESTAMP(paid_at) AS paid_epoch, UNIX_TIMESTAMP() AS now_epoch
         FROM order_payments
         WHERE order_id = :order_id
         LIMIT 1'
    );
    $statement->execute(['order_id' => $orderId]);
    $payment = $statement->fetch(PDO::FETCH_ASSOC);

    if ($payment === false) {
        return ['state' => 'unpaid', 'payment' => null];
    }

    return ['state' => 'paid', 'payment' => $payment];
}

function order_document_payment_status(array $paymentState, array $refundState): string
{
    if ($paymentState['state'] !== 'paid') {
        return $paymentState['state'];
    }
    return $refundState['state'] === 'none' ? 'paid' : $refundState['state'];
}

/**
 * Batched read-only payment states for an order list. Returns a map of
 * order id => 'paid'|'refunded'|'unpaid'. Orders missing from the
 * map could not be checked and should be shown as 'unavailable'.
 */
function orders_payment_states(PDO $pdo, array $orders): array
{
    return $orders === [] ? [] : orders_payment_lookup($pdo, $orders)['states'];
}

/** Payment availability is independent of how many orders match the current filters. */
function orders_payment_lookup(PDO $pdo, array $orders): array
{
    $orderIds = [];
    foreach ($orders as $order) {
        $orderIds[] = (int) $order['id'];
    }
    $unavailable = ['available' => false, 'states' => []];
    try {
        if (!order_payments_table_available($pdo)) {
            return $unavailable;
        }
        $placeholders = [];
        $parameters = [];
        foreach ($orderIds as $index => $orderId) {
            $name = 'order_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $orderId;
        }
        $refundTable = $pdo->query(
            "SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_refunds' AND TABLE_TYPE = 'BASE TABLE' LIMIT 1"
        )->fetchColumn() !== false;
        if (!$refundTable) {
            return $unavailable;
        }
        if ($orderIds === []) {
            return ['available' => true, 'states' => []];
        }
        $statement = $pdo->prepare(
            "SELECT p.order_id, MAX(r.id) AS refund_id FROM order_payments p LEFT JOIN order_refunds r ON r.payment_id = p.id
             WHERE p.order_id IN (" . implode(', ', $placeholders) . ') GROUP BY p.order_id'
        );
        $statement->execute($parameters);
        $paidIds = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $payment) {
            $paidIds[(int) $payment['order_id']] = $payment['refund_id'] === null ? 'paid' : 'refunded';
        }
        $states = [];
        foreach ($orderIds as $orderId) {
            $states[$orderId] = $paidIds[$orderId] ?? 'unpaid';
        }

        return ['available' => true, 'states' => $states];
    } catch (PDOException $exception) {
        error_log('Order payment states could not be loaded (' . get_class($exception) . ').');
        return $unavailable;
    }
}

const ORDER_DELIVERY_FIELDS = [
    'recipient_name' => ['Recipient Name', 180],
    'phone_number' => ['Phone Number', 50],
    'delivery_address' => ['Delivery Address', 4000],
    'delivery_notes' => ['Delivery Notes', 4000],
];

function validate_order_delivery(array $submitted): array
{
    $values = $errors = [];
    foreach (ORDER_DELIVERY_FIELDS as $field => [$label, $limit]) {
        $value = array_key_exists($field, $submitted) ? $submitted[$field] : '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            $values[$field] = '';
            $errors[$field] = 'Enter valid text for ' . strtolower($label) . '.';
            continue;
        }

        $values[$field] = trim($value);
        if ($values[$field] === '' && $field !== 'delivery_notes') {
            $errors[$field] = 'Enter a ' . strtolower($label) . '.';
        } elseif (mb_strlen($values[$field], 'UTF-8') > $limit) {
            $errors[$field] = $label . ' must be ' . number_format($limit) . ' characters or fewer.';
        }
    }

    return [$values, $errors];
}

function order_delivery_can_edit(string $status, string $paymentState): bool
{
    return $status === 'pending' && $paymentState === 'unpaid';
}

function order_delivery_values(array $order): array
{
    $values = [];
    foreach (ORDER_DELIVERY_FIELDS as $field => $_) {
        $values[$field] = (string) $order[$field];
    }

    return $values;
}

function order_delivery_version(array $order): string
{
    return hash('sha256', serialize(order_delivery_values($order)));
}

/**
 * Updates a Customer's delivery snapshot in its own order-locked transaction.
 * Returns saved (including an identical retry), stale, invalid, or an eligibility
 * result (not_found, processing, locked, payment_unavailable, payment_changed).
 * A failed write has stopped or rolled back. Reopen the order after unconfirmed.
 */
function update_order_delivery(PDO $pdo, int $orderId, int $customerId, array $submitted): array
{
    if ($pdo->inTransaction()) {
        return ['state' => 'failed'];
    }

    $commitAttempted = false;
    try {
        // The Admin status, COD and refund operations all acquire this order lock first.
        // Read payment state after acquiring it, with a fresh snapshot for the grouped lookup.
        if ($pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || !$pdo->beginTransaction()) {
            return ['state' => 'failed'];
        }
        $statement = $pdo->prepare(
            'SELECT id, status, recipient_name, phone_number, delivery_address, delivery_notes
             FROM orders WHERE id = :id AND user_id = :user_id FOR UPDATE'
        );
        $statement->execute(['id' => $orderId, 'user_id' => $customerId]);
        $order = $statement->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            return ['state' => 'not_found'];
        }
        if ($order['status'] !== 'pending') {
            return ['state' => $order['status'] === 'processing' ? 'processing' : 'locked'];
        }
        $paymentState = orders_payment_states($pdo, [$order])[$orderId] ?? 'unavailable';
        if (!order_delivery_can_edit($order['status'], $paymentState)) {
            return ['state' => $paymentState === 'unavailable' ? 'payment_unavailable' : 'payment_changed'];
        }

        $version = $submitted['delivery_version'] ?? null;
        if (!is_string($version) || preg_match('/\A[0-9a-f]{64}\z/', $version) !== 1) {
            return ['state' => 'stale'];
        }
        [$values, $errors] = validate_order_delivery($submitted);
        $unchanged = $errors === [] && $values === order_delivery_values($order);
        if (!$unchanged && !hash_equals(order_delivery_version($order), $version)) {
            return ['state' => 'stale'];
        }
        if ($errors !== []) {
            return ['state' => 'invalid', 'values' => $values, 'errors' => $errors, 'version' => $version];
        }
        if (!$unchanged) {
            $update = $pdo->prepare(
                'UPDATE orders SET recipient_name = :recipient_name, phone_number = :phone_number,
                    delivery_address = :delivery_address, delivery_notes = :delivery_notes
                 WHERE id = :id AND user_id = :user_id'
            );
            $values['delivery_notes'] = $values['delivery_notes'] === '' ? null : $values['delivery_notes'];
            if (!$update->execute($values + ['id' => $orderId, 'user_id' => $customerId])) {
                throw new PDOException('Delivery update did not execute.');
            }
        }

        $commitAttempted = true;
        if (!$pdo->commit()) {
            throw new PDOException('Delivery commit was not acknowledged.');
        }
        return ['state' => 'saved'];
    } catch (PDOException $exception) {
        // A closed transaction after COMMIT cannot tell us whether MariaDB saved the write.
        try {
            if ((!$commitAttempted || $pdo->inTransaction()) && stock_rollback_confirmed($pdo)) {
                return ['state' => 'failed'];
            }
        } catch (PDOException $rollbackException) {
            // The connection could not confirm the transaction state.
        }
        return ['state' => 'unconfirmed'];
    } finally {
        stock_rollback_confirmed($pdo);
    }
}

/** Resolve a previously committed attempt within the authenticated customer account. */
function order_for_checkout_token(PDO $pdo, int $userId, string $token): ?array
{
    $statement = $pdo->prepare(
        'SELECT id, order_reference
         FROM orders
         WHERE user_id = :user_id AND checkout_token = :checkout_token
         LIMIT 1'
    );
    $statement->execute([
        'user_id' => $userId,
        'checkout_token' => $token,
    ]);
    $order = $statement->fetch(PDO::FETCH_ASSOC);

    return $order === false ? null : $order;
}

function is_duplicate_key_exception(PDOException $exception): bool
{
    $errorInfo = $exception->errorInfo;

    return $exception->getCode() === '23000'
        && isset($errorInfo[1])
        && (int) $errorInfo[1] === 1062;
}

/**
 * Owns the order, snapshot and stock transaction. The caller validates delivery
 * input and reconciles an uncertain commit using the same customer and token.
 * Persist the locked catalogue identity and exact-cent prices in order items so
 * later catalogue edits cannot change the customer's historical document.
 */
function place_cod_order(
    PDO $pdo,
    int $userId,
    string $token,
    array $quantities,
    array $delivery,
    bool $trackStock = false
): int {
    $existing = order_for_checkout_token($pdo, $userId, $token);
    if ($existing !== null) {
        return (int) $existing['id'];
    }
    if ($quantities === []) {
        throw new OrderPlacementException('empty_cart');
    }

    // Validate product IDs in a stable order and lock the catalogue rows by ascending ID.
    ksort($quantities, SORT_NUMERIC);
    $placeholders = [];
    $parameters = [];
    $index = 0;
    foreach ($quantities as $productId => $quantity) {
        if (!is_int($productId) || $productId < 1 || !is_int($quantity) || $quantity < 1 || $quantity > CART_MAX_QUANTITY) {
            throw new OrderPlacementException('invalid_cart');
        }
        $placeholder = 'product_' . $index++;
        $placeholders[] = ':' . $placeholder;
        $parameters[$placeholder] = $productId;
    }

    if ($trackStock) {
        stock_require_provenance($pdo);
    }
    if (!$pdo->beginTransaction()) {
        throw new OrderPlacementException('transaction_start_failed');
    }
    try {
        $actor = $trackStock ? stock_lock_actor($pdo, $userId, 'customer') : null;
        $products = $pdo->prepare(
            'SELECT p.id, p.sku, p.name, p.price, p.stock_quantity, p.is_active,
                    c.is_active AS category_active
             FROM products AS p
             INNER JOIN categories AS c ON c.id = p.category_id
             WHERE p.id IN (' . implode(', ', $placeholders) . ')
             ORDER BY p.id ASC
             FOR UPDATE'
        );
        $products->execute($parameters);
        $lockedProducts = $products->fetchAll(PDO::FETCH_ASSOC);
        if (count($lockedProducts) !== count($quantities)) {
            throw new OrderPlacementException('unavailable_cart');
        }

        $items = [];
        $totalCents = 0;
        foreach ($lockedProducts as $product) {
            $productId = (int) $product['id'];
            $quantity = $quantities[$productId] ?? 0;
            if (
                $quantity < 1 ||
                (int) $product['is_active'] !== 1 ||
                (int) $product['category_active'] !== 1 ||
                (int) $product['stock_quantity'] < $quantity
            ) {
                throw new OrderPlacementException('unavailable_cart');
            }

            $unitCents = money_to_cents((string) $product['price']);
            $lineCents = checked_line_total($unitCents, $quantity);
            $totalCents = checked_total_add($totalCents, $lineCents);
            $items[] = [
                'product_id' => $productId,
                'product_name' => (string) $product['name'],
                'sku' => (string) $product['sku'],
                'quantity' => $quantity,
                'stock_before' => (int) $product['stock_quantity'],
                'unit_cents' => $unitCents,
                'line_cents' => $lineCents,
            ];
        }

        $orderReference = 'FM-' . date('Ymd') . '-' . strtoupper(substr($token, 0, 16));
        $orderInsert = $pdo->prepare(
            'INSERT INTO orders (
                order_reference, user_id, recipient_name, phone_number, delivery_address,
                delivery_notes, currency, order_total, payment_method, status, checkout_token
             ) VALUES (
                :order_reference, :user_id, :recipient_name, :phone_number, :delivery_address,
                :delivery_notes, :currency, :order_total, :payment_method, :status, :checkout_token
             )'
        );
        $orderInsert->execute([
            'order_reference' => $orderReference,
            'user_id' => $userId,
            'recipient_name' => $delivery['recipient_name'],
            'phone_number' => $delivery['phone_number'],
            'delivery_address' => $delivery['delivery_address'],
            'delivery_notes' => $delivery['delivery_notes'] !== '' ? $delivery['delivery_notes'] : null,
            'currency' => 'USD',
            'order_total' => cents_to_decimal($totalCents),
            'payment_method' => 'cash_on_delivery',
            'status' => 'pending',
            'checkout_token' => $token,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        // Keep names, SKUs and prices on the order so later catalogue edits cannot change its receipt.
        $itemInsert = $pdo->prepare(
            'INSERT INTO order_items (
                order_id, product_id, product_name, sku, unit_price, quantity, line_total
             ) VALUES (
                :order_id, :product_id, :product_name, :sku, :unit_price, :quantity, :line_total
             )'
        );
        $stockUpdate = $pdo->prepare(
            'UPDATE products
             SET stock_quantity = stock_quantity - :quantity_delta
             WHERE id = :product_id AND stock_quantity >= :quantity_min'
        );
        foreach ($items as $item) {
            $itemInsert->execute([
                'order_id' => $orderId,
                'product_id' => $item['product_id'],
                'product_name' => $item['product_name'],
                'sku' => $item['sku'],
                'unit_price' => cents_to_decimal($item['unit_cents']),
                'quantity' => $item['quantity'],
                'line_total' => cents_to_decimal($item['line_cents']),
            ]);
            $stockUpdate->execute([
                'quantity_delta' => $item['quantity'],
                'quantity_min' => $item['quantity'],
                'product_id' => $item['product_id'],
            ]);
            if ($stockUpdate->rowCount() !== 1) {
                throw new OrderPlacementException('unavailable_cart');
            }
            if ($actor !== null) {
                stock_record_automatic_movement(
                    $pdo,
                    $actor,
                    ['id' => $item['product_id'], 'name' => $item['product_name'], 'sku' => $item['sku']],
                    $item['stock_before'],
                    $item['stock_before'] - $item['quantity'],
                    'checkout',
                    stock_automatic_operation_id('checkout', $orderId, $item['product_id']),
                    $orderReference
                );
            }
        }

        if (!$pdo->commit()) {
            throw new OrderPlacementException('checkout_commit_unconfirmed');
        }

        return $orderId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function update_order_status(PDO $pdo, int $orderId, string $targetStatus): string
{
    $commitAttempted = false;
    try {
        if (!$pdo->beginTransaction()) {
            return 'failed';
        }
        $statement = $pdo->prepare('SELECT id, status FROM orders WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $orderId]);
        $order = $statement->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            return stock_rollback_confirmed($pdo) ? 'not_found' : 'failed';
        }
        if ($targetStatus === 'cancelled') {
            // Cancellations are handled exclusively through the transactional
            // cancel_order_and_restore_stock() workflow, which enforces the
            // paid-order cancellation guard. Generic status updates cannot
            // cancel orders.
            return stock_rollback_confirmed($pdo) ? 'invalid_transition' : 'failed';
        }
        if (!order_status_transition_allowed((string) $order['status'], $targetStatus)) {
            return stock_rollback_confirmed($pdo) ? 'invalid_transition' : 'failed';
        }

        $update = $pdo->prepare(
            'UPDATE orders SET status = :target_status
             WHERE id = :id AND status = :current_status'
        );
        $update->execute([
            'target_status' => $targetStatus,
            'id' => $orderId,
            'current_status' => $order['status'],
        ]);
        if ($update->rowCount() !== 1) {
            throw new OrderPlacementException('status_update_failed');
        }
        $commitAttempted = true;
        if ($pdo->commit()) {
            return 'updated';
        }
        throw new OrderPlacementException('status_update_commit_unconfirmed');
    } catch (Throwable $exception) {
        $rolledBack = stock_rollback_confirmed($pdo);
        error_log('Order status write failed (' . get_class($exception) . ').');
        return $commitAttempted || !$rolledBack ? 'unconfirmed' : 'failed';
    }
}

function cancel_order_and_restore_stock(PDO $pdo, int $orderId, int $adminId = 0, bool $trackStock = false): string
{
    if (!$pdo->beginTransaction()) {
        throw new OrderPlacementException('transaction_start_failed');
    }
    $commitAttempted = false;
    try {
        $orderStatement = $pdo->prepare('SELECT id, status, order_reference FROM orders WHERE id = :id FOR UPDATE');
        $orderStatement->execute(['id' => $orderId]);
        $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            $pdo->rollBack();
            return 'not_found';
        }
        if ($order['status'] === 'cancelled') {
            $pdo->rollBack();
            return 'already_cancelled';
        }
        if (!in_array($order['status'], ['pending', 'processing'], true)) {
            $pdo->rollBack();
            return 'invalid_transition';
        }
        $paymentState = order_payment_state($pdo, (int) $orderId);
        if ($paymentState['state'] === 'paid') {
            // A recorded full COD payment keeps the order from being cancelled
            // and its stock from being restored again.
            $pdo->rollBack();

            return 'order_paid';
        }
        if ($paymentState['state'] === 'unavailable') {
            // Payment tracking is unavailable, so an unpaid assumption could
            // cancel a paid order. Fail safely without changing the order status
            // or restoring stock.
            $pdo->rollBack();

            return 'payment_tracking_unavailable';
        }

        $actor = null;
        if ($trackStock) {
            stock_require_provenance($pdo);
            $actor = stock_lock_actor($pdo, $adminId, 'admin');
        }

        $itemsStatement = $pdo->prepare(
            'SELECT product_id, quantity
             FROM order_items
             WHERE order_id = :order_id
             ORDER BY product_id ASC
             FOR UPDATE'
        );
        $itemsStatement->execute(['order_id' => $orderId]);
        $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
        if ($items === []) {
            throw new OrderPlacementException('missing_order_items');
        }

        $productQuantities = [];
        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $quantity = (int) $item['quantity'];
            $restoredQuantity = ($productQuantities[$productId] ?? 0) + $quantity;
            if ($quantity < 1 || $restoredQuantity > 4294967295) {
                throw new OrderPlacementException('stock_restore_failed');
            }
            $productQuantities[$productId] = $restoredQuantity;
        }
        $productPlaceholders = [];
        $productParameters = [];
        foreach (array_keys($productQuantities) as $index => $productId) {
            $name = 'product_' . $index;
            $productPlaceholders[] = ':' . $name;
            $productParameters[$name] = $productId;
        }
        $productLocks = $pdo->prepare(
            'SELECT id, name, sku, stock_quantity
             FROM products
             WHERE id IN (' . implode(', ', $productPlaceholders) . ')
             ORDER BY id ASC
             FOR UPDATE'
        );
        $productLocks->execute($productParameters);
        $products = $productLocks->fetchAll(PDO::FETCH_ASSOC);
        if (count($products) !== count($productQuantities)) {
            throw new OrderPlacementException('missing_order_product');
        }

        $restock = $pdo->prepare(
            'UPDATE products
             SET stock_quantity = stock_quantity + :quantity
             WHERE id = :product_id AND stock_quantity <= :maximum_stock'
        );
        foreach ($products as $product) {
            $productId = (int) $product['id'];
            $quantity = $productQuantities[$productId];
            $restock->execute([
                'quantity' => $quantity,
                'product_id' => $productId,
                'maximum_stock' => 4294967295 - $quantity,
            ]);
            if ($restock->rowCount() !== 1) {
                throw new OrderPlacementException('stock_restore_failed');
            }
            if ($actor !== null) {
                $before = (int) $product['stock_quantity'];
                stock_record_automatic_movement(
                    $pdo,
                    $actor,
                    $product,
                    $before,
                    $before + $quantity,
                    'cancellation',
                    stock_automatic_operation_id('cancellation', $orderId, $productId),
                    $order['order_reference']
                );
            }
        }

        $cancel = $pdo->prepare(
            "UPDATE orders SET status = 'cancelled'
             WHERE id = :id AND status = :current_status"
        );
        $cancel->execute([
            'id' => $orderId,
            'current_status' => $order['status'],
        ]);
        if ($cancel->rowCount() !== 1) {
            throw new OrderPlacementException('cancel_failed');
        }
        $commitAttempted = true;
        if (!$pdo->commit()) {
            throw new OrderPlacementException('cancellation_commit_unconfirmed');
        }

        return 'cancelled';
    } catch (Throwable $exception) {
        $rolledBack = stock_rollback_confirmed($pdo);
        if ($commitAttempted || !$rolledBack) {
            error_log('Order cancellation outcome could not be confirmed.');
            return 'unconfirmed';
        }
        throw $exception;
    }
}

function product_has_order_history(PDO $pdo, int $productId): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM order_items WHERE product_id = :product_id LIMIT 1'
    );
    $statement->execute(['product_id' => $productId]);

    return $statement->fetchColumn() !== false;
}

/**
 * Records the full Cash on Delivery payment for an order.
 *
 * Returns a status code: 'recorded', 'already_paid', 'not_found', 'payment_order_cancelled'
 * or 'failed' if the attempt could not complete. An 'unconfirmed' result requires
 * a fresh payment read before retrying. The transaction locks the order before
 * the Admin actor, and the unique payment row protects the order from duplicates.
 */
function record_full_cod_payment(PDO $pdo, int $orderId, int $adminId): string
{
    $commitAttempted = false;
    try {
        if (!$pdo->beginTransaction()) {
            return 'failed';
        }
        $orderStatement = $pdo->prepare(
            'SELECT id, order_reference, status, order_total, currency
             FROM orders
             WHERE id = :id
             FOR UPDATE'
        );
        $orderStatement->execute(['id' => $orderId]);
        $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            return stock_rollback_confirmed($pdo) ? 'not_found' : 'failed';
        }
        if ((string) $order['status'] === 'cancelled') {
            return stock_rollback_confirmed($pdo) ? 'payment_order_cancelled' : 'failed';
        }

        $existingStatement = $pdo->prepare(
            'SELECT id FROM order_payments WHERE order_id = :order_id LIMIT 1'
        );
        $existingStatement->execute(['order_id' => $orderId]);
        if ($existingStatement->fetchColumn() !== false) {
            return stock_rollback_confirmed($pdo) ? 'already_paid' : 'failed';
        }

        // Hold the actor row through the payment commit, in order->actor order as for refunds.
        $adminStatement = $pdo->prepare(
            'SELECT id, role, is_active FROM users WHERE id = :id LOCK IN SHARE MODE'
        );
        $adminStatement->execute(['id' => $adminId]);
        $admin = $adminStatement->fetch(PDO::FETCH_ASSOC);
        if (
            $admin === false ||
            (string) $admin['role'] !== 'admin' ||
            (int) $admin['is_active'] !== 1
        ) {
            stock_rollback_confirmed($pdo);
            return 'failed';
        }

        $amountCents = money_to_cents((string) $order['order_total']);
        $receiptReference = 'FM-RCPT-' . strtoupper(str_replace('-', '', (string) $order['order_reference']));
        $paymentInsert = $pdo->prepare(
            'INSERT INTO order_payments (
                order_id, receipt_reference, amount, currency, payment_method, recorded_by, paid_at
             ) VALUES (
                :order_id, :receipt_reference, :amount, :currency, :payment_method, :recorded_by, CURRENT_TIMESTAMP
             )'
        );
        $paymentInsert->execute([
            'order_id' => (int) $order['id'],
            'receipt_reference' => $receiptReference,
            'amount' => cents_to_decimal($amountCents),
            'currency' => (string) $order['currency'],
            'payment_method' => 'cash_on_delivery',
            'recorded_by' => $adminId,
        ]);
        $commitAttempted = true;
        if ($pdo->commit()) {
            return 'recorded';
        }
        throw new OrderPlacementException('payment_commit_unconfirmed');
    } catch (Throwable $exception) {
        $rolledBack = stock_rollback_confirmed($pdo);
        if ($commitAttempted || !$rolledBack) {
            // Reopen the order to check its payment record before any new submission.
            error_log('COD payment outcome could not be confirmed.');
            return 'unconfirmed';
        }

        if ($exception instanceof PDOException && is_duplicate_key_exception($exception)) {
            // The unique order_payments order constraint protects against races.
            // Only treat a duplicate key on this order's payment as proof that
            // the order is already paid; unrelated receipt collisions are not.
            try {
                $duplicateStatement = $pdo->prepare(
                    'SELECT id FROM order_payments WHERE order_id = :order_id LIMIT 1'
                );
                $duplicateStatement->execute(['order_id' => $orderId]);
                if ($duplicateStatement->fetchColumn() !== false) {
                    return 'already_paid';
                }
            } catch (PDOException) {
                error_log('COD payment duplicate could not be reconciled.');
                return 'unconfirmed';
            }
        }

        return 'failed';
    }
}
