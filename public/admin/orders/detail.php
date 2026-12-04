<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'orders';
$back = ['Back to Orders', app_url('admin/orders/index.php')];
$actionUrl = 'action.php';
if (isset($_GET['cashbook'])) {
    require_once __DIR__ . '/../cashbook/_navigation.php';
    $cashContext = admin_cash_activity_order_context($_GET);
    if ($cashContext !== []) {
        $back = ['Back to Cash Activity', admin_cash_activity_url($cashContext['entry_type'], $cashContext['page']) . '#transaction-history'];
        $actionUrl .= '?' . http_build_query($cashContext);
    }
}

$orderId = isset($_GET['id']) && is_string($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT) : false;
if ($orderId === false || $orderId < 1) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}
$errorMessage = '';
$paymentState = ['state' => 'unavailable', 'payment' => null];
$refundState = ['state' => 'unavailable', 'refund' => null];
try {
    $schemaState = commerce_schema_state($pdo);
    if ($schemaState !== 'ready') {
        $errorMessage = commerce_schema_message($schemaState, true);
    } else {
        $orderStatement = $pdo->prepare(
            'SELECT o.*, u.username, u.email
             FROM orders AS o INNER JOIN users AS u ON u.id = o.user_id
             WHERE o.id = :id LIMIT 1'
        );
        $orderStatement->execute(['id' => (int) $orderId]);
        $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            http_response_code(404);
            require __DIR__ . '/../../errors/404.php';
            exit;
        }
        $itemsStatement = $pdo->prepare('SELECT product_name, sku, unit_price, quantity, line_total FROM order_items WHERE order_id = :id ORDER BY id ASC');
        $itemsStatement->execute(['id' => (int) $orderId]);
        $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
        $paymentState = order_payment_state($pdo, (int) $orderId);
        if ($paymentState['state'] === 'paid') {
            $refundState = order_refund_state($pdo, (int) $paymentState['payment']['id']);
        }
    }
} catch (PDOException $exception) {
    $errorMessage = 'Order details are temporarily unavailable. Please try again later.';
}
$paymentStatus = order_document_payment_status($paymentState, $refundState);
$result = isset($_GET['result']) && is_string($_GET['result']) ? $_GET['result'] : '';
$refundAttempt = $_SESSION['refund_attempts'][$orderId] ?? [];
unset($_SESSION['refund_attempts'][$orderId]['status']);
if ($refundState['state'] === 'refunded' || !isset($refundAttempt['operation'])) {
    unset($_SESSION['refund_attempts'][$orderId]);
}
$refundMessage = $refundAttempt['status'] ?? (isset($refundAttempt['operation']) ? 'refund_uncertain' : '');
if ($refundMessage === 'refund_uncertain' && $refundState['state'] === 'refunded') {
    $refundMessage = 'refund_duplicate';
}
$resultMessages = [
    'updated' => ['success', 'Order status updated.'],
    'cancelled' => ['success', 'Order cancelled and stock restored.'],
    'already_cancelled' => ['warning', 'This order was already cancelled; stock was not restored again.'],
    'invalid_transition' => ['warning', 'That status transition is not allowed.'],
    'failed' => ['error', 'The requested order update could not be completed.'],
    'unconfirmed' => ['warning', 'The database did not confirm this update. Review the current order and payment records before trying again.'],
    'unavailable' => ['warning', 'Order management is not available until the commerce migration is complete.'],
    'recorded' => ['success', 'Full cash on delivery payment recorded for this order.'],
    'already_paid' => ['warning', 'This order already has a recorded full cash on delivery payment.'],
    'not_found' => ['error', 'This order could not be found.'],
    'order_paid' => ['warning', 'This order already has a recorded full cash on delivery payment and cannot be cancelled.'],
    'payment_order_cancelled' => ['warning', 'Payment cannot be recorded for a cancelled order.'],
    'payment_tracking_unavailable' => ['error', 'Payment tracking is temporarily unavailable, so the order was not cancelled and its stock was not restored.'],
];
$refundMessages = [
    'refund_recorded' => ['success', 'Full COD refund recorded.'],
    'refund_replayed' => ['success', 'This submission was recorded previously. The original refund is shown below.'],
    'refund_duplicate' => ['warning', 'This payment already has a full refund on record.'],
    'refund_uncertain' => ['warning', 'The save could not be confirmed. Check the refund below. If it is missing, retry the same submission without handing out cash again.'],
    'refund_conflict' => ['error', 'This submission ID belongs to a different refund request. Check this order before proceeding.'],
    'refund_invalid' => ['error', 'A reason and confirmation of the completed cash payout are required.'],
    'refund_ineligible' => ['warning', 'A valid recorded COD payment is required for a refund.'],
    'refund_admin_required' => ['error', 'An active administrator is required to record a refund.'],
    'refund_unavailable' => ['warning', 'Refund recording is temporarily unavailable.'],
    'refund_failed' => ['error', 'The refund could not be saved. Check the record before retrying.'],
];
$h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Detail</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
<div class="admin-shell">
    <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

    <main class="admin-main">
        <section class="admin-card admin-order-detail">
    <div class="admin-list-heading">
        <div>
            <p class="admin-eyebrow">FurnishMe Admin</p><h1>Order Detail</h1>
            <?php if ($errorMessage === ''): ?>
                <p class="admin-order-ref"><span>Order reference</span> <strong><?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                <p class="admin-order-placed">Placed <?= htmlspecialchars((string) $order['created_at'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>
        <a class="admin-btn admin-btn-secondary" href="<?= $h($back[1]) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i><?= $h($back[0]) ?></a>
    </div>
    <?php if (isset($resultMessages[$result])): ?><p class="admin-message admin-message-<?= $resultMessages[$result][0] === 'success' ? 'success' : ($resultMessages[$result][0] === 'error' ? 'error' : 'warning') ?>"><?= htmlspecialchars($resultMessages[$result][1], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if (isset($refundMessages[$refundMessage])): ?>
        <p class="admin-message admin-message-<?= $h($refundMessages[$refundMessage][0]) ?>" role="status"><?= $h($refundMessages[$refundMessage][1]) ?></p>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
        <p class="admin-message admin-message-warning"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
    <?php else: ?>
        <div class="admin-order-meta">
            <div><span>Order status</span><strong><span class="admin-status admin-order-status-<?= htmlspecialchars((string) $order['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(order_status_label((string) $order['status']), ENT_QUOTES, 'UTF-8') ?></span></strong></div>
            <div><span>Payment status</span><strong><span class="admin-status admin-pay-<?= $h($paymentStatus) ?>"><?= $h(ucfirst($paymentStatus)) ?></span></strong></div>
            <div class="admin-order-meta-total"><span>Order total</span><strong><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $order['currency'], ENT_QUOTES, 'UTF-8') ?></strong></div>
            <div><span>Payment method</span><strong><?= (string) $order['payment_method'] === 'cash_on_delivery' ? 'Cash on delivery' : htmlspecialchars((string) $order['payment_method'], ENT_QUOTES, 'UTF-8') ?></strong></div>
        </div>
        <div class="admin-order-grid">
            <div class="admin-order-panel">
                <h2>Customer</h2>
                <p><strong><?= htmlspecialchars((string) $order['username'], ENT_QUOTES, 'UTF-8') ?></strong><br><?= htmlspecialchars((string) $order['email'], ENT_QUOTES, 'UTF-8') ?></p>
                <h2>Delivery</h2>
                <p><?= nl2br(htmlspecialchars((string) $order['recipient_name'] . "\n" . $order['phone_number'] . "\n" . $order['delivery_address'], ENT_QUOTES, 'UTF-8')) ?></p>
                <?php if ((string) $order['delivery_notes'] !== ''): ?><p><strong>Notes:</strong> <?= nl2br(htmlspecialchars((string) $order['delivery_notes'], ENT_QUOTES, 'UTF-8')) ?></p><?php endif; ?>
            </div>
            <div class="admin-order-panel">
                <h2>Payment</h2>
                <?php if ($paymentState['state'] === 'unavailable'): ?>
                    <p><span class="admin-status admin-pay-unavailable">Unavailable</span></p>
                    <p class="admin-pay-note">Payment tracking is temporarily unavailable, so this page cannot confirm whether a payment has been recorded.</p>
                <?php elseif ($paymentState['state'] === 'paid'): ?>
                    <p><?= $paymentStatus === 'paid' ? 'Receipt reference' : 'Original receipt reference' ?>: <strong><?= $h($paymentState['payment']['receipt_reference']) ?></strong></p>
                    <p><?= $paymentStatus === 'paid' ? 'Amount paid' : 'Original amount paid' ?>: <strong><?= $h(format_usd_cents(money_to_cents((string) $paymentState['payment']['amount']))) ?> <?= $h($paymentState['payment']['currency']) ?></strong></p>
                    <?php if ($paymentStatus === 'paid'): ?><p>Balance due: <strong><?= $h(format_usd_cents(0)) ?></strong></p><?php endif; ?>
                    <p>Recorded at: <strong><?= htmlspecialchars((string) $paymentState['payment']['paid_at'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                    <p><a class="admin-btn admin-btn-secondary admin-btn-compact" href="../../order.php?id=<?= (int) $order['id'] ?>"><?= $paymentStatus === 'unavailable' ? 'View Printable Order Summary' : 'View Printable Receipt' ?></a></p>
                    <h2>Refund</h2>
                    <?php if ($refundState['state'] === 'refunded'): $refund = $refundState['refund']; ?>
                        <p>Amount refunded <strong><?= $h($refund['amount']) ?> <?= $h($refund['currency']) ?></strong></p>
                        <p>Reason <strong><?= $h($refund['reason']) ?></strong></p>
                        <p>Recorded by <strong><?= $h($refund['username']) ?> (#<?= $h($refund['recorded_by']) ?>)</strong></p>
                        <p>Recorded at <strong><?= $h($refund['paid_out_at_utc']) ?> UTC</strong></p>
                    <?php elseif ($refundState['state'] === 'unavailable'): ?>
                        <p class="admin-pay-note">Refund records are unavailable. Current payment status and balance cannot be confirmed.</p>
                    <?php elseif ($order['status'] !== 'cancelled' && refund_payment_valid($paymentState['payment'])): ?>
                        <p class="admin-pay-note">Check eligibility and confirm that staff have paid the customer <?= $h($paymentState['payment']['amount']) ?> <?= $h($paymentState['payment']['currency']) ?> in cash. Handle any saleable returns separately in Inventory.</p>
                        <form method="post" action="<?= $h($actionUrl) ?>" class="admin-pay-confirm admin-refund-form" onsubmit="return confirm('Record this full cash refund as paid to the customer?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
                            <input type="hidden" name="action" value="record_refund">
                            <input type="hidden" name="refund_operation" value="<?= $h($refundAttempt['operation'] ?? bin2hex(random_bytes(32))) ?>">
                            <label for="refund-reason">Refund reason</label>
                            <input id="refund-reason" name="refund_reason" type="text" maxlength="255" required value="<?= $h($refundAttempt['reason'] ?? '') ?>"<?= isset($refundAttempt['operation']) ? ' readonly' : '' ?>>
                            <label class="admin-refund-payout"><input type="checkbox" name="payout_confirmed" value="yes" required> Staff have completed the full cash payout.</label>
                            <button class="admin-btn admin-btn-danger" type="submit"><?= isset($refundAttempt['operation']) ? 'Retry recording refund' : 'Record refund paid' ?></button>
                        </form>
                    <?php endif; ?>
                <?php elseif ($paymentState['state'] === 'unpaid'): ?>
                    <?php if ((string) $order['status'] === 'cancelled'): ?>
                        <p>This order has been cancelled. No payment is required.</p>
                    <?php else: ?>
                        <div class="admin-pay-summary">
                            <p><span class="admin-status admin-pay-unpaid">Unpaid</span></p>
                            <p>Order total due: <strong><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $order['currency'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                        </div>
                        <form method="post" action="<?= $h($actionUrl) ?>" class="admin-pay-confirm" onsubmit="return confirm('Record the full cash on delivery payment received for this order?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <input type="hidden" name="action" value="confirm_payment">
                            <button class="admin-btn admin-btn-primary" type="submit">Confirm COD cash received</button>
                        </form>
                        <p class="admin-pay-note">Only confirm after the cash has been collected. This records the full stored order total; no amount is entered or accepted from the browser.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php
                $nextStatuses = match ($order['status']) {
                    'pending' => ['processing'],
                    'processing' => ['completed'],
                    default => [],
                };
                if ($nextStatuses !== [] && $paymentState['state'] === 'unpaid') {
                    $nextStatuses[] = 'cancelled';
                }
                ?>
                <?php if ($nextStatuses !== []): ?>
                    <div class="admin-order-actions">
                        <h2>Fulfilment</h2>
                        <?php foreach ($nextStatuses as $nextStatus): ?>
                            <form method="post" action="<?= $h($actionUrl) ?>"<?= $nextStatus === 'cancelled' ? ' onsubmit="return confirm(\'Cancel this order and restore its stock?\');"' : '' ?>>
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                <input type="hidden" name="target_status" value="<?= htmlspecialchars($nextStatus, ENT_QUOTES, 'UTF-8') ?>">
                                <button class="admin-btn<?= $nextStatus === 'cancelled' ? ' admin-btn-danger' : ' admin-btn-primary' ?>" type="submit">Mark <?= htmlspecialchars(order_status_label($nextStatus), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <h2 class="admin-order-items-heading">Order items</h2>
        <div class="admin-table-wrap">
            <table class="admin-table admin-record-table" role="table" aria-label="Order items">
                <thead role="rowgroup">
                    <tr role="row">
                        <th role="columnheader" scope="col">Item</th>
                        <th role="columnheader" scope="col">SKU</th>
                        <th role="columnheader" scope="col" class="admin-col-money">Unit price</th>
                        <th role="columnheader" scope="col" class="admin-col-number">Qty</th>
                        <th role="columnheader" scope="col" class="admin-col-money">Total</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    <?php foreach ($items as $item): ?>
                        <tr role="row">
                            <th role="rowheader" scope="row" class="admin-record-title"><?= htmlspecialchars((string) $item['product_name'], ENT_QUOTES, 'UTF-8') ?></th>
                            <td role="cell"><span class="admin-record-label" aria-hidden="true">SKU</span><?= htmlspecialchars((string) $item['sku'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td role="cell" class="admin-col-money"><span class="admin-record-label" aria-hidden="true">Unit price</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $item['unit_price'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td role="cell" class="admin-col-number"><span class="admin-record-label" aria-hidden="true">Qty</span><?= (int) $item['quantity'] ?></td>
                            <td role="cell" class="admin-col-money"><span class="admin-record-label" aria-hidden="true">Total</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $item['line_total'])), ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
