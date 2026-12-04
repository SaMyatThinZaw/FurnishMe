# Fresh FurnishMe installation

This guide covers conventional installation. For Docker, follow the [Docker installation guide](docker-installation.md). Use an empty, dedicated MariaDB database. Both profiles install the canonical schema with eleven tables, six triggers and the current constraints.

| Profile | Command | Catalogue |
| --- | --- | --- |
| Assessment (recommended) | `php scripts/install.php install assessment` | Five categories, 35 products (34 text-free placeholders in the official release), and five curated Featured products |
| Base | `php scripts/install.php install base` | Five categories and 12 products with the built-in missing-image display. Omitting the profile selects base. |

Each profile applies one seed. Orders, stock history, payment and refund records, Cashbook tables, accounts and messages start empty.

## Requirements and startup

1. Use 64-bit PHP 8.2 or newer with PDO MySQL, mbstring, fileinfo, session and filter. Enable GD JPEG, PNG and WebP in the CLI that decodes uploads. Use MariaDB 10.4 or a compatible, verified version. Node is needed for JavaScript tests and dependency tooling. Runtime vendor files are included.
2. Keep the project outside shared document roots. Ask the DBA to provision a dedicated empty schema and separate installer and web logins using the [database privileges guide](database-privileges.md). Keep a private maintenance copy for the installer and first-Administrator command.
3. In that copy, create `config/config.local.php` from `config/config.example.php`. Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASSWORD` to the installer target. Set `APP_BASE_PATH` to an empty string for the loopback commands below. Confirm the target and run one profile command from the table. The official release includes all 35 assessment records. Text-free placeholders stand in for media not cleared for distribution documented in [Media-Substitutions.md](../Media-Substitutions.md). Run the installer directly from the extracted release with the bundled images.
4. With the maintenance credential and required first-admin grant, run `php scripts/create-admin.php create` in a private interactive terminal. Enter a unique username, email and password at the prompts. The command hashes the password and refuses a second Administrator. Keep credentials out of command-line arguments and records.
5. Configure the application copy with the limited runtime credentials and preserve the trigger definer as explained in the privileges guide. Leave `STOCK_AUTO_MOVEMENTS_ENABLED` at its example default of false until the provenance schema and runtime grants are verified for automatic logging. Stock still decrements and restores, and manual adjustments have their own movement history.
6. From the application root, start a local server. Use a free loopback port and ensure the PHP identity can write the four runtime directories and its configured temporary directory.

   ```powershell
   New-Item -ItemType Directory -Force -Path storage/logs,storage/sessions,storage/security,public/uploads/products | Out-Null
   php -d session.save_path=storage/sessions -d display_errors=Off -d log_errors=On -d error_log=storage/logs/php.log -S 127.0.0.1:8088 -t public
   ```

   Open `http://127.0.0.1:8088/`. For Apache, use the [deployment guide](apache-deployment.md). Validate runtime permissions, HTTPS and error handling for the target host.

## Existing databases and partial installation

The installer refuses a target with visible tables or views. Give it only a DBA-verified empty schema. Never use it to add catalogue data to an existing installation. A failed import can leave partial schema changes because MariaDB DDL commits implicitly. Inspect the target before deciding how to recover.

Fresh installs already include commerce, contact, payments, stock provenance, Cashbook compatibility tables and refunds. For a historical upgrade, inventory the actual schema and backups, review the relevant SQL and CLI checks under `database/migrations/` and `scripts/`, and exercise the matching upgrade in isolation. A successful fresh install does not certify any legacy upgrade sequence.
