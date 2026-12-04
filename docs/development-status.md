# Development status (historical)

> This milestone snapshot describes activation at the time. Follow the [installation guide](database-installation.md) for a current setup.

This project is in a focused completion pass for the agreed basic storefront scope. Commerce and contact database migrations were activated earlier; no migration commands were run in this session.

| Feature | Implementation status | Main entry point or relevant file | Concrete remaining limitation |
| --- | --- | --- | --- |
| Registration and authentication | Implemented | `public/register.php`, `public/login.php`, `public/logout.php`, `app/auth.php` | Runtime validation is limited to the current session flow and is not re-tested here. |
| Admin catalog management | Implemented | `public/admin/products/index.php`, `public/admin/categories/index.php` | Image fallback behavior depends on existing file uploads and current asset state. |
| Home and catalogue browsing | Implemented | `public/index.php`, `public/shop.php`, `public/product.php` | Live catalogue data depends on the configured local MariaDB database. |
| Cart and COD checkout | Implemented | `public/cart.php`, `public/checkout.php`, `app/cart.php` | Checkout is intentionally limited to cash-on-delivery without payment-gateway integration. |
| Customer order history and owner protection | Implemented | `public/orders.php`, `public/order.php` | Order summaries use stored snapshots and are owner-scoped; no cross-user access is allowed. |
| Account overview and profile editing | Implemented | `public/account.php`, `public/profile.php` | Username editing requires the current password; email/password changes are outside this version. |
| Contact submissions and inbox | Implemented | `public/contact.php`, `public/admin/messages/index.php`, `app/contact.php` | Review workflow is admin-only and does not send email delivery notifications. |
| Installation and migrations | Implemented | `scripts/install.php`, `scripts/migrate-orders.php`, `scripts/migrate-contact.php`, `docs/database-installation.md` | Migration activation was completed earlier; check an existing database before re-running additive migration scripts. |

- Account username updates require the current password for verification.
- Login now rejects ambiguous username/email matches without preferring one account, while registration and profile updates check both username and email columns for conflicts.
- Category name and slug validation now respect the database limits with controlled duplicate/save errors, and nested bundled catalogue image paths are accepted alongside uploads and top-level static assets.
- Order summaries intentionally use historical purchase data to preserve product names, SKUs, prices, and totals.
- Development and QA databases were left unchanged during this task; no new uniqueness guarantee or runtime application flow was introduced here.
