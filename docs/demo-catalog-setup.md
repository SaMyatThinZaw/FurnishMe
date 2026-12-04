# FurnishMe demonstration catalogue reference

Use the [assessment installation profile](database-installation.md) for a new site.

The assessment installer verifies all 35 catalogue image paths before reporting
success. This release includes the complete set at the required paths, with
neutral placeholders for restricted original files. Install directly into an
empty schema using the bundled assets. The `base` profile has 12 different
listings and uses the built-in missing-image display. See the
[image credits and restrictions](image-credits.md).

## Historical manual seed procedure

This reference documents the standalone seed and its guard. The installer profile is the supported assessment workflow.

This standalone seed reproduces the current 35-product demonstration catalogue
from the local FurnishMe database. It is separate from the sample catalogue
used by the existing fresh-install installer.

> **Never run this seed blindly on a populated working database.** Use only a
> newly created, disposable database. Do not use the project database that
> contains data you want to keep.

## Requirements and import order

- FurnishMe's project context targets PHP 8.2 with PDO MySQL. The C2
  verification harness ran on PHP CLI 8.5.0 with PDO MySQL; that does not
  certify the application under PHP 8.5.
- The schema documents MariaDB 10.4 compatibility. C2 used MariaDB 10.4.32
  and its bundled `mysql.exe` client (10.4.32); older MariaDB releases were
  not tested.
- The application schema from `database/schema.sql`.

The schema must be imported first. This file then creates five categories and
35 products. Do not import `database/seed.sql` into the same database: that is
the existing installer sample seed (five categories and 12 older sample
products), and its category slugs conflict with this catalogue.

Before the assessment profile was added, the installer used only
`database/seed.sql`. For the historical manual procedure, create a new,
empty database and import the schema and this seed manually. C2 verified this
order in the isolated `furnishme_seed_qa_c2` database, which is separate from
the working database and has been left in place for review. For a separate
demo database, from the repository root in PowerShell (replace `DB_USER` with
the account for that disposable database):

Adjust the `mysql.exe` path if XAMPP is installed in a different location.

```powershell
& 'C:\xampp\mysql\bin\mysql.exe' -u DB_USER -p -e "CREATE DATABASE furnishme_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
& 'C:\xampp\mysql\bin\mysql.exe' --default-character-set=utf8mb4 -u DB_USER -p --database=furnishme_demo --execute='SELECT DATABASE();'
cmd.exe /d /c '""C:\xampp\mysql\bin\mysql.exe" --default-character-set=utf8mb4 -u DB_USER -p --database=furnishme_demo < "database\schema.sql""'
& 'C:\xampp\mysql\bin\mysql.exe' --default-character-set=utf8mb4 -u DB_USER -p --database=furnishme_demo --execute='SELECT DATABASE();'
cmd.exe /d /c '""C:\xampp\mysql\bin\mysql.exe" --default-character-set=utf8mb4 -u DB_USER -p --database=furnishme_demo < "database\seeds\furnishme_demo_catalog.sql""'
```

Configure a separate local FurnishMe database connection before using the
application with that demo database. Do not point the project at a populated
working database. C2 verified the schema and demo-seed imports in an isolated
database; it did not run the main installer, provision an administrator, or
test the complete application startup or browser flow.

## Conflict behavior

The seed requires both `categories` and `products` to be empty. It uses a
temporary check constraint as a guard; if either table already has rows, the
guard insert fails and neither catalogue insert is allowed to insert data.
Stop on that error; do not continue a partially failed import in the same SQL
session. The seed contains no `REPLACE`, `UPDATE`, or duplicate-key update
behavior. Category relationships use category slugs, not fixed numeric IDs.
The schema's unique category-slug, product-SKU, and product-slug indexes
remain in force as additional conflict checks.

For a read-only preflight, this seed's SKUs use the `FM-CAT-` prefix; any
matching rows are conflicts. Existing category slugs can be checked the same
way:

```sql
SELECT sku FROM products WHERE sku LIKE 'FM-CAT-%' ORDER BY sku;

SELECT slug
FROM categories
WHERE slug IN ('sofas', 'desks', 'side-tables', 'office-chairs', 'wardrobes')
ORDER BY slug;
```

The seed's empty-catalogue guard is stricter than these checks: it refuses to
seed if either catalogue table contains any rows.

## Expected result and image check

After a successful import, the disposable database has five categories and
35 seeded products: six in Desks, seven each in Office Chairs, Sofas, and
Wardrobes, and eight in Side Tables. Each seeded product is active; featured
status, stock, descriptions, price, SKU, and image path match the source
catalogue.

Image paths are relative to `public/`, for example
`static/catalog/products/sofas/fm-sof-001-sofa-living-room.jpg`. The seed
references only canonical paths under `public/static/catalog/products/`; it
does not use `image-import-staging/` or `public/uploads/products/`. To check
the files after checkout, confirm each referenced path exists beneath
`public/`, for example:

```powershell
Test-Path .\public\static\catalog\products\sofas\fm-sof-001-sofa-living-room.jpg
```

For an automated read-only path audit, configure FurnishMe to use the
disposable demo database and run `php .\scripts\audit-product-images.php`.

## Deliberate exclusions

This catalogue seed inserts no users, passwords, customer information,
addresses, cart sessions, orders, payments, session tokens, or other records.
It does not include credentials or machine-specific paths. The only table it
creates is a session-scoped temporary guard; it does not create persistent
tables or alter the application schema.
