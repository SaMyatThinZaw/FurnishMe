# Database privileges

FurnishMe uses a limited web runtime login and separate maintenance credentials. The profile below passed fresh installation, schema inspection, application workflows, and permission checks on an isolated MariaDB **10.4.32** instance with binary logging off. Revalidate the profile on the MariaDB version and topology chosen for hosting.

The [Docker guide](docker-installation.md) describes the isolated local
provisioning procedure for MariaDB 11.4.14. It applies the runtime matrix
below and uses temporary schema-scoped installer grants on the dedicated
empty database. Finalization locks the installer and keeps only its three
table-level trigger grants.

## Web runtime

Use one application schema and restrict the login to the application host. The table below lists the verified table grants and the columns named in column grants. Both customer and administrator web routes use this runtime principal. Application authorization still controls which routes a session can use.

| Table | Read | Insert columns | Update columns | Delete |
| --- | --- | --- | --- | --- |
| `users` | `SELECT` | `username`, `email`, `password_hash` | `username`, `updated_at` | |
| `categories` | `SELECT` | `name`, `slug`, `description` | `name`, `slug`, `description`, `is_active` | `DELETE` |
| `products` | `SELECT` | `category_id`, `sku`, `name`, `slug`, `description`, `price`, `stock_quantity`, `image_path`, `is_active`, `is_featured` | Same as insert | `DELETE` |
| `contact_messages` | `SELECT` | `sender_name`, `sender_email`, `phone_number`, `subject`, `message_body`, `status`, `created_at`, `updated_at` | `status`, `updated_at` | |
| `orders` | `SELECT` | `order_reference`, `user_id`, `recipient_name`, `phone_number`, `delivery_address`, `delivery_notes`, `currency`, `order_total`, `payment_method`, `status`, `checkout_token` | `recipient_name`, `phone_number`, `delivery_address`, `delivery_notes`, `status` | |
| `order_items` | `SELECT` | `order_id`, `product_id`, `product_name`, `sku`, `unit_price`, `quantity`, `line_total` | | |
| `order_payments` | `SELECT` | `order_id`, `receipt_reference`, `amount`, `currency`, `payment_method`, `recorded_by`, `paid_at` | | |
| `order_refunds` | `SELECT` | `payment_id`, `operation_id`, `recorded_by`, `reason`, `amount`, `currency`, `paid_out_at_utc` | | |
| `stock_movements` | `SELECT` | `product_id`, `actor_user_id`, `product_name`, `sku`, `actor_username`, `delta`, `quantity_before`, `quantity_after`, `reason`, `reference`, `operation_id`, `request_hash`, `origin` | | |
| `cashbooks` | `SELECT` on `id`, `currency`, `business_timezone`, `start_date`, `start_at_utc` | | | |
| `cashbook_entries` | | | | |

Grant `SHOW VIEW` on the application schema. With the table grants alone, MariaDB 10.4.32 exposed stock CHECK names while hiding their expressions in `information_schema.CHECK_CONSTRAINTS`. `SHOW VIEW` on `stock_movements` alone had the same result. Schema-scoped `SHOW VIEW` exposed the expressions and let the stock compatibility gate return `ready`. This grant can expose view definitions within the named schema. Keep unrelated views and data in other schemas.

Use the table grants without inherited roles, `WITH GRANT OPTION`, global administrative grants, runtime DDL, or runtime `TRIGGER`. The active Cash Activity view reads the tracking header in `cashbooks` and records in `orders`, `order_payments` and `order_refunds`. The runtime leaves the historical `cashbook_entries` table inaccessible.

## Installer, maintenance and trigger definer

| Operation | Tested privileges and scope |
| --- | --- |
| Fresh `scripts/install.php install` against an empty DBA-provisioned schema | `CREATE` and `SELECT` on the eleven named tables above. `INSERT` on `categories` and `products` for the standard seed. `TRIGGER` on `cashbooks`, `cashbook_entries` and `order_refunds`. These grants installed all 15 foreign keys without an extra `REFERENCES` grant in this setup. |
| Assessment profile | Same installer grants plus `CREATE TEMPORARY TABLES` on the dedicated schema for the seed's empty-catalogue guard. Revoke the temporary privilege after setup. |
| First `scripts/create-admin.php create` | Add `INSERT (username, email, password_hash, role, is_active)` on `users` to the maintenance login with `SELECT` on `users`. The application runtime remains unable to write role and activation fields. |
| Read-only stock provenance and Cashbook migration checks after install | Application-schema `SHOW VIEW` plus existing table `SELECT` for metadata. The Cashbook checker also uses `TRIGGER` on `cashbooks` and `cashbook_entries` to inspect definitions and requires the reviewed trigger creation settings. Use `scripts/migrate-stock-movements.php check-provenance` and the explicit target arguments in `scripts/migrate-cashbook.php --help`. |
| Retain the six trigger definitions | The installer created them using its current MariaDB user as definer. Preserve that identity with `TRIGGER` on the three trigger tables. The isolated probe confirmed all six still reject mutations after the definer login was locked and its other maintenance grants were revoked. |

Use a private maintenance checkout for the local PHP configuration that drives the installer, first-admin and stock scripts. The Cashbook migration runner takes an explicit target and separate credentials. Load them from the operator's private credential store and use its `check` mode to inspect the live definitions. Verify definer, SQL mode, charset and collations before maintenance. A subsequent migration can use a separate reviewed login, with privileges for its exact tables and operations. Keep any account referenced by an installed trigger until an approved DBA change replaces its definitions and verifies enforcement.

Stock provenance and Cashbook migration **checks** passed on the freshly installed canonical schema. Historical `apply` paths and the installer path that creates the schema were outside this verification. Validate the particular migration and its required `CREATE` or `ALTER` on a copy of the matching baseline first. Binary logging can impose additional restrictions on trigger creation. Check the target policy with the DBA and keep those privileges out of the web account. [MariaDB GRANT](https://mariadb.com/docs/server/reference/sql-statements/account-management-sql-statements/grant) · [MariaDB SHOW CREATE TRIGGER](https://mariadb.com/docs/server/reference/sql-statements/administrative-sql-statements/show/show-create-trigger) · [MariaDB binary log settings](https://mariadb.com/docs/server/ha-and-performance/standard-replication/replication-and-binary-log-system-variables)

## Provisioning example

The schema and login names below are placeholders. Replace each host with the actual permitted application or maintenance origin. Set unique secrets through the DBA's private interface and store the runtime secret in the private `config/config.local.php` outside the web root. Keep passwords out of committed files, command histories, and grant evidence.

```sql
CREATE DATABASE furnishme_app CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'furnishme_installer'@'127.0.0.1' IDENTIFIED BY '<installer-secret>';
CREATE USER 'furnishme_runtime'@'127.0.0.1' IDENTIFIED BY '<runtime-secret>';

GRANT CREATE, SELECT ON furnishme_app.users TO 'furnishme_installer'@'127.0.0.1';
GRANT CREATE, SELECT, INSERT ON furnishme_app.categories TO 'furnishme_installer'@'127.0.0.1';
GRANT CREATE, SELECT, TRIGGER ON furnishme_app.cashbooks TO 'furnishme_installer'@'127.0.0.1';

GRANT SHOW VIEW ON furnishme_app.* TO 'furnishme_runtime'@'127.0.0.1';
GRANT SELECT, INSERT (username, email, password_hash), UPDATE (username, updated_at)
  ON furnishme_app.users TO 'furnishme_runtime'@'127.0.0.1';
GRANT SELECT (id, currency, business_timezone, start_date, start_at_utc)
  ON furnishme_app.cashbooks TO 'furnishme_runtime'@'127.0.0.1';
```

Repeat the installer patterns for each applicable table before running the supported installer against the new empty database. Issue one runtime statement per table with a nonempty grant in the runtime matrix after installation. After first-admin setup and maintenance checks, separate the credentials used by the web app from the maintenance login. For a definer shaped like the tested installer, have the DBA revoke its temporary schema/data grants, retain the three table `TRIGGER` grants, lock interactive login, and verify independent trigger enforcement.

## Verification before deployment

1. On a disposable target matching the host configuration, verify endpoint, database identity, version and expected authentication host. Test the standard installer and inspect the eleven InnoDB tables, seed counts, declared indexes, foreign keys, CHECKs and all six trigger definitions. Use the intended time zone and SQL modes in acceptance tests.
2. Open a fresh runtime connection. Check `CURRENT_USER()`, `CURRENT_ROLE()`, `SHOW GRANTS`, and `information_schema.APPLICABLE_ROLES`. Compare the exact table and column grants and verify that roles and grant delegation are absent. Grant output can contain authentication details. Record only privilege names and object scopes in shared logs or reports.
3. Confirm commerce and stock readiness, contact/payment/refund availability, and Cash Activity access. Exercise registration and role reload, catalogue maintenance, checkout, delivery edits, cancellation, payment, refund, stock adjustment, and a receipt read. Use two connections to check row contention and prove that a denied movement insert rolls back the associated stock update.
4. In the disposable schema, expect permission errors for DDL, a separate synthetic schema read, account creation or grant delegation, role/activation changes, order amount/item edits, payment/refund/movement mutations, tracking header writes, and access to `cashbook_entries`. Test immutable triggers independently with a temporary probe that has `SELECT`, `UPDATE` and `DELETE` on the three disposable trigger tables. The expected trigger result is SQLSTATE `45000`, distinct from runtime permission denials.
5. Verify the public-only web root, HTTPS and private error logs on the authorized deployment target. Confirm the active runtime credential and current Cash Activity boundary before cutover. Avoid replaying destructive denial probes on application records.
