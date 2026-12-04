<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'orders';

$allowedStatuses = ['pending', 'processing', 'completed', 'cancelled'];
$selectedStatus = isset($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], $allowedStatuses, true)
    ? $_GET['status']
    : '';
$allowedPayments = ['paid', 'refunded', 'unpaid'];
$selectedPayment = isset($_GET['payment']) && is_string($_GET['payment']) && in_array($_GET['payment'], $allowedPayments, true)
    ? $_GET['payment']
    : '';
$orders = [];
$paymentStates = [];
$paymentAvailable = true;
$errorMessage = '';
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$pageCount = 1;
try {
    $schemaState = commerce_schema_state($pdo);
    if ($schemaState !== 'ready') {
        $errorMessage = commerce_schema_message($schemaState, true);
    } else {
        $sql = 'SELECT o.id, o.order_reference, o.order_total, o.status, o.created_at,
                       u.username, u.email
                FROM orders AS o
                INNER JOIN users AS u ON u.id = o.user_id';
        $parameters = [];
        if ($selectedStatus !== '') {
            $sql .= ' WHERE o.status = :status';
            $parameters['status'] = $selectedStatus;
        }
        $sql .= ' ORDER BY o.id DESC';
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        $orders = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($orders !== [] || $selectedPayment !== '') {
            $paymentLookup = orders_payment_lookup($pdo, $orders);
            $paymentStates = $paymentLookup['states'];
            $paymentAvailable = $paymentLookup['available'];
        }
        if ($selectedPayment !== '' && $paymentAvailable) {
            $orders = array_values(array_filter($orders, static fn (array $order): bool =>
                ($paymentStates[(int) $order['id']] ?? 'unavailable') === $selectedPayment
            ));
        }
        $pageCount = max(1, (int) ceil(count($orders) / 10));
        $page = min($page, $pageCount);
        $orders = array_slice($orders, ($page - 1) * 10, 10);
    }
} catch (PDOException $exception) {
    $errorMessage = 'Order management is temporarily unavailable. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Management</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-orders-list-page">
            <header class="admin-dash-header admin-orders-header admin-page-hero">
                <div class="admin-page-hero-copy">
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Order Management</h1>
                    <a class="admin-dashboard-link" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>">Dashboard</a>
                </div>
            </header>
            <section class="admin-panel admin-order-list">
                <?php if ($errorMessage !== ''): ?>
                    <p class="admin-message admin-message-warning"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <?php if (!$paymentAvailable): ?>
                        <p class="admin-message admin-message-warning">Payment states and payment filtering are temporarily unavailable. Orders are shown without a payment filter.</p>
                    <?php endif; ?>
                    <form method="get" class="admin-filter-form">
                        <label for="status">Status</label>
                        <select id="status" name="status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $status): ?><option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"<?= $selectedStatus === $status ? ' selected' : '' ?>><?= htmlspecialchars(order_status_label($status), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                        <label for="payment">Payment</label>
                        <select id="payment" name="payment"<?= $paymentAvailable ? '' : ' disabled' ?>><option value=""><?= $paymentAvailable ? 'All payments' : 'Payment filter unavailable' ?></option><?php if ($paymentAvailable): foreach ($allowedPayments as $payment): ?><option value="<?= htmlspecialchars($payment, ENT_QUOTES, 'UTF-8') ?>"<?= $selectedPayment === $payment ? ' selected' : '' ?>><?= htmlspecialchars(ucfirst($payment), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; endif; ?></select>
                        <noscript><button class="admin-btn admin-btn-secondary" type="submit">Filter</button></noscript>
                    </form>
                    <?php if ($orders === []): ?>
                        <p class="admin-empty">No orders found<?= $selectedStatus !== '' || ($paymentAvailable && $selectedPayment !== '') ? ' for the selected filters' : '' ?>.</p>
                    <?php else: ?>
                        <div class="admin-table-wrap orders-desktop"><table class="admin-table orders-table"><thead><tr><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Payment</th><th scope="col" class="list-money">Total</th><th scope="col">Action</th></tr></thead><tbody>
                        <?php foreach ($orders as $order): ?>
                            <?php $paymentState = $paymentStates[(int) $order['id']] ?? 'unavailable'; ?>
                            <tr><td class="list-reference"><?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?></td><td><strong><?= htmlspecialchars((string) $order['username'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars((string) $order['email'], ENT_QUOTES, 'UTF-8') ?></small></td><td><?= htmlspecialchars((string) $order['created_at'], ENT_QUOTES, 'UTF-8') ?></td><td><span class="admin-status admin-order-status-<?= htmlspecialchars((string) $order['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(order_status_label((string) $order['status']), ENT_QUOTES, 'UTF-8') ?></span></td><td><span class="admin-status admin-pay-<?= htmlspecialchars($paymentState, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($paymentState), ENT_QUOTES, 'UTF-8') ?></span></td><td class="list-money"><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?></td><td><a class="admin-btn admin-btn-secondary admin-btn-compact list-action" href="detail.php?id=<?= (int) $order['id'] ?>" aria-label="View details for order <?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?>">View Details</a></td></tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                        <ul class="responsive-list-cards" aria-label="Orders">
                        <?php foreach ($orders as $order): ?>
                            <?php $paymentState = $paymentStates[(int) $order['id']] ?? 'unavailable'; ?>
                            <li class="responsive-list-card">
                                <div class="list-card-heading"><strong class="list-reference"><?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?></strong><strong class="list-money"><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?></strong></div>
                                <p><strong><?= htmlspecialchars((string) $order['username'], ENT_QUOTES, 'UTF-8') ?></strong> &middot; <?= htmlspecialchars((string) $order['created_at'], ENT_QUOTES, 'UTF-8') ?></p>
                                <div class="list-card-badges"><span class="admin-status admin-order-status-<?= htmlspecialchars((string) $order['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(order_status_label((string) $order['status']), ENT_QUOTES, 'UTF-8') ?></span><span class="admin-status admin-pay-<?= htmlspecialchars($paymentState, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($paymentState), ENT_QUOTES, 'UTF-8') ?></span></div>
                                <div class="list-card-footer"><a class="admin-btn admin-btn-secondary admin-btn-compact list-action" href="detail.php?id=<?= (int) $order['id'] ?>" aria-label="View details for order <?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?>">View Details</a></div>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($pageCount > 1): ?>
                        <?php $pageUrl = static function (int $target) use ($selectedStatus, $selectedPayment): string {
                            return '?' . http_build_query(array_filter(['status' => $selectedStatus, 'payment' => $selectedPayment, 'page' => $target], static fn ($value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);
                        }; ?>
                        <nav class="admin-pagination list-pages" aria-label="Order pages">
                            <?php if ($page > 1): ?><a class="admin-btn admin-btn-secondary admin-btn-compact list-action" rel="prev" href="<?= htmlspecialchars($pageUrl($page - 1), ENT_QUOTES, 'UTF-8') ?>">Previous</a><?php endif; ?>
                            <span>Page <?= $page ?> of <?= $pageCount ?></span>
                            <?php if ($page < $pageCount): ?><a class="admin-btn admin-btn-secondary admin-btn-compact list-action" rel="next" href="<?= htmlspecialchars($pageUrl($page + 1), ENT_QUOTES, 'UTF-8') ?>">Next</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script>
        document.querySelectorAll('.admin-filter-form select').forEach(function (select) {
            select.addEventListener('change', function () {
                this.form.requestSubmit();
            });
        });
    </script>
</body>
</html>
