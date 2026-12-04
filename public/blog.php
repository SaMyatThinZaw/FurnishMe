<?php
require_once __DIR__ . '/../app/bootstrap.php';

$blogGuides = [
    [
        'anchor' => 'guide-sofa',
        'category' => 'Living room',
        'title' => 'Choosing a Sofa That Fits Your Living Room',
        'card_title' => 'Choose a sofa that fits',
        'excerpt' => 'Measure its footprint and check the doorways it needs to pass through.',
        'image' => 'static/content/blog/blog-2.jpg',
        'image_alt' => 'Teal two-seater sofa with a light wooden frame in front of a tiled wall',
        'image_position' => '50% 55%',
        'paragraphs' => [
            'A sofa usually sets the scale of a living room, so it helps to start with a tape measure rather than a style. Measure the wall or area where the sofa will sit, then mark its outline on the floor with masking tape. Living with that outline for a day quickly shows whether the size feels right.',
            'Next, check the route into the room. Measure the width and height of doorways, hallways and any tight corners, and compare them with the height and depth of the sofa. A sofa that fits the room still needs to get there.',
            'Think about who will use it. A compact two-seater may suit one or two people, while a household that likes to stretch out may prefer three seats or a chaise. Deeper seats feel relaxed for lounging; shallower seats support more upright sitting.',
            'If you choose a chaise, decide which side it should sit on before you buy. It usually works best on the side away from the main walkway.',
        ],
        'tips_heading' => 'Before You Choose',
        'tips' => [
            'Leave roughly 75–90 cm for the main walking paths around the sofa.',
            'Keep about 40–45 cm between the sofa and a coffee table.',
            'Note the positions of windows, radiators and power sockets.',
        ],
    ],
    [
        'anchor' => 'guide-small-spaces',
        'category' => 'Small spaces',
        'title' => 'Making a Small Living Room Feel More Spacious',
        'card_title' => 'Arrange a small living room',
        'excerpt' => 'Keep a clear path from the doorway to your favourite seat.',
        'image' => 'static/content/blog/blog-4.jpg',
        'image_alt' => 'Living room with a wooden media unit, a light armchair, a rug and a wall shelf against a green wall',
        'image_position' => '50% 60%',
        'paragraphs' => [
            'In a small living room, the goal is not to fit in as much as possible but to choose pieces that suit the size of the space. A slim-armed sofa, a smaller coffee table or a pair of light chairs can offer the same comfort as bulkier furniture while using less floor.',
            'Look at how people move through the room. Keep the route from the doorway to the seating and windows free, and avoid placing furniture where it blocks a natural path. Clear circulation makes a room feel larger than it is.',
            'Storage helps too. When remotes, books and blankets have a place, surfaces stay clear and the room looks settled. Closed storage hides everyday clutter, while a few open shelves keep favourite items on display.',
            'Finally, aim for balance. Spread larger pieces around the room instead of grouping them all on one wall, and leave some empty space so the eye has somewhere to rest.',
        ],
        'tips_heading' => 'Small-Space Suggestions',
        'tips' => [
            'Choose furniture with visible legs to show more of the floor.',
            'Use wall shelves to free up floor space.',
            'Let one main piece, such as the sofa, lead and keep the rest simple.',
        ],
    ],
    [
        'anchor' => 'guide-workspace',
        'category' => 'Home workspace',
        'title' => 'Creating a Comfortable Home Workspace',
        'card_title' => 'Set up a home workspace',
        'excerpt' => 'Leave room for your equipment and enough space to pull out your chair.',
        'image' => 'static/catalog/products/desks/fm-dsk-001-white-workstation-desk.jpg',
        'image_alt' => 'White trestle desk with a laptop and task lamp, a white chair and framed prints on a shelf above',
        'image_position' => '50% 66%',
        'paragraphs' => [
            'Start with the work you do. A laptop and notebook need far less surface than two monitors, paperwork and a printer. Measure the space you have, then choose a desk that leaves room for your main tasks without crowding the room.',
            'Desk height matters. When you sit, your forearms should rest comfortably on the surface with your shoulders relaxed. Leave enough knee and leg room beneath the desk, and allow space behind it so the chair can move back easily.',
            'A supportive chair deserves careful thought. Look for a seat height you can adjust, so your feet rest flat on the floor, and a backrest that supports your lower back.',
            'Light the space in layers. Place the desk near a window if possible, ideally to one side so the screen avoids glare, and add a task lamp for evenings.',
            'Cables are easy to overlook. Gathering them with clips or a simple tray keeps the desk tidy and the floor safer.',
        ],
        'tips_heading' => 'Workspace Checklist',
        'tips' => [
            'Allow around 90 cm behind the desk for the chair.',
            'Keep the top of the screen at or slightly below eye level.',
            'Keep frequently used items within easy reach.',
        ],
    ],
    [
        'anchor' => 'guide-wardrobe',
        'category' => 'Storage',
        'title' => 'Simple Ways to Organize Your Wardrobe',
        'card_title' => 'Organize your wardrobe',
        'excerpt' => 'Keep everyday clothes within reach and give seasonal pieces their own place.',
        'image' => 'static/catalog/products/wardrobes/fm-wrd-004-wood-open-wardrobe.jpg',
        'image_alt' => 'Open wooden wardrobe with hanging rails, shelves and glass-fronted drawers',
        'image_position' => '50% 45%',
        'paragraphs' => [
            'A wardrobe works best when it reflects how you dress day to day. Start by taking everything out and sorting it into groups: everyday clothes, occasional pieces, seasonal items and things you no longer wear.',
            'Keep frequently used items in the easiest places to reach, roughly between shoulder and knee height. Store seasonal or occasional pieces on higher shelves or in labelled boxes.',
            'Use hanging space for clothes that crease, such as shirts, dresses and jackets. Fold knitwear and T-shirts on shelves, where they keep their shape. Drawers or small baskets are useful for accessories, socks and scarves.',
            'Avoid packing the wardrobe too tightly. When hangers are squeezed together, clothes crease and it becomes hard to see what you own. Leaving a little space makes everything easier to find and put away.',
        ],
        'tips_heading' => 'Wardrobe Suggestions',
        'tips' => [
            'Use matching slim hangers to save rail space.',
            'Group hanging clothes by type or colour.',
            'Review the wardrobe each season and set aside items you no longer wear.',
        ],
    ],
    [
        'anchor' => 'guide-side-table',
        'category' => 'Living room',
        'title' => 'Choose a side table for your sofa',
        'card_title' => 'Choose a side table for your sofa',
        'excerpt' => 'Pick a table that is easy to reach and leaves the walkway clear.',
        'image' => 'static/catalog/products/side-tables/fm-tbl-003-bedside-round-table.jpg',
        'image_alt' => 'Round wooden side table holding a plant and mirror beside a bed',
        'image_position' => '50% 58%',
        'paragraphs' => [
            'Start with the seat height. A side table should feel comfortable to reach from the sofa without leaning far forward; many sit close to the height of the sofa arm.',
            'Check the footprint. A small round top is forgiving in a narrow gap, while a rectangular table can use the space beside a longer sofa. Leave enough room for a lamp, cup or book without crowding the surface.',
            'Look at the route around the sofa. A table on the main walkway soon becomes an obstacle, so place it where it supports the seating without blocking access. If space is tight, a slim table or a wall-mounted shelf may work better.',
            'Think about how the table will be used. A stable top and a weighted base suit drinks and lamps, while a lighter design is easier to move when the room changes.',
        ],
        'tips_heading' => 'Side-Table Checklist',
        'tips' => [
            'Measure from the sofa seat to the tabletop before buying.',
            'Keep the table clear of the main walking route.',
            'Choose a stable base if it will hold a lamp or drinks.',
        ],
    ],
    [
        'anchor' => 'guide-office-chair',
        'category' => 'Home workspace',
        'title' => 'Choose a chair for your workspace',
        'card_title' => 'Choose a chair for your workspace',
        'excerpt' => 'Match the chair to your desk, floor and the way you move while working.',
        'image' => 'static/catalog/products/office-chairs/fm-chr-004-black-office-chair-workstation.jpg',
        'image_alt' => 'Black ergonomic office chair at a white desk with a monitor and keyboard',
        'image_position' => '50% 68%',
        'paragraphs' => [
            'Begin with the desk, not the chair. Note the desk height, the space beneath it and how much room the chair needs to move. A chair should fit the working setup rather than force you to work around it.',
            'Seat height matters most. You should be able to sit with your feet supported and your forearms resting near the desk surface. Adjustable height makes it easier to match the chair to the desk and to different users.',
            'Think about support and movement. A backrest that adjusts, a seat with useful depth, armrests that do not stop you moving close to the desk, and smooth castors can all make long sessions more comfortable.',
            'Test controls before buying. Check that levers and adjustments reach easily from a seated position, and choose a chair suited to the floor beneath it.',
        ],
        'tips_heading' => 'Chair Checklist',
        'tips' => [
            'Choose adjustable seat height that suits both desk and user.',
            'Check that armrests fit beneath the desk.',
            'Confirm castors suit hard floors or carpet.',
        ],
    ],
    [
        'anchor' => 'guide-materials',
        'category' => 'Materials',
        'title' => 'Mix wood tones and neutral fabrics',
        'card_title' => 'Mix wood tones and neutral fabrics',
        'excerpt' => 'Build a calm room by repeating tones and adding variation through texture.',
        'image' => 'static/content/blog/blog-6.jpg',
        'image_alt' => 'Pink upholstered sofa with a round wood coffee table against a green wall',
        'image_position' => '50% 55%',
        'paragraphs' => [
            'Wood tones do not need to match exactly. A room often feels more considered when two or three related tones repeat around the space. Pick one tone to lead, then use a darker or lighter wood for a smaller piece.',
            'Neutral fabrics give those woods room to stand out. Linen, cotton, wool or a soft woven upholstery in cream, stone or warm grey can complement the wood tones. If everything is neutral, add variation through texture rather than another strong colour.',
            'Look at the room in daylight before choosing a finish. Wood changes with light, and a sample viewed only on a screen may look different beside your floor, walls and existing furniture.',
            'Repeat a wood tone in more than one place, such as a table and a frame, so it feels intentional. Then let one texture, like a woven seat or a linen cushion, bring softness to the mix.',
        ],
        'tips_heading' => 'Materials Checklist',
        'tips' => [
            'Choose one dominant wood tone and repeat it once.',
            'Use texture, not more colour, to add variety to neutrals.',
            'Compare samples with your floor and walls in daylight.',
        ],
    ],
    [
        'anchor' => 'guide-reading-corner',
        'category' => 'Living room',
        'title' => 'Create a simple reading corner',
        'card_title' => 'Create a simple reading corner',
        'excerpt' => 'Give one comfortable seat good light, a small table and a little breathing room.',
        'image' => 'static/catalog/products/side-tables/fm-tbl-002-small-sofa-side-table.jpg',
        'image_alt' => 'Open book resting on a grey armchair beside a lit lamp and small side table',
        'image_position' => '50% 55%',
        'paragraphs' => [
            'A reading corner does not need a whole room. Begin with a comfortable seat that suits how you like to read: an armchair with good support, a sofa end or a deep window seat. Give it enough clearance for a lamp and a small table.',
            'Place the light beside the chair rather than behind it. A lamp at shoulder height can light the page without glare, and a warm bulb helps the corner feel separate from the rest of the room.',
            'Keep the table small. It only needs room for a book, a drink and perhaps glasses. A narrow shelf or basket nearby can hold the books you are reading without turning the corner into storage.',
            'Finally, reduce distractions. A rug, a cushion and a clear view of the room are often enough; the corner should feel inviting before it feels fully furnished.',
        ],
        'tips_heading' => 'Reading-Corner Checklist',
        'tips' => [
            'Put the light beside the seat so it reaches the page.',
            'Choose a side table large enough for a book and drink.',
            'Leave a clear route into and out of the corner.',
        ],
    ],
    [
        'anchor' => 'guide-furniture-care',
        'category' => 'Furniture care',
        'title' => 'Keep furniture looking its best',
        'card_title' => 'Keep furniture looking its best',
        'excerpt' => 'Follow the maker’s guidance and deal with everyday spills gently.',
        'image' => 'static/catalog/products/side-tables/fm-tbl-004-wood-accent-table.jpg',
        'image_alt' => 'Wooden side table with a glass vase of flowers in a neutral living room',
        'image_position' => '50% 60%',
        'paragraphs' => [
            'Begin with the manufacturer’s care instructions. Materials and finishes vary, and the maker knows which cleaners, cloths and conditions are suitable for a particular piece. Keep the instructions with the product for future reference.',
            'Regular, gentle care is usually safer than occasional deep cleaning. Dust with a soft cloth, wipe spills promptly and avoid harsh abrasives unless the manufacturer specifically recommends them.',
            'Consider the room. Strong sunlight, heat and damp can affect wood, fabric and finishes over time, so use blinds or curtains where needed and keep furniture away from radiators and leaks.',
            'Check fittings and moving parts occasionally, tightening only what the instructions allow. If a stain or mark needs more than basic care, contact the manufacturer or a suitable specialist rather than trying an unknown treatment.',
        ],
        'tips_heading' => 'Care Checklist',
        'tips' => [
            'Follow the manufacturer’s instructions for every material.',
            'Wipe spills promptly with a soft, suitable cloth.',
            'Keep furniture out of strong sun, heat and damp.',
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Blog | FurnishMe</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body class="blog-page storefront-page">
    <?php include(__DIR__ . '/../components/header.php'); ?>

    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <main class="blog-main storefront-main">
        <section class="storefront-page-header" aria-labelledby="blog-page-title">
            <h1 class="storefront-page-title" id="blog-page-title">FurnishMe Journal</h1>
            <p class="storefront-page-description">Simple ideas for choosing furniture, arranging your rooms, and making the most of your space.</p>
        </section>

        <aside class="blog-discovery" aria-labelledby="blog-discovery-title">
            <h2 id="blog-discovery-title"><i class="ri-book-open-line" aria-hidden="true"></i> Start With a Guide</h2>
            <nav class="blog-discovery-links" aria-label="Start with a guide">
                <a href="#guide-sofa"><i class="ri-arrow-right-line" aria-hidden="true"></i> Choose a sofa that fits</a>
                <a href="#guide-workspace"><i class="ri-arrow-right-line" aria-hidden="true"></i> Set up a home workspace</a>
                <a href="#guide-furniture-care"><i class="ri-arrow-right-line" aria-hidden="true"></i> Keep furniture looking its best</a>
                <a class="blog-shop-link" href="<?= htmlspecialchars(app_url('shop.php'), ENT_QUOTES, 'UTF-8') ?>">Browse Furniture <i class="ri-arrow-right-line" aria-hidden="true"></i></a>
            </nav>
        </aside>

        <section class="blog-previews" id="blog-articles" tabindex="-1" aria-label="Furniture guides">
            <div class="blog-card-grid">
                <?php foreach ($blogGuides as $guide): ?>
                    <article class="blog-card">
                        <div class="blog-card-image">
                            <img src="<?= htmlspecialchars($guide['image'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($guide['image_alt'], ENT_QUOTES, 'UTF-8') ?>" style="object-position: <?= htmlspecialchars($guide['image_position'], ENT_QUOTES, 'UTF-8') ?>;" loading="lazy">
                        </div>
                        <div class="blog-card-body">
                            <p class="blog-category"><?= htmlspecialchars($guide['category'], ENT_QUOTES, 'UTF-8') ?></p>
                            <h2 class="blog-card-title">
                                <a class="blog-card-title-link" href="#<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($guide['card_title'], ENT_QUOTES, 'UTF-8') ?></a>
                            </h2>
                            <p class="blog-card-excerpt"><?= htmlspecialchars($guide['excerpt'], ENT_QUOTES, 'UTF-8') ?></p>
                            <a class="blog-read-link" href="#<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>" aria-label="Read Guide: <?= htmlspecialchars($guide['card_title'], ENT_QUOTES, 'UTF-8') ?>"><i class="ri-book-open-line" aria-hidden="true"></i> Read Guide</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="blog-guides" aria-label="Selected guide">
            <?php foreach ($blogGuides as $guide): ?>
                <article class="blog-guide" tabindex="-1" id="<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>" aria-labelledby="<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>-title">
                    <header class="blog-guide-header">
                        <div class="blog-guide-heading">
                            <p class="blog-category"><?= htmlspecialchars($guide['category'], ENT_QUOTES, 'UTF-8') ?></p>
                            <h2 class="blog-guide-title" id="<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>-title"><?= htmlspecialchars($guide['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                        </div>
                        <a class="blog-back-link" href="#blog-articles"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to Guides</a>
                    </header>

                    <div class="blog-guide-layout">
                        <div class="blog-guide-copy">
                            <?php foreach ($guide['paragraphs'] as $paragraph): ?>
                                <p><?= htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8') ?></p>
                            <?php endforeach; ?>
                        </div>

                        <aside class="blog-guide-panel" aria-labelledby="<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>-tips-title">
                            <h3 class="blog-guide-tips-title" id="<?= htmlspecialchars($guide['anchor'], ENT_QUOTES, 'UTF-8') ?>-tips-title"><?= htmlspecialchars($guide['tips_heading'], ENT_QUOTES, 'UTF-8') ?></h3>
                            <ul class="blog-guide-tips" role="list">
                                <?php foreach ($guide['tips'] as $tip): ?>
                                    <li><i class="ri-checkbox-circle-line" aria-hidden="true"></i><span><?= htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </aside>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>

    </main>

    <?php include(__DIR__ . '/../components/footer.php'); ?>

    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
