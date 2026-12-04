<?php

require_once __DIR__ . '/cash_activity.php';

/**
 * Read-only metric queries for the admin dashboard.
 *
 * Every function returns ['state' => 'ok'|'setup'|'unavailable', ...] so a
 * missing or failing table only affects its own panel and is never shown as 0.
 */

function dashboard_unavailable(string $metric, Throwable $exception): array
{
    error_log('Admin dashboard ' . $metric . ' query failed: ' . $exception->getMessage());

    return ['state' => 'unavailable'];
}

/** 'ok' when order tables are usable, otherwise 'setup' or 'unavailable'. */
function dashboard_orders_state(PDO $pdo): string
{
    try {
        $state = commerce_schema_state($pdo);
    } catch (PDOException $exception) {
        dashboard_unavailable('order schema', $exception);

        return 'unavailable';
    }
    if ($state === 'ready') {
        return 'ok';
    }

    return in_array($state, ['missing', 'partial'], true) ? 'setup' : 'unavailable';
}

function dashboard_order_counts(PDO $pdo, string $ordersState): array
{
    if ($ordersState !== 'ok') {
        return ['state' => $ordersState];
    }

    try {
        $row = $pdo->query(
            "SELECT COUNT(*) AS total_orders,
                    COALESCE(SUM(status = 'pending'), 0) AS pending_orders,
                    COALESCE(SUM(status = 'processing'), 0) AS processing_orders,
                    COALESCE(SUM(status = 'completed'), 0) AS completed_orders
             FROM orders"
        )->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $exception) {
        return dashboard_unavailable('order counts', $exception);
    }

    return [
        'state' => 'ok',
        'total' => (int) $row['total_orders'],
        'pending' => (int) $row['pending_orders'],
        'processing' => (int) $row['processing_orders'],
        'completed' => (int) $row['completed_orders'],
    ];
}

/** Unpaid COD value and recorded cash received, both from exact DECIMAL sums. */
function dashboard_cod_totals(PDO $pdo, string $ordersState): array
{
    if ($ordersState !== 'ok') {
        return ['state' => $ordersState];
    }

    try {
        if (!order_payments_table_available($pdo)) {
            return ['state' => 'setup'];
        }

        $unpaid = $pdo->query(
            "SELECT COUNT(*) AS order_count, COALESCE(SUM(o.order_total), 0) AS amount
             FROM orders AS o
             WHERE o.status <> 'cancelled'
               AND NOT EXISTS (SELECT 1 FROM order_payments AS p WHERE p.order_id = o.id)"
        )->fetch(PDO::FETCH_ASSOC);

        $received = $pdo->query(
            'SELECT COUNT(*) AS payment_count, COALESCE(SUM(amount), 0) AS amount
             FROM order_payments'
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'state' => 'ok',
            'unpaid_count' => (int) $unpaid['order_count'],
            'unpaid_cents' => cashbook_parse_aggregate_amount((string) $unpaid['amount']),
            'received_count' => (int) $received['payment_count'],
            'received_cents' => cashbook_parse_aggregate_amount((string) $received['amount']),
        ];
    } catch (PDOException | InvalidArgumentException | OverflowException $exception) {
        return dashboard_unavailable('COD totals', $exception);
    }
}

function dashboard_product_counts(PDO $pdo): array
{
    try {
        $row = $pdo->query(
            'SELECT COALESCE(SUM(is_active = 1), 0) AS active_products,
                    COALESCE(SUM(is_active = 1 AND stock_quantity = 0), 0) AS out_of_stock
             FROM products'
        )->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $exception) {
        return dashboard_unavailable('product counts', $exception);
    }

    return [
        'state' => 'ok',
        'active' => (int) $row['active_products'],
        'out_of_stock' => (int) $row['out_of_stock'],
    ];
}

function dashboard_new_messages(PDO $pdo): array
{
    try {
        if (!contact_table_available($pdo)) {
            return ['state' => 'setup'];
        }

        return ['state' => 'ok', 'count' => contact_count_messages($pdo, 'new')];
    } catch (PDOException $exception) {
        return dashboard_unavailable('contact inbox count', $exception);
    }
}

/** Latest orders with payment state derived from an existing order_payments row. */
function dashboard_recent_orders(PDO $pdo, string $ordersState, int $limit = 6): array
{
    if ($ordersState !== 'ok') {
        return ['state' => $ordersState];
    }

    try {
        $statement = $pdo->prepare(
            'SELECT o.id, o.order_reference, o.order_total, o.status, o.created_at, u.username
             FROM orders AS o
             INNER JOIN users AS u ON u.id = o.user_id
             ORDER BY o.created_at DESC, o.id DESC
             LIMIT :limit'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        $orders = $statement->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $exception) {
        return dashboard_unavailable('recent orders', $exception);
    }

    $paymentStates = orders_payment_states($pdo, $orders);
    foreach ($orders as &$order) {
        $order['payment_state'] = $paymentStates[(int) $order['id']] ?? 'unavailable';
        try {
            $order['total_display'] = format_usd_cents(money_to_cents((string) $order['order_total']));
        } catch (InvalidArgumentException $exception) {
            $order['total_display'] = 'Unavailable';
        }
    }
    unset($order);

    return ['state' => 'ok', 'orders' => $orders];
}
