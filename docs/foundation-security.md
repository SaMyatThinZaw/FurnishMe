# Configuration, sessions and public forms

`app/config.php` evaluates the ignored `config/config.local.php` once per request.
It returns an array with optional defaults, independent of a caller's local
variables. `app/url.php` needs only APP_BASE_PATH; the PDO factory separately
validates database settings before constructing a DSN. Installer and maintenance
commands continue to validate their explicit configuration without starting web
sessions. Business contact overrides are read through the same configuration.
The example contact details are fictional and require owner review before hosting.

APP_BASE_PATH is empty for a domain root or a leading-slash mount such as
`/furnishme`. Paths contain ASCII letters, digits, slash, underscore, hyphen,
period, tilde and percent escapes. Escapes cannot hide dot traversal, controls,
backslashes, query/fragment delimiters, colons or nested escapes. Literal spaces,
schemes and protocol-relative paths are rejected. A leading slash is accepted as
an application-relative path. Trailing slashes on the prefix are removed.
`app_url()` separates the path before validation and preserves query/fragment
bytes, including encoded query values and URLs used as query data. Callers must
HTML-escape links and encode query values. Login return destinations remain an
explicit allowlist, rather than arbitrary submitted URLs.

## Sessions and identity

`app/session.php` owns web session policy. The name is FurnishMe plus a hash of
APP_BASE_PATH; the cookie path is the mount followed by `/`, or `/` at domain
root. Cookies are session-only, HttpOnly, SameSite=Lax, and Secure only when the
server's HTTPS value is `on` or `1`. Arbitrary Forwarded/X-Forwarded-* headers
have no authority. Configure a trusted TLS proxy at the server layer before
hosting. Changing mounts or adopting the new cookie name requires signing in
again. PHP's old PHPSESSID cookie is not read or deleted because other apps may
own it. Use a separate hostname for independent root deployments.

Authenticated sessions expire after 30 minutes idle or eight hours absolute by
default. SESSION_IDLE_SECONDS and SESSION_ABSOLUTE_SECONDS accept integer values
from 60 to 604800. Expiration and logout remove account and shopping state. Current
role/activation checks and transactional actor locks remain authoritative.

Guest-to-Customer login preserves cart quantities, revision, signed Add secret
and receipts. It drops stale checkout intent and rotates CSRF. Switching accounts
starts with no previous account state, including cart, checkout/refund intents,
stock review keys and flash messages. Same-account profile updates preserve cart
and recovery state; they no longer perform an unnecessary session-ID rotation.
Reauthentication rotates the ID and CSRF. Forms open before login require reload.

Before identity rotation/logout, a revocation marker is persisted in the old
session. Storage failures return 503 rather than a successful redirect. The
write helper reopens and checks a random marker because session_write_close()
can return true when a handler failed to write. A failed initial revocation write
cannot guarantee invalidation of the previous persistent session; the error does
not claim otherwise. If the revocation marker was saved but destruction failed,
later requests discard the revoked identity. Verify the selected hosting session
handler, locking, persistence and cookie behavior before public acceptance.

Registration/profile messages distinguish a committed write from failed session
refresh; do not repeat a saved operation. Browser username/current-password
autofill replaces the remembered-identifier cookie. Existing username_or_email
cookies are expired at both the legacy root and the current application path.
Browser-saved credentials remain under browser/user control.

## Public form budgets

`app/abuse.php` uses a private local file under ABUSE_STORAGE_PATH (default:
`storage/security`, outside public/). The PHP identity needs create/read/write
access; other users should have none. Set restrictive Windows ACLs or Unix
permissions. Never expose this directory through an alias or web server.

Fixed 15-minute windows allow 100 login attempts per peer, 30 registration,
profile or Contact attempts per peer, and 10 login/profile attempts per normalized
identifier/account. These include unsuccessful attempts. Friendly Contact session
cooldown remains in place. Budgets are shared across sessions and PHP workers.
No permanent account lock is stored, and denied attempts do not extend a window.
Registration duplicate feedback remains explicit for usability, protected by the
peer budget. Login failures use generic feedback for inactive/missing/ambiguous
accounts and run password verification for ordinary unknown identifiers.

One advisory lock protects read, increment and write. Expired counters are pruned
on each write; storage is bounded to 4096 hashed identities and 1 MiB. No submitted
identifiers, passwords or IP addresses are stored verbatim. Corrupt, full or
unwritable storage returns 503; exhausted budgets return 429 with Retry-After.
Crash-damaged storage fails closed and requires private operator repair. Only
remove the counter file while public form requests are paused. Do not unlink its
lock inode while workers may be using it.

This is a single-instance, local-filesystem design. Shared IPs share peer budgets;
attackers can temporarily exhaust account or capacity budgets. Adjusting limits,
multiple hosts, network filesystems, trusted proxy addressing and edge filtering
require deployment review. A proxy must rewrite REMOTE_ADDR from a verified peer
chain upstream; the application never trusts a visitor-supplied forwarding header.
Ordinary POST forms are limited to 64 KiB. Only the Admin Product Create and Edit
entry points opt in to a 6 MiB multipart envelope with a 5 MiB image limit. The
server controls the opt-in. A multipart header on any other route leaves the
64 KiB cap in place. Keep the route-specific Apache and PHP limits aligned as
described in [Apache deployment](apache-deployment.md).

Password verification rejects NUL and inputs over 4096 bytes without imposing a
new minimum on legacy accounts. New Customer passwords remain at least eight
characters and at most 72 bytes; first Admin passwords require twelve characters.
First-Admin CLI entry uses hidden terminal input (PowerShell SecureString on
Windows; terminal echo control on Unix), with no password arguments. Run from a
private interactive terminal. Interactive behavior still needs owner acceptance.

## Diagnostics and verification

Bootstrap installs `deployment/web-errors.php`; deployed Apache may also prepend
it. E_ALL diagnostics are logged privately, public display is disabled, exception
arguments are excluded, and generic 500/503 responses replace uncaught errors.
The header no longer changes error reporting. Direct 403/404 pages retain their
status when configuration is missing. Keep the P41A document-root, private-log,
upload execution and deployment restrictions; this change does not secure an
incorrectly exposed project root.

Run `php tests/test-foundation-security.php` for copied-helper/session/limiter
tests, including explicit failed storage operations and concurrent increments.
Run the four existing isolated UI, checkout-intent and refund suites listed in
[the testing guide](testing.md). These need no application database. Deliberate failure tests emit PHP
warnings; do not hide them or mistake them for assertion failures. A fresh lab
is required for real registration/profile SQL. Never point tests at the store DB.

PHP session references: [write persistence](https://www.php.net/manual/en/function.session-write-close.php)
and [ID rotation](https://www.php.net/manual/en/function.session-regenerate-id.php).
