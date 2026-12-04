<?php

declare(strict_types=1);

function admin_stock_h(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_stock_url(string $file = 'index.php', array $query = []): string
{
    return app_url('admin/stock/' . $file . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)));
}

function admin_stock_start(string $title, ?string $description = null): void
{
    $adminActiveSection = 'stock';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= admin_stock_h($title) ?> | FurnishMe Admin</title>
        <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
        <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
        <link rel="stylesheet" href="<?= admin_stock_h(app_url('css/admin.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css') ?>">
    </head>
    <body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>
        <main class="admin-main admin-stock">
            <header class="admin-dash-header admin-orders-header admin-page-hero admin-stock-hero">
                <div class="admin-page-hero-copy">
                    <?php if ($title !== 'Stock'): ?>
                        <a class="admin-orders-back" href="<?= admin_stock_h(admin_stock_url()) ?>">Stock overview</a>
                    <?php endif; ?>
                    <h1><?= admin_stock_h($title) ?></h1>
                    <?php if ($description !== null): ?><p><?= admin_stock_h($description) ?></p><?php endif; ?>
                    <div class="admin-toolbar">
                        <a class="admin-dashboard-link" href="<?= admin_stock_h(app_url('admin/index.php')) ?>">Dashboard</a>
                        <?php if ($title !== 'Stock Movement History'): ?>
                            <a class="admin-btn admin-btn-outline" href="<?= admin_stock_h(admin_stock_url('history.php')) ?>">Stock Movement History</a>
                        <?php endif; ?>
                    </div>
                </div>
            </header>
    <?php
}

function admin_stock_end(): void
{
    echo '</main></div></body></html>';
}

function admin_stock_notice(string $message, string $type = 'warning'): void
{
    ?>
    <p class="admin-message admin-message-<?= admin_stock_h($type) ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>"><?= admin_stock_h($message) ?></p>
    <?php
}

function admin_stock_schema_notice(string $state): void
{
    admin_stock_notice(admin_stock_schema_message($state));
}

function admin_stock_schema_message(string $state): string
{
    return match ($state) {
        'missing' => 'The stock movement table is missing. Manual adjustments and history are unavailable.',
        'unverified' => 'The required stock schema protections could not be verified. Manual adjustments and history are unavailable.',
        'incompatible' => 'The stock schema is incompatible with this version. Manual adjustments and history are unavailable.',
        'provenance_pending' => 'The stock provenance upgrade is incomplete. Manual adjustments and history are unavailable.',
        'unsupported_runtime' => 'The database runtime does not meet the stock service requirements. Manual adjustments and history are unavailable.',
        default => 'The database could not be checked. Please try again later.',
    };
}

function admin_stock_error(int $status, string $message): void
{
    http_response_code($status);
    admin_stock_start('Adjust Stock');
    echo '<section class="admin-panel">';
    admin_stock_notice($message, 'error');
    echo '</section>';
    admin_stock_end();
}

function admin_stock_table_start(string $label): void
{
    ?>
    <div class="admin-table-wrap">
        <table class="admin-table admin-record-table" role="table" aria-label="<?= admin_stock_h($label) ?>">
    <?php
}
