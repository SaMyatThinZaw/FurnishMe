# Install FurnishMe with Docker

Use a running Docker Engine with Linux containers and the Compose v2-compatible
plugin. Docker Desktop with the WSL 2 backend is one option on Windows. The
pinned Docker Official Images provide PHP 8.5.13 with Apache and MariaDB
11.4.14. The P45B walkthrough used Linux amd64, Docker Engine 29.10.1 and
Compose 5.8.1. The build downloads the base images and GD libraries.

Extract or clone the release outside any web root. Run the commands below in
the release directory containing `compose.yaml`. The default Compose project
name is `furnishme-p45b`. If you already use that name for another checkout,
choose a distinct project with `-p <name>` on **every** Compose command and an
unused web port. Install once per dedicated database volume.

## 1. Create private database credentials

Create `.furnishme-secrets/` and place three different random 64-character hex
values in `root.txt`, `installer.txt` and `runtime.txt`. The values are separate
from web account passwords. Store them in a user-private directory and retain
them for the lifetime of the volumes. These commands create the files without
printing their contents. Existing files are preserved.

PowerShell on Windows, in a directory private to your user:

```powershell
$secretDir = Join-Path (Get-Location) '.furnishme-secrets'
if (Test-Path -LiteralPath $secretDir) { throw 'Use the existing private secrets.' }
New-Item -ItemType Directory -Path $secretDir | Out-Null
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
try {
    foreach ($name in 'root', 'installer', 'runtime') {
        $bytes = New-Object byte[] 32
        $rng.GetBytes($bytes)
        $hex = [BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
        [IO.File]::WriteAllText((Join-Path $secretDir "$name.txt"), $hex, [Text.Encoding]::ASCII)
    }
} finally {
    $rng.Dispose()
}
```

POSIX shell with OpenSSL:

```sh
(umask 077 && mkdir .furnishme-secrets && cd .furnishme-secrets &&
 for name in root installer runtime; do openssl rand -hex 32 > "$name.txt" || exit; done)
```

## 2. Build and initialize the dedicated database

```sh
docker context show
docker compose config --quiet
docker compose build web
docker compose create db
docker compose ps -a db
docker compose up -d --wait db
docker compose exec -T db sh /opt/furnishme/provision-db.sh prepare
docker compose run --rm -T maintenance php scripts/install.php install assessment
```

Verify the selected Docker context, the Compose DB container, its project-owned
`database` volume at `/var/lib/mysql`, and the private `database` network before
running `prepare`. The database listens only inside the Compose network on
`db:3306`. The preparation command creates the empty `furnishme_app` schema and
separate installer and runtime accounts. Assessment installs five categories
and 35 products with all catalogue image files included. Text-free placeholders
stand in for restricted media. See [Media-Substitutions.md](../Media-Substitutions.md).
The optional `base` argument installs five categories and 12 products using
the built-in missing-image display.

If setup errors, inspect the dedicated schema and grants before retrying.
MariaDB DDL can leave partial state. Keep that volume for diagnosis and use a
different, unused Compose project for a clean retry.

## 3. Create the first Administrator and start the web application

Run the first command in a private interactive terminal. Enter your chosen
Administrator username, email and password at the prompts. Each installation
creates its own Administrator locally. When provisioning succeeds, finish
the database setup and start Apache.

```sh
docker compose run --rm maintenance php scripts/create-admin.php create
docker compose exec -T db sh /opt/furnishme/provision-db.sh finish
docker compose up -d web
docker compose ps
```

The web service receives only the runtime secret. Finalization applies the
[restricted web grants](database-privileges.md), locks the installer login and
keeps its trigger grants for the six installed triggers. Apache serves
`public/` at the URL root. Open `http://127.0.0.1:8088/`, register a fictional
Customer on the website, and sign in as Administrator in a separate browser
profile. Use an in-stock product and fictional delivery data to test COD.
In Admin, progress the order through Processing to Completed and confirm the simulated cash
receipt. Check the Customer's receipt and Admin Cash Activity.

If 8088 is occupied, set `FURNISHME_WEB_PORT` to a free port in your shell
(for example, PowerShell `$env:FURNISHME_WEB_PORT = '8089'` or POSIX
`export FURNISHME_WEB_PORT=8089`) before creating the web service and adjust
the URL. The address stays at `127.0.0.1`. Apache allows ordinary request
bodies up to 64 KiB and Admin product create/edit up to 6 MiB, including a
maximum 5 MiB image. JPEG, PNG and WebP uploads use the Linux PHP CLI worker.
Automatic stock movement logging defaults to off. Checkout still deducts stock.
The Docker PHP configuration excludes the shared request-size guard from
OPcache so it reads each route's PHP POST limit at request time.

## 4. Stop or resume

```sh
docker compose stop
docker compose up -d --wait db
docker compose up -d web
```

The named database, product upload and private runtime volumes survive a stop
or web-container recreation. Preserve the volumes and their corresponding
private secrets. PHP sessions, abuse counters and application logs live in
the private runtime volume. This is a loopback installation. Any hosted
deployment needs its own access, TLS and operational review.

For a conventional installation, use the
[fresh installation guide](database-installation.md).
