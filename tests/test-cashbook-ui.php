<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const UI_CASHBOOK = '/admin/cashbook/';
/** Run the real routes from a temporary copy with an in-memory PDO implementation. */
function uiCopyFixture(string $root): void
{
    $source = dirname(__DIR__);
    $files = [
        ...glob($source . '/app/*.php'),
        ...glob($source . '/public/admin/cashbook/*'),
        ...glob($source . '/components/*.php'),
        ...glob($source . '/public/errors/*.php'),
        ...glob($source . '/public/vendor/bootstrap-icons/fonts/*'),
        $source . '/public/vendor/bootstrap-icons/bootstrap-icons.min.css',
        $source . '/public/admin/index.php',
        $source . '/deployment/web-errors.php',
        $source . '/public/admin/orders/index.php', $source . '/public/admin/orders/detail.php', $source . '/public/admin/orders/action.php',
        $source . '/public/admin/messages/index.php',
        $source . '/public/order.php', $source . '/public/orders.php',
        $source . '/public/css/admin.css', $source . '/public/css/style.css', $source . '/public/css/customer-order.css',
        $source . '/public/css/logout-confirmation.css', $source . '/public/js/logout-confirmation.js',
        $source . '/public/js/admin-sidebar.js', $source . '/public/js/customer-order.js', $source . '/public/js/script.js',
        $source . '/public/static/brand/furnishme-logo-walnut.png', $source . '/public/static/brand/furnishme-mark-walnut.png',
        $source . '/public/static/catalog/products/desks/fm-dsk-007-wood-writing-desk.jpg',
        $source . '/public/static/catalog/products/sofas/fm-sof-004-pink-beige-sofa.jpg',
    ];
    foreach ($files as $file) {
        if ($file === $source . '/app/database.php') {
            continue;
        }
        $target = $root . substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $source)));
        $directory = dirname($target);
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Could not create fixture directory.');
        }
        if (!copy($file, $target)) {
            throw new RuntimeException('Could not copy fixture source.');
        }
    }
    mkdir($root . '/config', 0700);
    mkdir($root . '/sessions', 0700);
    file_put_contents($root . '/app/database.php', "<?php\n// The isolated HTTP router supplies the PDO stand-in.\n");
    file_put_contents($root . '/config/config.local.php', <<<'PHP'
<?php
return ['APP_BASE_PATH' => ''];
PHP);
}

function uiDisposeFixture(string $root): void
{
    $resolved = realpath($root);
    if ($resolved === false || dirname($resolved) !== realpath(sys_get_temp_dir())
        || !preg_match('/\Afurnishme-cashbook-ui-[0-9a-f]{16}\z/', basename($resolved))) {
        throw new RuntimeException('Fixture cleanup path could not be verified.');
    }
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($resolved);
}

final class CashbookUiClient
{
    private string $cookie = '';

    public function __construct(private readonly string $origin, private readonly string $profile = 'ready')
    {
    }

    public function request(string $path = 'history.php', array|string|null $body = null, array $headers = []): array
    {
        $method = $body === null ? 'GET' : 'POST';
        $request = $headers + ['X-Fixture-Profile' => $this->profile, 'Cookie' => $this->cookie];
        if ($method === 'POST') {
            $request += ['Content-Type' => 'application/x-www-form-urlencoded'];
        }
        $lines = [];
        foreach ($request as $name => $value) {
            $lines[] = "$name: $value";
        }
        $target = str_starts_with($path, '/') ? $path : UI_CASHBOOK . $path;
        $response = @file_get_contents($this->origin . $target, false, stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'ignore_errors' => true, 'follow_location' => 0,
            'timeout' => 3, 'content' => is_array($body) ? http_build_query($body, '', '&') : ($body ?? ''),
        ]]));
        // On PHP 8.2 the wrapper exposes headers in this request's local scope.
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : ($http_response_header ?? []);
        if ($response === false || !preg_match('/\AHTTP\/\S+ (\d{3})/', $responseHeaders[0] ?? '', $match)) {
            throw new RuntimeException('The isolated HTTP fixture did not respond.');
        }
        $location = '';
        foreach ($responseHeaders as $line) {
            if (preg_match('/\ASet-Cookie: (FurnishMe[a-z0-9]+=[^;]+|PHPSESSID=[^;]+)/i', $line, $cookie)) {
                $this->cookie = $cookie[1];
            } elseif (stripos($line, 'Location: ') === 0) {
                $location = substr($line, strlen('Location: '));
            }
        }
        uiCheck(!str_contains($response, 'Private fixture') && !str_contains($response, 'Fatal error')
            && !str_contains($response, 'Warning:'), "Controlled response for $path");

        return ['status' => (int) $match[1], 'body' => $response, 'location' => $location];
    }
}

function uiCheck(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function uiStatus(int $status, array $response): void
{
    uiCheck($response['status'] === $status, 'Expected HTTP ' . $status . ', received ' . $response['status']);
}

function uiContains(array $response, string ...$strings): void
{
    foreach ($strings as $string) {
        uiCheck(str_contains($response['body'], $string), "Missing page text '$string'");
    }
}

function uiOmits(array $response, string ...$strings): void
{
    foreach ($strings as $string) {
        uiCheck(!str_contains($response['body'], $string), "Unexpected page text '$string'");
    }
}

function uiPageXPath(array $response): DOMXPath
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $response['body'], LIBXML_NONET);
    return new DOMXPath($dom);
}

function uiLink(array $response, string $label): string
{
    $links = uiPageXPath($response)->query('//a[normalize-space(.)="' . $label . '"]');
    uiCheck($links->length === 1, "Expected one link labelled $label");
    return $links->item(0)->getAttribute('href');
}

function uiRows(array $response): array
{
    $rows = [];
    foreach (uiPageXPath($response)->query('//tbody/tr') as $row) {
        $rows[] = array_map(static fn (DOMElement $cell): string => trim($cell->textContent),
            iterator_to_array($row->getElementsByTagName('td')));
    }
    return $rows;
}

function uiOrderForm(array $response, string $action): array
{
    $xpath = uiPageXPath($response);
    $form = $xpath->query('//form[input[@name="action" and @value="' . $action . '"]]')->item(0);
    uiCheck($form instanceof DOMElement, "Expected order form for $action");
    $fields = [];
    foreach ($xpath->query('.//input[@type="hidden"]', $form) as $field) {
        $fields[$field->getAttribute('name')] = $field->getAttribute('value');
    }
    return ['/admin/orders/' . $form->getAttribute('action'), $fields];
}

function uiReference(array $response, string $label, string $reference, string $short): void
{
    $xpath = uiPageXPath($response);
    $button = $xpath->query('//button[@aria-label="Copy full ' . $label . ' reference"]');
    uiCheck($button->length === 1 && $button->item(0)->getAttribute('data-copy-reference') === $reference, "$label copy value");
    $field = $button->item(0)->parentNode->parentNode;
    $screen = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " customer-order-short-reference ")]', $field);
    $print = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " customer-order-full-reference ")]', $field);
    $reveal = $xpath->query('.//details/code', $field);
    uiCheck($screen->length === 1 && trim($screen->item(0)->textContent) === $short, "$label short screen reference");
    uiCheck($print->length === 1 && trim($print->item(0)->textContent) === $reference, "$label print reference");
    uiCheck($reveal->length === 1 && trim($reveal->item(0)->textContent) === $reference, "$label revealed reference");
}

function uiRun(string $origin): void
{
    $customer = new CashbookUiClient($origin, 'customer-order');
    foreach ([1 => ['Order Summary', 'Pending', 'Unpaid'], 2 => ['Payment Receipt', 'Completed', 'Paid'],
        3 => ['Payment Receipt — Refunded', 'Completed', 'Refunded'], 4 => ['Cancelled Order Summary', 'Cancelled', 'Unpaid'],
        5 => ['Order Summary', 'Processing', 'Unpaid'], 6 => ['Order Summary', 'Completed', 'Unpaid'],
        7 => ['Payment Receipt', 'Processing', 'Paid'], 8 => ['Payment Receipt', 'Completed', 'Paid']] as $id => $expected) {
        $page = $customer->request('/order.php?id=' . $id, headers: ['X-Fixture-Actor' => '8']);
        uiStatus(200, $page);
        uiContains($page, ...$expected);
        uiContains($page, '$123.45', 'All amounts in USD', 'Back to My Orders', 'Historical furniture &lt;snapshot&gt;');
        uiOmits($page, 'order-summary-photo', 'payment due on delivery');
        uiCheck(count(uiRows($page)) === ($id === 8 ? 3 : 1), 'All historical items rendered');
        $orderReference = 'FIX-ORDER-<' . $id . '>';
        uiReference($page, 'order', $orderReference, '…' . substr($orderReference, -8));
        if (in_array($id, [2, 3, 7, 8], true)) {
            $receiptReference = 'FIX-RECEIPT-' . $id;
            uiReference($page, 'receipt', $receiptReference, strlen($receiptReference) <= 16 ? $receiptReference : '…' . substr($receiptReference, -8));
        } else {
            uiOmits($page, 'Receipt reference', 'FIX-RECEIPT');
        }
        if ($id === 4) {
            uiContains($page, 'No payment is required.');
            uiOmits($page, 'Amount due', 'Balance due');
        }
        if ($id === 3) {
            uiContains($page, 'Full refund recorded.', 'Net payment after refund', '$0.00', 'All amounts in USD');
            uiOmits($page, 'Balance due');
        }
    }
    foreach (['customer-order-payment-error', 'customer-order-refund-error'] as $profile) {
        $page = (new CashbookUiClient($origin, $profile))->request('/order.php?id=2', headers: ['X-Fixture-Actor' => '8']);
        uiStatus(200, $page);
        uiContains($page, 'Unavailable', 'not a payment receipt');
        uiOmits($page, 'Payment received in full.', 'Balance due', '$0.00', 'Print Payment Receipt');
    }
    uiStatus(404, $customer->request('/order.php?id=2', headers: ['X-Fixture-Actor' => '10']));
    uiStatus(302, $customer->request('/order.php?id=2', headers: ['X-Fixture-Actor' => 'guest']));
    uiStatus(404, $customer->request('/order.php?id=invalid', headers: ['X-Fixture-Actor' => '8']));
    $adminReceipt = $customer->request('/order.php?id=2');
    uiContains($adminReceipt, 'order-summary-photo', 'Back to Admin Order', 'Admin navigation');
    uiOmits($adminReceipt, 'customer-order-document', 'customer-order.css');
    $customerPage = $customer->request('/order.php?id=2', headers: ['X-Fixture-Actor' => '8']);
    $script = uiPageXPath($customerPage)->query('//script[contains(@src, "/js/script.js")]')->item(0);
    uiCheck($script instanceof DOMElement && preg_match('~\A/js/script\.js\?v=[1-9][0-9]*\z~', $script->getAttribute('src')) === 1,
        'The page emits a versioned shared script URL');
    $asset = $customer->request($script->getAttribute('src'));
    uiStatus(200, $asset);
    uiCheck($asset['body'] === file_get_contents(__DIR__ . '/../public/js/script.js'), 'The emitted shared script URL serves the source bytes');
    fwrite(STDOUT, "PASS Versioned shared script is served by the HTTP fixture.\n");
    fwrite(STDOUT, "PASS Customer document states, snapshots, unavailable lookups, ownership and Admin receipt navigation.\n");
    foreach ([
        ['customer-order', 1, 'unpaid', 'processing', true],
        ['ready', 12, 'paid', 'processing', false],
        ['ready', 2, 'refunded', 'completed', false],
        ['admin-payment-unavailable', 12, 'unavailable', 'processing', false],
    ] as [$profile, $id, $payment, $progression, $canCancel]) {
        $detail = (new CashbookUiClient($origin, $profile))->request('/admin/orders/detail.php?id=' . $id);
        uiStatus(200, $detail);
        uiContains($detail, 'admin-pay-' . $payment, 'name="target_status" value="' . $progression . '"');
        uiCheck(str_contains($detail['body'], 'name="target_status" value="cancelled"') === $canCancel,
            "Cancellation eligibility for $payment");
    }
    fwrite(STDOUT, "PASS Admin cancellation eligibility and fulfilment progression for four payment states.\n");
    foreach ([1 => 'pending', 4 => 'cancelled', 5 => 'processing', 6 => 'completed'] as $id => $status) {
        $detail = $customer->request('/admin/orders/detail.php?id=' . $id);
        uiStatus(200, $detail);
        uiContains($detail, 'admin-order-status-' . $status, 'admin-pay-unpaid', '<span>Order total</span><strong>$123.45 USD</strong>');
        if ($status === 'cancelled') {
            uiContains($detail, 'This order has been cancelled. No payment is required.');
            uiOmits($detail, 'Order total due:', 'value="confirm_payment"', 'admin-pay-paid');
        } else {
            uiContains($detail, 'Order total due: <strong>$123.45 USD</strong>', 'value="confirm_payment"');
            uiOmits($detail, 'No payment is required.');
        }
    }
    fwrite(STDOUT, "PASS Admin detail preserves unpaid status and historical total, with no amount due for cancelled orders.\n");
    $client = new CashbookUiClient($origin);
    $history = UI_CASHBOOK . 'history.php';
    $legacy = ['index.php', 'reports.php', 'create.php', 'detail.php', 'setup.php', 'action.php'];
    foreach ([...$legacy, 'history.php', '/admin/index.php', '/admin/orders/detail.php?id=1'] as $route) {
        foreach (['guest' => 302, 8 => 403, 9 => 302] as $actor => $status) {
            uiStatus($status, $client->request($route, headers: ['X-Fixture-Actor' => (string) $actor]));
        }
    }
    $initial = $client->request('/__cash_activity_state')['body'];
    foreach ($legacy as $route) {
        $oldLink = $client->request($route . '?entry_type=cod_payment&page=2&expense_category=other');
        uiStatus(302, $oldLink);
        uiCheck($oldLink['location'] === $history . '?entry_type=cod_payment&page=2', "Safe redirect from $route");
        foreach (['setup', 'post_entry', 'reverse_entry', 'replace_entry', 'correct_opening'] as $action) {
            $retired = $client->request($route . '?stage=submit', ['action' => $action, 'amount' => '9.99']);
            uiStatus(410, $retired);
            uiContains($retired, 'Manual Cashbook actions have been retired');
        }
    }
    uiStatus(405, $client->request('history.php', ['action' => 'post_entry']));
    uiCheck($client->request('/__cash_activity_state')['body'] === $initial, 'Retired routes changed fixture state');
    fwrite(STDOUT, "PASS Admin authorization, legacy redirects and blocked manual writes.\n");

    $dashboard = $client->request('/admin/index.php');
    uiStatus(200, $dashboard);
    uiContains($dashboard, 'Net COD Collected', 'USD 1,134.50', 'Since <time datetime="2026-11-19">Nov 19, 2026</time>',
        'COD Received', 'USD 1,357.95', 'Customer Refunds', 'USD 223.45', 'All-time COD Received', 'USD 1,457.95',
        'Outstanding COD', 'USD 91.27', 'View All Cash Activity', '13 total orders', '1 completed', '3 active products');
    uiOmits($dashboard, '9,999.99', 'Recorded Cash Balance');
    $dashboardPage = uiPageXPath($dashboard);
    $cards = $dashboardPage->query('//a[@class="admin-attention-card"]');
    uiCheck($cards->length === 4, 'Dashboard must show four operational cards');
    foreach ([
        ['orders/index.php?status=pending', '1'],
        ['orders/index.php?status=processing', '10'],
        ['stock/index.php?status=out', '1'],
        ['messages/index.php?status=new', 'Setup required'],
    ] as $index => [$href, $count]) {
        $card = $cards->item($index);
        uiCheck($card->getAttribute('href') === $href && trim($card->getElementsByTagName('strong')->item(0)->textContent) === $count,
            "Attention route and live count for $href");
    }
    foreach (['pending', 'processing'] as $status) {
        $filtered = $client->request('/admin/orders/index.php?status=' . $status);
        uiStatus(200, $filtered);
        uiContains($filtered, 'value="' . $status . '" selected');
    }
    $ordersFirst = $client->request('/admin/orders/index.php');
    $ordersSecond = $client->request('/admin/orders/index.php?page=2');
    $allOrders = [...uiRows($ordersFirst), ...uiRows($ordersSecond)];
    uiCheck(count(uiRows($ordersFirst)) === 10 && count($allOrders) === 13
        && count(array_unique(array_column($allOrders, 0))) === 13, 'Orders pagination contains every order exactly once');
    uiCheck(uiLink($ordersFirst, 'Next') === '?page=2' && uiLink($ordersSecond, 'Previous') === '?page=1', 'Order page navigation');
    $filteredFirst = $client->request('/admin/orders/index.php?status=processing&payment=paid');
    $filteredRows = uiRows($filteredFirst);
    uiCheck(count($filteredRows) === 7 && count(array_unique(array_column($filteredRows, 0))) === 7,
        'Combined status and payment filters retain matching orders');
    $paginationClient = new CashbookUiClient($origin, 'pagination');
    $combinedFirst = $paginationClient->request('/admin/orders/index.php?status=processing&payment=unpaid');
    $combinedSecond = $paginationClient->request('/admin/orders/index.php?status=processing&payment=unpaid&page=2');
    $combined = [...uiRows($combinedFirst), ...uiRows($combinedSecond)];
    uiCheck(count($combined) === 13 && count(array_unique(array_column($combined, 0))) === 13
        && uiLink($combinedFirst, 'Next') === '?status=processing&payment=unpaid&page=2',
        'Pagination preserves combined filters and all matching orders');
    $empty = $client->request('/admin/orders/index.php?status=pending&payment=unpaid');
    uiContains($empty, 'No orders found for the selected filters');
    uiCheck(uiRows($client->request('/admin/orders/index.php?page=999')) === uiRows($ordersSecond), 'Out of range page clamps safely');
    fwrite(STDOUT, "PASS Order pagination, combined filters, empty and out-of-range pages.\n");
    $inboxClient = new CashbookUiClient($origin, 'inbox-ready');
    $inboxCard = uiPageXPath($inboxClient->request('/admin/index.php'))->query('//a[@class="admin-attention-card"][4]')->item(0);
    uiCheck(trim($inboxCard->getElementsByTagName('strong')->item(0)->textContent) === '1', 'New messages use the inbox count');
    $inbox = $inboxClient->request('/admin/' . $inboxCard->getAttribute('href'));
    uiStatus(200, $inbox);
    uiContains($inbox, 'value="new" selected', 'Fixture delivery question');
    uiCheck(uiLink($dashboard, 'Add Product') === 'products/create.php'
        && uiLink($dashboard, 'Add Category') === 'categories/create.php', 'Catalog shortcuts retain their destinations');
    uiStatus(200, $client->request('/admin/' . uiLink($dashboard, 'View All Orders')));
    $orderRows = $dashboardPage->query('//table[@class="admin-table admin-recent-table"]/tbody/tr');
    uiCheck($orderRows->length === 6, 'Dashboard must show six recent orders');
    foreach (range(13, 8) as $index => $orderId) {
        $row = $orderRows->item($index);
        $detail = $row->getElementsByTagName('a')->item(0);
        uiCheck($detail->getAttribute('href') === "orders/detail.php?id=$orderId"
            && str_contains($row->textContent, "FIX-ORDER-<$orderId>")
            && str_contains($row->textContent, 'Fixture Customer') && str_contains($row->textContent, 'Nov 18, 2026'),
            'Recent order data, ordering and detail route');
    }
    uiStatus(200, $client->request('/admin/' . $orderRows->item(0)->getElementsByTagName('a')->item(0)->getAttribute('href')));
    foreach (['View Cash Activity', 'View All Cash Activity'] as $label) {
        $href = uiLink($dashboard, $label);
        uiCheck($href === $history, "$label points to Cash Activity history");
        uiStatus(200, $client->request($href));
    }
    $recent = $dashboardPage->query('//ul[@class="cashbook-recent"]/li');
    uiCheck($recent->length === 3, 'Dashboard must show three recent cash events');
    foreach ([2, 12, 11] as $index => $orderId) {
        $row = $recent->item($index);
        uiCheck(str_contains($row->textContent, "FIX-ORDER-<$orderId>") &&
            str_contains($row->textContent, $index === 0 ? 'Cash Out' : 'Cash In'), 'Recent event ordering and direction');
    }
    $refundLink = $recent->item(0)->getElementsByTagName('a')->item(0)->getAttribute('href');
    uiContains($client->request($refundLink), 'Order Detail', 'FIX-ORDER-&lt;2&gt;', 'Refunded');
    fwrite(STDOUT, "PASS Dashboard attention counts and links, recent orders, COD amounts and mixed cash events.\n");
    $fresh = (new CashbookUiClient($origin, 'fresh'))->request('/admin/index.php');
    uiContains($fresh, 'All available payment and refund history', 'USD 1,234.50');
    foreach (['start-error', 'invalid-start', 'payment-error', 'refund-error', 'invalid-refund'] as $profile) {
        $broken = new CashbookUiClient($origin, $profile);
        $dashboardError = $broken->request('/admin/index.php');
        uiStatus(200, $dashboardError);
        uiContains($dashboardError, 'Cash activity cannot be verified right now.', 'Recent cash transactions are temporarily unavailable.');
        uiOmits($dashboardError, 'All available payment and refund history', 'USD 0.00');
        $historyError = $broken->request();
        uiStatus(503, $historyError);
        uiContains($historyError, 'Cash Activity is temporarily unavailable');
        uiCheck(uiRows($historyError) === [], "No partial rows for $profile");
    }
    fwrite(STDOUT, "PASS Dashboard reconciliation, actual event ordering, fresh installs and source failures.\n");

    $first = $client->request();
    uiStatus(200, $first);
    uiContains($first, 'Transaction History', 'Filter history', 'Cash In', 'Cash Out', 'Asia/Yangon',
        'FIX-ORDER-&lt;2&gt;', 'Fixture &lt;refund&gt;');
    uiOmits($first, 'Expense category', 'Opening Balance', 'Record Entry', 'Reports', 'Owner Contribution');
    $options = uiPageXPath($first)->query('//select[@id="history-type"]/option');
    uiCheck(array_map(static fn (DOMElement $option): string => trim($option->textContent), iterator_to_array($options))
        === ['All', 'COD Payments', 'Customer Refunds'], 'The three filter choices must match the product scope');
    uiCheck(uiLink($first, 'Next') === $history . '?page=2#transaction-history', 'All-history next link');
    $second = $client->request('history.php?page=2');
    $codFirst = $client->request('history.php?entry_type=cod_payment');
    $codSecond = $client->request('history.php?entry_type=cod_payment&page=2');
    $refundOnly = $client->request('history.php?entry_type=customer_refund');
    foreach ([$second, $codFirst, $codSecond, $refundOnly] as $response) {
        uiStatus(200, $response);
    }
    $all = [...uiRows($first), ...uiRows($second)];
    $codRows = [...uiRows($codFirst), ...uiRows($codSecond)];
    $refundRows = uiRows($refundOnly);
    uiCheck(count(uiRows($first)) === 10 && count($all) === 14 && count($codRows) === 12 && count($refundRows) === 2
        && $codRows === array_values(array_filter($all, static fn (array $row): bool => $row[1] === 'COD Payment'))
        && $refundRows === array_values(array_filter($all, static fn (array $row): bool => $row[1] === 'Customer Refund')), 'Exactly one row per event across filters and pages');
    uiCheck($refundRows[0][3] === '—' && $refundRows[0][4] === '$123.45'
        && $codRows[0][3] === '$123.45' && $codRows[0][4] === '—'
        && str_contains(end($codRows)[0], 'Nov 18, 2026 23:59:59'), 'Cash In/Out and Yangon display date');
    $orderLink = uiPageXPath($codSecond)->query('//tbody/tr[1]/td[last()]/a')->item(0)->getAttribute('href');
    $order = $client->request($orderLink);
    uiStatus(200, $order);
    uiContains($order, 'Order Detail', 'FIX-ORDER-&lt;2&gt;', 'Refunded', 'View Printable Receipt');
    uiCheck(uiLink($order, 'Back to Cash Activity') === $history . '?entry_type=cod_payment&page=2#transaction-history', 'Order backlink preserves filter and page');
    uiCheck(uiRows($client->request('history.php?entry_type[]=bad&page[]=2')) === uiRows($first), 'Malformed filters use safe defaults');
    fwrite(STDOUT, "PASS Complete history, pagination, all three filters, directions, escaping and Order Detail return context.\n");

    $unpaid = $client->request('/admin/orders/detail.php?id=13');
    [$paymentAction, $paymentFields] = uiOrderForm($unpaid, 'confirm_payment');
    $beforePayment = $client->request('/__cash_activity_state')['body'];
    foreach ([8, 9, 999] as $lockedActor) {
        $denied = $client->request($paymentAction, $paymentFields, ['X-Fixture-Lock-Actor' => (string) $lockedActor]);
        uiStatus(302, $denied);
        uiCheck(str_contains($denied['location'], 'result=failed')
            && $client->request('/__cash_activity_state')['body'] === $beforePayment,
            'A non-Admin, inactive or missing locked actor must not record a payment');
    }
    $recorded = $client->request($paymentAction, $paymentFields + ['amount' => '0.01']);
    uiStatus(302, $recorded);
    uiCheck(str_contains($recorded['location'], 'result=recorded'), 'Full COD collection fixture');
    $afterPayment = $client->request('/__cash_activity_state')['body'];
    $duplicate = $client->request($paymentAction, $paymentFields);
    uiStatus(302, $duplicate);
    uiCheck(str_contains($duplicate['location'], 'result=already_paid')
        && $client->request('/__cash_activity_state')['body'] === $afterPayment, 'Duplicate COD must not write twice');
    $paid = $client->request('/admin/orders/' . $recorded['location']);
    uiContains($paid, 'Full cash on delivery payment recorded', '$91.27', 'View Printable Receipt');
    $paidCustomersHistory = $client->request('/orders.php', headers: ['X-Fixture-Actor' => '8']);
    uiStatus(200, $paidCustomersHistory);
    uiContains($paidCustomersHistory, 'My Orders', 'FIX-ORDER-&lt;13&gt;');
    $link = uiPageXPath($client->request('history.php?entry_type=cod_payment'))->query('//tbody/tr[1]/td[last()]/a')->item(0)->getAttribute('href');
    [$refundAction, $refundFields] = uiOrderForm($client->request($link), 'record_refund');
    $refunded = $client->request($refundAction, $refundFields + [
        'refund_reason' => 'Full fixture return', 'payout_confirmed' => 'yes', 'amount' => '0.01',
    ]);
    uiStatus(303, $refunded);
    $updated = $client->request('/admin/orders/' . $refunded['location']);
    uiContains($updated, 'Amount refunded <strong>91.27 USD', 'Full fixture return', 'View Printable Receipt');
    uiCheck(uiLink($updated, 'Back to Cash Activity') === $history . '?entry_type=cod_payment#transaction-history', 'Refund redirect keeps history filter');
    $receipt = $client->request('/order.php?id=13', headers: ['X-Fixture-Actor' => '8']);
    uiStatus(200, $receipt);
    uiContains($receipt, 'Payment Receipt — Refunded', 'Full refund recorded.', '$91.27', 'All amounts in USD', 'Net payment after refund');
    $referenceButton = uiPageXPath($receipt)->query('//button[@aria-label="Copy full receipt reference"]')->item(0);
    uiCheck($referenceButton instanceof DOMElement, 'Customer receipt copy control');
    $receiptReference = $referenceButton->getAttribute('data-copy-reference');
    uiCheck($receiptReference !== '', 'Customer receipt reference is present');
    $shortReceipt = strlen($receiptReference) <= strlen('FM-RCPT-') + 8 ? $receiptReference
        : (strncasecmp($receiptReference, 'FM-RCPT-', 8) === 0 ? 'FM-RCPT-…' : '…') . substr($receiptReference, -8);
    uiReference($receipt, 'receipt', $receiptReference, $shortReceipt);
    uiOmits($receipt, 'order-summary-photo', 'payment due on delivery');
    $state = json_decode($client->request('/__cash_activity_state')['body'], true, 512, JSON_THROW_ON_ERROR);
    uiCheck(count($state['payments']) === 13 && count($state['refunds']) === 3 && count($state['manual']) === 1, 'Fixture wrote one payment and one refund only');
    $updatedDashboard = $client->request('/admin/index.php');
    uiContains($updatedDashboard, 'USD 1,134.50', 'USD 1,449.22', 'USD 314.72', 'USD 1,549.22', 'admin-pay-refunded');
    $updatedRecent = uiPageXPath($updatedDashboard)->query('//ul[@class="cashbook-recent"]/li');
    uiCheck(str_contains($updatedRecent->item(0)->textContent, 'Cash Out')
        && str_contains($updatedRecent->item(1)->textContent, 'Cash In')
        && $updatedRecent->item(0)->getElementsByTagName('time')->item(0)->getAttribute('datetime')
            === $updatedRecent->item(1)->getElementsByTagName('time')->item(0)->getAttribute('datetime'),
        'Tied refund and payment timestamps retain deterministic order');
    fwrite(STDOUT, "PASS Isolated full COD and refund actions, customer history, receipts and Dashboard reconciliation after writes.\n");
}

function uiBrowser(string $root, string $origin, string $executable, int $width = 0): void
{
    $layout = $width === 0 ? '' : '?dashboard_width=' . $width;
    $profile = $root . '/browser-' . $width;
    $browser = proc_open([
        $executable, '--headless=new', '--disable-gpu', '--no-first-run', '--no-proxy-server',
        '--force-prefers-reduced-motion',
        '--disable-background-networking', '--host-resolver-rules=MAP fonts.googleapis.com ~NOTFOUND',
        '--virtual-time-budget=8000', '--dump-dom', '--user-data-dir=' . $profile,
        $origin . '/__cash_activity_layout' . $layout,
    ], [0 => ['pipe', 'r'], 1 => ['file', $root . '/browser.html', 'w'], 2 => ['file', $root . '/browser.log', 'w']], $pipes, $root);
    uiCheck(is_resource($browser), 'Could not start Chromium');
    fclose($pipes[0]);
    $status = proc_close($browser);
    preg_match('/<p id="result">([^<]+)/', file_get_contents($root . '/browser.html'), $result);
    $expected = $width === 0 ? 'PASS Cash Activity responsive layout and automatic filters'
        : 'PASS Dashboard responsive layout and navigation';
    $viewport = $width === 0 ? '1440, 1024, 768, 425, 390 and 320px' : $width . 'px';
    uiCheck($status === 0 && ($result[1] ?? '') === $expected, "Chromium fixture at $viewport: " . ($result[1] ?? 'no layout result'));
    fwrite(STDOUT, "$expected at $viewport.\n");
}

$root = sys_get_temp_dir() . '/furnishme-cashbook-ui-' . bin2hex(random_bytes(8));
$server = null;
$result = 1;
if (!mkdir($root, 0700)) {
    exit(1);
}
try {
    uiCopyFixture($root);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not allocate a loopback test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $documentRoot = realpath($root . '/public');
    $env = getenv() + $_ENV;
    $env['FURNISHME_CASHBOOK_UI_FIXTURE'] = $documentRoot;
    $server = proc_open([
        PHP_BINARY, '-d', 'session.save_path=' . realpath($root . '/sessions'), '-d', 'display_errors=1',
        '-S', $address, '-t', $documentRoot, __DIR__ . '/fixtures/cashbook-ui-router.php',
    ], [0 => ['pipe', 'r'], 1 => ['file', $root . '/http.log', 'a'], 2 => ['file', $root . '/http.log', 'a']],
        $pipes, $root, $env, ['bypass_shell' => true]);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the isolated route fixture.');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @stream_socket_client('tcp://' . $address, timeout: 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    uiCheck($ready && proc_get_status($server)['running'], 'Isolated HTTP fixture started.');
    $origin = 'http://' . $address;
    uiRun($origin);
    if (isset($argv[1])) {
        foreach ([0, 1440, 1024, 768, 390, 320] as $width) {
            uiBrowser($root, $origin, $argv[1], $width);
        }
    }
    $result = 0;
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL ' . $exception->getMessage() . "\n");
    $log = $root . '/http.log';
    if (is_file($log)) {
        foreach (file($log) as $line) {
            if (str_contains($line, 'PHP Fatal') || str_contains($line, 'PHP Warning')) {
                fwrite(STDERR, $line);
            }
        }
    }
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    uiDisposeFixture($root);
}
exit($result);
