<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }

// Every worker runs against copied helpers and synthetic configuration, never local config.
if (($argv[1] ?? '') === 'worker') {
    $root = $argv[2];
    ini_set('session.save_path', $root . '/sessions');
    require $root . '/app/session.php';
    require $root . '/app/abuse.php';
    require $root . '/app/csrf.php';
    require $root . '/app/password_policy.php';
    $case = $argv[3];
    function check(bool $ok, string $label): void { if (!$ok) { throw new RuntimeException($label); } }
    if ($case === 'counter') {
        exit(abuse_consume($root . '/limits', [['parallel', 1000, 900]], 100) === 0 ? 0 : 1);
    }
    if ($case === 'urls') {
        check(app_url('shop.php?q=https://a.test\\b&v=%2F#x') === '/shop.php?q=https://a.test\\b&v=%2F#x', 'suffix changed');
        app_url('index.php');
        check(($GLOBALS['config_loads'] ?? 0) === 1, 'configuration loaded more than once');
        foreach (['../x', '/a/%2e%2e/x', '//host/x', 'https://host', "a\r\nb", '%252e%252e/x', 'a/%5cx', '/a b', '%00'] as $bad) {
            try { app_url($bad); throw new LogicException('accepted invalid path'); } catch (RuntimeException $e) {
                if ($e instanceof LogicException) { throw $e; }
            }
        }
        check(verification_password_valid('old') && !verification_password_valid("old\0x") && !verification_password_valid(str_repeat('x', 4097)), 'password compatibility');
    } elseif ($case === 'missing-config') {
        unlink($root . '/config/config.local.php');
        try { app_config(); throw new LogicException('missing configuration accepted'); }
        catch (RuntimeException $e) { if ($e instanceof LogicException) { throw $e; } }
    } elseif ($case === 'prefix') {
        check(app_url('order.php?id=1#receipt') === '/furnishme/order.php?id=1#receipt', 'prefix mismatch');
        app_session_start(app_config());
        check(session_get_cookie_params()['path'] === '/furnishme/', 'prefix cookie scope');
        session_abort();
    } elseif ($case === 'limits') {
        $dir = $root . '/sequential';
        check(abuse_consume($dir, [['a', 2, 10]], 100) === 0, 'first attempt');
        check(abuse_consume($dir, [['a', 2, 10]], 100) === 0, 'second attempt');
        check(abuse_consume($dir, [['a', 2, 10]], 100) === 10, 'cross-session limit');
        check(abuse_consume($dir, [['a', 2, 10]], 111) === 0, 'expiration');
        try { abuse_consume(__FILE__, [['x', 1, 10]]); throw new LogicException('storage failure accepted'); }
        catch (RuntimeException $e) { if ($e instanceof LogicException) { throw $e; } }
    } else {
        if (in_array($case, ['rotation-fail', 'write-fail', 'auth-write-fail', 'destroy-fail'], true)) {
            $handler = new class($case) extends SessionHandler {
                public bool $failDestroy = false;
                private int $writes = 0;
                public function __construct(private string $case) {}
                public function write(string $id, string $data): bool {
                    ++$this->writes;
                    return ($this->case === 'write-fail' || ($this->case === 'auth-write-fail' && $this->writes === 2)) ? false : parent::write($id, $data);
                }
                public function destroy(string $id): bool { return ($this->case === 'rotation-fail' || $this->failDestroy) ? false : parent::destroy($id); }
            };
            session_set_save_handler($handler, true);
        }
        if ($case === 'init-fail') { ini_set('session.save_path', $root . '/absent'); }
        $failed = false;
        try {
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            if ($case === 'https') { $_SERVER['HTTPS'] = 'on'; }
            app_session_start(app_config());
            if ($case === 'init-fail') { throw new LogicException('initialization failure accepted'); }
            check(session_get_cookie_params()['secure'] === ($case === 'https')
                && session_get_cookie_params()['httponly'] && session_get_cookie_params()['samesite'] === 'Lax', 'cookie attributes');
            $_SESSION['cart'] = [5 => 2];
            $_SESSION['cart_revision'] = 3;
            $csrf = csrf_token();
            $oldId = session_id();
            $user = ['id' => 1, 'username' => 'Synthetic', 'email' => 'fixture@example.test', 'role' => 'customer'];
            app_session_login($user);
            if (in_array($case, ['rotation-fail', 'write-fail', 'auth-write-fail'], true)) { throw new LogicException('session failure accepted'); }
            check(session_id() !== $oldId && $_SESSION['cart'] === [5 => 2] && $_SESSION['cart_revision'] === 3 && !csrf_verify($csrf), 'guest transition');
            $_SESSION['checkout_intent'] = ['user_id' => 1, 'token' => 'synthetic'];
            app_session_persist();
            check(isset($_SESSION['checkout_intent']), 'same-account persistence lost intent');
            app_session_login(array_replace($user, ['id' => 2]));
            check(!isset($_SESSION['cart'], $_SESSION['checkout_intent']), 'identity switch leaked state');
            if (in_array($case, ['expire', 'absolute-expire'], true)) {
                $_SESSION[$case === 'expire' ? '_last_seen' : '_auth_started'] = time() - ($case === 'expire' ? 1801 : 28801);
                app_session_start(app_config());
                check(!isset($_SESSION['user_id']), 'expired identity survived');
            } else {
                $authenticatedId = session_id();
                if ($case === 'destroy-fail') { $handler->failDestroy = true; }
                app_session_end();
                if ($case === 'destroy-fail') { throw new LogicException('destruction failure accepted'); }
                session_id($authenticatedId);
                app_session_start(app_config());
                check(!isset($_SESSION['user_id']), 'old logout session authenticated');
            }
        } catch (SessionUnavailable $e) { $failed = true; }
        check($failed === in_array($case, ['init-fail', 'rotation-fail', 'write-fail', 'auth-write-fail', 'destroy-fail'], true), 'wrong failure outcome');
        if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); }
    }
    exit(0);
}

$root = sys_get_temp_dir() . '/furnishme-foundation-' . bin2hex(random_bytes(8));
mkdir($root . '/app', 0700, true); mkdir($root . '/config'); mkdir($root . '/sessions');
$worker = [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr',
    '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', __FILE__, 'worker', $root];
try {
    foreach (['config', 'url', 'session', 'csrf', 'abuse', 'password_policy'] as $file) {
        copy(__DIR__ . '/../app/' . $file . '.php', $root . '/app/' . $file . '.php');
    }
    $config = '<?php $GLOBALS["config_loads"] = ($GLOBALS["config_loads"] ?? 0) + 1; return ["APP_BASE_PATH" => ""];';
    file_put_contents($root . '/config/config.local.php', $config);
    foreach (['urls', 'limits', 'normal', 'https', 'expire', 'absolute-expire', 'init-fail', 'rotation-fail', 'write-fail', 'auth-write-fail', 'destroy-fail', 'prefix', 'missing-config'] as $case) {
        if ($case === 'prefix') { file_put_contents($root . '/config/config.local.php', str_replace('=> ""', '=> "/furnishme"', $config)); }
        $p = proc_open([...$worker, $case], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        fclose($pipes[0]);
        if (proc_close($p) !== 0) { throw new RuntimeException('FAIL ' . $case); }
        echo 'PASS ' . $case . "\n";
    }
    $workers = [];
    for ($i = 0; $i < 16; ++$i) {
        $workers[] = proc_open([...$worker, 'counter'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        fclose($pipes[0]);
    }
    foreach ($workers as $p) { if (proc_close($p) !== 0) { throw new RuntimeException('Concurrent counter failed.'); } }
    $rows = json_decode(file_get_contents($root . '/limits/limits.json'), true);
    if (array_values($rows)[0]['count'] !== 16) { throw new RuntimeException('Lost counter update.'); }
    echo "PASS 16 concurrent counter updates\n";
} finally {
    $resolved = realpath($root);
    if ($resolved !== false && dirname($resolved) === realpath(sys_get_temp_dir()) && str_starts_with(basename($resolved), 'furnishme-foundation-')) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
        rmdir($resolved);
    }
}
