# Frontend assets

PHP templates serve the committed CSS, JavaScript and media from `public/`.
Bootstrap Icons ships with its stylesheet, WOFF and WOFF2 fonts, and upstream
MIT license in `public/vendor/bootstrap-icons/`. The local asset files work
on an installation without Node or npm. Bootstrap CSS and JavaScript and
Popper have no application consumers.

## Refresh Bootstrap Icons

The root npm manifest is an optional maintainer tool. From a fresh developer
checkout, use the pinned version in the lockfile.

```powershell
npm.cmd ci --ignore-scripts
Copy-Item node_modules/bootstrap-icons/font/bootstrap-icons.min.css public/vendor/bootstrap-icons/
Copy-Item node_modules/bootstrap-icons/font/fonts/bootstrap-icons.woff public/vendor/bootstrap-icons/fonts/
Copy-Item node_modules/bootstrap-icons/font/fonts/bootstrap-icons.woff2 public/vendor/bootstrap-icons/fonts/
Copy-Item node_modules/bootstrap-icons/LICENSE public/vendor/bootstrap-icons/
```

Preserve the original bytes and relative font URLs. When deliberately updating
the version, review the upstream license, commit the stylesheet and both
fonts together, and check representative icons with the browser's network and
font inspection tools. Keep `node_modules/` outside deployment artifacts.

## External resources and media

Storefront templates load Remix Icon 3.0.0 from jsDelivr. The shared stylesheet
loads Poppins from Google Fonts. CDN access affects those icons and type.
Review the pinned upstream asset rights and fallback behavior before any
decision to host them locally. See [image credits](image-credits.md) and the
[import history](catalog-image-import.md) for image provenance.

Keep original materials and future import staging in a private workspace
outside the checkout. Existing public image paths can be referenced by seeded
and older catalogue rows. Review stored paths before removing duplicate files.
