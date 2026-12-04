<?php
require_once __DIR__ . '/../app/cashbook_dates.php';

$h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$usd = static fn (int $cents): string => format_usd_cents($cents);
$shortReference = static function (string $reference, string $prefix): string {
    if ($reference === '' || strlen($reference) <= strlen($prefix) + 8) {
        return $reference;
    }
    if (strncasecmp($reference, $prefix, strlen($prefix)) === 0) {
        return $prefix . "\xE2\x80\xA6" . substr($reference, -8);
    }
    return "\xE2\x80\xA6" . substr($reference, -8);
};
$dateFormat = "j M Y \xC2\xB7 g:i A";
// MariaDB returns order and payment TIMESTAMPs in Yangon wall time.
// The refund DATETIME is stored in UTC and must be converted once.
$formatBusinessTimestamp = static function (mixed $value) use ($dateFormat): string {
    $raw = (string) $value;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, cashbook_business_timezone());
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || $date->format('Y-m-d H:i:s') !== $raw
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        return $raw;
    }
    return $date->format($dateFormat);
};
$formatUtcTimestamp = static function (mixed $value) use ($dateFormat): string {
    $raw = (string) $value;
    try {
        return cashbook_read_utc_instant($raw)->setTimezone(cashbook_business_timezone())->format($dateFormat);
    } catch (Throwable $exception) {
        return $raw;
    }
};
$printLabel = $documentTitle === 'Payment Receipt — Refunded' ? 'Print Refunded Receipt'
    : ($documentTitle === 'Payment Receipt' ? 'Print Payment Receipt' : 'Print Order Summary');
if (!isset($availabilityMessage)) {
    $orderTotalCents = money_to_cents((string) $order['order_total']);
    $isRefunded = $paymentStatus === 'refunded';
    $refundUnavailable = $isPaid && $paymentStatus === 'unavailable';
    $isCancelledUnpaid = $cancelledUnpaid;
    $paymentLabel = ucfirst($paymentStatus);
    $refundAmountCents = $isRefunded ? money_to_cents((string) $refund['amount']) : null;
    $orderDateDisplay = $formatBusinessTimestamp($order['created_at']);
    $paymentDateDisplay = $isPaid ? $formatBusinessTimestamp($payment['paid_at']) : '';
    $refundDateDisplay = $isRefunded && !empty($refund['paid_out_at_utc']) ? $formatUtcTimestamp($refund['paid_out_at_utc']) : '';
}
?>
<main class="storefront-main customer-order-main">
    <section class="storefront-page-header customer-order-screen-only" aria-labelledby="customer-order-title">
        <nav class="storefront-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= $h(app_url('index.php')) ?>">Home</a><i class="bi bi-chevron-right" aria-hidden="true"></i>
            <a href="<?= $h(app_url('orders.php')) ?>">My Orders</a><i class="bi bi-chevron-right" aria-hidden="true"></i>
            <span aria-current="page">Order Details</span>
        </nav>
        <div class="storefront-page-heading-row">
            <h1 class="storefront-page-title" id="customer-order-title">Order Details</h1>
            <div class="storefront-page-actions">
                <a class="customer-order-action customer-order-action-secondary" href="<?= $h($backUrl) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i><?= $h($backLabel) ?></a>
                <?php if (!isset($availabilityMessage)): ?>
                    <button type="button" class="customer-order-action" data-customer-order-print onclick="customerOrderPrint()"><i class="bi bi-printer" aria-hidden="true"></i><?= $h($printLabel) ?></button>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php if (isset($availabilityMessage)): ?>
        <p class="customer-order-notice" role="status"><?= $h($availabilityMessage) ?></p>
    <?php else: ?>
        <?php if (($_GET['replayed'] ?? '') === '1'): ?>
            <p class="customer-order-notice customer-order-screen-only" role="status">This checkout was already received. This is your existing order.</p>
        <?php elseif (($_GET['placed'] ?? '') === '1'): ?>
            <div class="customer-order-notice customer-order-success customer-order-screen-only" role="status"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><div><strong>Order Placed Successfully!</strong><p>We've received your order and it's awaiting processing.</p></div></div>
        <?php endif; ?>
        <article class="customer-order-document" aria-label="<?= $h($documentTitle) ?>">
            <header class="customer-order-paper-heading">
                <p class="customer-order-brand"><img class="customer-order-brand-logo" src="<?= $h(app_url('static/brand/furnishme-logo-walnut.png')) ?>" alt="FurnishMe"><span class="customer-order-brand-fallback" hidden>FurnishMe</span></p><h1><?= $h($documentTitle) ?></h1>
            </header>
            <p class="customer-order-currency-note">All amounts in USD</p>
            <div class="customer-order-meta">
                <div class="customer-order-reference" data-reference-field>
                    <span>Order reference</span>
                    <span class="customer-order-reference-value">
                        <strong class="customer-order-short-reference"><?= $h($shortReference((string) $order['order_reference'], 'FM-')) ?></strong>
                        <span class="customer-order-print-only customer-order-full-reference"><?= $h($order['order_reference']) ?></span>
                        <button type="button" class="customer-order-copy-button" data-copy-reference="<?= $h($order['order_reference']) ?>" aria-label="Copy full order reference"><i class="bi bi-copy" aria-hidden="true"></i></button>
                        <span class="customer-order-copy-status" aria-live="polite"></span>
                    </span>
                    <details class="customer-order-reference-details"><summary>Show full order reference</summary><code><?= $h($order['order_reference']) ?></code></details>
                </div>
                <div><span>Placed</span><strong><?= $h($orderDateDisplay) ?></strong></div>
                <div><span>Fulfilment status</span><strong class="order-status order-status-<?= $h($order['status']) ?>"><?= $h(order_status_label((string) $order['status'])) ?></strong></div>
                <div><span>Payment status</span><strong class="order-status customer-order-pay-<?= strtolower($paymentLabel) ?>"><?= $h($paymentLabel) ?></strong></div>
            </div>
            <section class="customer-order-items" aria-labelledby="customer-order-items-title">
                <h2 id="customer-order-items-title"><i class="bi bi-box-seam customer-order-screen-only" aria-hidden="true"></i>Order Items</h2>
                <div class="customer-order-table-wrap">
                    <table class="customer-order-table">
                        <colgroup><col class="customer-order-product-col"><col class="customer-order-money-col"><col class="customer-order-quantity-col"><col class="customer-order-money-col"></colgroup>
                        <thead><tr><th scope="col">Product</th><th scope="col">Unit Price</th><th scope="col"><span class="customer-order-quantity-long">Quantity</span><span class="customer-order-quantity-short">Qty</span></th><th scope="col">Line Total</th></tr></thead>
                        <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr><td><strong><?= $h($item['product_name']) ?></strong><small>SKU: <?= $h($item['sku']) ?></small></td><td><?= $h($usd(money_to_cents((string) $item['unit_price']))) ?></td><td><?= (int) $item['quantity'] ?></td><td><?= $h($usd(money_to_cents((string) $item['line_total']))) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="customer-order-total"><span><?= $isRefunded || $isCancelledUnpaid ? 'Original Order Total' : 'Order Total' ?></span><strong><?= $h($usd($orderTotalCents)) ?></strong></p>
            </section>
            <div class="customer-order-detail-panels">
                <section class="customer-order-delivery<?= $showDeliveryForm ? ' customer-order-delivery-editing' : '' ?>" aria-labelledby="customer-order-delivery-title">
                    <div class="customer-order-delivery-heading">
                        <h2 id="customer-order-delivery-title"><i class="bi bi-truck customer-order-screen-only" aria-hidden="true"></i>Delivery Details</h2>
                        <?php if ($canEditDelivery && !$showDeliveryForm): ?>
                            <a class="customer-order-action customer-order-action-secondary customer-order-edit-link customer-order-screen-only" href="<?= $h($orderUrl . '&edit=delivery#customer-order-delivery-title') ?>"><i class="bi bi-pencil" aria-hidden="true"></i>Edit Details</a>
                        <?php endif; ?>
                    </div>
                    <?php if ($deliverySaved): ?>
                        <p class="customer-order-notice customer-order-screen-only" role="status">Delivery details updated.</p>
                    <?php elseif ($deliveryMessage !== ''): ?>
                        <p class="customer-order-notice customer-order-screen-only" role="alert"><?= $h($deliveryMessage) ?></p>
                    <?php endif; ?>
                    <dl class="customer-order-facts customer-order-delivery-saved">
                        <div><dt>Recipient</dt><dd><?= $h($order['recipient_name']) ?></dd></div>
                        <div><dt>Phone</dt><dd><?= $h($order['phone_number']) ?></dd></div>
                        <div><dt>Address</dt><dd><?= nl2br($h($order['delivery_address'])) ?></dd></div>
                        <?php if (trim((string) $order['delivery_notes']) !== ''): ?>
                            <div><dt>Notes</dt><dd><?= nl2br($h($order['delivery_notes'])) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <?php if ($showDeliveryForm): ?>
                        <form method="post" enctype="multipart/form-data" action="<?= $h($orderUrl . '#customer-order-delivery-title') ?>" class="customer-order-delivery-form customer-order-screen-only">
                            <?= csrf_field() ?>
                            <input type="hidden" name="delivery_version" value="<?= $h($deliveryVersion) ?>">
                            <?php $focusField = array_key_first($deliveryErrors) ?? 'recipient_name'; ?>
                            <?php foreach (ORDER_DELIVERY_FIELDS as $name => [$label, $limit]): ?>
                                <?php
                                $fieldId = 'order-edit-' . $name;
                                $error = $deliveryErrors[$name] ?? null;
                                $optional = $name === 'delivery_notes';
                                $multiline = $name === 'delivery_address' || $optional;
                                ?>
                                <div class="checkout-field<?= $multiline ? ' customer-order-delivery-wide' : '' ?>">
                                    <label for="<?= $fieldId ?>"><?= $h($label) ?><?= $optional ? ' <span>(Optional)</span>' : '' ?></label>
                                    <?php if ($multiline): ?>
                                        <textarea id="<?= $fieldId ?>" name="<?= $name ?>" rows="2" maxlength="<?= $limit ?>"<?= $optional ? '' : ' required' ?><?= $name === $focusField ? ' autofocus' : '' ?><?= $error !== null ? ' aria-invalid="true" aria-describedby="' . $fieldId . '-error"' : '' ?>><?= $h($deliveryValues[$name]) ?></textarea>
                                    <?php else: ?>
                                        <input id="<?= $fieldId ?>" name="<?= $name ?>" type="<?= $name === 'phone_number' ? 'tel' : 'text' ?>" maxlength="<?= $limit ?>" required<?= $name === $focusField ? ' autofocus' : '' ?><?= $error !== null ? ' aria-invalid="true" aria-describedby="' . $fieldId . '-error"' : '' ?> value="<?= $h($deliveryValues[$name]) ?>">
                                    <?php endif; ?>
                                    <?php if ($error !== null): ?>
                                        <p class="customer-order-field-error" id="<?= $fieldId ?>-error"><?= $h($error) ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="customer-order-delivery-wide customer-order-delivery-actions">
                                <a class="customer-order-action customer-order-action-secondary" href="<?= $h($orderUrl . '#customer-order-delivery-title') ?>">Cancel</a>
                                <button type="submit" class="customer-order-action">Save Changes</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>
                <section class="customer-order-payment customer-order-payment-<?= $paymentUnavailable || $refundUnavailable ? 'unavailable' : ($isRefunded ? 'refunded' : ($isPaid ? 'paid' : ($isCancelledUnpaid ? 'cancelled' : 'unpaid'))) ?>" aria-labelledby="customer-order-payment-title">
                    <h2 id="customer-order-payment-title"><span class="customer-order-screen-only"><i class="bi bi-wallet2" aria-hidden="true"></i>Payment Summary</span><span class="customer-order-print-only">Financial Summary</span></h2>
                    <dl class="customer-order-facts">
                        <div><dt>Payment method</dt><dd><?= $h($order['payment_method'] === 'cash_on_delivery' ? 'Cash on Delivery' : $order['payment_method']) ?></dd></div>
                        <?php if ($isPaid): ?>
                            <div class="customer-order-paid-amount"><dt><?= $isRefunded || $refundUnavailable ? 'Original amount paid' : 'Amount paid' ?></dt><dd class="customer-order-money"><?= $h($usd($paymentAmountCents)) ?></dd></div>
                            <?php if ($isRefunded): ?>
                                <div class="customer-order-refund-amount"><dt>Amount refunded</dt><dd class="customer-order-money"><?= $h($usd($refundAmountCents)) ?></dd></div>
                                <?php if ($refundAmountCents <= $paymentAmountCents): ?>
                                    <div><dt>Net payment after refund</dt><dd class="customer-order-money"><?= $h($usd($paymentAmountCents - $refundAmountCents)) ?></dd></div>
                                <?php endif; ?>
                            <?php elseif (!$refundUnavailable && $paymentAmountCents <= $orderTotalCents): ?>
                                <div<?= $paymentAmountCents === $orderTotalCents ? ' class="customer-order-balance"' : '' ?>><dt>Balance due</dt><dd class="customer-order-money"><?= $h($usd($orderTotalCents - $paymentAmountCents)) ?></dd></div>
                            <?php endif; ?>
                        <?php elseif (!$paymentUnavailable && !$isCancelledUnpaid): ?>
                            <div class="customer-order-amount-due"><dt>Amount due</dt><dd class="customer-order-money"><?= $h($usd($orderTotalCents)) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <p class="customer-order-payment-note">
                        <?php if ($paymentUnavailable): ?>
                            Payment tracking is temporarily unavailable and payment cannot be confirmed. This document is not a payment receipt.
                        <?php elseif ($refundUnavailable): ?>
                            The original payment is recorded, but refund records are unavailable. Current payment state and net payment cannot be confirmed. This document is not a payment receipt.
                        <?php elseif ($isRefunded): ?>
                            <?= $refundAmountCents === $paymentAmountCents ? 'Full refund recorded.' : 'Refund recorded.' ?> The original payment remains a historical record.
                        <?php elseif ($isPaid): ?>
                            <?= $paymentAmountCents === $orderTotalCents ? 'Payment received in full.' : 'Payment recorded.' ?>
                        <?php elseif ($isCancelledUnpaid): ?>
                            This order has been cancelled. No payment is required.
                        <?php else: ?>
                            No payment has been recorded. This is an order summary, not a payment receipt.
                        <?php endif; ?>
                    </p>
                    <?php if ($isPaid): ?>
                        <section class="customer-order-receipt" aria-labelledby="customer-order-receipt-title">
                            <h2 id="customer-order-receipt-title"><?= $isRefunded || $refundUnavailable ? 'Original Receipt Details' : 'Receipt Details' ?></h2>
                            <dl class="customer-order-records">
                                <div data-reference-field><dt><?= $isRefunded || $refundUnavailable ? 'Original receipt reference' : 'Receipt reference' ?></dt><dd>
                                    <span class="customer-order-reference-value">
                                        <span class="customer-order-short-reference"><?= $h($shortReference((string) $payment['receipt_reference'], 'FM-RCPT-')) ?></span>
                                        <span class="customer-order-print-only customer-order-full-reference"><?= $h($payment['receipt_reference']) ?></span>
                                        <button type="button" class="customer-order-copy-button" data-copy-reference="<?= $h($payment['receipt_reference']) ?>" aria-label="Copy full receipt reference"><i class="bi bi-copy" aria-hidden="true"></i></button>
                                        <span class="customer-order-copy-status" aria-live="polite"></span>
                                    </span>
                                    <details class="customer-order-reference-details"><summary>Show full receipt reference</summary><code><?= $h($payment['receipt_reference']) ?></code></details>
                                </dd></div>
                                <div><dt><?= $isRefunded || $refundUnavailable ? 'Original payment recorded at' : 'Payment recorded at' ?></dt><dd><?= $h($paymentDateDisplay) ?></dd></div>
                                <?php if ($isRefunded && $refundDateDisplay !== ''): ?>
                                    <div><dt>Refund recorded at</dt><dd><?= $h($refundDateDisplay) ?></dd></div>
                                <?php endif; ?>
                            </dl>
                        </section>
                    <?php endif; ?>
                </section>
            </div>
        </article>
    <?php endif; ?>
</main>
