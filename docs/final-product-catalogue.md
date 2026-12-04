# FurnishMe Final Product Catalogue Proposal

**Status:** Proposal for review only
**Prepared:** 2026-10-31
**Scope:** 35 proposed new records; no database or application changes

All prices and stock quantities in this proposal are **fictional demo values
for review**, not verified prices, inventory, or purchasing commitments. Prices
are shown in USD, matching the order schema's default currency. Product names
and descriptions are limited to what the approved images and mapping identify;
they do not assert brands, materials, dimensions, or unverified technical
features. Proposed records are active. Featured status is not requested and
would use the product-create form's default of `0` (not featured).

## Proposed records

`image_path` values are the exact database paths from
`image-import-staging/FurnishMe_Catalog_35_Ready/image-mapping.csv` in the original import workspace.
Product IDs are omitted because the database assigns them automatically.

| # | Proposed product name | Proposed SKU | Slug | Category (ID — name) | Exact image_path | Fictional demo price (USD) | Fictional demo stock | Short description | Active |
|---:|---|---|---|---|---|---:|---:|---|---|
| 1 | Living-Room Sofa | `FM-CAT-SOF-001` | `fm-cat-sof-001-living-room-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-001-sofa-living-room.jpg` | $799.00 | 8 | Sofa pictured in a living-room setting. | Yes (`1`) |
| 2 | Grey Sectional Sofa | `FM-CAT-SOF-002` | `fm-cat-sof-002-grey-sectional-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-002-grey-sectional-sofa.jpg` | $1,199.00 | 5 | Grey sectional sofa pictured in an interior. | Yes (`1`) |
| 3 | Grey Upholstered Sofa | `FM-CAT-SOF-003` | `fm-cat-sof-003-grey-upholstered-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-003-grey-upholstered-sofa.jpg` | $899.00 | 7 | Grey upholstered sofa pictured in a room setting. | Yes (`1`) |
| 4 | Blush-Tone Sofa | `FM-CAT-SOF-004` | `fm-cat-sof-004-blush-tone-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-004-pink-beige-sofa.jpg` | $949.00 | 6 | Pink-beige sofa pictured with a foreground table. | Yes (`1`) |
| 5 | Tufted Sofa | `FM-CAT-SOF-005` | `fm-cat-sof-005-tufted-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-005-tufted-sofa.jpg` | $1,099.00 | 4 | Sofa with a tufted appearance. | Yes (`1`) |
| 6 | Green Upholstered Sofa | `FM-CAT-SOF-006` | `fm-cat-sof-006-green-upholstered-sofa` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-006-green-upholstered-sofa.jpg` | $999.00 | 6 | Green upholstered sofa pictured in a room setting. | Yes (`1`) |
| 7 | Sofa in Bedroom Setting | `FM-CAT-SOF-007` | `fm-cat-sof-007-sofa-bedroom-setting` | 1 — Sofas | `static/catalog/products/sofas/fm-sof-007-sofa-bedroom-setting.jpg` | $799.00 | 5 | Sofa pictured in a bedroom; the sofa is not the primary focus of the image. | Yes (`1`) |
| 8 | White Workstation Desk | `FM-CAT-DSK-001` | `fm-cat-dsk-001-white-workstation-desk` | 2 — Desks | `static/catalog/products/desks/fm-dsk-001-white-workstation-desk.jpg` | $429.00 | 8 | White desk pictured in a workstation setting. | Yes (`1`) |
| 9 | White Table in Interior Setting | `FM-CAT-DSK-002` | `fm-cat-dsk-002-white-table-interior` | 2 — Desks | `static/catalog/products/desks/fm-dsk-002-white-table.jpg` | $249.00 | 10 | White table pictured indoors; confirm desk use before publication. | Yes (`1`) |
| 10 | White Writing Desk | `FM-CAT-DSK-003` | `fm-cat-dsk-003-white-writing-desk` | 2 — Desks | `static/catalog/products/desks/fm-dsk-003-white-writing-desk.jpg` | $329.00 | 7 | White writing desk pictured in an interior. | Yes (`1`) |
| 11 | Compact Workstation Desk | `FM-CAT-DSK-004` | `fm-cat-dsk-004-compact-workstation-desk` | 2 — Desks | `static/catalog/products/desks/fm-dsk-004-compact-workstation.jpg` | $449.00 | 6 | Compact desk pictured in a workstation setting. | Yes (`1`) |
| 12 | Office Desk in Work Setting | `FM-CAT-DSK-005` | `fm-cat-dsk-005-office-desk-work-setting` | 2 — Desks | `static/catalog/products/desks/fm-dsk-005-adjustable-office-desk.jpg` | $549.00 | 5 | Office desk pictured in a work setting. | Yes (`1`) |
| 13 | Wood-Tone Work Desk | `FM-CAT-DSK-006` | `fm-cat-dsk-006-wood-tone-work-desk` | 2 — Desks | `static/catalog/products/desks/fm-dsk-006-wood-work-desk.jpg` | $399.00 | 8 | Work desk with a wood-tone appearance. | Yes (`1`) |
| 14 | Wood-Tone Writing Desk | `FM-CAT-DSK-007` | `fm-cat-dsk-007-wood-tone-writing-desk` | 2 — Desks | `static/catalog/products/desks/fm-dsk-007-wood-writing-desk.jpg` | $349.00 | 7 | Writing desk with a wood-tone appearance. | Yes (`1`) |
| 15 | Yellow Bistro Table | `FM-CAT-TBL-001` | `fm-cat-tbl-001-yellow-bistro-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-001-yellow-bistro-table.jpg` | $169.00 | 8 | Yellow table pictured in an outdoor cafe setting. | Yes (`1`) |
| 16 | Small Sofa-Side Table | `FM-CAT-TBL-002` | `fm-cat-tbl-002-small-sofa-side-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-002-small-sofa-side-table.jpg` | $119.00 | 12 | Small table pictured beside a sofa. | Yes (`1`) |
| 17 | Round Bedside Table | `FM-CAT-TBL-003` | `fm-cat-tbl-003-round-bedside-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-003-bedside-round-table.jpg` | $139.00 | 10 | Round table pictured beside a bed. | Yes (`1`) |
| 18 | Wood-Tone Accent Table | `FM-CAT-TBL-004` | `fm-cat-tbl-004-wood-tone-accent-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-004-wood-accent-table.jpg` | $179.00 | 7 | Accent table with a wood-tone appearance. | Yes (`1`) |
| 19 | Small Round Side Table | `FM-CAT-TBL-005` | `fm-cat-tbl-005-small-round-side-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-005-small-round-table.jpg` | $129.00 | 10 | Small round table pictured in an interior. | Yes (`1`) |
| 20 | Tall Accent Table | `FM-CAT-TBL-006` | `fm-cat-tbl-006-tall-accent-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-006-tall-accent-table.jpg` | $199.00 | 6 | Tall accent table pictured in an interior. | Yes (`1`) |
| 21 | White Outdoor Table | `FM-CAT-TBL-007` | `fm-cat-tbl-007-white-outdoor-table` | 3 — Side Tables | `static/catalog/products/side-tables/fm-tbl-007-white-outdoor-table.jpg` | $149.00 | 8 | White table pictured outdoors; the image is identified as a cafe-table scene in the mapping. | Yes (`1`) |
| 22 | Black Mesh Office Chair | `FM-CAT-CHR-001` | `fm-cat-chr-001-black-mesh-office-chair` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-001-black-mesh-office-chair.jpg` | $299.00 | 8 | Black mesh office chair pictured in a room setting. | Yes (`1`) |
| 23 | Orange Chair | `FM-CAT-CHR-002` | `fm-cat-chr-002-orange-chair` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-002-orange-swivel-chair.jpg` | $249.00 | 6 | Orange chair; the mapping flags its office use for confirmation. | Yes (`1`) |
| 24 | White Office Chair | `FM-CAT-CHR-003` | `fm-cat-chr-003-white-office-chair` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-003-white-office-chair.jpg` | $229.00 | 8 | White office chair pictured in a room setting. | Yes (`1`) |
| 25 | Black Office Chair at Workstation | `FM-CAT-CHR-004` | `fm-cat-chr-004-black-office-chair-workstation` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-004-black-office-chair-workstation.jpg` | $279.00 | 7 | Black office chair pictured at a workstation. | Yes (`1`) |
| 26 | Mesh Office Chair at Desk | `FM-CAT-CHR-005` | `fm-cat-chr-005-mesh-office-chair-at-desk` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-005-mesh-office-chair-desk.jpg` | $289.00 | 6 | Mesh office chair pictured beside a desk. | Yes (`1`) |
| 27 | Mesh Office Chair, Side View | `FM-CAT-CHR-006` | `fm-cat-chr-006-mesh-office-chair-side-view` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-006-mesh-office-chair-side-view.jpg` | $289.00 | 6 | Side view of a mesh office chair. | Yes (`1`) |
| 28 | Office Chairs in Workspace | `FM-CAT-CHR-007` | `fm-cat-chr-007-office-chairs-workspace` | 4 — Office Chairs | `static/catalog/products/office-chairs/fm-chr-007-office-chairs-workspace.jpg` | $499.00 | 5 | The image shows multiple office chairs in a workspace; the record represents one product listing. | Yes (`1`) |
| 29 | White Built-In Wardrobe | `FM-CAT-WRD-001` | `fm-cat-wrd-001-white-built-in-wardrobe` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-001-white-built-in-wardrobe.jpg` | $1,099.00 | 4 | White built-in wardrobe pictured in a room setting. | Yes (`1`) |
| 30 | White Open Wardrobe | `FM-CAT-WRD-002` | `fm-cat-wrd-002-white-open-wardrobe` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-002-white-open-wardrobe.jpg` | $999.00 | 5 | White open wardrobe pictured in a room setting. | Yes (`1`) |
| 31 | Closet Storage Detail | `FM-CAT-WRD-003` | `fm-cat-wrd-003-closet-storage-detail` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-003-closet-storage-detail.jpg` | $399.00 | 6 | Close view of closet storage; the image shows an interior detail rather than a full exterior view. | Yes (`1`) |
| 32 | Wood-Tone Open Wardrobe | `FM-CAT-WRD-004` | `fm-cat-wrd-004-wood-tone-open-wardrobe` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-004-wood-open-wardrobe.jpg` | $1,199.00 | 4 | Open wardrobe with a wood-tone appearance. | Yes (`1`) |
| 33 | Walk-In Wardrobe | `FM-CAT-WRD-005` | `fm-cat-wrd-005-walk-in-wardrobe` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-005-walk-in-wardrobe.jpg` | $1,599.00 | 3 | Walk-in wardrobe pictured in an interior setting. | Yes (`1`) |
| 34 | Wood-Tone Wardrobe Storage | `FM-CAT-WRD-006` | `fm-cat-wrd-006-wood-tone-wardrobe-storage` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-006-wood-wardrobe-storage.jpg` | $1,099.00 | 5 | Wardrobe storage with a wood-tone appearance. | Yes (`1`) |
| 35 | Mirrored Wardrobe | `FM-CAT-WRD-007` | `fm-cat-wrd-007-mirrored-wardrobe` | 5 — Wardrobes | `static/catalog/products/wardrobes/fm-wrd-007-mirrored-wardrobe.jpg` | $1,299.00 | 4 | Wardrobe pictured with a mirrored front. | Yes (`1`) |

## Category distribution

| Category ID | Category name | Proposed records |
|---:|---|---:|
| 1 | Sofas | 7 |
| 2 | Desks | 7 |
| 3 | Side Tables | 7 |
| 4 | Office Chairs | 7 |
| 5 | Wardrobes | 7 |
| **Total** | | **35** |

## SKU and slug conventions

- SKUs use `FM-CAT-{category code}-{three-digit sequence}`. Category codes are
  `SOF`, `DSK`, `TBL`, `CHR`, and `WRD`; numbering runs from `001` to `007`
  separately within each category.
- Slugs use lowercase letters, digits, and hyphens, beginning with
  `fm-cat-{category code}-{sequence}` and ending with a descriptive product
  phrase. This follows the product-create validation pattern.
- All 35 proposed SKUs and slugs are distinct. They do not collide with the 11
  existing product SKUs/slugs listed in the read-only inventory in
  `docs/catalog-cleanup-plan.md`. The `FM-CAT-` SKU prefix also differs from the
  `FM-{category code}-` SKUs in `database/seed.sql`.

## Suggested demo pricing approach

The table uses **fictional USD review values only**. The suggested amounts are
tiered broadly by furniture category and visual presentation to make the
proposal reviewable; they are not derived from image metadata, supplier quotes,
or market research. Stock quantities are likewise fictional integer examples.
Approve or replace all values before any catalogue creation.

## Legacy product transition plan

1. Keep all 11 legacy product records, IDs, SKUs, names, category assignments,
   images, and other fields unchanged while preparing the new catalogue.
2. In a separately approved implementation, create all 35 new records first,
   then verify the saved records, category counts, SKU/slug uniqueness, and
   image resolution.
3. Only after that verification succeeds, deactivate the 11 legacy records by
   changing `is_active` to `0`. Do not delete records, change their IDs or
   existing SKUs, or remove legacy image files/runtime uploads.
4. Do not modify `orders` or `order_items`. In particular, order items already
   reference legacy product IDs 2, 3, and 8 and contain historical name, SKU,
   and price snapshots.

Inactive products remain visible in the admin product list with their status,
but the storefront queries only active products. Cart validation and checkout
also reject inactive products, so a legacy item already in a customer's cart
may become unavailable at the next cart validation/checkout. Historical order
rows and their stored item snapshots are not changed by deactivation.

## Review notes and verification

- Confirm desk use for the white table image (`fm-dsk-002`) and office-chair
  use for the orange chair (`fm-chr-002`) before publication; those uses are
  flagged as uncertain in the mapping.
- Review the outdoor cafe/bistro table images (`fm-tbl-001`, `fm-tbl-007`),
  the workspace image showing multiple chairs (`fm-chr-007`), and the
  interior-only wardrobe detail (`fm-wrd-003`) to confirm that each is suitable
  as the primary product image.
- The image mapping has 35 rows, 35 distinct database image paths, and seven
  rows per category. A filesystem check confirmed that all 35 exact paths
  exist under `public/`.
- The product schema requires `category_id`, `sku`, `name`, `slug`,
  `description`, `price`, `stock_quantity`, `image_path`, `is_active`, and
  `is_featured`; each is included or explicitly defaulted in this proposal.
  `id` is database-generated, while timestamps use schema defaults. The product
  table enforces unique SKU and slug values.
- This task made no live database connections or writes, ran no migrations or
  seed scripts, and changed no application code. MariaDB remains unchanged.
