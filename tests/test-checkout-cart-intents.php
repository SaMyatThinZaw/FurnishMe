<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../app/cart.php';
require_once __DIR__ . '/../app/orders.php';

function require_intent_check(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$_SESSION = ['cart' => [5 => 2], 'checkout_token' => str_repeat('a', 64)];
reconcile_committed_checkout(1, $_SESSION['checkout_token']);
require_intent_check(cart_quantities() === [5 => 2], 'A legacy token cannot establish which cart was submitted.');

$first = checkout_token(1);
require_intent_check($first !== str_repeat('a', 64), 'A legacy token must be replaced for a new checkout.');
cart_set_quantity(5, 2);
require_intent_check(checkout_intent_matches(1, $first) && cart_revision() === 0, 'An unchanged cart preserves its checkout intent.');

cart_set_quantity(5, 3);
cart_set_quantity(5, 2);
reconcile_committed_checkout(1, $first);
require_intent_check(cart_quantities() === [5 => 2] && cart_revision() === 2, 'A later cart with the same contents is still a different cart.');

$current = checkout_token(1);
reconcile_committed_checkout(1, $first);
reconcile_committed_checkout(2, $current);
require_intent_check(checkout_intent_matches(1, $current), 'An older token or another customer must leave the current intent intact.');
reconcile_committed_checkout(1, $current);
require_intent_check(cart_quantities() === [] && !isset($_SESSION['checkout_intent']), 'A matching committed checkout clears its cart and intent.');

$addToken = cart_add_token(5);
require_intent_check(cart_add_token_expiry($addToken, 5) !== null, 'A valid Add token works for its product.');
require_intent_check(cart_add_token_expiry($addToken, 6) === null, 'An Add token is bound to its product.');
$expiredNonce = (time() - 1) . '-' . str_repeat('a', 32);
$expiredToken = $expiredNonce . '-' . hash_hmac('sha256', "cart-add:5:$expiredNonce", $_SESSION['cart_add_secret']);
require_intent_check(cart_add_token_expiry($expiredToken, 5) === null, 'A correctly signed Add expires without permitting a new mutation.');
$_SESSION['cart_add_receipts'] = [
    'expired' => ['expiry' => time() - 1, 'quantity' => 1],
    $addToken => ['expiry' => time() + 60, 'quantity' => 1],
];
require_intent_check(array_keys(cart_add_receipts()) === [$addToken], 'Receipt expiry must preserve live Add operations.');
$_SESSION = [];
require_intent_check(cart_add_token_expiry($addToken, 5) === null, 'An Add token is bound to the issuing session.');

echo "Checkout and cart intent checks passed.\n";
