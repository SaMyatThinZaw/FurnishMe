<?php

declare(strict_types=1);

function stock_commerce_fixture_query(string $sql, array $params, int &$lastId): ?array
{
    $fixture = &$_SESSION['fixture'];
    if (str_starts_with($sql, 'SELECT 1 FROM information_schema.TABLES')) {
        return [$fixture['payment'] === 'unavailable' ? [] : [[1]], 0];
    }
    if (str_contains($sql, 'FROM order_payments WHERE order_id')) {
        return [$fixture['payment'] === 'paid' ? [['id' => 1]] : [], 0];
    }
    if (str_contains($sql, 'FROM orders WHERE user_id = :user_id AND checkout_token = :checkout_token')) {
        if (!empty($fixture['fail_reconciliation_once'])) {
            unset($fixture['fail_reconciliation_once']);
            throw new PDOException('Fixture reconciliation lookup unavailable.');
        }
        $orders = array_filter($fixture['orders'], static fn(array $order): bool =>
            $order['user_id'] === $params['user_id'] && $order['checkout_token'] === $params['checkout_token']);
        return [array_values($orders), 0];
    }
    if (str_contains($sql, 'FROM orders WHERE id = :id FOR UPDATE')) {
        $order = $fixture['orders'][$params['id']] ?? null;
        return [$order === null ? [] : [$order], 0];
    }
    if (str_starts_with($sql, 'INSERT INTO orders (')) {
        $lastId = count($fixture['orders']) + 1;
        $fixture['orders'][$lastId] = $params + ['id' => $lastId];
        return [[], 1];
    }
    if (str_starts_with($sql, 'INSERT INTO order_items (')) {
        $fixture['items'][] = $params;
        return [[], 1];
    }
    if (str_contains($sql, 'FROM order_items WHERE order_id = :order_id')) {
        $items = array_values(array_filter($fixture['items'], static fn(array $item): bool => $item['order_id'] === $params['order_id']));
        usort($items, static fn(array $a, array $b): int => $a['product_id'] <=> $b['product_id']);
        return [$items, 0];
    }
    if (str_starts_with($sql, "UPDATE orders SET status = 'cancelled'")) {
        $fixture['orders'][$params['id']]['status'] = 'cancelled';
        return [[], 1];
    }
    if (str_contains($sql, 'WHERE p.id IN (') || str_contains($sql, 'FROM products WHERE id IN (')) {
        $products = array_intersect_key($fixture['products'], array_flip($params));
        ksort($products);
        return [array_values($products), 0];
    }
    if (str_starts_with($sql, 'UPDATE products SET stock_quantity = stock_quantity -')) {
        $product = &$fixture['products'][$params['product_id']];
        if ($product['stock_quantity'] < $params['quantity_min']) {
            return [[], 0];
        }
        $product['stock_quantity'] -= $params['quantity_delta'];
        return [[], 1];
    }
    if (str_starts_with($sql, 'UPDATE products SET stock_quantity = stock_quantity +')) {
        $product = &$fixture['products'][$params['product_id']];
        if ($product['stock_quantity'] > $params['maximum_stock']) {
            return [[], 0];
        }
        $product['stock_quantity'] += $params['quantity'];
        return [[], 1];
    }
    if (str_contains($sql, 'FROM categories')) {
        return [str_starts_with($sql, 'SELECT is_active ')
            ? ($params['id'] === 1 ? [['is_active' => 1]] : [])
            : [['id' => 1, 'name' => 'Living & Dining']], 0];
    }
    if (preg_match('/FROM products WHERE (sku|slug) = :\1/', $sql, $match) === 1) {
        $field = $match[1];
        $rows = array_filter($fixture['products'], static fn(array $r): bool =>
            $r[$field] === $params[$field] && $r['id'] !== ($params['id'] ?? null));
        return [array_values($rows), 0];
    }
    if (str_starts_with($sql, 'UPDATE products SET category_id =')) {
        $product = &$fixture['products'][$params['id']];
        $product = $params + $product;
        $product['stock_quantity'] = (int) $product['stock_quantity'];
        return [[], 1];
    }
    if (str_starts_with($sql, 'INSERT INTO products (')) {
        $lastId = max(array_keys($fixture['products'])) + 1;
        $fixture['products'][$lastId] = array_replace($params, ['id' => $lastId, 'stock_quantity' => (int) $params['stock_quantity']]);
        return [[], 1];
    }
    return null;
}

function stock_commerce_movement(array $fixture, string $origin, int $productId, int $actorId, int $before, int $after): array
{
    $matching = array_filter($fixture['movements'], static fn(array $row): bool =>
        $row['origin'] === $origin && $row['product_id'] === $productId && $row['quantity_before'] === $before && $row['quantity_after'] === $after);
    stock_ui_require(count($matching) === 1, "$origin must record exactly one matching movement for product $productId.");
    $movement = reset($matching);
    stock_ui_require($movement['actor_user_id'] === $actorId && $movement['actor_username'] === $fixture['accounts'][$actorId]['username'] &&
        $movement['delta'] === $after - $before && stock_operation_id_is_valid($movement['operation_id']),
        "$origin stored an incorrect actor, delta or operation ID.");
    return $movement;
}

function stock_commerce_checkout(StockUiHttp $http, array $params): array
{
    $http->fixture('?role=customer&' . http_build_query($params));
    [$page] = $http->check('/checkout.php', 200, ['Place Order']);
    return stock_ui_fields($page) + [
        'recipient_name' => 'Recipient', 'phone_number' => '123456', 'delivery_address' => 'Fixture address',
        'delivery_notes' => '', 'actor_user_id' => '7', 'actor_username' => 'Forged Admin',
    ];
}

function stock_commerce_http_tests(StockUiHttp $http): void
{
    $checkout = '/checkout.php';
    $adminAction = '/admin/orders/action.php';
    $history = '/admin/stock/history.php';

    $form = stock_commerce_checkout($http, ['schema' => 'missing', 'cart' => 'one']);
    $http->check($checkout, 302, [], [], $form);
    $fixture = $http->fixture();
    stock_ui_require(count($fixture['orders']) === 1 && $fixture['products'][1]['stock_quantity'] === 8 && $fixture['movements'] === [],
        'Disabled tracking must preserve checkout on an installation without a movement table.');

    $form = stock_commerce_checkout($http, ['track' => 1, 'cart' => 'one']);
    [, $headers] = $http->check($checkout, 302, [], [], $form);
    stock_ui_require(str_contains($headers['location'], 'placed=1'), 'Checkout should return the accepted order.');
    $fixture = $http->fixture();
    $move = stock_commerce_movement($fixture, 'checkout', 1, 8, 10, 8);
    stock_ui_require(count($fixture['movements']) === 1 && $move['reference'] === $fixture['orders'][1]['order_reference'] &&
        $move['operation_id'] === stock_automatic_operation_id('checkout', 1, 1) && $fixture['orders'][1]['order_total'] === '20.50' &&
        $fixture['items'][0]['unit_price'] === '10.25', 'Checkout order reference, identity or prices changed.');
    [, $headers] = $http->check($checkout, 302, [], [], $form);
    stock_ui_require(str_contains($headers['location'], 'replayed=1') && $http->fixture() === $fixture,
        'Repeated checkout must return the same order and leave stock and history untouched.');

    foreach (['missing' => 'ok', 'legacy' => 'ok', 'hidden_table' => 'ok', 'ready' => 'fail_second_insert'] as $schema => $mode) {
        $form = stock_commerce_checkout($http, ['track' => 1, 'schema' => $schema, 'cart' => 'two', 'commit' => $mode]);
        $before = $http->fixture();
        $http->check($checkout, 200, ['Your cart has been kept', 'Fixture address'], [], $form);
        stock_ui_require($http->fixture() === $before, 'Failed tracked checkout must roll back the order, items, stock and any earlier movement.');
    }
    $form = stock_commerce_checkout($http, ['track' => 1, 'cart' => 'one', 'commit' => 'insert_denied']);
    $before = $http->fixture();
    $http->check($checkout, 200, ['Your cart has been kept'], ['Fixture INSERT privilege denied'], $form);
    stock_ui_require($http->fixture() === $before, 'A missing movement INSERT grant must roll back checkout.');

    $form = stock_commerce_checkout($http, ['track' => 1, 'cart' => 'two']);
    $http->check($checkout, 302, [], [], $form);
    $fixture = $http->fixture();
    stock_commerce_movement($fixture, 'checkout', 1, 8, 10, 8);
    stock_commerce_movement($fixture, 'checkout', 2, 8, 6, 3);
    stock_ui_require(count($fixture['items']) === 2 && count($fixture['movements']) === 2, 'Expected one checkout movement per cart product.');

    $http->fixture('?actor=admin&split_items=1');
    $cancel = ['csrf_token' => $form['csrf_token'], 'order_id' => '1', 'target_status' => 'cancelled', 'actor_user_id' => '8'];
    foreach (['paid' => 'order_paid', 'unavailable' => 'payment_tracking_unavailable', 'unpaid' => 'failed'] as $state => $expected) {
        $before = $http->fixture('?payment=' . $state . '&commit=fail_second_insert');
        [, $headers] = $http->check($adminAction, 302, [], [], $cancel);
        stock_ui_require(str_contains($headers['location'], 'result=' . $expected) && $http->fixture() === $before,
            'Cancellation payment guard or rollback failed for ' . $state);
    }
    $http->fixture('?commit=ok');
    [, $headers] = $http->check($adminAction, 302, [], [], $cancel);
    $fixture = $http->fixture();
    $move = stock_commerce_movement($fixture, 'cancellation', 1, 7, 8, 10);
    stock_commerce_movement($fixture, 'cancellation', 2, 7, 3, 6);
    stock_ui_require(str_contains($headers['location'], 'result=cancelled') && $fixture['orders'][1]['status'] === 'cancelled' &&
        count($fixture['movements']) === 4 && $move['reference'] === $fixture['orders'][1]['order_reference'] &&
        $move['operation_id'] === stock_automatic_operation_id('cancellation', 1, 1), 'Cancellation must restore repeated item rows once per product.');
    [, $headers] = $http->check($adminAction, 302, [], [], $cancel);
    stock_ui_require(str_contains($headers['location'], 'result=already_cancelled') && $http->fixture() === $fixture,
        'Repeated cancellation must leave history and stock untouched.');
    $http->check($history, 200, ['>Order Checkout</td>', '>Order Cancellation</td>', '>Stock In</td>', '>Stock Out</td>',
        'Customer<small>User #8', 'Admin &lt;Owner&gt;<small>User #7'], ['Automatic tracking is off', 'Forged Admin']);

    $form = stock_commerce_checkout($http, ['schema' => 'legacy', 'cart' => 'one']);
    $http->check($checkout, 302, [], [], $form);
    $http->fixture('?actor=admin&track=1');
    $cancel['csrf_token'] = $form['csrf_token'];
    $before = $http->fixture();
    [, $headers] = $http->check($adminAction, 302, [], [], $cancel);
    stock_ui_require(str_contains($headers['location'], 'result=failed') && $http->fixture() === $before,
        'Enabled cancellation must refuse a legacy movement schema.');
    $http->fixture('?track=0');
    [, $headers] = $http->check($adminAction, 302, [], [], $cancel);
    $fixture = $http->fixture();
    stock_ui_require(str_contains($headers['location'], 'result=cancelled') && $fixture['products'][1]['stock_quantity'] === 10 &&
        $fixture['movements'] === [], 'Disabled cancellation must preserve legacy restocking.');

    stock_commerce_product_tests($http);
}

function stock_commerce_product_tests(StockUiHttp $http): void
{
    $edit = '/admin/products/edit.php?id=1';
    $create = '/admin/products/create.php';
    $http->fixture('?role=admin&track=1');
    $fields = ['category_id' => '1', 'sku' => 'FM%1', 'name' => 'Sofa <Oak>', 'slug' => 'sofa-oak', 'description' => 'Updated',
        'price' => '10.25', 'is_active' => '1', 'is_featured' => '0', 'actor_user_id' => '8'];
    [$page] = $http->check($edit, 200);
    $increase = stock_ui_fields($page) + $fields + ['stock_quantity' => '15'];
    $http->check($edit, 302, [], [], $increase);
    stock_commerce_movement($http->fixture(), 'admin_stock_edit', 1, 7, 10, 15);
    $http->check($edit, 200, ['Stock changed after this form was opened'], [], $increase);

    [$page] = $http->check($edit, 200);
    $reduce = stock_ui_fields($page) + $fields + ['stock_quantity' => '10'];
    $http->check($edit, 302, [], [], $reduce);
    $before = $http->fixture();
    stock_commerce_movement($before, 'admin_stock_edit', 1, 7, 15, 10);
    $http->check($edit, 200, ['could not be safely updated'], [], $increase);
    stock_ui_require($http->fixture() === $before, 'Replaying a form after stock returned to its old quantity must not apply twice.');

    [$page] = $http->check($edit, 200);
    $unchanged = stock_ui_fields($page) + $fields + ['stock_quantity' => '10'];
    $http->check($edit, 302, [], [], $unchanged);
    $http->fixture('?quantity=12');
    $http->check($edit, 302, [], [], array_replace($unchanged, ['description' => 'Description only']));
    $fixture = $http->fixture();
    stock_ui_require(count($fixture['movements']) === 2 && $fixture['products'][1]['stock_quantity'] === 12 &&
        $fixture['products'][1]['description'] === 'Description only', 'Unchanged stock must not overwrite concurrent inventory changes or post movement.');
    [$page] = $http->check($edit, 200);
    $failedEdit = stock_ui_fields($page) + array_replace($fields, ['description' => 'Must roll back']) + ['stock_quantity' => '13'];
    $before = $http->fixture('?commit=insert_failure');
    $http->check($edit, 200, ['could not be safely updated'], [], $failedEdit);
    stock_ui_require($http->fixture() === $before, 'A failed edit movement must roll back stock and the whole product update.');

    $http->fixture('?commit=ok');
    [$page] = $http->check($create, 200);
    $positive = stock_ui_fields($page) + array_replace($fields, ['sku' => 'FM-3', 'slug' => 'fixture-3']) + ['stock_quantity' => '7'];
    $http->check($create, 302, [], [], $positive);
    $fixture = $http->fixture();
    stock_commerce_movement($fixture, 'product_create', 3, 7, 0, 7);
    $http->check($create, 200, ['Product SKU already exists'], [], $positive);
    $http->check($create, 200, ['could not be saved'], [], array_replace($positive, ['sku' => 'FM-replay', 'slug' => 'fixture-replay']));
    stock_ui_require($http->fixture() === $fixture, 'A replayed create form must never commit a second stock-bearing product.');
    [$page] = $http->check($create, 200);
    $zero = stock_ui_fields($page) + array_replace($fields, ['sku' => 'FM-4', 'slug' => 'fixture-4']) + ['stock_quantity' => '0'];
    $http->check($create, 302, [], [], $zero);
    $fixture = $http->fixture();
    stock_ui_require(count($fixture['movements']) === 3 && $fixture['products'][4]['stock_quantity'] === 0,
        'Zero-stock creation should save the product without a movement.');
    [$page] = $http->check($create, 200);
    $failedCreate = stock_ui_fields($page) + array_replace($fields, ['sku' => 'FM-5', 'slug' => 'fixture-5']) + ['stock_quantity' => '5'];
    $before = $http->fixture('?commit=insert_failure');
    $http->check($create, 200, ['could not be saved'], [], $failedCreate);
    stock_ui_require($http->fixture() === $before, 'Failed initial movement must roll back product creation.');
    $http->check('/admin/stock/history.php', 200, ['>Admin Stock Edit</td>', '>Product Creation</td>']);
    stock_commerce_uncertain_commit_tests($http);
}

// commit=ambiguous persists the transaction, then loses the acknowledgement once.
function stock_commerce_uncertain_commit_tests(StockUiHttp $http): void
{
    $checkout = '/checkout.php';
    foreach (['ambiguous', 'ambiguous_lookup_failure'] as $mode) {
        $form = stock_commerce_checkout($http, ['track' => 1, 'cart' => 'one']);
        $beforeSession = $http->fixture('?session_state=1');
        $http->fixture('?commit=' . $mode);
        if ($mode === 'ambiguous') {
            [, $headers] = $http->check($checkout, 302, [], [], $form);
            stock_ui_require($headers['location'] === '/order.php?id=1&replayed=1', 'Available reconciliation must redirect to the original order.');
            $session = $http->fixture('?session_state=1');
            stock_ui_require($session['cart'] === [] && $session['intent'] === null, 'Reconciliation must clear the matching cart and intent.');
        } else {
            $http->check($checkout, 200, ['We could not confirm your order. Your cart has been kept.'], ['Order placed successfully'], $form);
            $session = $http->fixture('?session_state=1');
            stock_ui_require($session['cart'] === $beforeSession['cart'] && $session['intent']['token'] === $beforeSession['intent']['token']
                && $session['intent']['user_id'] === 8 && $session['intent']['submitted'] === true,
                'An unavailable reconciliation must retain the submitted cart and intent.');
        }
        $fixture = $http->fixture();
        stock_commerce_movement($fixture, 'checkout', 1, 8, 10, 8);
        stock_ui_require(count($fixture['orders']) === 1 && count($fixture['movements']) === 1 && $fixture['products'][1]['stock_quantity'] === 8,
            'A lost acknowledgement must leave exactly one order and stock deduction.');
        [, $headers] = $http->check($checkout, 302, [], [], $form);
        stock_ui_require($headers['location'] === '/order.php?id=1&replayed=1' && $http->fixture() === $fixture,
            'Replay must return the original order without another movement.');
        $session = $http->fixture('?session_state=1');
        stock_ui_require($session['cart'] === [] && $session['intent'] === null, 'Successful replay must clear the matching cart and intent.');
    }

    $cancel = ['csrf_token' => $form['csrf_token'], 'order_id' => '1', 'target_status' => 'cancelled'];
    $http->fixture('?actor=admin&commit=ambiguous');
    [, $headers] = $http->check('/admin/orders/action.php', 302, [], [], $cancel);
    $fixture = $http->fixture();
    stock_commerce_movement($fixture, 'cancellation', 1, 7, 8, 10);
    stock_ui_require(str_contains($headers['location'], 'result=unconfirmed') && count($fixture['movements']) === 2 &&
        $fixture['orders'][1]['status'] === 'cancelled', 'An unconfirmed cancellation commit must report uncertainty and preserve its effect.');
    [, $headers] = $http->check('/admin/orders/action.php', 302, [], [], $cancel);
    stock_ui_require(str_contains($headers['location'], 'result=already_cancelled') && $http->fixture() === $fixture,
        'Retrying an unconfirmed cancellation must not restore stock twice.');

    $edit = '/admin/products/edit.php?id=1';
    $create = '/admin/products/create.php';
    $fields = ['category_id' => '1', 'sku' => 'FM%1', 'name' => 'Sofa <Oak>', 'slug' => 'sofa-oak', 'description' => 'Updated',
        'price' => '10.25', 'is_active' => '1', 'is_featured' => '0'];
    $http->fixture('?role=admin&track=1');
    [$page] = $http->check($edit, 200);
    $increase = stock_ui_fields($page) + $fields + ['stock_quantity' => '15'];
    $http->fixture('?commit=ambiguous');
    $http->check($edit, 200, ['did not confirm whether this update was saved'], [], $increase);
    $fixture = $http->fixture();
    stock_commerce_movement($fixture, 'admin_stock_edit', 1, 7, 10, 15);
    $http->check($edit, 200, ['Stock changed after this form was opened'], [], $increase);
    stock_ui_require($http->fixture() === $fixture, 'Retrying an unconfirmed stock edit must not apply it twice.');

    [$page] = $http->check($create, 200);
    $positive = stock_ui_fields($page) + array_replace($fields, ['sku' => 'FM-3', 'slug' => 'fixture-3']) + ['stock_quantity' => '7'];
    $http->fixture('?commit=ambiguous');
    $http->check($create, 200, ['did not confirm whether the product was saved'], [], $positive);
    $fixture = $http->fixture();
    stock_commerce_movement($fixture, 'product_create', 3, 7, 0, 7);
    $http->check($create, 200, ['Product SKU already exists'], [], $positive);
    stock_ui_require($http->fixture() === $fixture && count($fixture['movements']) === 2,
        'Retrying an unconfirmed product creation must not create a second product or movement.');
}
