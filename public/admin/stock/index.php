<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

$status = $_GET['status'] ?? '';
$status = is_string($status) && isset(ADMIN_STOCK_STATUSES[$status]) ? $status : '';
$search = $_GET['search'] ?? '';
$search = is_string($search) && mb_check_encoding($search, 'UTF-8')
    ? mb_substr(trim($search), 0, 100, 'UTF-8')
    : '';
$filtersActive = $status !== '' || $search !== '';
$schemaState = admin_stock_schema_state($pdo);

try {
    $products = admin_stock_products($pdo, $search, $status);
} catch (Throwable) {
    http_response_code(503);
    $products = null;
}

admin_stock_start('Stock', 'View current product quantities and record manual adjustments.');
?>
<section class="admin-panel admin-management-list stock-overview">
    <?php if (!stock_manual_schema_ready($schemaState)): ?>
        <?php admin_stock_schema_notice($schemaState); ?>
    <?php endif; ?>

    <?php if ($products === null): ?>
        <?php admin_stock_notice('Current product stock could not be loaded. Please try again later.', 'error'); ?>
    <?php else: ?>
        <form method="get" class="admin-filter-form stock-filters" role="search">
            <div>
                <label for="stock-search">Product name or SKU</label>
                <input type="search" id="stock-search" name="search" value="<?= admin_stock_h($search) ?>" maxlength="100">
            </div>
            <div>
                <label for="stock-status">Stock status</label>
                <select id="stock-status" name="status">
                    <?php foreach (ADMIN_STOCK_STATUSES as $value => $label): ?>
                        <option value="<?= admin_stock_h($value) ?>"<?= $status === $value ? ' selected' : '' ?>><?= admin_stock_h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="admin-btn admin-btn-primary" type="submit">Search</button>
            <?php if ($filtersActive): ?>
                <a class="admin-panel-link" href="<?= admin_stock_h(admin_stock_url()) ?>">Clear filters</a>
            <?php endif; ?>
        </form>

        <?php if ($products === []): ?>
            <p class="admin-empty"><?= $filtersActive ? 'No products match these filters.' : 'There are no products to show.' ?></p>
        <?php else: ?>
            <?php admin_stock_table_start('Current product stock'); ?>
                <thead role="rowgroup"><tr role="row">
                    <th role="columnheader" scope="col">Product</th><th role="columnheader" scope="col">SKU</th><th role="columnheader" scope="col">Category</th>
                    <th role="columnheader" scope="col">Current Stock</th><th role="columnheader" scope="col">Status</th>
                    <?php if (stock_manual_schema_ready($schemaState)): ?><th role="columnheader" scope="col">Actions</th><?php endif; ?>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($products as $product): ?>
                    <tr role="row">
                        <th role="rowheader" scope="row" class="admin-record-title"><?= admin_stock_h($product['name']) ?><?php if (!(int) $product['is_active']): ?><small>Inactive product</small><?php endif; ?></th>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">SKU</span><?= admin_stock_h($product['sku']) ?></td>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Category</span><?= admin_stock_h($product['category_name'] ?? '—') ?></td>
                        <td role="cell" class="stock-number"><span class="admin-record-label" aria-hidden="true">Current stock</span><?= admin_stock_h($product['stock_quantity']) ?></td>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Status</span>
                            <?php $inStock = (int) $product['stock_quantity'] > 0; ?>
                            <span class="admin-status <?= $inStock ? 'admin-status-in-stock' : 'admin-status-out-of-stock' ?>"><?= $inStock ? 'In stock' : 'Out of stock' ?></span>
                        </td>
                        <?php if (stock_manual_schema_ready($schemaState)): ?>
                            <td role="cell" class="admin-record-actions"><a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url('adjust.php', ['product_id' => $product['id']])) ?>" aria-label="<?= admin_stock_h('Adjust stock for ' . $product['name']) ?>">Adjust stock</a></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php admin_stock_end(); ?>
