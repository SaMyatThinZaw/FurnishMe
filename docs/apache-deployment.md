# Apache deployment

Use a dedicated Apache 2.4 service and place the checkout outside every existing document root, alias, and user-directory mapping. On Windows, `C:/Sites/FurnishMe` is an example. Serve its `public/` directory. Keep the rest of the project, private logs, TLS keys, and PHP session and temporary directories outside web mappings.

## Configure the site

1. From the dedicated server configuration, load `mod_authz_core`, `mod_alias`, `mod_dir`, `mod_log_config`, `mod_mime`, and the platform-compatible PHP module. Enable PHP PDO MySQL, fileinfo, and mbstring. Enable GD with JPEG, PNG and WebP support in the PHP CLI executable used for upload validation. Use a compatible threaded PHP build for Apache on Windows. Load `mod_ssl` and its platform dependencies for a TLS listener.
2. Create the private log directory, the configured PHP session and temporary directories, the `ABUSE_STORAGE_PATH` directory (default `storage/security`), and `public/uploads/products` before starting the service. Give the service read access to code and the local configuration, write access to private logs, session, temp and abuse storage, and modify access to `public/uploads/products`. Protect the parent `public/uploads` directory and all other application code and assets from writes by the service. Use the host's file ownership or Windows ACLs to limit access.
3. Adapt the following in the dedicated server configuration. This example binds to loopback. Set the main fallback document root to a separate empty directory with access denied. Keep the configuration free of inherited shared aliases, CGI or PHP aliases, user directories, proxy fallbacks, and catch-all rewrites. The FurnishMe include denies access to the checkout at server scope and permits `public/` within the FurnishMe virtual host.

   ```apache
   Listen 127.0.0.1:8088
   ServerName 127.0.0.1:8088
   ServerTokens Prod
   DocumentRoot "C:/Sites/FurnishMe-empty"
   <Directory />
       AllowOverride None
       Options None
       Require all denied
   </Directory>

   Define FURNISHME_ADDRESS 127.0.0.1:8088
   Define FURNISHME_HOST 127.0.0.1:8088
   Define FURNISHME_PROJECT "C:/Sites/FurnishMe"
   Define FURNISHME_LOG_DIR "C:/Sites/FurnishMe-private/logs"
   Include "C:/Sites/FurnishMe/deployment/apache-furnishme.conf"
   ```

4. Set `APP_BASE_PATH` in `config/config.local.php` to `''` for the root layout. For a deliberate mount at `/furnishme`, define `FURNISHME_PREFIX /furnishme` and `FURNISHME_EMPTY_ROOT "C:/Sites/FurnishMe-empty"` before the include and set `APP_BASE_PATH` to `'/furnishme'`. Use one leading slash and simple ASCII path segments made of letters, digits, underscores, or hyphens, with no trailing slash. The prefixed layout maps that prefix to `public/` and denies the fallback root.
5. Run `httpd -t -f <dedicated-config>` and `httpd -S -f <dedicated-config>` before enabling the dedicated listener. Review effective document roots, vhost selection, aliases and inherited mappings on all other listeners, including default hosts. Keep any validation service on loopback. Use dummy files in a separate copy to confirm that internal folders, including `tests/` and `storage/`, and Git metadata are inaccessible. Check the site root, a stylesheet, an authorized image, an upload-directory request, and a missing URL. The expected missing response is HTTP 404 with the FurnishMe error page when configuration is available.

## TLS and sessions

For direct TLS, define `FURNISHME_TLS`, `FURNISHME_TLS_CERT`, and `FURNISHME_TLS_KEY` before the include, and set the listener and host to match the TLS endpoint. The PHP session uses Apache's HTTPS state to set `Secure`, and logout uses the same cookie path and security attributes. At a TLS-terminating proxy, restrict backend access to the trusted proxy and configure Apache/PHP to recognize TLS from that trusted connection. Never derive HTTPS state from an unrestricted client header. Verify HTTPS, authenticated cache headers, and the session creation and logout headers in the chosen topology. Keep session files private.

## Error handling and uploads

The vhost loads `deployment/web-errors.php` before PHP entry points. It returns generic HTTP 500 responses for uncaught application exceptions and HTTP 503 with `Retry-After` for an unavailable database connection. The private PHP log records the exception type and source location. The vhost disables displayed diagnostics and exception arguments. Set `display_errors=Off`, `display_startup_errors=Off`, and `log_errors=On` in the dedicated PHP INI as well to cover PHP startup. Restrict and rotate the Apache and PHP logs. Existing application-specific log messages can contain operational details. Request logs use method, status and byte count with remote address and time, omitting URLs and query strings.

The isolated PHP CLI image worker fully decodes JPEG, PNG, and WebP including
pixel data. Enable GD with all three decoders in the CLI runtime and verify
them with `gd_info()`. Where the web runtime cannot locate the PHP CLI in
`PHP_BINDIR`, set `PRODUCT_IMAGE_PHP_CLI` to its absolute path in the private
configuration. The service needs `proc_open` and permission to launch that
binary and access the upload temporary file. The decoder has five seconds and
a 192 MiB PHP memory budget. A stalled or failed decoder rejects the upload.
Animated WebP uses the same worker to validate each frame's pixel data and
canvas bounds. Existing image files remain in their current locations.
Apache disables script handling and directory listing under `uploads/` and
serves approved JPEG, PNG, WebP, GIF, and AVIF names as static images. Simple
legacy names may contain internal periods. The application only removes
unreferenced uploads with generated names after confirmed database writes.
Inventory uploads before switching a deployment and confirm referenced images
match this naming rule. Keep imports and original media outside writable paths.

The example uses `mod_php`. A PHP-FPM deployment needs equivalent PHP settings in its dedicated pool and an explicitly scoped PHP handler. Verify the same failure, mapping and upload checks in that setup before using it.

The example applies `LimitRequestBody 65536` and `post_max_size=64K` to ordinary
routes. Product Create and Edit use a 6 MiB request limit with
`post_max_size=6M`, `upload_max_filesize=5M` and enabled PHP file uploads. The
envelope leaves 1 MiB above the image limit for the 65,535-byte description,
the 50-character SKU, 180-character name, 200-byte slug, numeric and status
fields, CSRF and stock fields, and multipart framing. With conventional browser
framing the fields and overhead fit within 70 KiB. Keep PHP's memory limit
above its POST limit and use a private writable upload temporary directory.
PHP parses the body before application code. Apply the route-specific request
limits at the HTTP ingress too, keep a valid Content-Length for nonempty POST
forms, and verify both root and prefixed site layouts when using a proxy.
