<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

$schemaState = admin_stock_schema_state($pdo);
$filters = [];
$hasInvalidFilters = false;
foreach (['movement_id', 'product_id', 'from', 'to'] as $field) {
    $value = $_GET[$field] ?? '';
    if ($value !== '') {
        $parsed = in_array($field, ['from', 'to'], true) ? admin_stock_date($value) : stock_id_value($value);
        if ($parsed === null) {
            $hasInvalidFilters = true;
        } else {
            $filters[$field] = $parsed;
        }
    }
}
if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
    $hasInvalidFilters = true;
}
$requestedPage = (int) (stock_id_value($_GET['page'] ?? null) ?? 1);
$movementId = $filters['movement_id'] ?? null;
$result = null;
$products = [];

if (stock_manual_schema_ready($schemaState) && !$hasInvalidFilters) {
    try {
        $result = admin_stock_history($pdo, $filters, $requestedPage, $schemaState === 'legacy');
        if ($movementId === null) {
            $products = $pdo->query('SELECT id, name, sku FROM products ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable) {
        http_response_code(503);
        $result = null;
    }
}

admin_stock_start('Stock Movement History', 'Movement records begin when tracking is activated for each workflow.');
?>
<section class="admin-panel admin-management-list stock-history">
    <?php if (!stock_automatic_tracking_enabled($config)): ?>
        <?php admin_stock_notice('Automatic tracking is off. Only manual adjustments are recorded while it is off.'); ?>
    <?php elseif ($schemaState === 'legacy'): ?>
        <?php admin_stock_notice('The legacy stock schema contains manual adjustments only. Automatic tracking requires the provenance upgrade.'); ?>
    <?php endif; ?>
    <?php if (!stock_manual_schema_ready($schemaState)): ?>
        <?php admin_stock_schema_notice($schemaState); ?>
    <?php elseif ($hasInvalidFilters): ?>
        <?php admin_stock_notice('Choose a valid product and date range.', 'error'); ?>
        <a class="admin-panel-link" href="<?= admin_stock_h(admin_stock_url('history.php')) ?>">Reset history filters</a>
    <?php elseif ($result === null): ?>
        <?php admin_stock_notice('Stock movement history could not be loaded. Please try again later.', 'error'); ?>
    <?php else: ?>
        <?php if ($movementId !== null): ?>
            <div class="admin-toolbar stock-history-links">
                <a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url('history.php')) ?>">View full history</a>
            </div>
            <?php if ($result['rows'] !== []): ?>
                <?php admin_stock_notice('Before and After show the quantities at the time of the movement.', 'success'); ?>
            <?php endif; ?>
        <?php else: ?>
            <form method="get" class="admin-filter-form stock-filters">
                <div>
                    <label for="history-product">Product</label>
                    <select id="history-product" name="product_id">
                        <option value="">All products</option>
                        <?php foreach ($products as $product): ?>
                            <option value="<?= admin_stock_h($product['id']) ?>"<?= ($filters['product_id'] ?? '') === (string) $product['id'] ? ' selected' : '' ?>><?= admin_stock_h($product['name'] . ' · ' . $product['sku']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="history-from">From date</label>
                    <input type="date" id="history-from" name="from" value="<?= admin_stock_h($filters['from'] ?? '') ?>">
                </div>
                <div>
                    <label for="history-to">To date</label>
                    <input type="date" id="history-to" name="to" value="<?= admin_stock_h($filters['to'] ?? '') ?>">
                </div>
                <button class="admin-btn admin-btn-primary" type="submit">Filter history</button>
                <?php if ($filters !== []): ?>
                    <a class="admin-panel-link" href="<?= admin_stock_h(admin_stock_url('history.php')) ?>">Clear filters</a>
                <?php endif; ?>
            </form>
        <?php endif; ?>

        <?php if ($result['rows'] === []): ?>
            <p class="admin-empty"><?= $filters === [] ? 'No stock movements have been recorded yet.' : 'No stock movements match this view.' ?></p>
        <?php else: ?>
            <?php admin_stock_table_start('Stock movement history'); ?>
                <thead role="rowgroup"><tr role="row">
                    <th role="columnheader" scope="col">Date / Time</th><th role="columnheader" scope="col">Product</th><th role="columnheader" scope="col">Movement</th>
                    <th role="columnheader" scope="col">Quantity Change</th><th role="columnheader" scope="col">Before</th><th role="columnheader" scope="col">After</th>
                    <th role="columnheader" scope="col">Reason</th><th role="columnheader" scope="col">Reference</th><th role="columnheader" scope="col">Actor</th><th role="columnheader" scope="col">Origin</th>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($result['rows'] as $row): ?>
                    <?php $added = !str_starts_with((string) $row['delta'], '-'); ?>
                    <tr role="row">
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Date / Time</span><time datetime="<?= admin_stock_h(str_replace(' ', 'T', $row['created_at'])) ?>"><?= admin_stock_h($row['created_at']) ?></time></td>
                        <th role="rowheader" scope="row" class="admin-record-title"><?= admin_stock_h($row['product_name']) ?><small><?= admin_stock_h($row['sku']) ?></small></th>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Movement</span><?= $added ? 'Stock In' : 'Stock Out' ?></td>
                        <td role="cell" class="stock-number"><span class="admin-record-label" aria-hidden="true">Quantity change</span><?= $added ? '+' : '' ?><?= admin_stock_h($row['delta']) ?></td>
                        <td role="cell" class="stock-number"><span class="admin-record-label" aria-hidden="true">Before</span><?= admin_stock_h($row['quantity_before']) ?></td>
                        <td role="cell" class="stock-number"><span class="admin-record-label" aria-hidden="true">After</span><?= admin_stock_h($row['quantity_after']) ?></td>
                        <td role="cell" class="stock-history-text"><span class="admin-record-label" aria-hidden="true">Reason</span><?= admin_stock_h($row['reason']) ?></td>
                        <td role="cell" class="stock-history-text"><span class="admin-record-label" aria-hidden="true">Reference</span><?= admin_stock_h($row['reference'] ?? '—') ?></td>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Actor</span><?= admin_stock_h($row['actor_username']) ?><small>User #<?= admin_stock_h($row['actor_user_id']) ?></small></td>
                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Origin</span><?= admin_stock_h(STOCK_MOVEMENT_ORIGINS[$row['origin']]) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($result['pages'] > 1): ?>
                <nav class="admin-pagination" aria-label="History pages">
                    <span class="admin-pagination-label">Page <?= $result['page'] ?> of <?= $result['pages'] ?></span>
                    <div class="admin-toolbar">
                        <?php if ($result['page'] > 1): ?>
                            <a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url('history.php', $filters + ['page' => $result['page'] - 1])) ?>">Previous</a>
                        <?php endif; ?>
                        <?php if ($result['page'] < $result['pages']): ?>
                            <a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url('history.php', $filters + ['page' => $result['page'] + 1])) ?>">Next</a>
                        <?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php admin_stock_end(); ?>
