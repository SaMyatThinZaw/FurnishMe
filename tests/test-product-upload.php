<?php

declare(strict_types=1);

// Run against a disposable site copy paired with a separate loopback database.
// Seed an administrator named p40c3-upload-admin, category 1, and product 1
// with SKU P40C3-EDIT-FIXTURE and a stock quantity of 4.
require_once __DIR__ . '/../app/database.php';

function upload_test_assert(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function upload_test_png(int $size, int $width = 1): string
{
    $chunk = static fn(string $type, string $data): string =>
        pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
    $header = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, 1, 8, 2, 0, 0, 0));
    $pixels = $chunk('IDAT', gzcompress("\0\x81\x52\x31"));
    $end = $chunk('IEND', '');
    $padding = $size - strlen($header . $pixels . $end) - 12;
    return $header . $chunk('tEXt', "Fixture\0" . str_repeat('x', $padding - 8)) . $pixels . $end;
}

function upload_test_http(CurlHandle $http, string $url, array|string|null $post = null, string $type = ''): array
{
    curl_setopt_array($http, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POST => $post !== null,
        CURLOPT_HTTPHEADER => $type === '' ? [] : ['Content-Type: ' . $type, 'Expect:'],
    ]);
    if ($post !== null) {
        curl_setopt($http, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : $post);
    } else {
        curl_setopt($http, CURLOPT_HTTPGET, true);
    }
    $body = curl_exec($http);
    if (!is_string($body)) {
        throw new RuntimeException('HTTP request failed.');
    }
    return [(int) curl_getinfo($http, CURLINFO_RESPONSE_CODE), $body];
}

function upload_test_csrf(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([a-f0-9]{64})"/', $html, $match)) {
        throw new RuntimeException('No CSRF token in fixture page.');
    }
    return $match[1];
}

function upload_test_multipart(array $fields, string $png, string $filename = 'boundary.png'): array
{
    $boundary = 'FurnishMeFixture' . bin2hex(random_bytes(16));
    $body = '';
    foreach ($fields as $name => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"$filename\"\r\n"
        . "Content-Type: image/png\r\n\r\n" . $png . "\r\n--$boundary--\r\n";
    return [$body, 'multipart/form-data; boundary=' . $boundary];
}

function upload_test_record(PDO $pdo, string $sku): array|false
{
    $statement = $pdo->prepare('SELECT id, sku, name, slug, description, price, image_path FROM products WHERE sku = ?');
    $statement->execute([$sku]);
    return $statement->fetch();
}

function upload_test_file_count(string $site): int
{
    return count(glob($site . '/public/uploads/products/*.png'));
}

function upload_test_routes(string $origin, string $site, PDO $pdo, string $password): void
{
    $admin = curl_init();
    $guest = curl_init();
    $login = $origin . '/login.php';
    [$status, $body] = upload_test_http($admin, $login);
    upload_test_assert($status === 200, 'isolated login form');
    [$status] = upload_test_http($admin, $login, [
        'csrf_token' => upload_test_csrf($body), 'username_or_email' => 'p40c3-upload-admin',
        'password' => $password, 'login' => '1',
    ]);
    upload_test_assert($status === 302, 'real administrator login');

    $nonce = bin2hex(random_bytes(4));
    $routePath = '/admin/products/';
    $fiveMiB = 5 * 1024 * 1024;
    foreach (['create.php', 'edit.php?id=1'] as $route) {
        $edit = $route !== 'create.php';
        $page = $origin . $routePath . $route;
        [$status, $html] = upload_test_http($admin, $page);
        upload_test_assert($status === 200, "$route authenticated form");
        $fields = [
            'csrf_token' => upload_test_csrf($html),
            'category_id' => '1', 'sku' => 'P40C3-EDIT-FIXTURE',
            'name' => str_repeat('🧪', 180), 'slug' => str_repeat('x', 200),
            'description' => str_repeat('d', 65535), 'price' => '99999999.99',
            'stock_quantity' => $edit ? '4' : '0', 'stock_quantity_original' => '4',
            'is_active' => '1', 'is_featured' => '0',
        ];
        foreach ([1820, 110882, $fiveMiB, $fiveMiB + 1, 6 * 1024 * 1024] as $size) {
            if (!$edit) {
                $fields['sku'] = str_pad("UPLOAD-$nonce-$size", 50, 'X');
            }
            $fields['slug'] = str_pad("upload-$nonce-$size-" . (int) $edit, 200, 'x');
            $fields['description'] = $size === 1820 ? 'Small fixture' : str_repeat('d', 65535);
            $png = upload_test_png($size);
            [$multipart, $type] = upload_test_multipart($fields, $png);
            if ($size === $fiveMiB) {
                upload_test_assert(strlen($multipart) - $size < 70 * 1024, "$route maximum field and multipart framing budget");
                echo 'INFO ' . strlen($multipart) . " bytes with a 5 MiB image\n";
            }
            $before = upload_test_record($pdo, $fields['sku']);
            $filesBefore = upload_test_file_count($site);
            [$status] = upload_test_http($admin, $page, $multipart, $type);
            $record = upload_test_record($pdo, $fields['sku']);
            if ($size > $fiveMiB) {
                upload_test_assert($status === 413 && $record === $before && upload_test_file_count($site) === $filesBefore,
                    "$route rejects $size bytes without changing rows or files");
                continue;
            }
            $relative = $record['image_path'] ?? '';
            if ($status !== 302) {
                throw new RuntimeException("$route expected redirect for $size bytes, received $status.");
            }
            upload_test_assert(
                ($record['description'] ?? null) === $fields['description']
                && $record['name'] === $fields['name'] && $record['slug'] === $fields['slug'] && $record['price'] === $fields['price']
                && preg_match('~\Auploads/products/[a-f0-9]{32}\.png\z~', $relative) === 1
                && hash_file('sha256', "$site/public/$relative") === hash('sha256', $png),
                "$route saved $size-byte image and exact fields in MariaDB"
            );
        }
        $fields['sku'] = $edit ? 'P40C3-EDIT-FIXTURE' : "DENIED-$nonce";
        $before = upload_test_record($pdo, $fields['sku']);
        $filesBefore = upload_test_file_count($site);
        [$multipart, $type] = upload_test_multipart($fields, upload_test_png(110882));
        [$status] = upload_test_http($guest, $page, $multipart, $type);
        upload_test_assert(in_array($status, [302, 403], true), "$route denies unauthenticated upload");
        $fields['csrf_token'] = 'invalid';
        [$multipart, $type] = upload_test_multipart($fields, upload_test_png(110882));
        [$status] = upload_test_http($admin, $page, $multipart, $type);
        upload_test_assert($status === 403 && upload_test_record($pdo, $fields['sku']) === $before
            && upload_test_file_count($site) === $filesBefore, "$route denies invalid CSRF; denied requests left rows and files intact");
        [$status] = upload_test_http($admin, $page, 'missing multipart delimiters', 'multipart/form-data');
        upload_test_assert($status === 400, "$route rejects invalid multipart form");
        $fields['csrf_token'] = upload_test_csrf($html);
        foreach ([
            [substr(upload_test_png(1820), 0, 33), 'truncated.png', 'damaged, incomplete'],
            ['plain text', 'wrong.png', 'Please upload a JPEG'],
            [upload_test_png(1820, 5001), 'dimensions.png', '5000 by 5000'],
            [upload_test_png(1820), 'wrong.txt', 'file extension must match'],
        ] as [$image, $filename, $feedback]) {
            [$multipart, $type] = upload_test_multipart($fields, $image, $filename);
            [$status, $body] = upload_test_http($admin, $page, $multipart, $type);
            upload_test_assert($status === 200 && str_contains($body, $feedback)
                && upload_test_record($pdo, $fields['sku']) === $before && upload_test_file_count($site) === $filesBefore,
                "$route rejects $filename without changing rows or files");
        }
    }
    [$status] = upload_test_http($guest, $login, ['payload' => str_repeat('X', 65536)]);
    upload_test_assert($status === 413, 'ordinary form over 64 KiB rejected');
    [$multipart, $type] = upload_test_multipart([], upload_test_png(110882));
    [$status] = upload_test_http($guest, $login . '?upload=1', $multipart, $type);
    upload_test_assert($status === 413, 'multipart declaration and query cannot expand another route limit');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

try {
    $site = realpath($argv[1] ?? '') ?: '';
    $datadir = realpath($argv[2] ?? '') ?: '';
    $password = getenv('FM_UPLOAD_TEST_PASSWORD');
    $project = realpath(__DIR__ . '/..');
    $normalPath = static fn(string $path): string => rtrim(str_replace('\\', '/', $path), '/');
    if (PHP_SAPI !== 'cli' || $site === '' || $datadir === '' || $password === false || $password === ''
        || str_starts_with(strtolower($normalPath($site) . '/'), strtolower($normalPath($project) . '/'))
        || dirname($site) !== dirname($datadir)) {
        throw new RuntimeException('Use php tests/test-product-upload.php SITE DATADIR with FM_UPLOAD_TEST_PASSWORD for an isolated lab.');
    }
    $config = require $site . '/config/config.local.php';
    if (($config['DB_HOST'] ?? null) !== '127.0.0.1'
        || (int) ($config['DB_PORT'] ?? 0) <= 1024 || (int) $config['DB_PORT'] === 3306
        || !preg_match('/\Afurnishme_[a-z0-9_]+_lab\z/', $config['DB_NAME'] ?? '')) {
        throw new RuntimeException('A dedicated loopback lab configuration is required.');
    }
    $pdo = createDatabaseConnection($config);
    $identity = $pdo->query('SELECT @@port port, @@datadir datadir, DATABASE() db')->fetch();
    upload_test_assert((int) $identity['port'] === (int) $config['DB_PORT'] && $identity['db'] === $config['DB_NAME']
        && $normalPath(realpath($identity['datadir']) ?: '') === $normalPath($datadir), 'verified disposable database port, schema and datadir');

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a loopback HTTP port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $sessions = $site . '/lab-upload-sessions';
    if (!is_dir($sessions) && !mkdir($sessions, 0700)) {
        throw new RuntimeException('Could not create isolated sessions directory.');
    }
    $server = proc_open([PHP_BINARY, '-d', "session.save_path=$sessions", '-d', 'display_errors=0',
        '-d', 'post_max_size=6M', '-d', 'upload_max_filesize=5M', '-S', $address, '-t', $site . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', $site . '/lab-upload-http.log', 'a'], 2 => ['file', $site . '/lab-upload-http.log', 'a']],
        $pipes, $site, null, ['bypass_shell' => true]);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the disposable HTTP server.');
    }
    fclose($pipes[0]);
    try {
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $probe = @stream_socket_client('tcp://' . $address, $code, $error, 0.1);
            if ($probe !== false) {
                fclose($probe);
                break;
            }
            usleep(100000);
        }
        if ($attempt === 50) {
            throw new RuntimeException('Disposable HTTP server did not start.');
        }
        upload_test_routes('http://' . $address, $site, $pdo, $password);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
