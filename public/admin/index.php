<?php
require __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/admin_dashboard.php';
require_once __DIR__ . '/cashbook/_navigation.php';

require_admin();

$ordersState = dashboard_orders_state($pdo);
$orderCounts = dashboard_order_counts($pdo, $ordersState);
$codTotals = dashboard_cod_totals($pdo, $ordersState);
$cashActivity = cash_activity($pdo, pageSize: 3);
$productCounts = dashboard_product_counts($pdo);
$newMessages = dashboard_new_messages($pdo);
$recentOrders = dashboard_recent_orders($pdo, $ordersState);
$adminActiveSection = 'dashboard';

$h = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$stateLabel = static function (string $state): string {
    return $state === 'setup' ? 'Setup required' : 'Unavailable';
};
$usd = static function (int $cents): string {
    return str_replace('$', 'USD ', cash_activity_format_usd($cents));
};

$attentionCards = [
    [
        'label' => 'Pending Orders',
        'count' => $orderCounts['pending'] ?? null,
        'state' => $orderCounts['state'],
        'note' => 'Review pending orders',
        'href' => 'orders/index.php?status=pending',
        'icon' => 'clock',
    ],
    [
        'label' => 'Processing Orders',
        'count' => $orderCounts['processing'] ?? null,
        'state' => $orderCounts['state'],
        'note' => 'Review orders in progress',
        'href' => 'orders/index.php?status=processing',
        'icon' => 'box-seam',
    ],
    [
        'label' => 'Out-of-Stock Products',
        'count' => $productCounts['out_of_stock'] ?? null,
        'state' => $productCounts['state'],
        'note' => 'Check stock for active products',
        'href' => 'stock/index.php?status=out',
        'icon' => 'boxes',
    ],
    [
        'label' => 'New Contact Messages',
        'count' => $newMessages['count'] ?? null,
        'state' => $newMessages['state'],
        'note' => 'Open Contact Inbox',
        'href' => 'messages/index.php?status=new',
        'icon' => 'envelope',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FurnishMe Admin Dashboard</title>
    <?php require_once __DIR__ . '/../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= $h(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell admin-dashboard-shell">
        <?php require __DIR__ . '/../../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-dashboard">
            <header class="admin-dash-header admin-dashboard-welcome">
                <div class="admin-dashboard-welcome-copy">
                    <h1>Dashboard Overview</h1>
                    <p class="admin-dashboard-greeting">Welcome, <?= $h($_SESSION['username'] ?? 'Administrator') ?></p>
                    <p class="admin-welcome">Manage orders, inventory and payments at a glance.</p>
                </div>
            </header>

            <section class="admin-attention" aria-labelledby="needs-attention-heading">
                <h2 class="admin-dash-title" id="needs-attention-heading">Needs Attention</h2>
                <div class="admin-attention-grid">
                    <?php foreach ($attentionCards as $card): ?>
                        <a class="admin-attention-card" href="<?= $h($card['href']) ?>">
                            <span class="admin-attention-icon"><i class="bi bi-<?= $h($card['icon']) ?>" aria-hidden="true"></i></span>
                            <span class="admin-attention-label"><?= $h($card['label']) ?></span>
                            <?php if ($card['state'] === 'ok'): ?>
                                <strong class="admin-attention-count"><?= number_format($card['count']) ?></strong>
                            <?php else: ?>
                                <strong class="admin-attention-count admin-metric-unavailable"><?= $h($stateLabel($card['state'])) ?></strong>
                            <?php endif; ?>
                            <span class="admin-attention-note"><?= $h($card['note']) ?></span>
                            <i class="bi bi-arrow-up-right admin-attention-arrow" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="admin-dashboard-primary">
                <section class="admin-panel admin-recent-orders" aria-labelledby="recent-orders-heading">
                    <div class="admin-panel-head">
                        <div>
                            <h2 class="admin-dash-title" id="recent-orders-heading">Recent Orders</h2>
                            <?php if ($orderCounts['state'] === 'ok'): ?>
                                <p class="admin-dashboard-note">
                                    <?= number_format($orderCounts['total']) ?> total <?= $orderCounts['total'] === 1 ? 'order' : 'orders' ?>
                                    <span aria-hidden="true">&middot;</span>
                                    <a class="admin-panel-link" href="orders/index.php?status=completed"><?= number_format($orderCounts['completed']) ?> completed</a>
                                </p>
                            <?php endif; ?>
                        </div>
                        <a class="admin-btn admin-btn-secondary admin-btn-compact admin-dashboard-action" href="orders/index.php">View All Orders<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                    </div>
                    <?php if ($recentOrders['state'] !== 'ok'): ?>
                        <p class="admin-empty"><?= $recentOrders['state'] === 'setup' ? 'Order management setup required.' : 'Recent orders are temporarily unavailable.' ?></p>
                    <?php elseif ($recentOrders['orders'] === []): ?>
                        <p class="admin-empty">No orders have been placed yet.</p>
                    <?php else: ?>
                        <table class="admin-table admin-recent-table" role="table" aria-labelledby="recent-orders-heading">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th scope="col" role="columnheader">Order</th>
                                    <th scope="col" role="columnheader">Status / Payment</th>
                                    <th scope="col" role="columnheader">Total</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                <?php foreach ($recentOrders['orders'] as $order): ?>
                                    <?php $createdAt = strtotime((string) $order['created_at']); ?>
                                    <tr role="row">
                                        <th scope="row" role="rowheader">
                                            <strong class="admin-recent-reference"><?= $h($order['order_reference']) ?></strong>
                                            <div class="admin-recent-meta">
                                                <span><?= $h($order['username']) ?></span>
                                                <time datetime="<?= $h($order['created_at']) ?>"><?= $h($createdAt === false ? $order['created_at'] : date('M j, Y', $createdAt)) ?></time>
                                            </div>
                                        </th>
                                        <td role="cell">
                                            <div class="admin-recent-statuses">
                                                <span class="admin-status admin-order-status-<?= $h($order['status']) ?>"><?= $h(order_status_label((string) $order['status'])) ?></span>
                                                <span class="admin-status admin-pay-<?= $h($order['payment_state']) ?>"><?= $h(ucfirst($order['payment_state'])) ?></span>
                                            </div>
                                        </td>
                                        <td role="cell">
                                            <strong class="admin-recent-total"><?= $h($order['total_display']) ?></strong>
                                            <a class="admin-panel-link admin-recent-detail-link" href="orders/detail.php?id=<?= (int) $order['id'] ?>">View Details<span class="sr-only"> for <?= $h($order['order_reference']) ?></span></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>

                <section class="admin-panel admin-cash-summary" aria-labelledby="cash-summary-heading">
                    <h2 class="admin-dash-title" id="cash-summary-heading">Cash at a Glance</h2>
                    <div class="admin-cash-summary-net">
                        <h3>Net COD Collected</h3>
                        <?php if ($cashActivity['state'] === 'ok'): ?>
                            <strong class="admin-cash-value"><?= $h($usd($cashActivity['net_cents'])) ?></strong>
                            <p class="admin-dashboard-note">
                                <?php if ($cashActivity['start'] !== null): ?>
                                    Since <time datetime="<?= $h($cashActivity['start']->format('Y-m-d')) ?>"><?= $h($cashActivity['start']->format('M j, Y')) ?></time> (Asia/Yangon)
                                <?php else: ?>
                                    All available payment and refund history
                                <?php endif; ?>
                            </p>
                        <?php else: ?>
                            <strong class="admin-cash-value admin-metric-unavailable">Unavailable</strong>
                            <p class="admin-dashboard-note">Cash activity cannot be verified right now.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($cashActivity['state'] === 'ok'): ?>
                        <dl class="admin-cash-summary-totals">
                            <div><dt>COD Received</dt><dd><?= $h($usd($cashActivity['received_cents'])) ?></dd></div>
                            <div><dt>Customer Refunds</dt><dd><?= $h($usd($cashActivity['refund_cents'])) ?></dd></div>
                        </dl>
                    <?php endif; ?>

                    <dl class="admin-cash-summary-totals admin-cash-summary-overall">
                        <div>
                            <dt>Outstanding COD</dt>
                            <?php if ($codTotals['state'] === 'ok'): ?>
                                <dd><?= $h($usd($codTotals['unpaid_cents'])) ?></dd>
                                <dd class="admin-dashboard-note"><?= number_format($codTotals['unpaid_count']) ?> unpaid <?= $codTotals['unpaid_count'] === 1 ? 'order' : 'orders' ?>, excluding cancelled</dd>
                            <?php else: ?>
                                <dd><?= $h($stateLabel($codTotals['state'])) ?></dd>
                            <?php endif; ?>
                        </div>
                        <div>
                            <dt>All-time COD Received</dt>
                            <?php if ($codTotals['state'] === 'ok'): ?>
                                <dd><?= $h($usd($codTotals['received_cents'])) ?></dd>
                                <dd class="admin-dashboard-note">Gross receipts from <?= number_format($codTotals['received_count']) ?> COD <?= $codTotals['received_count'] === 1 ? 'payment' : 'payments' ?></dd>
                            <?php else: ?>
                                <dd><?= $h($stateLabel($codTotals['state'])) ?></dd>
                            <?php endif; ?>
                        </div>
                    </dl>
                    <a class="admin-btn admin-btn-secondary admin-btn-compact admin-dashboard-action" href="<?= $h(admin_cash_activity_url()) ?>">View Cash Activity<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                </section>
            </div>

            <section class="admin-panel admin-cash-recent" aria-labelledby="cash-recent-heading">
                <div class="admin-panel-head">
                    <h2 class="admin-dash-title" id="cash-recent-heading">Recent Cash Activity</h2>
                    <a class="admin-btn admin-btn-secondary admin-btn-compact admin-dashboard-action" href="<?= $h(admin_cash_activity_url()) ?>">View All Cash Activity<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                </div>
                <?php if ($cashActivity['state'] !== 'ok'): ?>
                    <p class="admin-empty">Recent cash transactions are temporarily unavailable.</p>
                <?php elseif ($cashActivity['rows'] === []): ?>
                    <p class="admin-empty">No cash transactions have been recorded.</p>
                <?php else: ?>
                    <ul class="cashbook-recent">
                        <?php foreach ($cashActivity['rows'] as $row): ?>
                            <?php $date = $row['occurred_at']; ?>
                            <li>
                                <span class="admin-cash-event">
                                    <strong><?= $h(CASH_ACTIVITY_TYPES[$row['entry_type']]) ?></strong>
                                    <time class="admin-dashboard-note" datetime="<?= $h($date->format(DATE_ATOM)) ?>"><?= $h($date->format('M j, Y H:i:s')) ?></time>
                                </span>
                                <a class="admin-panel-link" href="<?= $h(admin_cash_activity_order_url((int) $row['order_id'])) ?>"><?= $h($row['order_reference']) ?></a>
                                <span class="admin-cash-event-amount">
                                    <span class="admin-dashboard-note"><?= $row['entry_type'] === 'cod_payment' ? 'Cash In' : 'Cash Out' ?></span>
                                    <strong><?= $h(cash_activity_format_usd($row['amount_cents'])) ?></strong>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <nav class="admin-dashboard-catalog" aria-label="Catalog actions">
                <?php if ($productCounts['state'] === 'ok'): ?>
                    <a class="admin-panel-link admin-catalog-count" href="products/index.php?status=active"><?= number_format($productCounts['active']) ?> active <?= $productCounts['active'] === 1 ? 'product' : 'products' ?></a>
                <?php else: ?>
                    <a class="admin-panel-link admin-catalog-count" href="products/index.php">View Products</a>
                <?php endif; ?>
                <div class="admin-catalog-actions">
                    <a class="admin-btn admin-btn-secondary admin-btn-compact admin-dashboard-action" href="products/create.php"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add Product</a>
                    <a class="admin-btn admin-btn-secondary admin-btn-compact admin-dashboard-action" href="categories/create.php"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add Category</a>
                </div>
            </nav>
        </main>
    </div>
</body>
</html>
