<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../app/cash_activity.php';

function admin_cash_activity_filters(array $query): array
{
    $type = $query['entry_type'] ?? '';
    $page = $query['page'] ?? null;
    $page = is_string($page) ? filter_var($page, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 1000000],
    ]) : false;

    return [
        'entry_type' => is_string($type) && isset(CASH_ACTIVITY_FILTERS[$type]) ? $type : '',
        'page' => $page === false ? 1 : $page,
    ];
}

function admin_cash_activity_url(string $type = '', int $page = 1): string
{
    $query = [];
    if ($type !== '') {
        $query['entry_type'] = $type;
    }
    if ($page > 1) {
        $query['page'] = $page;
    }
    return app_url('admin/cashbook/history.php' . ($query === [] ? '' : '?' . http_build_query($query)));
}

function admin_cash_activity_order_url(int $orderId, string $type = '', int $page = 1): string
{
    return app_url('admin/orders/detail.php?' . http_build_query([
        'id' => $orderId, 'cashbook' => 'history', 'entry_type' => $type, 'page' => $page,
    ]));
}

function admin_cash_activity_order_context(array $query): array
{
    if (in_array($query['cashbook'] ?? null, ['history', 'overview'], true)) {
        return ['cashbook' => 'history'] + admin_cash_activity_filters($query);
    }
    return [];
}
