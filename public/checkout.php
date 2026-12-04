<?php
require __DIR__ . '/../app/bootstrap.php';

block_admin_from_customer_area();

if (!isset($_SESSION['user_id']) || !filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT)) {
    header('Location: ' . app_url('login.php?return_to=checkout'));
    exit;
}

$userId = (int) $_SESSION['user_id'];
$accountStatement = $pdo->prepare('SELECT id FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
$accountStatement->execute(['id' => $userId]);
$activeAccount = $accountStatement->fetchColumn() !== false;

$values = [
    'recipient_name' => '',
    'phone_number' => '',
    'delivery_address' => '',
    'delivery_notes' => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_SESSION['username']) && is_string($_SESSION['username'])) {
    $values['recipient_name'] = $_SESSION['username'];
}

$errors = [];
$availabilityMessage = '';
$schemaState = 'missing';

try {
    $schemaState = commerce_schema_state($pdo);
    if ($schemaState !== 'ready') {
        $availabilityMessage = commerce_schema_message($schemaState, ($_SESSION['role'] ?? '') === 'admin');
    }
} catch (PDOException $exception) {
    $schemaState = 'error';
    $availabilityMessage = 'Checkout is temporarily unavailable. Your cart has been kept.';
}

if (!$activeAccount) {
    $errors[] = 'Your account is no longer active. Please contact the store for assistance.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $schemaState === 'ready' && $activeAccount) {
    [$values, $deliveryErrors] = validate_order_delivery($_POST);

    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        $errors[] = 'Your session expired or the security token was invalid. Please reload the page and try again.';
    } else {
        $submittedToken = $_POST['checkout_token'] ?? null;
        if (!is_string($submittedToken) || preg_match('/\A[0-9a-f]{64}\z/', $submittedToken) !== 1) {
            $errors[] = 'This checkout session is no longer valid. Please reload the page and try again.';
        } else {
            $replayLookupFailed = false;
            try {
                $existingOrder = order_for_checkout_token($pdo, $userId, $submittedToken);
            } catch (PDOException $exception) {
                $errors[] = 'Checkout is temporarily unavailable. Your cart has been kept.';
                $existingOrder = null;
                $replayLookupFailed = true;
            }

            if ($existingOrder !== null) {
                reconcile_committed_checkout($userId, $submittedToken);
                header('Location: ' . app_url('order.php?id=' . (int) $existingOrder['id'] . '&replayed=1'));
                exit;
            }

            // An overlapping request with this token may have committed after the lookup above.
            $redirectToAcceptedOrder = static function () use ($pdo, $userId, $submittedToken): void {
                try {
                    $acceptedOrder = order_for_checkout_token($pdo, $userId, $submittedToken);
                } catch (PDOException $exception) {
                    return;
                }
                if ($acceptedOrder !== null) {
                    reconcile_committed_checkout($userId, $submittedToken);
                    header('Location: ' . app_url('order.php?id=' . (int) $acceptedOrder['id'] . '&replayed=1'));
                    exit;
                }
            };

            if (!$replayLookupFailed && checkout_intent_matches($userId, $submittedToken)) {
                $errors = array_merge($errors, array_values($deliveryErrors));

                $summary = cart_summary($pdo);
                if ($summary['has_issues']) {
                    $redirectToAcceptedOrder();
                }
                if ($summary['lines'] === []) {
                    $errors[] = 'Your cart is empty.';
                } elseif ($summary['has_issues']) {
                    $errors[] = 'Update your cart before placing this order.';
                }

                if ($errors === []) {
                    $_SESSION['checkout_intent']['submitted'] = true;
                    try {
                        $orderId = place_cod_order(
                            $pdo, $userId, $submittedToken, cart_quantities(), $values, stock_automatic_tracking_enabled($config)
                        );
                        reconcile_committed_checkout($userId, $submittedToken);
                        header('Location: ' . app_url('order.php?id=' . $orderId . '&placed=1'));
                        exit;
                    } catch (OrderPlacementException $exception) {
                        $redirectToAcceptedOrder();
                        $errors[] = in_array($exception->getMessage(), ['empty_cart', 'invalid_cart', 'unavailable_cart'], true)
                            ? 'Your cart changed or an item is no longer available. Review it and try again.'
                            : 'We could not confirm your order. Your cart has been kept. Retry this checkout to check its status.';
                    } catch (InvalidArgumentException $exception) {
                        $errors[] = 'Your cart contains an unsupported price or total. Please contact the store.';
                    } catch (Throwable $exception) {
                        $redirectToAcceptedOrder();
                        $errors[] = 'We could not confirm your order. Your cart has been kept. Retry this checkout to check its status.';
                    }
                }
            } elseif (!$replayLookupFailed) {
                $errors[] = 'This checkout session is no longer valid. Please reload the page and try again.';
            }
        }
    }
}

$summary = cart_summary($pdo);
$token = $schemaState === 'ready' && $activeAccount && $summary['lines'] !== [] ? checkout_token($userId) : '';
$retryCheckout = $token !== '' && ($_SESSION['checkout_intent']['submitted'] ?? false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout | FurnishMe</title>
    <?php include __DIR__ . '/../components/css.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/../components/header.php'; ?>
    <?php include __DIR__ . '/../components/navbar.php'; ?>
    <main class="checkout-page">
        <div class="checkout-container">
            <header class="checkout-heading">
                <div><p class="checkout-eyebrow">FurnishMe</p><h1>Checkout</h1></div>
                <?php if ($summary['lines'] === []): ?>
                    <a class="checkout-return-link" href="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-arrow-left-circle-line" aria-hidden="true"></i><span>Return to Cart</span></a>
                <?php endif; ?>
            </header>

            <?php if ($availabilityMessage !== ''): ?>
                <p class="commerce-message commerce-message-warning"><?= htmlspecialchars($availabilityMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php foreach ($errors as $error): ?>
                <p class="commerce-message commerce-message-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endforeach; ?>

            <?php if ($summary['lines'] === []): ?>
                <div class="checkout-empty"><p>Your cart is empty.</p><a class="btn" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Browse products</a></div>
            <?php else: ?>
                <?php if ($summary['total_issue'] !== null): ?>
                    <p class="commerce-message commerce-message-warning"><?= htmlspecialchars($summary['total_issue'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php $canSubmitCheckout = $schemaState === 'ready' && $activeAccount && (!$summary['has_issues'] || $retryCheckout); ?>
                <div class="checkout-layout">
                    <form id="checkout-details" method="post" enctype="multipart/form-data" action="<?= htmlspecialchars(app_url('checkout.php'), ENT_QUOTES, 'UTF-8') ?>" class="checkout-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="checkout_token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                        <h2>Delivery Information</h2>
                        <div class="checkout-contact-fields">
                            <div class="checkout-field">
                                <label for="recipient_name">Recipient Name</label>
                                <input id="recipient_name" name="recipient_name" maxlength="180" required value="<?= htmlspecialchars($values['recipient_name'], ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="checkout-field">
                                <label for="phone_number">Phone Number</label>
                                <input id="phone_number" name="phone_number" maxlength="50" required value="<?= htmlspecialchars($values['phone_number'], ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                        <div class="checkout-field">
                            <label for="delivery_address">Delivery Address</label>
                            <textarea id="delivery_address" name="delivery_address" maxlength="4000" required><?= htmlspecialchars($values['delivery_address'], ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>
                        <div class="checkout-field">
                            <label for="delivery_notes">Delivery Notes <span>(Optional)</span></label>
                            <textarea id="delivery_notes" name="delivery_notes" maxlength="4000"><?= htmlspecialchars($values['delivery_notes'], ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>
                        <section class="checkout-payment-note" aria-labelledby="checkout-payment-title">
                            <h3 id="checkout-payment-title">Payment Method</h3>
                            <strong>Cash on Delivery</strong>
                            <p>Pay when your order is delivered.</p>
                        </section>
                        <?php if ($canSubmitCheckout): ?>
                            <button class="btn checkout-submit checkout-submit-wide" type="submit"><?= $retryCheckout ? 'Retry Checkout' : 'Place Order' ?></button>
                        <?php else: ?>
                            <p class="commerce-disabled checkout-disabled-wide">Checkout is unavailable until the issues above are resolved.</p>
                        <?php endif; ?>
                    </form>
                    <div class="checkout-side">
                        <a class="checkout-return-link" href="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-arrow-left-circle-line" aria-hidden="true"></i><span>Return to Cart</span></a>
                        <aside class="checkout-summary" aria-labelledby="checkout-summary-title">
                            <h2 id="checkout-summary-title">Order Summary</h2>
                            <ul>
                            <?php foreach ($summary['lines'] as $line): ?>
                                <li>
                                    <span class="checkout-item-description">
                                        <span class="checkout-item-name"><?= htmlspecialchars($line['product'] !== null ? (string) $line['product']['name'] : 'Unavailable product', ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="checkout-item-quantity">× <?= (int) $line['quantity'] ?></span>
                                    </span>
                                    <strong><?= $line['line_cents'] === null ? '—' : htmlspecialchars(format_usd_cents($line['line_cents']), ENT_QUOTES, 'UTF-8') ?></strong>
                                </li>
                            <?php endforeach; ?>
                            </ul>
                            <p class="checkout-order-total"><span>Order Total</span><strong><?= $summary['total_cents'] === null ? 'Total unavailable' : htmlspecialchars(format_usd_cents($summary['total_cents']), ENT_QUOTES, 'UTF-8') ?></strong></p>
                        </aside>
                        <?php if ($canSubmitCheckout): ?>
                            <button form="checkout-details" class="btn checkout-submit checkout-submit-mobile" type="submit"><?= $retryCheckout ? 'Retry Checkout' : 'Place Order' ?></button>
                        <?php else: ?>
                            <p class="commerce-disabled checkout-disabled-mobile">Checkout is unavailable until the issues above are resolved.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>
    <?php include __DIR__ . '/../components/footer.php'; ?>
    <?php include __DIR__ . '/../components/js.php'; ?>
</body>
</html>
