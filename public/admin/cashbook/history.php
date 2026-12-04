<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_navigation.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$filters = admin_cash_activity_filters($_GET);
$type = $filters['entry_type'];
$page = $filters['page'];
$activity = cash_activity($pdo, $type, $page, 10);
$adminActiveSection = 'cashbook';
$h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($activity['state'] !== 'ok') {
    http_response_code(503);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cash Activity | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= $h(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= $h(app_url('css/admin.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css') ?>">
    <script src="<?= $h(app_url('admin/cashbook/cashbook.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/cashbook.js') ?>" defer></script>
</head>
<body class="admin-body">
<div class="admin-shell">
    <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>
    <main class="admin-main admin-cashbook">
        <header class="admin-dash-header admin-orders-header admin-page-hero admin-cashbook-header">
            <div class="admin-page-hero-copy">
                <h1>Cash Activity</h1>
                <p>All recorded COD payments and customer refunds. Times shown in Asia/Yangon.</p>
                <div class="admin-toolbar">
                    <a class="admin-dashboard-link" href="<?= $h(app_url('admin/index.php')) ?>">Dashboard</a>
                </div>
            </div>
        </header>
        <section class="admin-panel admin-order-list" id="transaction-history" aria-labelledby="cash-activity-history-title">
            <h2 id="cash-activity-history-title" class="admin-dash-title">Transaction History</h2>
            <form method="get" action="<?= $h(admin_cash_activity_url()) ?>#transaction-history" class="admin-product-form cashbook-filter" data-cash-activity-filter>
                <div class="admin-product-field">
                    <label for="history-type">Transaction type</label>
                    <select id="history-type" name="entry_type">
                        <?php foreach (CASH_ACTIVITY_FILTERS as $value => $label): ?>
                            <option value="<?= $h($value) ?>"<?= $value === $type ? ' selected' : '' ?>><?= $h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <noscript><button class="admin-btn admin-btn-secondary" type="submit">Filter history</button></noscript>
            </form>

            <?php if ($activity['state'] !== 'ok'): ?>
                <p class="admin-message admin-message-warning" role="status">Cash Activity is temporarily unavailable.</p>
            <?php elseif ($activity['rows'] === []): ?>
                <p class="admin-empty">No transactions on this page.</p>
            <?php else: ?>
                <div class="admin-table-wrap orders-desktop" role="region" aria-label="Cash Activity table">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th scope="col">Date</th><th scope="col">Transaction Type</th><th scope="col">Order Reference / Description</th>
                                <th scope="col" class="admin-col-money">Cash In</th><th scope="col" class="admin-col-money">Cash Out</th>
                                <th scope="col" class="admin-col-actions">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activity['rows'] as $row): ?>
                                <?php
                                $payment = $row['entry_type'] === 'cod_payment';
                                $amount = $h(cash_activity_format_usd($row['amount_cents']));
                                $date = $row['occurred_at'];
                                ?>
                                <tr>
                                    <td><time datetime="<?= $h($date->format(DATE_ATOM)) ?>"><?= $h($date->format('M j, Y H:i:s')) ?></time></td>
                                    <td><?= $h(CASH_ACTIVITY_TYPES[$row['entry_type']]) ?></td>
                                    <td class="cashbook-history-text">
                                        <?= $h($row['order_reference']) ?>
                                        <?php if ($row['description'] !== null): ?><small><?= $h($row['description']) ?></small><?php endif; ?>
                                    </td>
                                    <td class="admin-col-money"><?= $payment ? $amount : '&mdash;' ?></td>
                                    <td class="admin-col-money"><?= $payment ? '&mdash;' : $amount ?></td>
                                    <td class="admin-col-actions">
                                        <a class="admin-btn admin-btn-secondary admin-btn-compact list-action"
                                            href="<?= $h(admin_cash_activity_order_url((int) $row['order_id'], $type, $page)) ?>"
                                            aria-label="<?= $h('View order ' . $row['order_reference']) ?>">View Order</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="responsive-list-cards" aria-label="Cash Activity transactions">
                    <?php foreach ($activity['rows'] as $row): ?>
                        <?php $payment = $row['entry_type'] === 'cod_payment'; $date = $row['occurred_at']; ?>
                        <li class="responsive-list-card">
                            <div class="list-card-heading"><strong><?= $h(CASH_ACTIVITY_TYPES[$row['entry_type']]) ?></strong><strong class="list-money"><?= $payment ? 'Cash In ' : 'Cash Out ' ?><?= $h(cash_activity_format_usd($row['amount_cents'])) ?></strong></div>
                            <p><time datetime="<?= $h($date->format(DATE_ATOM)) ?>"><?= $h($date->format('M j, Y H:i:s')) ?></time></p>
                            <p class="list-reference">Order <?= $h($row['order_reference']) ?></p>
                            <?php if ($row['description'] !== null): ?><p class="list-description"><?= $h($row['description']) ?></p><?php endif; ?>
                            <div class="list-card-footer"><a class="admin-btn admin-btn-secondary admin-btn-compact list-action" href="<?= $h(admin_cash_activity_order_url((int) $row['order_id'], $type, $page)) ?>" aria-label="<?= $h('View order ' . $row['order_reference']) ?>">View Order</a></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($activity['state'] === 'ok' && ($page > 1 || $activity['has_next'])): ?>
                <nav class="cashbook-actions cashbook-pages" aria-label="Cash Activity pages">
                    <?php if ($page > 1): ?>
                        <a class="admin-btn admin-btn-secondary admin-btn-compact list-action" rel="prev" href="<?= $h(admin_cash_activity_url($type, $page - 1)) ?>#transaction-history">Previous</a>
                    <?php endif; ?>
                    <span>Page <?= $page ?></span>
                    <?php if ($activity['has_next']): ?>
                        <a class="admin-btn admin-btn-secondary admin-btn-compact list-action" rel="next" href="<?= $h(admin_cash_activity_url($type, $page + 1)) ?>#transaction-history">Next</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
