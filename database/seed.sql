-- FurnishMe database seed data
-- MariaDB 10.4 compatible
--
-- Adds fictional demonstration categories and products for fresh installations.
--
-- Import order: run schema.sql FIRST, then this file.
-- Categories are inserted before products because products reference category ids.

-- Categories
-- ids are set by hand so the product rows below can point at them clearly.
INSERT INTO `categories` (`id`, `name`, `slug`, `description`, `is_active`) VALUES
(1, 'Sofas',         'sofas',         'Comfortable sofas for living rooms and lounges.', 1),
(2, 'Desks',         'desks',         'Writing and office desks for home workspaces.', 1),
(3, 'Side Tables',   'side-tables',   'Side tables for living rooms, seating areas, and everyday essentials.', 1),
(4, 'Office Chairs', 'office-chairs', 'Ergonomic office chairs for comfortable workspaces.', 1),
(5, 'Wardrobes',     'wardrobes',     'Wardrobes for organized clothing and bedroom storage.', 1);

-- Products
-- category_id refers to the category ids inserted above.
-- NULL image paths use the storefront placeholder. The assessment seed supplies catalogue photos.
INSERT INTO `products` (`category_id`, `sku`, `name`, `slug`, `description`, `price`, `stock_quantity`, `image_path`, `is_active`, `is_featured`) VALUES
(1, 'FM-SOF-001', 'Nordic Two-Seater Sofa', 'nordic-two-seater-sofa', 'A compact two-seat sofa with gently tapered legs and removable seat cushions, suited to smaller living rooms or reading spaces.', 899.00, 8, NULL, 1, 1),
(1, 'FM-SOF-002', 'Oak Lounge Sofa', 'oak-lounge-sofa', 'A three-seat lounge sofa with a visible oak frame, broad armrests, and room for relaxed everyday seating.', 1249.00, 5, NULL, 1, 1),
(2, 'FM-DSK-001', 'Walnut Writing Desk', 'walnut-writing-desk', 'A writing desk with a warm walnut-toned top, a shallow drawer for stationery, and a simple open-leg profile.', 649.00, 7, NULL, 1, 1),
(2, 'FM-DSK-002', 'Minimalist Office Desk', 'minimalist-office-desk', 'A straightforward office desk with a wide work surface and discreet cable clearance along the back edge.', 429.00, 12, NULL, 1, 0),
(3, 'FM-TBL-001', 'Round Coffee Table', 'round-coffee-table', 'A low round coffee table with a smooth wood top and a compact base for use beside a sofa.', 289.00, 14, NULL, 1, 1),
(3, 'FM-TBL-002', 'Scandinavian Side Table', 'scandinavian-side-table', 'A small side table with a light wood finish and lower shelf for books or living-room essentials.', 159.00, 20, NULL, 1, 0),
(4, 'FM-CHR-001', 'Ergonomic Office Chair', 'ergonomic-office-chair', 'A desk chair with adjustable seat height, supportive back shaping, and rolling casters for a home workspace.', 349.00, 10, NULL, 1, 1),
(4, 'FM-CHR-002', 'Executive Mesh Chair', 'executive-mesh-chair', 'A high-back office chair with a breathable mesh back, padded seat, and adjustable tilt for daily desk use.', 459.00, 6, NULL, 1, 0),
(4, 'FM-CHR-003', 'Padded Task Chair', 'padded-task-chair', 'A compact task chair with a fabric-covered padded seat, height adjustment, and a five-wheel base.', 229.00, 15, NULL, 1, 0),
(5, 'FM-WRD-001', 'Sliding Door Wardrobe', 'sliding-door-wardrobe', 'A bedroom wardrobe with two sliding doors, a hanging rail, and upper storage space for folded items.', 1099.00, 4, NULL, 1, 1),
(5, 'FM-WRD-002', 'Oak Storage Wardrobe', 'oak-storage-wardrobe', 'A two-door wardrobe in an oak finish with a hanging section and adjustable shelves for clothing and linens.', 899.00, 6, NULL, 1, 0),
(5, 'FM-WRD-003', 'Compact Two-Door Wardrobe', 'compact-two-door-wardrobe', 'A space-conscious wardrobe with hinged doors, a hanging rail, and a lower drawer for smaller items.', 599.00, 9, NULL, 1, 0);
