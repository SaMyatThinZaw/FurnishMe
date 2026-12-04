# FurnishMe Catalog Image Import

The assessment seed now uses all 35 imported paths. The historical assignment
status below describes the original file-import operation. See [image credits](image-credits.md)
for publication restrictions and the distinction between catalogue and legacy copies.

## Historical import summary

The staging paths below record the original import. For future imports, keep
source images and their mapping files in a private workspace outside the
checkout. Place only reviewed web derivatives in the documented public paths.

- Source images: `image-import-staging/FurnishMe_Catalog_35_Ready/catalog/products/`
- Provenance source: `image-import-staging/FurnishMe_Catalog_35_Ready/image-mapping.csv`
- Destination root: `public/static/catalog/products/`
- Result: 35 JPEG files copied; no existing files were overwritten and no files were skipped.
- File sizes: 8,517,168 bytes total.
- Verification: every destination SHA-256 matches both its source file and the mapping CSV `web_sha256` value.
- Product image assignments are **not yet completed**. The mapping CSV marks these rows `NOT ASSIGNED` and has blank product IDs and SKUs. This file import did not alter existing database image mappings or product records.
- Provenance is recorded as provided by `image-mapping.csv`; no image credits or license claims are added here.

## Imported files

| Category | Imported filename | Relative image path | Source filename | Import status | SHA-256 verification |
|---|---|---|---|---|---|
| sofas | `fm-sof-001-sofa-living-room.jpg` | `static/catalog/products/sofas/fm-sof-001-sofa-living-room.jpg` | `pexels-alexandra-kollstrem-77751824-9290601.jpg` | Imported | PASS — source, destination, and mapping match (`1d06439ec310f5716f94348c6097af0c66f0727317b196151bcf6b3c21ff6c13`) |
| sofas | `fm-sof-002-grey-sectional-sofa.jpg` | `static/catalog/products/sofas/fm-sof-002-grey-sectional-sofa.jpg` | `pexels-artbovich-6588592.jpg` | Imported | PASS — source, destination, and mapping match (`205a8cbf255dbbddd314a2bbf818cdec58270e0e4df4b7d26cbabdc92c9c5dfc`) |
| sofas | `fm-sof-003-grey-upholstered-sofa.jpg` | `static/catalog/products/sofas/fm-sof-003-grey-upholstered-sofa.jpg` | `pexels-artbovich-6758245.jpg` | Imported | PASS — source, destination, and mapping match (`9e42bb0ae92e2624c65a4f4f7fe2bfadaa04631639acd6859ea68ad47097a08c`) |
| sofas | `fm-sof-004-pink-beige-sofa.jpg` | `static/catalog/products/sofas/fm-sof-004-pink-beige-sofa.jpg` | `pexels-artbovich-7018400.jpg` | Imported | PASS — source, destination, and mapping match (`b14db1be440c3eac084993781aec5ae43f752adf7aece22acbf9ddd4a289b3e0`) |
| sofas | `fm-sof-005-tufted-sofa.jpg` | `static/catalog/products/sofas/fm-sof-005-tufted-sofa.jpg` | `pexels-artbovich-8135275.jpg` | Imported | PASS — source, destination, and mapping match (`4eba7a038a261f21a047933b7cdc4a17481b4d85982b674d71c403c99c419416`) |
| sofas | `fm-sof-006-green-upholstered-sofa.jpg` | `static/catalog/products/sofas/fm-sof-006-green-upholstered-sofa.jpg` | `pexels-rachel-claire-4846097.jpg` | Imported | PASS — source, destination, and mapping match (`f1e1382d22677148e84be2dd6045d5f1001af749aa6eabc1df451c97e2afa86c`) |
| sofas | `fm-sof-007-sofa-bedroom-setting.jpg` | `static/catalog/products/sofas/fm-sof-007-sofa-bedroom-setting.jpg` | `pexels-rachel-claire-4857775.jpg` | Imported | PASS — source, destination, and mapping match (`4ebb28332b2e975dd8c5f4fd1e416891bc79979f5e2e8278aae891920b6c430e`) |
| desks | `fm-dsk-001-white-workstation-desk.jpg` | `static/catalog/products/desks/fm-dsk-001-white-workstation-desk.jpg` | `pexels-carlos-montelara-3450804-5998739.jpg` | Imported | PASS — source, destination, and mapping match (`3a8b531c63712dafe398598bc64eaf6f63a2282481adc5c5b6baf046eae3934b`) |
| desks | `fm-dsk-002-white-table.jpg` | `static/catalog/products/desks/fm-dsk-002-white-table.jpg` | `pexels-cottonbro-5076513.jpg` | Imported | PASS — source, destination, and mapping match (`04f985b84eb3bd36841d5612ae8f915cb12e83de59765b8ff3e1bc4343f5db01`) |
| desks | `fm-dsk-003-white-writing-desk.jpg` | `static/catalog/products/desks/fm-dsk-003-white-writing-desk.jpg` | `pexels-darina-belonogova-8004023.jpg` | Imported | PASS — source, destination, and mapping match (`6358de69e52f240783f65436d62c1f9fe68e52c89520f41b1379377ca4661ca3`) |
| desks | `fm-dsk-004-compact-workstation.jpg` | `static/catalog/products/desks/fm-dsk-004-compact-workstation.jpg` | `pexels-elvis-1316342-2528116.jpg` | Imported | PASS — source, destination, and mapping match (`4308a0c982da5fffae78e5566848d675ff9947049fbcde3f67cb732289e3b35e`) |
| desks | `fm-dsk-005-adjustable-office-desk.jpg` | `static/catalog/products/desks/fm-dsk-005-adjustable-office-desk.jpg` | `pexels-karola-g-8546651.jpg` | Imported | PASS — source, destination, and mapping match (`1223a447921caba8b96d16ba61d5978aaf77406faca7f60935b719757d0d1f97`) |
| desks | `fm-dsk-006-wood-work-desk.jpg` | `static/catalog/products/desks/fm-dsk-006-wood-work-desk.jpg` | `pexels-pnw-prod-8251166.jpg` | Imported | PASS — source, destination, and mapping match (`40423f9f0be4a6f208050cf865318520bcf1a8fc70b34184f346e47132f93473`) |
| desks | `fm-dsk-007-wood-writing-desk.jpg` | `static/catalog/products/desks/fm-dsk-007-wood-writing-desk.jpg` | `pexels-ron-lach-10567168.jpg` | Imported | PASS — source, destination, and mapping match (`acd44953087564c4e4029f8d2931506d95650d7d3947560459842580f56b5b2e`) |
| side-tables | `fm-tbl-001-yellow-bistro-table.jpg` | `static/catalog/products/side-tables/fm-tbl-001-yellow-bistro-table.jpg` | `pexels-bilgekutukoglu-29211647.jpg` | Imported | PASS — source, destination, and mapping match (`287c5281b23f209e723a00ca54edb7529305244fc90b44ee4cc69ba83b3f1776`) |
| side-tables | `fm-tbl-002-small-sofa-side-table.jpg` | `static/catalog/products/side-tables/fm-tbl-002-small-sofa-side-table.jpg` | `pexels-bitugbaa-33067082.jpg` | Imported | PASS — source, destination, and mapping match (`85e0fc8f64cfc50119b9d734d4cfee0c197fb2a9e37dc3db1fd4dd0b0c48e5bd`) |
| side-tables | `fm-tbl-003-bedside-round-table.jpg` | `static/catalog/products/side-tables/fm-tbl-003-bedside-round-table.jpg` | `pexels-cottonbro-4058767.jpg` | Imported | PASS — source, destination, and mapping match (`d8669b8bd224b509b200be45040a29693c2eb7168d2f6687123e22d27e305e28`) |
| side-tables | `fm-tbl-004-wood-accent-table.jpg` | `static/catalog/products/side-tables/fm-tbl-004-wood-accent-table.jpg` | `pexels-jonathanborba-28613063.jpg` | Imported | PASS — source, destination, and mapping match (`189a8fda44f613d6596d561a505f57f2daf3d0f3ba3071c45fd0a79132398f42`) |
| side-tables | `fm-tbl-005-small-round-table.jpg` | `static/catalog/products/side-tables/fm-tbl-005-small-round-table.jpg` | `pexels-karola-g-4195598.jpg` | Imported | PASS — source, destination, and mapping match (`031a1a27666aaf75cb0fec37cfd3914e222ec032d06cc0e66fea25d92de9ab56`) |
| side-tables | `fm-tbl-006-tall-accent-table.jpg` | `static/catalog/products/side-tables/fm-tbl-006-tall-accent-table.jpg` | `pexels-pu-ca-adryan-163345030-26579911.jpg` | Imported | PASS — source, destination, and mapping match (`117c72134ddbd090e03ef0eecc4762984f0b201d03bf97014202f8095a2f6342`) |
| side-tables | `fm-tbl-007-white-outdoor-table.jpg` | `static/catalog/products/side-tables/fm-tbl-007-white-outdoor-table.jpg` | `pexels-withoguz-25034209.jpg` | Imported | PASS — source, destination, and mapping match (`5ffa06b4a1c1b8af6ba19e9e3b3c3b6e0fa047c9a4bc0df7392161045bcfaa33`) |
| office-chairs | `fm-chr-001-black-mesh-office-chair.jpg` | `static/catalog/products/office-chairs/fm-chr-001-black-mesh-office-chair.jpg` | `pexels-brunxs-20388126.jpg` | Imported | PASS — source, destination, and mapping match (`8bfefc75aaab91a15dc5e80be54e5b41dfbee674067fcbbc3958a01c38de6531`) |
| office-chairs | `fm-chr-002-orange-swivel-chair.jpg` | `static/catalog/products/office-chairs/fm-chr-002-orange-swivel-chair.jpg` | `pexels-ivan-s-4899424.jpg` | Imported | PASS — source, destination, and mapping match (`f5fa175f071e4a6eca67a740c9721c97269f716f2b32fcb1e7300eb1f8646bd0`) |
| office-chairs | `fm-chr-003-white-office-chair.jpg` | `static/catalog/products/office-chairs/fm-chr-003-white-office-chair.jpg` | `pexels-aboodi-18435547.jpg` | Imported | PASS — source, destination, and mapping match (`d55432f135724f58501f2a81547266ca3c9169ee04591ec72f85ce30c4951c0a`) |
| office-chairs | `fm-chr-004-black-office-chair-workstation.jpg` | `static/catalog/products/office-chairs/fm-chr-004-black-office-chair-workstation.jpg` | `pexels-alphaen-31236089.jpg` | Imported | PASS — source, destination, and mapping match (`7c1b43d0f618264a7f948d4365008c9ca36b64412b4f574bd32c4bf856729535`) |
| office-chairs | `fm-chr-005-mesh-office-chair-desk.jpg` | `static/catalog/products/office-chairs/fm-chr-005-mesh-office-chair-desk.jpg` | `pexels-alphaen-31726650.jpg` | Imported | PASS — source, destination, and mapping match (`b9e5ef31560660893be2930e715d6898fd6df228d902b870d82c20278ee12ee2`) |
| office-chairs | `fm-chr-006-mesh-office-chair-side-view.jpg` | `static/catalog/products/office-chairs/fm-chr-006-mesh-office-chair-side-view.jpg` | `pexels-alphaen-31726674.jpg` | Imported | PASS — source, destination, and mapping match (`66920858da1022d341e591868bbcdccaea1ae20c06551ea371b2a3a06bf0403f`) |
| office-chairs | `fm-chr-007-office-chairs-workspace.jpg` | `static/catalog/products/office-chairs/fm-chr-007-office-chairs-workspace.jpg` | `pexels-startup-stock-photos-7071.jpg` | Imported | PASS — source, destination, and mapping match (`10f86f856325c6419ca4fc204f3f7f65bb703155033a764a9a82e8abf47d229b`) |
| wardrobes | `fm-wrd-001-white-built-in-wardrobe.jpg` | `static/catalog/products/wardrobes/fm-wrd-001-white-built-in-wardrobe.jpg` | `pexels-artbovich-6301178.jpg` | Imported | PASS — source, destination, and mapping match (`51d97fb6dc35baf6e91acf11bbc80adcb878304a5602db1bc2db0570f4058a9e`) |
| wardrobes | `fm-wrd-002-white-open-wardrobe.jpg` | `static/catalog/products/wardrobes/fm-wrd-002-white-open-wardrobe.jpg` | `pexels-artbovich-6508343.jpg` | Imported | PASS — source, destination, and mapping match (`b6ba8ad4236719a039b2a11d14fac8910b47d39be7dff0e69015f85b4c46ae08`) |
| wardrobes | `fm-wrd-003-closet-storage-detail.jpg` | `static/catalog/products/wardrobes/fm-wrd-003-closet-storage-detail.jpg` | `pexels-artbovich-6580394.jpg` | Imported | PASS — source, destination, and mapping match (`a5d4d3ba0342daf2dbb8554b3d10633997166a5a06ef15e0c764524742f45736`) |
| wardrobes | `fm-wrd-004-wood-open-wardrobe.jpg` | `static/catalog/products/wardrobes/fm-wrd-004-wood-open-wardrobe.jpg` | `pexels-artbovich-7061419.jpg` | Imported | PASS — source, destination, and mapping match (`902ef81f48c14ee8134b8baa6a284d13e738f9b3f7735573bbad40585aed907b`) |
| wardrobes | `fm-wrd-005-walk-in-wardrobe.jpg` | `static/catalog/products/wardrobes/fm-wrd-005-walk-in-wardrobe.jpg` | `pexels-artbovich-8135001.jpg` | Imported | PASS — source, destination, and mapping match (`0e18c471241bd811e26c5c20e64079674c9ebf6c8c3180b07b86cf064dff2bd8`) |
| wardrobes | `fm-wrd-006-wood-wardrobe-storage.jpg` | `static/catalog/products/wardrobes/fm-wrd-006-wood-wardrobe-storage.jpg` | `pexels-lisa-anna-901356985-19878531.jpg` | Imported | PASS — source, destination, and mapping match (`642f386933469da595380871a4cfbfda977573801bac6a27074cbbfbd9c7f0dd`) |
| wardrobes | `fm-wrd-007-mirrored-wardrobe.jpg` | `static/catalog/products/wardrobes/fm-wrd-007-mirrored-wardrobe.jpg` | `pexels-the-ghazi-2152398165-32331030.jpg` | Imported | PASS — source, destination, and mapping match (`dfaa0b76802dbf865a4676d2a18155e4e7f5f2957903427fb9c33975b1c81746`) |
