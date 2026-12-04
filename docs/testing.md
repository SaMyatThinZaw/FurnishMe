# Testing FurnishMe

Run the commands from the repository root with 64-bit PHP. Set
`error_reporting=-1` to keep PHP diagnostics visible. Use PHP 8.2 and 8.5
when checking cross-version compatibility. Classes below describe what each
test actually exercises.

## A. Offline logic and fixture contracts

These commands use local source or synthetic data and open no database
connection. The foundation suite uses its own temporary configuration,
sessions and counter files. Its intentional session-write failures emit warnings.
Enable GD with JPEG, PNG and WebP in the CLI configuration inherited by the
catalogue suite and its decoder subprocess.

```powershell
php -d error_reporting=-1 tests/test-cashbook-core.php
php -d error_reporting=-1 tests/test-cashbook-http.php
php -d error_reporting=-1 tests/test-cashbook-money.php
php -d error_reporting=-1 tests/test-cashbook-posting.php
php -d error_reporting=-1 tests/test-cashbook-reporting.php
php -d error_reporting=-1 tests/test-cashbook-schema.php
php -d error_reporting=-1 tests/test-catalogue-validation.php
php -d error_reporting=-1 tests/test-checkout-cart-intents.php
php -d error_reporting=-1 tests/test-foundation-security.php
php -d error_reporting=-1 tests/test-order-refunds.php
php -d error_reporting=-1 tests/test-stock-adjustments.php list
php -d error_reporting=-1 tests/test-stock-adjustments.php schema-sql schema
php -d error_reporting=-1 tests/test-stock-adjustments.php schema-sql migration
```

The following recovery suite requires Node.js and exercises simulated JavaScript
request recovery using fixture DOM and network stand-ins; it does not run a real
browser or connect to MariaDB.

```powershell
node --test tests/test-cart-request-recovery.mjs
```

Cashbook HTTP, posting and reporting use PDO stand-ins. Their coverage
includes caller contracts and simulated database responses. Real MariaDB
constraints and locking need the isolated integration tests.

## B. Isolated loopback HTTP

These suites copy source into temporary fixtures. Their servers bind to
loopback and use generated fixture configuration and PDO stand-ins. Enable
the cURL extension for Stock Admin UI.

```powershell
php -d error_reporting=-1 tests/test-cashbook-ui.php
php -d error_reporting=-1 tests/test-stock-admin-ui.php
```

The delivery envelope regression requires Python 3 and a PHP CLI executable.
It runs a temporary loopback PHP server and the real size gate without a database;
pass the PHP executable path when it is not on `PATH`.

```powershell
python tests/test-delivery-envelope.py C:/xampp/php/php.exe
```

## C. Disposable MariaDB integration

Use a fresh loopback-only MariaDB instance with a separate data directory,
credentials and synthetic rows. Verify its port, canonical data directory,
database name and grants before writes. Only operate on the named fixture.

- **Delivery and concurrency.** Copy the project to a disposable workspace and
  create that copy's `config/config.local.php` with the verified lab settings.
  Run `php -d error_reporting=-1 tests/test-order-delivery.php --isolated`
  **from the clone**. The provisioner must be able to create and drop the
  harness's random `furnishme_delivery_test_*` schema and observe InnoDB lock
  waits. The launcher without `--isolated` prints usage without opening configuration.
- **Stock adjustments.** In the lab, provision an empty database such as
  `furnishme_stock_test_demo` with the DDL rendered by one of the Class A
  `schema-sql` commands. Use separate databases for the two variants. Set the
  five `FM_TEST_DB_HOST`, `FM_TEST_DB_PORT`, `FM_TEST_DB_NAME`,
  `FM_TEST_DB_USER`, and `FM_TEST_DB_PASSWORD` variables for the restricted
  fixture account and run `php tests/test-stock-adjustments.php check-config`.
  Then run
  `php -d error_reporting=-1 tests/test-stock-adjustments.php run --ack-disposable=furnishme_stock_test_demo`.
  The acknowledgment must match the configured name. See
  `php tests/test-stock-adjustments.php --help` for exact grants and the
  special-name guard. The normal prefix avoids reading application config.
- **Product upload (also B).** Provision a sibling `site` and `data`
  directory in the lab. Provision synthetic administrator `p40c3-upload-admin`,
  category ID 1 and product ID 1 with SKU `P40C3-EDIT-FIXTURE` and stock 4.
  Configure the site with the restricted web runtime login. Set `FM_UPLOAD_TEST_PASSWORD`
  to the synthetic administrator password in the process environment. Run
  `php -d error_reporting=-1 tests/test-product-upload.php C:/Labs/furnishme/site C:/Labs/furnishme/data`
  with the actual disposable paths. The harness verifies the loopback port, lab
  schema and data directory before writing and starts its own HTTP server.

## D. Browser verification

These are the Class B suites with a Chromium executable argument. Use a
local installation of Chrome or Chromium and the dedicated fixture profiles
created by the harnesses.

```powershell
php -d error_reporting=-1 tests/test-cashbook-ui.php 'C:/Program Files/Google/Chrome/Application/chrome.exe'
php -d error_reporting=-1 tests/test-stock-admin-ui.php 'C:/Program Files/Google/Chrome/Application/chrome.exe'
```

## E. Historical Cashbook provisioning

These commands have their own exact target and provisioning gates. They are
for a separately verified fresh fixture instance at the endpoint the
harness expects, or the exact preserved fixture for reporting resume.
The historical default is `127.0.0.1:3306`. Use their help and missing-opt-in
paths to inspect invocation safely when another server owns that endpoint.
Provide fixture credentials in the process environment.

| Entry point | Exact historical invocation and credential variable |
| --- | --- |
| `test-cashbook-live.php` | `php -d error_reporting=-1 tests/test-cashbook-live.php --fresh-local` with `CASHBOOK_LIVE_PROVISION_PASSWORD`. Use `--empty-root-password` only for a verified fixture provisioner with an empty password. |
| `test-cashbook-corrections-live.php` | `php -d error_reporting=-1 tests/test-cashbook-corrections-live.php --fresh-local` with `CASHBOOK_LIVE_PROVISION_PASSWORD`. The same explicit empty-password option applies. |
| `test-cashbook-reporting-live.php` | `php tests/test-cashbook-reporting-live.php --help` lists exact `--provision=127.0.0.1:3306/furnishme_cashbook_test_p13f_reporting`, `--preflight=127.0.0.1:3306/furnishme_cashbook_test_p13f_reporting`, and `--resume=127.0.0.1:3306/furnishme_cashbook_test_p13f_reporting` options. Set `CASHBOOK_P13F_PROVISION_PASSWORD`. For resume, supply the three additional fixture passwords named in help. |

`tests/fixtures/` holds support code and synthetic data. Keep installation and
migration commands under `scripts/` for explicit operational use.
