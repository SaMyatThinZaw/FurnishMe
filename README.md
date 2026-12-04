# FurnishMe

FurnishMe V1.0 is a furniture storefront and administration system originally built as an educational certification project. This is the single official application for source distribution, independent installation, Docker and hosting. The 35-product catalogue includes one permitted product photograph and uses text-free placeholders for the other 34. See [Media-Substitutions.md](Media-Substitutions.md). Use fictional personal and delivery information when testing.

- **Guests** browse Home, Shop and Product Detail, build a session cart, send contact messages, and register or sign in.
- **Customers** check out by COD, view their own orders and printable documents, and edit eligible pending delivery details.
- **Administrators** manage the catalogue and stock, review the contact inbox, progress orders, record received COD and completed full cash refunds, and review Cash Activity.

## Install and run

Use the [Docker installation guide](docs/docker-installation.md) for an isolated installation, or install conventionally with 64-bit PHP 8.2+ and MariaDB. The [fresh installation guide](docs/database-installation.md) explains how to provision an empty database, run `php scripts/install.php install assessment`, create the first Administrator, switch to the limited runtime account, and start the loopback site. The separate `base` profile provides 12 unillustrated products for development. Both profiles install the same schema.

Local verification used Windows PHP 8.2.12 and MariaDB 10.4.32. Selected offline checks also ran on Windows PHP 8.5.0. Use `php scripts/create-admin.php create` interactively to create the first Administrator, then register a Customer account. Use separate browser profiles for the two roles.

## Verification

For independent testing, follow the installation guide, create an Administrator and Customer, and use separate browser profiles with synthetic data.

The local P43 checks accepted customer isolation, commerce workflows and the F01 guest-cart and F02 cart recovery visibility corrections. Cash Activity displays recorded COD payments and refunds. Manual Cashbook operations are retired. The interface provides on-screen confirmations and order updates. Target hosting, TLS and physical-device acceptance remain outstanding.

## Source distribution and publication

The planned GitHub repository will start private. The owner authorizes coworkers and the instructor to download, install and run the approved package for educational evaluation. Public visibility requires publication acceptance. The owner confirms that the instructor created the original FurnishMe template and permits its publication and use. FurnishMe has no general open-source licence at this stage. Third-party files retain their applicable terms and notices. See [image credits and publication restrictions](docs/image-credits.md) for the media restrictions and their history.

Hosted and GitHub publication require owner acceptance. Distribute only the permitted media in the approved payload. The original files held in P44C remain restricted until separately cleared.

Before publishing, verify the exact distribution or hosted payload, including media permissions, fresh-install asset paths and exclusion of private configuration, data and Git history. For public hosting, use a fresh synthetic database and verify TLS, the `public/` document root, runtime permissions, Admin access, backups and recovery on the target host. See the [Apache deployment guide](docs/apache-deployment.md).

## Architecture and project map

PHP page controllers serve HTML and handle form submissions. Pages compose shared templates and call application helpers. PDO connects to MariaDB with prepared statements for submitted values. CSS and vanilla JavaScript provide responsive layouts and progressive enhancement. The application serves local Bootstrap Icons and loads Remix Icon and Poppins from CDNs.

| Path | Responsibility |
| --- | --- |
| `public/` | Customer and Administrator entry points, browser assets and the public document root |
| `app/`, `components/` | Application helpers and shared PHP templates |
| `config/`, `storage/` | Configuration examples and private runtime storage |
| `database/`, `scripts/` | Schema, seeds, historical migrations and operator commands |
| `deployment/`, `tests/`, `docs/` | Apache examples, fixtures and technical documentation |

## Documentation index

- **Operate and verify:** [Docker installation](docs/docker-installation.md), [conventional installation and extensions](docs/database-installation.md), [database privileges](docs/database-privileges.md), [Apache deployment](docs/apache-deployment.md), [testing](docs/testing.md) and [engineering rules](AGENTS.md).
- **Understand the application:** [Commerce and transaction contracts](docs/commerce-workflow.md), [foundation security](docs/foundation-security.md) and [frontend assets](docs/frontend-assets.md).
- **Review catalogue assets:** [Assessment catalogue setup](docs/demo-catalog-setup.md), [historical catalogue proposal](docs/final-product-catalogue.md), [image import](docs/catalog-image-import.md), [image credits](docs/image-credits.md) and [team portraits](docs/team-portrait-manifest.md).
- **Historical development:** [Development status snapshot](docs/development-status.md), [asset migration record](docs/asset-migration-map.md) and [demo catalogue planning](docs/demo-catalog.md).

Cash Activity totals cover all recorded payments and refunds when no tracking header exists; an approved tracking boundary limits totals when one exists. Automatic checkout and cancellation stock movement logs are optional. Product uploads require a compatible GD decoder. No public deployment has been verified.
