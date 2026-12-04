-- FurnishMe demonstration catalogue seed (MariaDB 10.4 compatible)
-- Import database/schema.sql first. Do not import database/seed.sql as well.
-- Assessment profile: 35 photographed products, five categories and five Featured flags.
SET NAMES utf8mb4;

-- A non-empty catalogue is a conflict, not a request to merge or overwrite.
-- The CHECK failure leaves this gate empty; both INSERTs below are gated by it.
CREATE TEMPORARY TABLE _furnishme_demo_catalog_seed_guard (
  `ready` TINYINT NOT NULL,
  CONSTRAINT `chk_furnishme_demo_catalog_empty` CHECK (`ready` = 1)
) ENGINE=MEMORY;

START TRANSACTION;

INSERT INTO _furnishme_demo_catalog_seed_guard (`ready`)
SELECT IF(
  (SELECT COUNT(*) FROM `categories`) = 0
  AND (SELECT COUNT(*) FROM `products`) = 0,
  1,
  0
);

INSERT INTO `categories` (`name`, `slug`, `description`, `is_active`)
SELECT seeded.`name`, seeded.`slug`, seeded.`description`, seeded.`is_active`
FROM (
  SELECT 'Sofas' AS `name`, 'sofas' AS `slug`,
         'Comfortable sofas for living rooms and lounges.' AS `description`, 1 AS `is_active`
  UNION ALL SELECT 'Desks', 'desks',
         'Writing and office desks for home workspaces.', 1
  UNION ALL SELECT 'Side Tables', 'side-tables',
         'Side tables for living rooms, seating areas, and everyday essentials.', 1
  UNION ALL SELECT 'Office Chairs', 'office-chairs',
         'Ergonomic office chairs for comfortable workspaces.', 1
  UNION ALL SELECT 'Wardrobes', 'wardrobes',
         'Wardrobes for organized clothing and bedroom storage.', 1
) AS seeded
CROSS JOIN _furnishme_demo_catalog_seed_guard AS guard;

INSERT INTO `products` (
  `category_id`,
  `sku`,
  `name`,
  `slug`,
  `description`,
  `price`,
  `stock_quantity`,
  `image_path`,
  `is_active`,
  `is_featured`
)
SELECT
  c.`id`,
  seeded.`sku`,
  seeded.`name`,
  seeded.`slug`,
  seeded.`description`,
  seeded.`price`,
  seeded.`stock_quantity`,
  seeded.`image_path`,
  seeded.`is_active`,
  seeded.`is_featured`
FROM (
  SELECT 'sofas' AS `category_slug`, 'FM-CAT-SOF-001' AS `sku`, 'Living-Room Sofa' AS `name`, 'fm-cat-sof-001-living-room-sofa' AS `slug`, 'Sofa pictured in a living-room setting.' AS `description`, 799.00 AS `price`, 5 AS `stock_quantity`, 'static/catalog/products/sofas/fm-sof-001-sofa-living-room.jpg' AS `image_path`, 1 AS `is_active`, 0 AS `is_featured`
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-002', 'Grey Sectional Sofa', 'fm-cat-sof-002-grey-sectional-sofa', 'Grey sectional sofa pictured in an interior.', 1199.00, 2, 'static/catalog/products/sofas/fm-sof-002-grey-sectional-sofa.jpg', 1, 1
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-003', 'Grey Upholstered Sofa', 'fm-cat-sof-003-grey-upholstered-sofa', 'Grey upholstered sofa pictured in a room setting.', 899.00, 0, 'static/catalog/products/sofas/fm-sof-003-grey-upholstered-sofa.jpg', 1, 0
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-004', 'Blush-Tone Sofa', 'fm-cat-sof-004-blush-tone-sofa', 'Pink-beige sofa pictured with a foreground table.', 949.00, 1, 'static/catalog/products/sofas/fm-sof-004-pink-beige-sofa.jpg', 1, 0
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-005', 'Tufted Sofa', 'fm-cat-sof-005-tufted-sofa', 'Sofa with a tufted appearance.', 1099.00, 4, 'static/catalog/products/sofas/fm-sof-005-tufted-sofa.jpg', 1, 0
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-006', 'Green Upholstered Sofa', 'fm-cat-sof-006-green-upholstered-sofa', 'Green upholstered sofa pictured in a room setting.', 999.00, 4, 'static/catalog/products/sofas/fm-sof-006-green-upholstered-sofa.jpg', 1, 0
  UNION ALL SELECT 'sofas', 'FM-CAT-SOF-007', 'Sofa in Bedroom Setting', 'fm-cat-sof-007-sofa-bedroom-setting', 'Sofa pictured in a bedroom; the sofa is not the primary focus of the image.', 799.00, 0, 'static/catalog/products/sofas/fm-sof-007-sofa-bedroom-setting.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-001', 'White Workstation Desk', 'fm-cat-dsk-001-white-workstation-desk', 'White desk pictured in a workstation setting.', 429.00, 3, 'static/catalog/products/desks/fm-dsk-001-white-workstation-desk.jpg', 1, 1
  UNION ALL SELECT 'side-tables', 'FM-CAT-DSK-002', 'White Table in Interior Setting', 'fm-cat-dsk-002-white-table-interior', 'White table pictured indoors; confirm desk use before publication.', 249.00, 10, 'static/catalog/products/desks/fm-dsk-002-white-table.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-003', 'White Writing Desk', 'fm-cat-dsk-003-white-writing-desk', 'White writing desk pictured in an interior.', 329.00, 6, 'static/catalog/products/desks/fm-dsk-003-white-writing-desk.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-004', 'Compact Workstation Desk', 'fm-cat-dsk-004-compact-workstation-desk', 'Compact desk pictured in a workstation setting.', 449.00, 5, 'static/catalog/products/desks/fm-dsk-004-compact-workstation.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-005', 'Office Desk in Work Setting', 'fm-cat-dsk-005-office-desk-work-setting', 'Office desk pictured in a work setting.', 549.00, 2, 'static/catalog/products/desks/fm-dsk-005-adjustable-office-desk.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-006', 'Wood-Tone Work Desk', 'fm-cat-dsk-006-wood-tone-work-desk', 'Work desk with a wood-tone appearance.', 399.00, 8, 'static/catalog/products/desks/fm-dsk-006-wood-work-desk.jpg', 1, 0
  UNION ALL SELECT 'desks', 'FM-CAT-DSK-007', 'Wood-Tone Writing Desk', 'fm-cat-dsk-007-wood-tone-writing-desk', 'Writing desk with a wood-tone appearance.', 349.00, 7, 'static/catalog/products/desks/fm-dsk-007-wood-writing-desk.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-001', 'Yellow Bistro Table', 'fm-cat-tbl-001-yellow-bistro-table', 'Yellow table pictured in an outdoor cafe setting.', 169.00, 7, 'static/catalog/products/side-tables/fm-tbl-001-yellow-bistro-table.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-002', 'Small Sofa-Side Table', 'fm-cat-tbl-002-small-sofa-side-table', 'Small table pictured beside a sofa.', 119.00, 11, 'static/catalog/products/side-tables/fm-tbl-002-small-sofa-side-table.jpg', 1, 1
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-003', 'Round Bedside Table', 'fm-cat-tbl-003-round-bedside-table', 'Round table pictured beside a bed.', 139.00, 10, 'static/catalog/products/side-tables/fm-tbl-003-bedside-round-table.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-004', 'Wood-Tone Accent Table', 'fm-cat-tbl-004-wood-tone-accent-table', 'Accent table with a wood-tone appearance.', 179.00, 6, 'static/catalog/products/side-tables/fm-tbl-004-wood-accent-table.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-005', 'Small Round Side Table', 'fm-cat-tbl-005-small-round-side-table', 'Small round table pictured in an interior.', 129.00, 9, 'static/catalog/products/side-tables/fm-tbl-005-small-round-table.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-006', 'Tall Accent Table', 'fm-cat-tbl-006-tall-accent-table', 'Tall accent table pictured in an interior.', 199.00, 6, 'static/catalog/products/side-tables/fm-tbl-006-tall-accent-table.jpg', 1, 0
  UNION ALL SELECT 'side-tables', 'FM-CAT-TBL-007', 'White Outdoor Table', 'fm-cat-tbl-007-white-outdoor-table', 'White table pictured outdoors; the image is identified as a cafe-table scene in the mapping.', 149.00, 8, 'static/catalog/products/side-tables/fm-tbl-007-white-outdoor-table.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-001', 'Black Mesh Office Chair', 'fm-cat-chr-001-black-mesh-office-chair', 'Black mesh office chair pictured in a room setting.', 299.00, 8, 'static/catalog/products/office-chairs/fm-chr-001-black-mesh-office-chair.jpg', 1, 1
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-002', 'Orange Chair', 'fm-cat-chr-002-orange-chair', 'Orange chair; the mapping flags its office use for confirmation.', 249.00, 6, 'static/catalog/products/office-chairs/fm-chr-002-orange-swivel-chair.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-003', 'White Office Chair', 'fm-cat-chr-003-white-office-chair', 'White office chair pictured in a room setting.', 229.00, 8, 'static/catalog/products/office-chairs/fm-chr-003-white-office-chair.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-004', 'Black Office Chair at Workstation', 'fm-cat-chr-004-black-office-chair-workstation', 'Black office chair pictured at a workstation.', 279.00, 6, 'static/catalog/products/office-chairs/fm-chr-004-black-office-chair-workstation.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-005', 'Mesh Office Chair at Desk', 'fm-cat-chr-005-mesh-office-chair-at-desk', 'Mesh office chair pictured beside a desk.', 289.00, 6, 'static/catalog/products/office-chairs/fm-chr-005-mesh-office-chair-desk.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-006', 'Mesh Office Chair, Side View', 'fm-cat-chr-006-mesh-office-chair-side-view', 'Side view of a mesh office chair.', 289.00, 6, 'static/catalog/products/office-chairs/fm-chr-006-mesh-office-chair-side-view.jpg', 1, 0
  UNION ALL SELECT 'office-chairs', 'FM-CAT-CHR-007', 'Office Chairs in Workspace', 'fm-cat-chr-007-office-chairs-workspace', 'The image shows multiple office chairs in a workspace; the record represents one product listing.', 499.00, 5, 'static/catalog/products/office-chairs/fm-chr-007-office-chairs-workspace.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-001', 'White Built-In Wardrobe', 'fm-cat-wrd-001-white-built-in-wardrobe', 'White built-in wardrobe pictured in a room setting.', 1099.00, 4, 'static/catalog/products/wardrobes/fm-wrd-001-white-built-in-wardrobe.jpg', 1, 1
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-002', 'White Open Wardrobe', 'fm-cat-wrd-002-white-open-wardrobe', 'White open wardrobe pictured in a room setting.', 999.00, 5, 'static/catalog/products/wardrobes/fm-wrd-002-white-open-wardrobe.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-003', 'Closet Storage Detail', 'fm-cat-wrd-003-closet-storage-detail', 'Close view of closet storage; the image shows an interior detail rather than a full exterior view.', 399.00, 6, 'static/catalog/products/wardrobes/fm-wrd-003-closet-storage-detail.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-004', 'Wood-Tone Open Wardrobe', 'fm-cat-wrd-004-wood-tone-open-wardrobe', 'Open wardrobe with a wood-tone appearance.', 1199.00, 4, 'static/catalog/products/wardrobes/fm-wrd-004-wood-open-wardrobe.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-005', 'Walk-In Wardrobe', 'fm-cat-wrd-005-walk-in-wardrobe', 'Walk-in wardrobe pictured in an interior setting.', 1599.00, 3, 'static/catalog/products/wardrobes/fm-wrd-005-walk-in-wardrobe.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-006', 'Wood-Tone Wardrobe Storage', 'fm-cat-wrd-006-wood-tone-wardrobe-storage', 'Wardrobe storage with a wood-tone appearance.', 1099.00, 4, 'static/catalog/products/wardrobes/fm-wrd-006-wood-wardrobe-storage.jpg', 1, 0
  UNION ALL SELECT 'wardrobes', 'FM-CAT-WRD-007', 'Mirrored Wardrobe', 'fm-cat-wrd-007-mirrored-wardrobe', 'Wardrobe pictured with a mirrored front.', 1299.00, 2, 'static/catalog/products/wardrobes/fm-wrd-007-mirrored-wardrobe.jpg', 1, 0
) AS seeded
JOIN `categories` AS c ON c.`slug` = seeded.`category_slug`
CROSS JOIN _furnishme_demo_catalog_seed_guard AS guard;

COMMIT;
DROP TEMPORARY TABLE _furnishme_demo_catalog_seed_guard;
