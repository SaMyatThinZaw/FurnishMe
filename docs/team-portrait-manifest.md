# Fictional Team portrait manifest

Status: **Imported (P8B.2).** All six supplied PNGs in `image-import-staging/team-portraits/` were visually inspected and matched to their assigned fictional profiles before export. Source PNGs were left untouched.

The owner confirmed on 2026-12-04 that all six fictional portraits were
generated using ChatGPT for FurnishMe and approved their inclusion in the
proposed hosted demonstration and private educational-evaluation package.
The owner also confirmed that the FurnishMe logo and brand mark were generated
using ChatGPT for the project. This is a limited project permission, not a
general open-source licence or a finding about any third-party rights in
generated output. See [image credits](image-credits.md).

| Fictional name | Local source basename | Original brief attachment basename | Final repository image path | Exported dimensions | Exported file size |
| --- | --- | --- | --- | --- | --- |
| Avery Morgan | `01_Avery_Morgan.png` | `01_Avery_Morgan(1).png` | `public/static/team/portraits/01-avery-morgan.webp` | 1200 × 900 | 137,958 bytes (134.7 KiB) |
| Jordan Blake | `02_Jordan_Blake.png` | `02_Jordan_Blake(1).png` | `public/static/team/portraits/02-jordan-blake.webp` | 1200 × 900 | 119,468 bytes (116.7 KiB) |
| Kenji Sato | `03_Kenji_Sato.png` | `a8546c09-cd5f-4da0-97c3-deccba5c0260.png` | `public/static/team/portraits/03-kenji-sato.webp` | 960 × 1200 | 126,972 bytes (124.0 KiB) |
| Aisha Rahman | `04_Aisha_Rahman.png` | `5671915a-3db2-4cdf-a3de-30592ad49f0d.png` | `public/static/team/portraits/04-aisha-rahman.webp` | 960 × 1200 | 121,598 bytes (118.7 KiB) |
| Nia Okafor | `05_Nia_Okafor.png` | `427e5cb0-fecc-47cc-8dcd-b07500d0517b.png` | `public/static/team/portraits/05-nia-okafor.webp` | 960 × 1200 | 156,014 bytes (152.4 KiB) |
| Omar Haddad | `06_Omar_Haddad.png` | `a2855342-3f72-4f9c-9907-4b1ab61d0448.png` | `public/static/team/portraits/06-omar-haddad.webp` | 960 × 1200 | 146,238 bytes (142.8 KiB) |

## Export and framing

Local Pillow export: WebP quality 88, method 6, Lanczos resizing, maximum longest edge 1200px, without upscaling. Sources were 1448 × 1086 for Avery/Jordan and 1122 × 1402 for the other four. Opaque alpha channels were removed; no filters, retouching, or permanent crops were applied.

All six exported 4:3 presentations were visually reviewed using a local crop preview matching CSS `object-fit: cover` and focal positions. Avery/Jordan retain `50% 20%` (their exports are already 4:3). Kenji, Aisha, Nia, and Omar use `50% 0%` to preserve full hair/headscarf, faces, and headroom. Their source aspect ratios remain intact.

The existing 3/2/1 responsive grid, profile content, shared components, and visible fictional-profile disclosure are preserved. This manifest identifies the portraits as AI-generated. Crop-preview inspection is not a browser or mobile layout test.

Validation: all six WebP files decoded successfully in Pillow and returned HTTP 200 with `image/webp` content type; served bytes matched the repository exports. Rendered profile order, image paths, alternative text, and intrinsic dimensions matched all six assigned portraits, with no missing-image fallbacks. `php -l public/team.php` and `git diff --check` passed.
