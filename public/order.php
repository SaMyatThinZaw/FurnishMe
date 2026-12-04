<?php
require __DIR__ . '/../app/bootstrap.php';

$currentAccount = resolve_session_account($pdo, $_SESSION['user_id'] ?? null);

if (in_array($currentAccount['status'], ['invalid_session', 'inactive', 'missing', 'invalid'], true)) {
    if (session_has_authentication_state($_SESSION)) {
        clear_session_authentication();
    }
    header('Location: ' . app_url('login.php?return_to=orders'));
    exit;
}

if ($currentAccount['status'] === 'active') {
    $_SESSION['role'] = $currentAccount['role'];
}

$orderId = isset($_GET['id']) && is_string($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT) : false;
if ($orderId === false || $orderId < 1) {
    http_response_code(404);
    require __DIR__ . '/errors/404.php';
    exit;
}

$isAdministrator = $currentAccount['role'] === 'admin';
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$orderUrl = app_url('order.php?id=' . (int) $orderId);
$deliveryResult = [];
$deliveryMessage = '';
$deliverySaved = false;
if ($requestMethod === 'POST' && $currentAccount['status'] === 'active') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if ($currentAccount['role'] !== 'customer' || !is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        require __DIR__ . '/errors/403.php';
        exit;
    }
}
$isPaid = false;
$paymentState = ['state' => 'unavailable', 'payment' => null];
$paymentAmountCents = 0;
$paymentUnavailable = true;
$documentTitle = 'Order Summary';
$backUrl = app_url('orders.php');
$backLabel = 'Back to My Orders';

if ($currentAccount['status'] === 'error') {
    http_response_code(503);
    $availabilityMessage = 'Order details are temporarily unavailable. Please try again later.';
} else {
    try {
        $schemaState = commerce_schema_state($pdo);
    } catch (PDOException $exception) {
        $schemaState = 'error';
    }
    if ($schemaState !== 'ready') {
        http_response_code(503);
        $availabilityMessage = $schemaState === 'error'
            ? 'Order details are temporarily unavailable. Please try again later.'
            : commerce_schema_message($schemaState, $isAdministrator);
    } else {
        try {
            if ($requestMethod === 'POST') {
                $deliveryResult = update_order_delivery($pdo, (int) $orderId, $currentAccount['id'], $_POST);
                switch ($deliveryResult['state']) {
                    case 'saved':
                        $_SESSION['delivery_saved_order_id'] = (int) $orderId;
                        header('Location: ' . $orderUrl . '#customer-order-delivery-title', true, 303);
                        exit;
                    case 'not_found':
                        http_response_code(404);
                        require __DIR__ . '/errors/404.php';
                        exit;
                    case 'invalid':
                        http_response_code(422);
                        break;
                    default:
                        $deliveryMessage = match ($deliveryResult['state']) {
                            'processing' => 'This order is now being processed. Delivery details can no longer be changed.',
                            'locked' => 'Delivery details can no longer be changed for this order.',
                            'payment_changed' => 'Payment has been recorded. Delivery details can no longer be changed.',
                            'payment_unavailable' => 'Payment status could not be verified. Delivery details were not changed.',
                            'stale' => 'The saved delivery details changed. Open Edit Details again to review them before saving.',
                            'unconfirmed' => 'We could not confirm whether your delivery details were saved. Reopen this order to review the saved details before trying again.',
                            default => 'Delivery details could not be saved. Please try again.',
                        };
                        http_response_code(in_array($deliveryResult['state'], ['failed', 'unconfirmed', 'payment_unavailable'], true) ? 503 : 409);
                }
            }
            $orderSql = 'SELECT id, order_reference, recipient_name, phone_number, delivery_address,
                                delivery_notes, currency, order_total, payment_method, status, created_at
                         FROM orders
                         WHERE id = :id';
            $orderParameters = ['id' => (int) $orderId];
            if (!$isAdministrator) {
                $orderSql .= ' AND user_id = :user_id';
                $orderParameters['user_id'] = $currentAccount['id'];
            }
            $orderSql .= ' LIMIT 1';
            $orderStatement = $pdo->prepare($orderSql);
            $orderStatement->execute($orderParameters);
            $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
            if ($order === false) {
                http_response_code(404);
                require __DIR__ . '/errors/404.php';
                exit;
            }
            if ($isAdministrator) {
                $backUrl = app_url('admin/orders/detail.php?id=' . (int) $order['id']);
                $backLabel = 'Back to Admin Order';
            }
            $itemsStatement = $pdo->prepare(
                'SELECT product_name, sku, unit_price, quantity, line_total
                 FROM order_items WHERE order_id = :order_id ORDER BY id ASC'
            );
            $itemsStatement->execute(['order_id' => (int) $order['id']]);
            $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);

            try {
                $paymentState = order_payment_state($pdo, (int) $order['id']);
                if (!$isAdministrator && $paymentState['state'] === 'unpaid'
                    && (orders_payment_states($pdo, [$order])[(int) $order['id']] ?? 'unavailable') !== 'unpaid') {
                    $paymentState = ['state' => 'unavailable', 'payment' => null];
                }
                if ($paymentState['state'] === 'paid') {
                    $paymentAmountCents = money_to_cents((string) $paymentState['payment']['amount']);
                }
            } catch (Throwable $exception) {
                $paymentState = ['state' => 'unavailable', 'payment' => null];
                $paymentAmountCents = 0;
            }
            $isPaid = $paymentState['state'] === 'paid';
            $paymentUnavailable = $paymentState['state'] === 'unavailable';
            $payment = $isPaid ? $paymentState['payment'] : null;
            $refundState = $isPaid ? order_refund_state($pdo, (int) $payment['id']) : ['state' => 'none', 'refund' => null];
            $refund = $refundState['refund'];
            $paymentStatus = order_document_payment_status($paymentState, $refundState);
            $cancelledUnpaid = $paymentStatus === 'unpaid' && $order['status'] === 'cancelled';
            $documentTitle = match ($paymentStatus) {
                'paid' => 'Payment Receipt',
                'refunded' => 'Payment Receipt — Refunded',
                default => $cancelledUnpaid ? 'Cancelled Order Summary' : 'Order Summary',
            };
            if (!$isAdministrator) {
                $canEditDelivery = order_delivery_can_edit($order['status'], $paymentState['state']);
                $showDeliveryForm = $canEditDelivery && ($requestMethod === 'GET'
                    ? ($_GET['edit'] ?? '') === 'delivery'
                    : ($deliveryResult['state'] ?? '') === 'invalid');
                if ($showDeliveryForm) {
                    $deliveryValues = $deliveryResult['values'] ?? order_delivery_values($order);
                    $deliveryErrors = $deliveryResult['errors'] ?? [];
                    $deliveryVersion = $deliveryResult['version'] ?? order_delivery_version($order);
                } elseif (($deliveryResult['state'] ?? '') === 'invalid') {
                    http_response_code(409);
                    $deliveryMessage = 'Delivery details can no longer be changed for this order.';
                }
                if ($requestMethod === 'GET' && ($_SESSION['delivery_saved_order_id'] ?? null) === (int) $orderId) {
                    $deliverySaved = true;
                    unset($_SESSION['delivery_saved_order_id']);
                }
            }
        } catch (PDOException $exception) {
            http_response_code(503);
            $availabilityMessage = ($deliveryResult['state'] ?? '') === 'unconfirmed'
                ? $deliveryMessage
                : 'Order details are temporarily unavailable. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?> | FurnishMe</title>
    <?php if (!$isAdministrator): ?>
        <?php include __DIR__ . '/../components/css.php'; ?>
        <link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/customer-order.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/css/customer-order.css') ?>">
        <script src="<?= htmlspecialchars(app_url('js/customer-order.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/customer-order.js') ?>" defer></script>
    <?php else: ?>
        <?php require_once __DIR__ . '/../components/favicon.php'; ?>
        <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
        <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
        <link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/admin.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/css/admin.css') ?>">
    <?php endif; ?>
</head>
<body<?= !$isAdministrator ? ' class="storefront-page customer-order-page"' : ' class="admin-body admin-document"' ?>>
    <?php if (!$isAdministrator): ?>
        <?php include __DIR__ . '/../components/header.php'; ?>
        <?php include __DIR__ . '/../components/navbar.php'; ?>
        <?php require __DIR__ . '/../components/customer_order_document.php'; ?>
        <?php include __DIR__ . '/../components/footer.php'; ?>
        <?php include __DIR__ . '/../components/js.php'; ?>
    <?php else: ?>
    <div class="admin-shell">
        <?php $adminActiveSection = 'orders'; require __DIR__ . '/../components/admin_sidebar.php'; ?>
    <main class="admin-main commerce-page order-summary-page">
        <section class="commerce-card order-summary-card">
            <div class="commerce-heading">
                <div><p class="commerce-eyebrow">FurnishMe</p><h1><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?></h1></div>
                <div class="order-summary-actions">
                    <?php if (!isset($availabilityMessage) && ($_GET['placed'] ?? '') === '1' && ($_GET['replayed'] ?? '') !== '1'): ?>
                        <a class="btn order-summary-primary" href="<?= htmlspecialchars(app_url('orders.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-shopping-bag-line" aria-hidden="true"></i><span>View My Orders</span></a>
                    <?php else: ?>
                        <a class="commerce-link" href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8') ?></a>
                    <?php endif; ?>
                    <?php if (!isset($availabilityMessage)): ?>
                        <button type="button" class="btn btn-secondary order-summary-print" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i><span><?= $paymentStatus === 'refunded' ? 'Print Refunded Receipt' : ($paymentStatus === 'paid' ? 'Print Payment Receipt' : 'Print Order Summary') ?></span></button>
                    <?php endif; ?>
                </div>
            </div>
            <?php if (isset($availabilityMessage)): ?>
                <p class="commerce-message commerce-message-warning"><?= htmlspecialchars($availabilityMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <?php if (($_GET['replayed'] ?? '') === '1'): ?>
                    <p class="commerce-message commerce-message-success">This checkout was already received. This is your existing order.</p>
                <?php elseif (($_GET['placed'] ?? '') === '1'): ?>
                    <section class="order-success" role="status" aria-labelledby="order-success-heading">
                        <span class="order-success-icon" aria-hidden="true"><i class="ri-checkbox-circle-fill"></i></span>
                        <div class="order-success-copy">
                            <h2 id="order-success-heading">Order Placed Successfully!</h2>
                            <p>We've received your order and it's awaiting processing.</p>
                        </div>
                    </section>
                <?php endif; ?>
                <?php
                $orderDateRaw = (string) $order['created_at'];
                $orderDate = strpos($orderDateRaw, "\0") === false ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $orderDateRaw) : false;
                $dateErrors = DateTimeImmutable::getLastErrors();
                $orderDateDisplay = $orderDate !== false && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
                    ? $orderDate->format('j M Y') . " \xC2\xB7 " . $orderDate->format('g:i A')
                    : $orderDateRaw;
                ?>
                <div class="order-content-grid">
                    <section class="order-items-column" aria-label="Order items">
                        <div class="order-detail-header">
                            <div><strong><?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?></strong><p>Placed <?= htmlspecialchars($orderDateDisplay, ENT_QUOTES, 'UTF-8') ?></p></div>
                            <span class="order-status order-status-<?= htmlspecialchars((string) $order['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars('Order: ' . order_status_label((string) $order['status']), ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="commerce-table-wrap">
                            <table class="commerce-table admin-record-table" role="table" aria-label="Order items">
                                <thead role="rowgroup">
                                    <tr role="row">
                                        <th scope="col" role="columnheader">Item</th>
                                        <th scope="col" role="columnheader">SKU</th>
                                        <th scope="col" role="columnheader">Unit Price</th>
                                        <th scope="col" role="columnheader">Quantity</th>
                                        <th scope="col" role="columnheader">Line Total</th>
                                    </tr>
                                </thead>
                                <tbody role="rowgroup">
                            <?php foreach ($items as $item): ?>
                                <tr role="row">
                                    <th scope="row" role="rowheader" class="admin-record-title"><?= htmlspecialchars((string) $item['product_name'], ENT_QUOTES, 'UTF-8') ?></th>
                                    <td role="cell"><span class="admin-record-label" aria-hidden="true">SKU</span><?= htmlspecialchars((string) $item['sku'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td role="cell"><span class="admin-record-label" aria-hidden="true">Unit price</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $item['unit_price'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td role="cell"><span class="admin-record-label" aria-hidden="true">Quantity</span><?= (int) $item['quantity'] ?></td>
                                    <td role="cell"><span class="admin-record-label" aria-hidden="true">Line total</span><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $item['line_total'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                            <?php endforeach; ?>
                            </tbody></table>
                        </div>
                        <div class="receipt-totals">
                            <p class="commerce-order-total"><span>Order Total</span><strong><?= htmlspecialchars(format_usd_cents(money_to_cents((string) $order['order_total'])), ENT_QUOTES, 'UTF-8') ?></strong></p>
                            <?php if ($isPaid): ?>
                                <p class="commerce-order-total"><span><?= $paymentStatus === 'paid' ? 'COD payment amount' : 'Original COD payment amount' ?></span><strong><?= htmlspecialchars(format_usd_cents($paymentAmountCents), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $payment['currency'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                                <?php if ($refund !== null): ?>
                                    <p class="commerce-order-total"><span>Amount refunded</span><strong><?= htmlspecialchars($refund['amount'] . ' ' . $refund['currency'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </section>
                    <div class="order-detail-grid">
                        <section>
                            <h2>Delivery</h2>
                            <p><?= nl2br(htmlspecialchars((string) $order['recipient_name'] . "\n" . $order['phone_number'] . "\n" . $order['delivery_address'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <?php if ((string) $order['delivery_notes'] !== ''): ?>
                                <p><strong>Notes:</strong> <?= nl2br(htmlspecialchars((string) $order['delivery_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <?php endif; ?>
                        </section>
                        <section>
                            <h2>Payment</h2>
                            <p>Payment status: <strong><?= ucfirst($paymentStatus) ?></strong> (Cash on Delivery)</p>
                            <?php if ($paymentUnavailable): ?>
                                <p class="receipt-note receipt-note-unavailable">Payment tracking is temporarily unavailable and payment cannot be confirmed. This document is not a payment receipt.</p>
                            <?php elseif ($isPaid): ?>
                                <?php if ($paymentStatus === 'unavailable'): ?>
                                    <p class="receipt-note receipt-note-unavailable">The original payment is recorded. Refund records are unavailable, so current payment status and balance cannot be confirmed.</p>
                                <?php elseif ($refund !== null): ?>
                                    <p class="commerce-muted">Full refund recorded for <?= htmlspecialchars($refund['amount'] . ' ' . $refund['currency'], ENT_QUOTES, 'UTF-8') ?>.</p>
                                    <p>Refund recorded at: <strong><?= htmlspecialchars($refund['paid_out_at_utc'], ENT_QUOTES, 'UTF-8') ?> UTC</strong></p>
                                <?php else: ?>
                                    <p class="commerce-muted">Payment received in full. Balance due <?= htmlspecialchars(format_usd_cents(0), ENT_QUOTES, 'UTF-8') ?>.</p>
                                <?php endif; ?>
                                <div class="receipt-meta">
                                    <div>
                                        <span><?= $paymentStatus === 'paid' ? 'Receipt reference' : 'Original receipt reference' ?></span>
                                        <strong><?= htmlspecialchars((string) $payment['receipt_reference'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    </div>
                                    <div><span>Original order</span><strong><?= htmlspecialchars((string) $order['order_reference'], ENT_QUOTES, 'UTF-8') ?></strong></div>
                                    <div><span>Payment date</span><strong><?= htmlspecialchars((string) $payment['paid_at'], ENT_QUOTES, 'UTF-8') ?></strong></div>
                                    <div><span><?= $paymentStatus === 'paid' ? 'Amount paid' : 'Original amount paid' ?></span><strong><?= htmlspecialchars(format_usd_cents($paymentAmountCents), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $payment['currency'], ENT_QUOTES, 'UTF-8') ?></strong></div>
                                </div>
                            <?php elseif ($cancelledUnpaid): ?>
                                <p class="receipt-note receipt-note-pending">This order has been cancelled. No payment is required.</p>
                            <?php else: ?>
                                <p class="receipt-note receipt-note-pending">No payment has been recorded. This document is not a payment receipt.</p>
                            <?php endif; ?>
                        </section>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <div class="order-summary-photo" aria-hidden="true">
            <img src="static/catalog/products/sofas/fm-sof-002-grey-sectional-sofa.jpg" alt="">
        </div>
    </main>
    </div>
    <?php endif; ?>
</body>
</html>
