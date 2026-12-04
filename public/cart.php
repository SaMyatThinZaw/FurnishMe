<?php
require __DIR__ . '/../app/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isCartAsyncRequest = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

$respond = static function (int $status, string $message, bool $includeSummary = false, array $extra = []) use ($pdo): never {
    $response = ['ok' => $status === 200, 'message' => $message] + $extra;
    if ($includeSummary) {
        $summary = cart_summary($pdo);
        $response += [
            'unit_count' => (int) $summary['unit_count'],
            'revision' => cart_revision(),
            'total_cents' => $summary['total_cents'],
            'total_formatted' => $summary['total_cents'] === null ? null : format_usd_cents($summary['total_cents']),
            'total_issue' => $summary['total_issue'],
            'has_issues' => $summary['has_issues'],
            'can_checkout' => $summary['lines'] !== [] && !$summary['has_issues'],
            'lines' => [],
        ];
        foreach ($summary['lines'] as $line) {
            $stock = $line['product'] === null ? null : max(0, (int) $line['product']['stock_quantity']);
            $response['lines'][(int) $line['product_id']] = [
                'quantity' => (int) $line['quantity'],
                'unit_formatted' => $line['unit_cents'] === null ? null : format_usd_cents($line['unit_cents']),
                'line_cents' => $line['line_cents'],
                'line_formatted' => $line['line_cents'] === null ? "\u{2014}" : format_usd_cents($line['line_cents']),
                'issue' => $line['issue'],
                'available' => $line['available'],
                'stock_limit' => $stock === null ? null : min(CART_MAX_QUANTITY, $stock),
                'stock_quantity' => $stock,
            ];
        }
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (($isCartAsyncRequest && $method !== 'POST') || !in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: ' . ($isCartAsyncRequest ? 'POST' : 'GET, HEAD, POST'));
    if ($isCartAsyncRequest) {
        $respond(405, 'Use POST for cart requests.');
    }
    http_response_code(405);
    exit;
}

block_admin_from_customer_area($isCartAsyncRequest ? $respond : null);

$errorMessage = '';
if ($method === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        $errorMessage = 'Your session expired or the security token was invalid. Reload the page before continuing.';
        if ($isCartAsyncRequest) {
            $respond(403, $errorMessage);
        }
        http_response_code(403);
    } else {
        $action = $_POST['action'] ?? '';
        $productId = is_string($_POST['product_id'] ?? null)
            ? filter_var($_POST['product_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $quantityInput = $_POST['quantity'] ?? ($action === 'add' ? '1' : '');
        $quantity = is_string($quantityInput) && preg_match('/\A[1-9][0-9]*\z/', $quantityInput) === 1
            ? (int) $quantityInput
            : 0;
        $status = 200;
        $extra = [];

        if ($isCartAsyncRequest && $action === 'summary') {
            $respond(200, 'Current cart.', true);
        } elseif ($action === 'add' || $action === 'update') {
            $cart = cart_quantities();
            $addToken = $_POST['add_token'] ?? null;
            $needsAddReceipt = $action === 'add' && ($isCartAsyncRequest || array_key_exists('add_token', $_POST));
            $expiry = $needsAddReceipt && is_string($addToken) && $productId !== false
                ? cart_add_token_expiry($addToken, $productId)
                : null;
            $receipts = $expiry === null ? [] : cart_add_receipts();
            $receipt = $expiry === null ? null : ($receipts[$addToken] ?? null);
            $isAsyncUpdate = $isCartAsyncRequest && $action === 'update';
            $revision = $_POST['revision'] ?? null;
            $checkRevision = $action === 'update' && ($isAsyncUpdate || $revision !== null);
            if ($productId === false) {
                [$status, $message] = [400, 'The selected cart item is invalid.'];
            } elseif ($quantity < 1 || $quantity > CART_MAX_QUANTITY) {
                [$status, $message] = [422, 'Please choose a quantity between 1 and ' . CART_MAX_QUANTITY . '.'];
            } elseif ($checkRevision && (!is_string($revision) || preg_match('/\A[0-9]+\z/', $revision) !== 1)) {
                [$status, $message] = [400, 'Reload this cart page before updating.'];
            } elseif ($checkRevision && $revision !== (string) cart_revision()) {
                [$status, $message] = [409, 'Your cart changed. Review the current totals and use Update to save your requested quantity.'];
            } elseif ($needsAddReceipt && $expiry === null) {
                [$status, $message] = [409, 'This Add request expired or is invalid. Check your cart, then reopen the catalogue before trying again.'];
                $extra['reload_required'] = true;
            } elseif ($receipt !== null && $receipt['quantity'] !== $quantity) {
                [$status, $message] = [409, 'This Add request belongs to a different quantity. Check your cart before continuing.'];
                $extra['reload_required'] = true;
            } elseif ($receipt !== null) {
                $message = 'This Add request was already saved.';
                $extra['replayed'] = true;
            } elseif ($needsAddReceipt && count($receipts) >= CART_ADD_RECEIPT_LIMIT) {
                [$status, $message] = [429, 'The cart has reached its Add request limit. Check your cart and try again later.'];
            } elseif ($action === 'update' && !isset($cart[$productId])) {
                [$status, $message] = [404, 'This item is no longer in your cart.'];
            } else {
                $product = cart_active_product($pdo, $productId);
                $desired = $quantity + ($action === 'add' ? ($cart[$productId] ?? 0) : 0);
                if ($product === null || $desired > min(CART_MAX_QUANTITY, (int) $product['stock_quantity'])) {
                    [$status, $message] = [409, 'The requested quantity is not currently available.'];
                } elseif ($action === 'update') {
                    cart_set_quantity($productId, $quantity);
                    // Even a confirmed no-op must supersede an older request still in transit.
                    if ($isAsyncUpdate && $cart[$productId] === $quantity) {
                        $_SESSION['cart_revision'] = cart_revision() + 1;
                    }
                    $message = 'Cart quantity updated.';
                } elseif (!cart_add_quantity($productId, $quantity)) {
                    [$status, $message] = [409, 'Your cart can contain up to ' . CART_MAX_LINES . ' different products.'];
                } else {
                    // PHP saves the cart and its Add receipt together in the same locked session.
                    if ($needsAddReceipt) {
                        $_SESSION['cart_add_receipts'][$addToken] = ['expiry' => $expiry, 'quantity' => $quantity];
                    }
                    $message = 'Item added to your cart.';
                }
            }

            if ($isCartAsyncRequest && $status === 200 && $action === 'add') {
                $extra['next_add_token'] = cart_add_token($productId);
            }
        } elseif (!$isCartAsyncRequest && $action === 'clear') {
            cart_clear();
            $message = 'Your cart has been cleared.';
        } elseif (!$isCartAsyncRequest && $action === 'remove' && $productId !== false) {
            cart_remove_product($productId);
            $message = 'Item removed from your cart.';
        } else {
            [$status, $message] = [400, 'That cart action is not available.'];
        }

        if ($isCartAsyncRequest) {
            $respond($status, $message, true, $extra);
        }
        if ($status === 200 || $status === 404) {
            cart_flash($status === 200 ? 'success' : 'warning', $message);
            header('Location: ' . app_url('cart.php'));
            exit;
        }
        http_response_code($status);
        $errorMessage = $message;
    }
}

$summary = cart_summary($pdo);
$flash = cart_take_flash();
$updateDraftId = $errorMessage !== '' && ($action ?? null) === 'update'
    && ($productId ?? false) !== false && ($quantity ?? 0) > 0 && $quantity <= CART_MAX_QUANTITY
    && isset(cart_quantities()[$productId]) ? $productId : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your Cart | FurnishMe</title>
    <?php include __DIR__ . '/../components/css.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/../components/header.php'; ?>
    <?php include __DIR__ . '/../components/navbar.php'; ?>

    <main class="cart-page">
        <div class="cart-container<?= $summary['lines'] === [] ? ' cart-container-empty' : '' ?>" data-cart-page
             data-cart-revision="<?= cart_revision() ?>" data-cart-url="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>"
             data-cart-csrf="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <header class="cart-heading">
                <div>
                    <h1>Your Cart</h1>
                    <?php if ($summary['lines'] !== []): ?>
                        <p class="cart-count" data-cart-unit-summary><?= (int) $summary['unit_count'] ?> item<?= $summary['unit_count'] === 1 ? '' : 's' ?> in your cart</p>
                    <?php endif; ?>
                </div>
                <?php if ($summary['lines'] !== []): ?>
                    <div class="cart-heading-actions">
                        <a class="cart-continue-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="ri-store-2-line" aria-hidden="true"></i><span>Continue Shopping</span></a>
                        <form class="cart-clear-form" method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" data-cart-clear-form>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="clear">
                            <button class="cart-clear-button" type="submit"><i class="ri-delete-bin-line" aria-hidden="true"></i><span>Clear Cart</span></button>
                        </form>
                        <noscript><p class="cart-clear-fallback-note">JavaScript is required for confirmation. Without it, Clear Cart submits immediately.</p></noscript>
                    </div>
                <?php endif; ?>
            </header>

            <div class="cart-page-messages" data-cart-messages aria-live="polite">
                <?php if ($flash !== null): ?>
                    <p class="cart-message cart-message-<?= $flash['type'] === 'success' ? 'success' : 'warning' ?>"><?= htmlspecialchars((string) $flash['message'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php if ($errorMessage !== ''): ?>
                    <p class="cart-message cart-message-error"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
            </div>
            <button class="btn" type="button" data-cart-refresh hidden>Refresh cart</button>

            <?php if ($summary['lines'] === []): ?>
                <section class="cart-empty-state" aria-labelledby="cart-empty-title">
                    <div class="cart-empty-copy">
                        <h2 id="cart-empty-title">Your Cart Is Empty</h2>
                        <p class="cart-empty-description">Your space is waiting. Discover pieces that make home feel complete.</p>
                        <a class="btn cart-empty-button" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Browse Furniture <i class="ri-arrow-right-line" aria-hidden="true"></i></a>
                    </div>
                    <div class="cart-empty-photo" aria-hidden="true"></div>
                </section>
            <?php else: ?>
                <div data-cart-global-warnings>
                    <?php if ($summary['has_issues']): ?>
                        <p class="cart-message cart-message-warning">Some items need attention before checkout. Update or remove unavailable quantities.</p>
                    <?php endif; ?>
                    <?php if ($summary['total_issue'] !== null): ?>
                        <p class="cart-message cart-message-warning" data-cart-total-issue><?= htmlspecialchars($summary['total_issue'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </div>
                <div class="cart-layout">
                    <section class="cart-items-panel" aria-label="Cart items">
                        <div class="cart-items-list">
                        <?php foreach ($summary['lines'] as $line): ?>
                            <?php $product = $line['product']; $stockLimit = $product === null ? CART_MAX_QUANTITY : min(CART_MAX_QUANTITY, max(1, (int) $product['stock_quantity'])); ?>
                            <article class="cart-item" data-cart-line data-product-id="<?= (int) $line['product_id'] ?>">
                                <div class="cart-item-product">
                                    <?php if ($product !== null && ($image = cart_image_path($product['image_path'])) !== null): ?>
                                        <img src="<?= htmlspecialchars($image, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?php else: ?>
                                        <div class="cart-item-image-placeholder" role="img" aria-label="Product image unavailable"></div>
                                    <?php endif; ?>
                                    <div class="cart-item-name">
                                        <?php if ($product !== null && (int) $product['is_active'] === 1 && (int) ($product['category_active'] ?? 0) === 1 && !empty($product['slug'])): ?>
                                            <a href="<?= htmlspecialchars(app_url('product.php') . '?slug=' . rawurlencode((string) $product['slug']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></a>
                                        <?php else: ?>
                                            <strong><?= htmlspecialchars($product !== null ? (string) $product['name'] : 'Unavailable product', ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php endif; ?>
                                        <small class="cart-item-issue" data-cart-line-issue<?= $line['issue'] === null ? ' hidden' : '' ?>><?= htmlspecialchars((string) ($line['issue'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                    </div>
                                </div>
                                <div class="cart-item-unit-price">
                                    <span>Unit Price</span>
                                    <strong data-cart-unit-price><?= $line['unit_cents'] === null ? '—' : htmlspecialchars(format_usd_cents($line['unit_cents']), ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <form class="cart-quantity-form" method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>" data-cart-update-form data-product-id="<?= (int) $line['product_id'] ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="product_id" value="<?= (int) $line['product_id'] ?>">
                                    <input type="hidden" name="revision" value="<?= cart_revision() ?>">
                                    <label for="quantity-<?= (int) $line['product_id'] ?>">Quantity</label>
                                    <div class="cart-quantity-controls">
                                        <div class="cart-stepper">
                                            <button type="button" class="cart-stepper-button" data-cart-step="-1" aria-label="Decrease quantity"<?= (int) $line['quantity'] <= 1 ? ' disabled' : '' ?>><i class="ri-subtract-line" aria-hidden="true"></i></button>
                                            <input id="quantity-<?= (int) $line['product_id'] ?>" type="number" name="quantity" min="1" max="<?= $stockLimit ?>" value="<?= $updateDraftId === (int) $line['product_id'] ? $quantity : (int) $line['quantity'] ?>" data-cart-confirmed-quantity="<?= (int) $line['quantity'] ?>" inputmode="numeric" required>
                                            <button type="button" class="cart-stepper-button" data-cart-step="1" aria-label="Increase quantity"<?= (int) $line['quantity'] >= $stockLimit ? ' disabled' : '' ?>><i class="ri-add-line" aria-hidden="true"></i></button>
                                        </div>
                                        <button type="submit" class="cart-update-button">Update</button>
                                    </div>
                                    <?php $stockQuantity = $product === null ? null : max(0, (int) $product['stock_quantity']); ?>
                                    <p class="cart-stock<?= $stockQuantity !== null && $stockQuantity > 0 && (int) $line['quantity'] >= $stockQuantity ? ' cart-stock-limit' : '' ?>" data-cart-stock data-stock-quantity="<?= $stockQuantity === null ? '' : $stockQuantity ?>"<?= $stockQuantity === null || $stockQuantity === 0 ? ' hidden' : '' ?>><?= $stockQuantity !== null && $stockQuantity > 0 ? ((int) $line['quantity'] >= $stockQuantity ? 'Only ' : '') . $stockQuantity . ' in stock' : '' ?></p>
                                    <p class="cart-line-status" data-cart-line-status aria-live="polite"></p>
                                </form>
                                <div class="cart-item-total">
                                    <span>Line Total</span>
                                    <strong data-cart-line-total><?= $line['line_cents'] === null ? '—' : htmlspecialchars(format_usd_cents($line['line_cents']), ENT_QUOTES, 'UTF-8') ?></strong>
                                    <form method="post" action="<?= htmlspecialchars(app_url('cart.php'), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="product_id" value="<?= (int) $line['product_id'] ?>">
                                        <button class="cart-remove-button" type="submit"><i class="ri-delete-bin-line" aria-hidden="true"></i><span>Remove</span></button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                        </div>
                        <dialog class="cart-clear-dialog" data-cart-clear-dialog aria-labelledby="cart-clear-dialog-title" aria-describedby="cart-clear-dialog-description">
                            <div class="cart-clear-dialog-content">
                                <h2 id="cart-clear-dialog-title">Clear Your Cart?</h2>
                                <p id="cart-clear-dialog-description">Are you sure you want to remove all items from your cart? This action cannot be undone.</p>
                                <div class="cart-clear-dialog-actions">
                                    <button class="cart-clear-cancel" type="button" data-cart-clear-cancel>Cancel</button>
                                    <button class="cart-clear-confirm" type="button" data-cart-clear-confirm>Clear Cart</button>
                                </div>
                            </div>
                        </dialog>
                    </section>
                    <aside class="cart-summary-panel" aria-labelledby="cart-summary-title">
                        <h2 id="cart-summary-title">Order Summary</h2>
                        <div class="cart-summary-count">
                            <span>Items</span>
                            <strong data-cart-summary-items><?= (int) $summary['unit_count'] ?></strong>
                        </div>
                        <div class="cart-summary-total">
                            <span>Cart Total</span>
                            <strong data-cart-summary-total><?= $summary['total_cents'] === null ? 'Total unavailable' : htmlspecialchars(format_usd_cents($summary['total_cents']), ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>
                        <div class="cart-checkout" data-cart-checkout data-logged-in="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>" data-checkout-url="<?= htmlspecialchars(app_url('checkout.php'), ENT_QUOTES, 'UTF-8') ?>" data-login-url="<?= htmlspecialchars(app_url('login.php?return_to=checkout'), ENT_QUOTES, 'UTF-8') ?>">
                        <?php if ($updateDraftId !== null): ?>
                            <span class="cart-checkout-disabled">Save your cart quantity changes before checking out.</span>
                        <?php elseif ($summary['has_issues']): ?>
                            <span class="cart-checkout-disabled">Checkout unavailable until the cart is updated</span>
                        <?php elseif (isset($_SESSION['user_id'])): ?>
                            <a class="btn cart-checkout-button" href="<?= htmlspecialchars(app_url('checkout.php'), ENT_QUOTES, 'UTF-8') ?>">Proceed to Checkout</a>
                        <?php else: ?>
                            <a class="btn cart-checkout-button" href="<?= htmlspecialchars(app_url('login.php?return_to=checkout'), ENT_QUOTES, 'UTF-8') ?>">Log in to checkout</a>
                        <?php endif; ?>
                        </div>
                    </aside>
                </div>
            <?php endif; ?>
        </div>
    </main>
    <?php include __DIR__ . '/../components/footer.php'; ?>
    <?php include __DIR__ . '/../components/js.php'; ?>
    <script src="<?= htmlspecialchars(app_url('js/cart-request.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/cart-request.js') ?>"></script>
    <script src="<?= htmlspecialchars(app_url('js/cart.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/cart.js') ?>"></script>
</body>
</html>
