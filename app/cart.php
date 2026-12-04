<?php

/**
 * Session-cart and exact-money helpers.  The cart intentionally contains only
 * product IDs and quantities; catalogue details are always reloaded from the
 * database before they are displayed or used for checkout.
 */

const CART_MAX_LINES = 50;
const CART_MAX_QUANTITY = 99;
const CART_ADD_RECEIPT_TTL = 3600;
const CART_ADD_RECEIPT_LIMIT = 256;
const ORDER_TOTAL_MAX_CENTS = 999999999999; // DECIMAL(12,2)

function cart_quantities(): array
{
    $stored = $_SESSION['cart'] ?? [];
    if (!is_array($stored)) {
        $stored = [];
    }

    $cart = [];
    foreach ($stored as $productId => $quantity) {
        $id = filter_var($productId, FILTER_VALIDATE_INT);
        $qty = filter_var($quantity, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1 || $qty === false || $qty < 1) {
            continue;
        }

        $cart[(int) $id] = min((int) $qty, CART_MAX_QUANTITY);
        if (count($cart) >= CART_MAX_LINES) {
            break;
        }
    }

    ksort($cart, SORT_NUMERIC);
    $_SESSION['cart'] = $cart;

    return $cart;
}

function cart_total_units(): int
{
    return array_sum(cart_quantities());
}

function cart_revision(): int
{
    return $_SESSION['cart_revision'] ?? 0;
}

/** Advance the revision on a real change so other tabs reconcile and older checkout intents expire. */
function cart_store_change(array $cart): void
{
    if ($cart !== cart_quantities()) {
        $_SESSION['cart'] = $cart;
        $_SESSION['cart_revision'] = cart_revision() + 1;
        unset($_SESSION['checkout_intent']);
    }
}

function cart_add_quantity(int $productId, int $quantity): bool
{
    if ($productId < 1 || $quantity < 1) {
        return false;
    }

    $cart = cart_quantities();
    if (!isset($cart[$productId]) && count($cart) >= CART_MAX_LINES) {
        return false;
    }

    $cart[$productId] = min(CART_MAX_QUANTITY, ($cart[$productId] ?? 0) + $quantity);
    ksort($cart, SORT_NUMERIC);
    cart_store_change($cart);

    return true;
}

/**
 * Returns false, leaving the cart unchanged, when the product has no cart line.
 */
function cart_set_quantity(int $productId, int $quantity): bool
{
    $cart = cart_quantities();
    if (!isset($cart[$productId])) {
        return false;
    }

    if ($quantity < 1) {
        unset($cart[$productId]);
    } else {
        $cart[$productId] = min($quantity, CART_MAX_QUANTITY);
    }
    cart_store_change($cart);

    return true;
}

function cart_remove_product(int $productId): void
{
    $cart = cart_quantities();
    unset($cart[$productId]);
    cart_store_change($cart);
}

function cart_clear(): void
{
    cart_store_change([]);
}

/** Sign the product and expiry so a retry can reuse the same Add receipt within the session. */
function cart_add_token(int $productId): string
{
    $nonce = (time() + CART_ADD_RECEIPT_TTL) . '-' . bin2hex(random_bytes(16));
    $secret = $_SESSION['cart_add_secret'] ??= bin2hex(random_bytes(32));
    return $nonce . '-' . hash_hmac('sha256', "cart-add:$productId:$nonce", $secret);
}

function cart_add_token_expiry(string $token, int $productId): ?int
{
    $secret = $_SESSION['cart_add_secret'] ?? null;
    if ($secret === null || !preg_match('/\A([0-9]{1,12})-[a-f0-9]{32}-[a-f0-9]{64}\z/', $token, $parts)) {
        return null;
    }
    $nonce = substr($token, 0, -65);
    $signature = hash_hmac('sha256', "cart-add:$productId:$nonce", $secret);
    $expiry = (int) $parts[1];
    return $expiry > time() && hash_equals($signature, substr($token, -64)) ? $expiry : null;
}

function cart_add_receipts(): array
{
    $now = time();
    $receipts = array_filter($_SESSION['cart_add_receipts'] ?? [], static fn (array $receipt): bool => $receipt['expiry'] > $now);
    $_SESSION['cart_add_receipts'] = $receipts;

    return $receipts;
}

function cart_flash(string $type, string $message): void
{
    $_SESSION['cart_flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function cart_take_flash(): ?array
{
    $flash = $_SESSION['cart_flash'] ?? null;
    unset($_SESSION['cart_flash']);

    return is_array($flash) ? $flash : null;
}

function cart_image_path($imagePath): ?string
{
    return resolve_product_image_path($imagePath);
}

/**
 * Converts a positive DECIMAL string to cents without float arithmetic.
 */
function money_to_cents(string $decimal): int
{
    $decimal = trim($decimal);
    if (preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/', $decimal, $matches) !== 1) {
        throw new InvalidArgumentException('Invalid monetary value.');
    }

    $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
    $whole = (int) $matches[1];
    if ($whole > intdiv(PHP_INT_MAX - 99, 100)) {
        throw new InvalidArgumentException('Monetary value is too large.');
    }

    return ($whole * 100) + (int) $fraction;
}

function cents_to_decimal(int $cents): string
{
    if ($cents < 0 || $cents > ORDER_TOTAL_MAX_CENTS) {
        throw new InvalidArgumentException('Monetary value is outside the supported range.');
    }

    return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

function format_usd_cents(int $cents): string
{
    return '$' . number_format(intdiv($cents, 100), 0, '.', ',') . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

function checked_line_total(int $unitCents, int $quantity): int
{
    if ($unitCents < 0 || $quantity < 1 || $unitCents > intdiv(ORDER_TOTAL_MAX_CENTS, $quantity)) {
        throw new InvalidArgumentException('Order total is outside the supported range.');
    }

    return $unitCents * $quantity;
}

function checked_total_add(int $totalCents, int $lineCents): int
{
    if ($totalCents < 0 || $lineCents < 0 || $totalCents > ORDER_TOTAL_MAX_CENTS - $lineCents) {
        throw new InvalidArgumentException('Order total is outside the supported range.');
    }

    return $totalCents + $lineCents;
}

/**
 * Resolves the cart against current catalogue data. Missing or inactive items
 * deliberately remain in the result so the customer can remove them.
 * total_cents is null, with total_issue explaining why, unless every line is priced within the order maximum.
 */
function cart_summary(PDO $pdo): array
{
    $quantities = cart_quantities();
    if ($quantities === []) {
        return [
            'lines' => [],
            'total_cents' => 0,
            'total_issue' => null,
            'unit_count' => 0,
            'has_issues' => false,
        ];
    }

    $placeholders = [];
    $parameters = [];
    $index = 0;
    foreach (array_keys($quantities) as $id) {
        $name = 'id_' . $index++;
        $placeholders[] = ':' . $name;
        $parameters[$name] = $id;
    }

    $statement = $pdo->prepare(
        'SELECT p.id, p.sku, p.name, p.slug, p.price, p.stock_quantity, p.image_path, p.is_active,
                c.name AS category_name, c.is_active AS category_active
         FROM products AS p
         LEFT JOIN categories AS c ON c.id = p.category_id
         WHERE p.id IN (' . implode(', ', $placeholders) . ')'
    );
    $statement->execute($parameters);

    $products = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $products[(int) $product['id']] = $product;
    }

    $lines = [];
    $pricedTotalCents = 0;
    $allLinesPriced = true;
    $hasIssues = false;
    foreach ($quantities as $id => $quantity) {
        $product = $products[$id] ?? null;
        $line = [
            'product_id' => $id,
            'quantity' => $quantity,
            'product' => $product,
            'unit_cents' => null,
            'line_cents' => null,
            'available' => false,
            'issue' => null,
        ];

        if ($product === null) {
            $line['issue'] = 'This product is no longer available.';
            $hasIssues = true;
        } else {
            try {
                $line['unit_cents'] = money_to_cents((string) $product['price']);
                $line['line_cents'] = checked_line_total($line['unit_cents'], $quantity);
            } catch (InvalidArgumentException $exception) {
                $line['issue'] = 'This product cannot be priced at the moment.';
                $hasIssues = true;
            }

            if ($line['line_cents'] !== null && $pricedTotalCents !== null) {
                try {
                    $pricedTotalCents = checked_total_add($pricedTotalCents, $line['line_cents']);
                } catch (InvalidArgumentException $exception) {
                    $pricedTotalCents = null;
                    $hasIssues = true;
                }
            }

            if ($line['issue'] === null && (int) $product['is_active'] !== 1) {
                $line['issue'] = 'This product is no longer active.';
            } elseif ($line['issue'] === null && (int) ($product['category_active'] ?? 0) !== 1) {
                $line['issue'] = 'This product category is no longer available.';
            } elseif ($line['issue'] === null && (int) $product['stock_quantity'] < $quantity) {
                $line['issue'] = 'Only ' . max(0, (int) $product['stock_quantity']) . ' currently available.';
            }

            if ($line['issue'] === null) {
                $line['available'] = true;
            } else {
                $hasIssues = true;
            }
        }

        if ($line['line_cents'] === null) {
            $allLinesPriced = false;
        }
        $lines[] = $line;
    }

    $totalIssue = null;
    if ($pricedTotalCents === null) {
        $totalIssue = 'The cart total exceeds the maximum supported order total of '
            . format_usd_cents(ORDER_TOTAL_MAX_CENTS) . '. Reduce quantities or remove items to continue.';
    } elseif (!$allLinesPriced) {
        $totalIssue = 'The cart total cannot be calculated while some items are unavailable or cannot be priced.';
    }

    return [
        'lines' => $lines,
        'total_cents' => $totalIssue === null ? $pricedTotalCents : null,
        'total_issue' => $totalIssue,
        'unit_count' => array_sum($quantities),
        'has_issues' => $hasIssues,
    ];
}

function cart_active_product(PDO $pdo, int $productId): ?array
{
    $statement = $pdo->prepare(
        'SELECT p.id, p.stock_quantity
         FROM products AS p
         INNER JOIN categories AS c ON c.id = p.category_id
         WHERE p.id = :id AND p.is_active = 1 AND c.is_active = 1
         LIMIT 1'
    );
    $statement->execute(['id' => $productId]);
    $product = $statement->fetch(PDO::FETCH_ASSOC);

    return $product === false ? null : $product;
}
