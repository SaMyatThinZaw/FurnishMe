# Furniture image credits and publication restrictions

## P44C media clearance

Reviewed 2026-12-04 against the accepted P44B candidate. The assessment seed
uses 35 catalogue JPEGs; five homepage hero WebPs derive from five of them.
The [catalogue import record](catalog-image-import.md) preserves the imported
filenames and output hashes. P44C technical evidence and the two path-level
inclusion manifests are in the sanitized review ZIP. That ZIP is evidence, not
a distribution payload. The original held media remains excluded from the official release.

### Owner-confirmed permissions

The owner confirms that the instructor created the original FurnishMe template
and permits publication and use of the instructor-authored template work,
including its inherited styles. This is an owner-attested permission record;
no separate signed permission document is retained. It does not clear
third-party photographs embedded in the template archive.

The owner confirms that the six fictional [Team portraits](team-portrait-manifest.md),
the FurnishMe logo at `public/static/brand/furnishme-logo-walnut.png` and the
brand mark at `public/static/brand/furnishme-mark-walnut.png` were generated
using ChatGPT for this project and approves their inclusion in the proposed
hosted demonstration and private educational-evaluation package. This is a
limited project permission, not a general open-source licence or a finding
about any third-party rights in generated output.

### Third-party media

The recovered P44C research records official Pexels listing checks for 16 of
the 35 photos, including photo 7071, and identifies 19 catalogue photos whose
official listing or photo-specific permission remains unverified. Three hero
derivatives follow cleared regular-license parents; two follow unresolved
parents. Pexels listing research and licence decisions are reused from the
interrupted P44C evidence, not independently re-fetched in this recovery:
requests to Pexels returned HTTP 403. The source URLs, recorded contributors,
hashes and per-path dispositions are in the review manifests. Do not treat a
filename, embedded metadata, derivative hash or this summary as a permission
grant. Keep Pexels files out of GitHub and release archives unless a verified
exception or separate distribution permission is recorded.

The P44C record identifies photo 7071 as a CC0 exception based on its
reported official listing link and contributor information; the downloaded
file metadata names Eric Bailey and Sculpt, LLC. This finding is reused from
the interrupted research and was not independently re-fetched here. The
[CC0 1.0 deed](https://creativecommons.org/publicdomain/zero/1.0/) explains
the public-domain dedication but does not verify that a particular file was
validly dedicated or clear rights in depicted subjects. Retain the recorded
provenance and do not infer endorsement.

The P44C record for photo 4058767 lists Pexels contributor cottonbro studio
and embedded artist/copyright information for Anna Avilova; preserve both
roles. Photo 28613063 remains held: the filename contributor and embedded
Eduardo Fin credit differ, and the recovered research did not verify an
authoritative listing or contributor authority. Its side-table hero is held
with it. See the P44C catalogue source inventory for exact rows and hashes.

The two byte-identical `fm-tbl-002.jpg` compatibility copies are attributed
to Sebastian Morelli-Peyton. Recovered research identifies the official
Unsplash photo page and standard Unsplash License; keep the optional credit
when including them. These copies are not the active assessment side-table
photo, which has a separate Pexels source. See the
[Unsplash source page](https://unsplash.com/photos/wooden-side-table-with-arched-cutout-and-plants-efhBw_BRimk),
[Unsplash License](https://unsplash.com/license/) and
[Unsplash Terms](https://unsplash.com/terms).

### Template archive images and official installation

Eight active paths remain held because their exact embedded image rights were
not established: `public/static/categories/icon-1.png` through
`icon-5.png`, and `public/static/content/blog/blog-2.jpg`, `blog-4.jpg` and
`blog-6.jpg`. The 58 unreferenced legacy archive paths are omitted from a
fresh payload. Review stored image paths separately before omitting assets
from an existing database.

The official release includes all 35 assessment records and the complete
set of image paths. Text-free placeholders stand in for restricted catalogue,
hero and template images. Use the bundled release files for
[Docker](docker-installation.md) or [conventional installation](database-installation.md).
[Media-Substitutions.md](../Media-Substitutions.md) lists the substitutions.
Keep any original files on hold private unless their distribution receives
separate clearance.

Retain the Bootstrap Icons MIT notice. See [frontend assets](frontend-assets.md)
for the bundled and CDN-backed icon and font dependencies. FurnishMe has no
general open-source licence.

## Historical image search

Checked on 2026-10-27. These older proposals do not identify the 35 active
assessment photos. The Unsplash compatibility photo above is the exception.

| SKU | Product name | Local filename | Source platform | Actual source photo page URL | Photographer/creator | License/source terms | Date verified | Status |
|---|---|---|---|---|---|---|---|---|
| FM-SOF-001 | Nordic Two-Seater Sofa | Image pending | Openverse search pending | [Previously selected Unsplash page](https://unsplash.com/photos/a-beige-sofa-with-decorative-pillows-and-a-side-table-pYqXT6hoRbQ) (not retried) | Not verified | Not verified; no alternative source found | — | Image pending; Openverse API timed out before returning candidate results |
| FM-SOF-002 | Oak Lounge Sofa | Image pending | Openverse search pending | [Previously selected Unsplash page](https://unsplash.com/photos/grey-fabric-sofa-with-wooden-frame-vXlB1ig69N0) (not retried) | Not verified | Not verified; no alternative source found | — | Image pending; Openverse API timed out before returning candidate results |
| FM-DSK-001 | Walnut Writing Desk | Image pending | Openverse search pending | [Previously selected Unsplash page](https://unsplash.com/photos/home-office-workspace-with-wooden-desk-TlRQin0iwjE) (not retried) | Not verified | Not verified; no alternative source found | — | Image pending; Openverse API timed out before returning candidate results |
| FM-DSK-002 | Minimalist Office Desk | Image pending | Openverse search pending | [Previously selected Unsplash page](https://unsplash.com/photos/workspace-with-laptop-and-wooden-desk-ngpAHJludHA) (not retried) | Not verified | Not verified; no alternative source found | — | Image pending; Openverse API timed out before returning candidate results |
| FM-TBL-001 | Round Coffee Table | Image pending | Openverse search pending | [Previously selected Unsplash page](https://unsplash.com/photos/a-living-room-with-a-white-couch-and-a-round-coffee-table-jZtvnZShDT8) (not retried) | Not verified | Not verified; no alternative source found | — | Image pending; Openverse API timed out before returning candidate results |
| FM-TBL-002 | Scandinavian Side Table | `fm-tbl-002.jpg` | Unsplash | [Wooden side table with arched cutout and plants](https://unsplash.com/photos/wooden-side-table-with-arched-cutout-and-plants-efhBw_BRimk) | [Sebastian Morelli-Peyton](https://unsplash.com/@sebastianmorellipeyton) | [Unsplash License](https://unsplash.com/license): free commercial and non-commercial use; attribution is not required. | 2026-10-27 | Downloaded and verified as JPEG, 870 × 580 pixels, 60,404 bytes |

## Access notes

- The FM-TBL-002 photo page was accessible. Its displayed photographer and
  image were verified on 2026-10-27; the saved JPEG was decoded and checked for
  image format and dimensions.
- The other five selected photo pages returned HTTP 401 through direct requests
  and failed to load in the browser. Their image downloads and photographer
  details remain pending. No access restrictions were bypassed and no
  alternative photos were used.
- The [Unsplash License](https://unsplash.com/license) was checked on
  2026-10-27. It allows free commercial and non-commercial use without
  attribution.
- Openverse API requests for the five pending products timed out without
  returning candidate results. No source pages, creators, or licenses could
  therefore be verified; no alternative images were downloaded.
