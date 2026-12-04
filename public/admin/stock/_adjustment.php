<?php

declare(strict_types=1);

function admin_stock_show_form(PDO $pdo, ?string $productId, array $input = [], array $errors = [], ?string $message = null): void
{
    $state = admin_stock_schema_state($pdo);
    $product = null;
    if ($productId !== null) {
        try {
            $product = admin_stock_product($pdo, $productId);
        } catch (Throwable) {
            admin_stock_error(503, 'The product could not be loaded. Please try again later.');
            return;
        }
        if ($product === null && $message === null) {
            http_response_code(404);
            $message = 'This product could not be found. Select a product from the stock overview.';
        }
    }
    admin_stock_start('Adjust Stock');
    ?>
    <section class="admin-panel admin-product-card">
        <?php if ($message !== null): ?><?php admin_stock_notice($message, 'error'); ?><?php endif; ?>
        <?php if (!stock_manual_schema_ready($state)): ?>
            <?php admin_stock_schema_notice($state); ?>
        <?php elseif ($product === null): ?>
            <p class="admin-empty">Choose a product to adjust from the stock overview.</p>
        <?php else: ?>
            <?php if ($errors !== []): ?><?php admin_stock_notice('Check the highlighted fields and review the adjustment again.', 'error'); ?><?php endif; ?>
            <form method="post" action="<?= admin_stock_h(admin_stock_url('action.php')) ?>" class="admin-product-form">
                <?= csrf_field() ?>
                <input type="hidden" name="product_id" value="<?= admin_stock_h($productId) ?>">
                <input type="hidden" name="operation_id" value="<?= admin_stock_h($input['operation_id'] ?? stock_generate_operation_id()) ?>">
                <div class="admin-product-field">
                    <label for="adjustment-product">Product</label>
                    <input id="adjustment-product" value="<?= admin_stock_h($product['name'] . ' · ' . $product['sku']) ?>" readonly>
                </div>
                <div class="admin-product-field">
                    <label for="current-stock">Current stock</label>
                    <input id="current-stock" value="<?= admin_stock_h($product['stock_quantity']) ?>" readonly>
                </div>
                <div class="admin-product-field">
                    <label for="stock-operation">Adjustment type</label>
                    <select id="stock-operation" name="operation" required<?= admin_stock_field_error_attributes('operation', $errors) ?>>
                        <option value="">Choose type</option>
                        <?php foreach (ADMIN_STOCK_OPERATIONS as $value => $label): ?>
                            <option value="<?= admin_stock_h($value) ?>"<?= ($input['operation'] ?? '') === $value ? ' selected' : '' ?>><?= admin_stock_h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php admin_stock_field_error('operation', $errors, 'Select Add stock or Reduce stock.'); ?>
                </div>
                <div class="admin-product-field">
                    <label for="stock-quantity">Quantity</label>
                    <input id="stock-quantity" name="quantity" type="text" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10" required value="<?= admin_stock_h(admin_stock_input_value($input, 'quantity')) ?>"<?= admin_stock_field_error_attributes('quantity', $errors) ?>>
                    <?php admin_stock_field_error('quantity', $errors, 'Enter a positive whole number up to 4,294,967,295.'); ?>
                </div>
                <div class="admin-product-field admin-product-field-wide">
                    <label for="stock-reason">Reason</label>
                    <input id="stock-reason" name="reason" maxlength="4096" required value="<?= admin_stock_h(admin_stock_input_value($input, 'reason')) ?>"<?= admin_stock_field_error_attributes('reason', $errors) ?>>
                    <?php admin_stock_field_error('reason', $errors, $errors['reason'] ?? ''); ?>
                </div>
                <div class="admin-product-field admin-product-field-wide">
                    <label for="stock-reference">Reference (optional)</label>
                    <input id="stock-reference" name="reference" maxlength="4096" value="<?= admin_stock_h(admin_stock_input_value($input, 'reference')) ?>"<?= admin_stock_field_error_attributes('reference', $errors) ?>>
                    <?php admin_stock_field_error('reference', $errors, $errors['reference'] ?? ''); ?>
                </div>
                <div class="admin-product-actions admin-product-field-wide">
                    <button class="admin-btn admin-btn-primary" type="submit" name="step" value="review">Review adjustment</button>
                    <a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url()) ?>">Cancel</a>
                </div>
            </form>
        <?php endif; ?>
        <?php if ($product === null || !stock_manual_schema_ready($state)): ?>
            <a class="admin-panel-link" href="<?= admin_stock_h(admin_stock_url()) ?>">Choose a product</a>
        <?php endif; ?>
    </section>
    <?php
    admin_stock_end();
}

function admin_stock_input_value(array $input, string $field): string
{
    $value = $input[$field] ?? null;

    return is_string($value) ? substr($value, 0, 4096) : '';
}

function admin_stock_field_error_attributes(string $field, array $errors): string
{
    return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="stock-error-' . $field . '"' : '';
}

function admin_stock_field_error(string $field, array $errors, string $message): void
{
    if (isset($errors[$field])) {
        echo '<p class="stock-field-error" id="stock-error-' . admin_stock_h($field) . '">' . admin_stock_h($message) . '</p>';
    }
}

function admin_stock_review_fields(array $input, string $token): void
{
    echo csrf_field();
    foreach ($input as $field => $value) {
        ?><input type="hidden" name="<?= admin_stock_h($field) ?>" value="<?= admin_stock_h($value) ?>"><?php
    }
    ?><input type="hidden" name="review_token" value="<?= admin_stock_h($token) ?>"><?php
}

function admin_stock_show_review(array $product, array $values, string $token): void
{
    $quantity = (int) $values['quantity'];
    $delta = $values['operation'] === 'add' ? $quantity : -$quantity;
    $before = (int) $product['stock_quantity'];
    $preview = $before + $delta;
    $withinRange = $preview >= 0 && $preview <= 4294967295;
    $summary = [
        'Product' => $product['name'] . ' · ' . $product['sku'],
        'Current stock' => $before,
        'Adjustment' => ADMIN_STOCK_OPERATIONS[$values['operation']] . ' (' . ($delta > 0 ? '+' : '') . $delta . ')',
        'Expected resulting stock' => $preview,
        'Reason' => $values['reason'],
        'Reference' => $values['reference'] ?? '—',
    ];

    admin_stock_start('Review Stock Adjustment', 'Stock may change before you confirm. History shows the quantities used when the adjustment is recorded.');
    ?>
    <section class="admin-panel admin-product-card">
        <dl class="stock-review">
            <?php foreach ($summary as $label => $value): ?>
                <div><dt><?= admin_stock_h($label) ?></dt><dd><?= admin_stock_h($value) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <?php if (!$withinRange): ?>
            <?php admin_stock_notice($preview < 0
                ? 'There is not enough stock for this reduction.'
                : 'This addition would exceed the maximum stock quantity.', 'error'); ?>
        <?php endif; ?>
        <form method="post" action="<?= admin_stock_h(admin_stock_url('action.php')) ?>" class="admin-toolbar">
            <?php admin_stock_review_fields($values, $token); ?>
            <?php if ($withinRange): ?>
                <button class="admin-btn admin-btn-primary" type="submit" name="step" value="apply">Record adjustment</button>
            <?php endif; ?>
            <button class="admin-btn admin-btn-outline" type="submit" name="step" value="edit">Edit adjustment</button>
        </form>
    </section>
    <?php
    admin_stock_end();
}

function admin_stock_show_lookup(array $input, string $token): void
{
    http_response_code(503);
    admin_stock_start('Check Stock Adjustment');
    ?>
    <section class="admin-panel admin-product-card">
        <?php admin_stock_notice('The database has not confirmed this adjustment. Check this same operation again or review manual history before submitting another adjustment.'); ?>
        <form method="post" action="<?= admin_stock_h(admin_stock_url('action.php')) ?>">
            <?php admin_stock_review_fields($input, $token); ?>
            <button class="admin-btn admin-btn-primary" type="submit" name="step" value="lookup">Check this adjustment</button>
        </form>
    </section>
    <?php
    admin_stock_end();
}
