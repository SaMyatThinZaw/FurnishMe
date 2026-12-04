<?php
require __DIR__ . '/../app/bootstrap.php';

block_admin_from_customer_area();

if (!isset($_SESSION['user_id']) || !filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT)) {
    header('Location: ' . app_url('login.php?return_to=orders'));
    exit;
}

$allowedFilters = ['all', 'pending', 'processing', 'completed', 'cancelled'];
$filter = $_GET['status'] ?? 'all';
if (!is_string($filter) || !in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

$pageInput = $_GET['page'] ?? '1';
$page = 1;
if (is_scalar($pageInput) && !is_array($pageInput) && trim((string) $pageInput) !== '') {
    $validatedPage = filter_var((string) $pageInput, FILTER_VALIDATE_INT);
    if ($validatedPage !== false && $validatedPage >= 1) {
        $page = (int) $validatedPage;
    }
}
$perPage = 12;

$schemaState = 'missing';
$orders = [];
$paymentStates = [];
$totalOrders = 0;
$errorMessage = '';

try {
    $schemaState = commerce_schema_state($pdo);
    if ($schemaState === 'ready') {
        $whereClause = 'WHERE user_id = :user_id';
        $params = ['user_id' => (int) $_SESSION['user_id']];
        if ($filter !== 'all') {
            $whereClause .= ' AND status = :status';
            $params['status'] = $filter;
        }

        $countStatement = $pdo->prepare(
            'SELECT COUNT(*) FROM orders ' . $whereClause
        );
        $countStatement->execute($params);
        $totalOrders = (int) $countStatement->fetchColumn();

        $totalPages = $totalOrders > 0 ? (int) ceil($totalOrders / $perPage) : 1;
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $statement = $pdo->prepare(
            'SELECT id, order_reference, order_total, currency, payment_method, status, created_at
             FROM orders
             ' . $whereClause . '
             ORDER BY id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        foreach ($params as $key => $value) {
            $statement->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        $orders = $statement->fetchAll(PDO::FETCH_ASSOC);
        $paymentStates = $orders === [] ? [] : orders_payment_states($pdo, $orders);
    } else {
        $errorMessage = commerce_schema_message($schemaState, ($_SESSION['role'] ?? '') === 'admin');
    }
} catch (PDOException $exception) {
    $errorMessage = 'Order history is temporarily unavailable. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Orders | FurnishMe</title>
    <?php include __DIR__ . '/../components/css.php'; ?>
</head>
<body class="orders-page storefront-page">
    <?php include __DIR__ . '/../components/header.php'; ?>
    <?php include __DIR__ . '/../components/navbar.php'; ?>
    <main class="orders-main storefront-main commerce-page">
        <section class="storefront-page-header" aria-labelledby="orders-title">
            <div class="storefront-page-heading-row">
                <h1 class="storefront-page-title" id="orders-title">My Orders</h1>
                <div class="storefront-page-actions">
                    <a class="orders-shopping-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-arrow-left-line" aria-hidden="true"></i><span>Continue Shopping</span></a>
                </div>
            </div>
        </section>

        <section class="commerce-card orders-card" aria-label="Order history">
            <?php if ($errorMessage !== ''): ?>
                <p class="commerce-message commerce-message-warning"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <div class="order-filter-bar">
                    <?php foreach ($allowedFilters as $status): ?>
                        <?php $isActive = $status === $filter; ?>
                        <a class="order-filter <?= $isActive ? 'order-filter-active' : '' ?>" href="<?= htmlspecialchars(app_url('orders.php?status=' . $status . '&page=1'), ENT_QUOTES, 'UTF-8') ?>"<?= $isActive ? ' aria-current="page"' : '' ?>><?= htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') ?></a>
                    <?php endforeach; ?>
                    <?php if ($filter !== 'all'): ?>
                        <a class="commerce-link" href="<?= htmlspecialchars(app_url('orders.php?status=all&page=1'), ENT_QUOTES, 'UTF-8') ?>">Clear filter</a>
                    <?php endif; ?>
                </div>

                <?php if ($orders === []): ?>
                    <div class="commerce-empty"><p><?= $filter === 'all' ? 'You have not placed an order yet.' : 'No orders match the selected status.' ?></p><a class="btn" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Browse products</a></div>
                <?php else: ?>
                    <div class="commerce-table-wrap">
                        <table class="commerce-table" role="table" aria-label="Order history">
                            <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">Order</th><th scope="col" role="columnheader">Date</th><th scope="col" role="columnheader">Order Status</th><th scope="col" role="columnheader">Payment Status</th><th scope="col" role="columnheader">Total</th><th scope="col" role="columnheader">Actions</th></tr></thead>
                            <tbody role="rowgroup">
                            <?php foreach ($orders as $order): ?>
                                <?php
                                $orderDateRaw = (string) $order['created_at'];
                                $orderDate = strpos($orderDateRaw, "\0") === false ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $orderDateRaw) : false;
                                $dateErrors = DateTimeImmutable::getLastErrors();
                                $orderDateDisplay = $orderDate !== false && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
                                    ? $orderDate->format('j M Y') . " \xC2\xB7 " . $orderDate->format('g:i A')
                                    : $orderDateRaw;
                                $paymentState = $paymentStates[(int) $order['id']] ?? 'unavailable';
                                $fullOrderReference = (string) $order['order_reference'];
                                $shortOrderReference = $fullOrderReference;
                                if (strlen($fullOrderReference) > strlen('FM-') + 8
                                    && strncasecmp($fullOrderReference, 'FM-', strlen('FM-')) === 0) {
                                    $shortOrderReference = 'FM-…' . substr($fullOrderReference, -8);
                                }
                                ?>
                                <tr role="row">
                                    <td role="cell" title="<?= htmlspecialchars($fullOrderReference, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($shortOrderReference, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td role="cell"><?= htmlspecialchars($orderDateDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td role="cell"><span class="orders-mobile-label" aria-hidden="true">Order Status</span><span class="order-status order-status-<?= htmlspecialchars((string) $order['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(order_status_label((string) $order['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td role="cell"><span class="orders-mobile-label" aria-hidden="true">Payment Status</span><span class="order-status customer-order-pay-<?= htmlspecialchars($paymentState, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($paymentState), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td role="cell"><span class="orders-mobile-label" aria-hidden="true">Total</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td role="cell"><a class="orders-view-link" href="<?= htmlspecialchars(app_url('order.php?id=' . (int) $order['id']), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-eye-line" aria-hidden="true"></i><span>View Order</span></a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($totalPages > 1): ?>
                        <div class="commerce-pagination">
                            <?php if ($page > 1): ?>
                                <a class="commerce-link" href="<?= htmlspecialchars(app_url('orders.php?status=' . $filter . '&page=' . ($page - 1)), ENT_QUOTES, 'UTF-8') ?>">Previous</a>
                            <?php endif; ?>
                            <span><?= (int) $page ?> of <?= (int) $totalPages ?></span>
                            <?php if ($page < $totalPages): ?>
                                <a class="commerce-link" href="<?= htmlspecialchars(app_url('orders.php?status=' . $filter . '&page=' . ($page + 1)), ENT_QUOTES, 'UTF-8') ?>">Next</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>
    <?php include __DIR__ . '/../components/footer.php'; ?>
    <?php include __DIR__ . '/../components/js.php'; ?>
</body>
</html>
