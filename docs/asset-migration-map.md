# FurnishMe asset migration map (historical)

> See [frontend assets](frontend-assets.md) for current paths and the [assessment setup](demo-catalog-setup.md) for catalogue requirements.

Date: 2026-10-31
Status: Existing static assets were organized into the new folder structure without deleting the originals. Database records were not modified.

## Summary

- Total copied or renamed image assets documented: 28
- Original files retained: yes
- New organized folders used: yes
- Database image updates pending: yes, for live product catalog entries that still reference old static paths

## Migration table

| Original path | New path | Asset group | Current reference location | Migration status | Database update needed? |
|---|---|---|---|---|---|
| `public/static/favicon.ico` | `public/static/branding/favicon.ico` | Branding and favicon | `public/index.php`, `public/shop.php`, `public/about.php`, `public/account.php`, `public/blog.php`, `public/cart.php`, `public/checkout.php`, `public/contact.php`, `public/login.php`, `public/order.php`, `public/orders.php`, `public/product.php`, `public/profile.php`, `public/register.php`, `public/team.php` | Copied and referenced via the site favicon include | No |
| `public/static/home-img-1.png` | `public/static/homepage/home-img-1.png` | Homepage hero images | `public/index.php` | Copied and referenced in the homepage hero section | No |
| `public/static/home-img-2.png` | `public/static/homepage/home-img-2.png` | Homepage hero images | No current source-code reference found in the inspected PHP files | Copied and retained; no direct active reference found | No |
| `public/static/banner-1.jpg` | `public/static/banners/banner-1.jpg` | Promotional banners | No current source-code reference found in the inspected PHP files | Copied and retained; no direct active reference found | No |
| `public/static/banner-2.jpg` | `public/static/banners/banner-2.jpg` | Promotional banners | No current source-code reference found in the inspected PHP files | Copied and retained; no direct active reference found | No |
| `public/static/banner-3.jpg` | `public/static/banners/banner-3.jpg` | Promotional banners | No current source-code reference found in the inspected PHP files | Copied and retained; no direct active reference found | No |
| `public/static/icon-1.png` | `public/static/categories/icon-1.png` | Category icons | `public/index.php`, `public/shop.php` | Copied and referenced in category cards | No |
| `public/static/icon-2.png` | `public/static/categories/icon-2.png` | Category icons | `public/index.php`, `public/shop.php` | Copied and referenced in category cards | No |
| `public/static/icon-3.png` | `public/static/categories/icon-3.png` | Category icons | `public/index.php`, `public/shop.php` | Copied and referenced in category cards | No |
| `public/static/icon-4.png` | `public/static/categories/icon-4.png` | Category icons | `public/index.php`, `public/shop.php` | Copied and referenced in category cards | No |
| `public/static/icon-5.png` | `public/static/categories/icon-5.png` | Category icons | `public/index.php`, `public/shop.php` | Copied and referenced in category cards | No |
| `public/static/about-img.jpg` | `public/static/content/about/about-img.jpg` | About, Blog, and Team content | `public/about.php` | Copied and referenced in the about page hero image | No |
| `public/static/blog-1.jpg` | `public/static/content/blog/blog-1.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/blog-2.jpg` | `public/static/content/blog/blog-2.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/blog-3.jpg` | `public/static/content/blog/blog-3.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/blog-4.jpg` | `public/static/content/blog/blog-4.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/blog-5.jpg` | `public/static/content/blog/blog-5.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/blog-6.jpg` | `public/static/content/blog/blog-6.jpg` | About, Blog, and Team content | `public/blog.php` | Copied and referenced in blog cards | No |
| `public/static/serv-1.png` | `public/static/content/services/serv-1.png` | About, Blog, and Team content | `public/about.php` | Copied and referenced in the services section | No |
| `public/static/serv-2.png` | `public/static/content/services/serv-2.png` | About, Blog, and Team content | `public/about.php` | Copied and referenced in the services section | No |
| `public/static/serv-3.png` | `public/static/content/services/serv-3.png` | About, Blog, and Team content | `public/about.php` | Copied and referenced in the services section | No |
| `public/static/team-1.jpg` | `public/static/content/team/team-1.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/team-2.jpg` | `public/static/content/team/team-2.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/team-3.jpg` | `public/static/content/team/team-3.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/team-4.jpg` | `public/static/content/team/team-4.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/team-5.jpg` | `public/static/content/team/team-5.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/team-6.jpg` | `public/static/content/team/team-6.jpg` | About, Blog, and Team content | `public/team.php` | Copied and referenced in the team page | No |
| `public/static/catalog/products/fm-tbl-002.jpg` | `public/static/catalog/products/side-tables/fm-tbl-002.jpg` | Product catalogue images | Live DB `products.image_path` is still `static/catalog/products/fm-tbl-002.jpg`; no inspected PHP page explicitly references this file directly | Copied and preserved as a compatibility copy; mapping is pending because the live product catalogue still points to the old path | Pending |

## Notes

- The original files in `public/static/` were not removed, and the new organized copies remain alongside them for compatibility.
- `public/static/catalog/products/sofas/`, `desks/`, `office-chairs/`, and `wardrobes/` currently contain `.gitkeep` placeholders only; no product image assignment was inferred from the existing filenames.
- The current live database is the active catalogue and uses legacy `FUR-*` values with static product images (`static/product-1.png` through `static/product-8.png`) and uploaded product assets. The new product-category layout is not yet mapped into live `products.image_path` values, so no database migration was performed.
