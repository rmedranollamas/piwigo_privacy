# `piwigo_privacy` (v2.0.0)

Privacy and access-control gatekeeper plugin for **Piwigo >= 16.5.0** (including Piwigo 17), **PHP 8.3–8.6** (PHP 8.2 reached security EOL on 2026-12-31), and **Nginx (`X-Accel-Redirect`)**.

Enforces Piwigo user, group, album, privacy-level, HD resolution (`enabled_high`), `Piwigo-private_share`, `pwg_format/`, `piwigo-videojs` companions, `piwigo_lounge`, and `X-PIWIGO-API` permissions on every media file—originals, `pwg_representative` posters, RAW/sidecar formats, and all `i.php` / `_data/i/` derivatives.

> [!IMPORTANT]
> **Minimum Recommended Runtime Baseline:** Run **Piwigo >= 16.5.0** (earlier 16.0–16.4 releases contain critical `i.php` and `X-PIWIGO-API` security advisories) on a **patched PHP 8.3+** runtime and patched Nginx/PHP-FPM packages. **PHP 8.2 reached security End-of-Life on `2026-12-31`**—upgrade to PHP 8.3+ before deploying to production.

## Architecture Overview (v2.0.0)

`piwigo_privacy` operates in **strict two-mode delivery**:

1. **Nginx Zero-Copy Gatekeeper (`MODE_NGINX`, Recommended):**
   * Configured with `$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';` (or `$conf['piwigo_privacy_mode'] = 'nginx';`).
   * Nginx intercepts `/upload/`, `/galleries/`, `/_data/i/`, `/i.php`, and `/i` using `merge_slashes on;` and regex-immune `=` / `^~` locations (plus case-insensitive fallback lockdown, `disable_symlinks on`, `PATH_INFO` blocking, and `limit_except GET HEAD`) and forwards them to [get.php](get.php).
   * [get.php](get.php) authenticates statelessly or via session cookie, verifies warm `user_cache` permissions (`SEC-001`), **closes or unlinks the PHP session lock immediately**, checks indexed ACLs + maintenance lock, generates missing/stale derivatives (including transparent EXIF-stripped copies in `_data/i/` for small originals), and hands delivery back to Nginx via `X-Accel-Redirect: /_pwg_priv/...` (`upload/`, `galleries/`, `_data/i/`).
   * Canonical Piwigo URLs stay untouched, making Web Services (`ws.php`), mobile apps, `piwigo-videojs`, `bootstrap_darkroom`, and **all** `$conf['derivative_url_style']` settings (`0` Auto, `1` Static, `2` `i.php`) work out of the box.
2. **Standalone PHP Mode (`MODE_PHP`, Fallback):**
   * Active whenever `piwigo_privacy_redirect_header` is unset (or set to any value other than `'X-Accel-Redirect'`).
   * Also used automatically for out-of-webroot `../upload` directories unless `$conf['piwigo_privacy_external_upload_prefix']` is configured.
   * Serves authorized files directly via PHP with RFC 9110 Byte-Ranges (`206`), strict `ETag`/`Last-Modified` (`304`), `HEAD`, `gzip`-encoded `.svgz`, forced `Content-Disposition: attachment` on active content, and zero buffering overhead (`X-Accel-Buffering: no`).
   * Displays an explicit reminder banner in *Admin -> Plugins -> Piwigo Privacy* recommending Nginx `X-Accel-Redirect`.
   * > [!WARNING]
     > **Web-Server Perimeter Rules Are Mandatory in `MODE_PHP`:** `MODE_PHP` rewrites HTML/API URLs to route through `get.php`, but **PHP alone cannot stop direct HTTP requests** to static files or Piwigo core's unauthenticated `i.php`. You **MUST** configure your web server (Apache `VirtualHost`/`.htaccess` below or [piwigo-nginx-site](piwigo-nginx-site)) to deny direct access to `/upload/`, `/galleries/`, `/_data/i/`, `/i.php`, `/i`, `/local/`, and `/_data/logs/`.

---

## Installation (Nginx + Piwigo >= 16.5.0)

1. Place this plugin in `plugins/piwigo_privacy`. PHP resolves renamed directories (such as `piwigo_privacy-master`) automatically, **but** if you use a non-default folder name you must also update all 4 `/plugins/piwigo_privacy/` references in [piwigo-nginx-site](piwigo-nginx-site) (see [Custom Paths, Subfolders, Symlinks & Log Redaction](#custom-paths-subfolders-symlinks--log-redaction)). No Composer dependencies are required at runtime.
2. Activate **piwigo_privacy** in *Admin -> Plugins -> Manage*. All `$conf['derivative_url_style']` values (`0`, `1`, `2`) are supported.
   > [!IMPORTANT]
   > If you deactivate `piwigo_privacy` in Piwigo Admin while Nginx still routes `/upload/` to `get.php`, `get.php` **fails closed** with `503 Service Unavailable` (`Cache-Control: private, no-store`) until you either re-enable the plugin or remove the Nginx gatekeeper rules.
3. Configure `local/config/config.inc.php`:

```php
$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';
```

4. Apply the hardened server configuration in [piwigo-nginx-site](piwigo-nginx-site) (enabling the TLS 1.2/1.3 listener, HTTP->HTTPS redirect, `default_server` catch-all, HSTS, redacted `log_format piwigo_redacted`, and adjusting `server_name`, `root`, `/_pwg_priv/{upload,galleries,_data/i}` aliases, and `$php_fpm_upstream`).
5. Visit *Admin -> Plugins -> Piwigo Privacy* and click **Run Perimeter Check** to verify anonymous blocks (`/local/`, `/_data/logs/`, `/admin/include/functions.php/info`, `/plugins/<dir>/include/Config.php`, `/_pwg_priv/upload/probe.jpg`, `/upload/`, `/galleries/`, `/_data/i/`, `/i.php`) and authenticated `get.php` health (`403` with `Cache-Control: private`, `Vary: ... X-PIWIGO-API`, and `X-Content-Type-Options: nosniff`).

> [!NOTE]
> **Upgrading from v1.x:** Legacy `auth.php` has been removed due to security flaws—delete any leftover `auth.php` copy from your Piwigo webroot. Replace old v1.x `location /upload { internal; }` Nginx blocks with the updated [piwigo-nginx-site](piwigo-nginx-site) rules (which use `/_pwg_priv/` `internal;` aliases and `=`/`^~` interception, and no longer require `/_pwg_priv/themes/` or `/_pwg_priv/plugins/` because theme/plugin derivatives always materialize into `_data/i/`). Also replace any symlinks inside `_data/i/`, `galleries/`, or `upload/` with real directories (or bind mounts), since `disable_symlinks on from=$document_root;` rejects symlink traversal with `20: Not a directory`.

---

## Apache / Standalone PHP Mode Perimeter Hardening

If you run Piwigo on **Apache HTTP Server** (using `MODE_PHP`), you **must** block direct client access to media directories, Piwigo core's `i.php` / `/i` derivative endpoints, private config/log directories, and non-public plugin files.

### Option A: Apache 2.4 `<VirtualHost>` (Recommended — works even with `AllowOverride None`)

Add the following directives inside your Piwigo `<VirtualHost>` (if Piwigo is installed in a subfolder such as `/piwigo`, prefix every `^/` pattern below with `/piwigo`):

```apache
# Block direct access to media directories, private _data subdirs (keeping _data/combined .css/.js),
# and non-public Piwigo core/local directories.
<LocationMatch "(?i)^/(?:(?:upload|galleries|local|install|include|tools|doc|template-extension)(?:/|$)|_data(?:/(?!combined/[^/]+\.(?:css|js)$)|$))">
    Require all denied
</LocationMatch>

# Block direct execution of unauthenticated core i.php / clean /i and post-install/upgrade scripts.
<LocationMatch "(?i)^/(?:i(?:\.php)?|install\.php|upgrade\.php|upgrade_feed\.php)(?:/|$)">
    Require all denied
</LocationMatch>

# Lock down piwigo_privacy plugin files except get.php and default.png
# (update /plugins/piwigo_privacy/ if installed under a renamed folder).
<LocationMatch "(?i)^/plugins/piwigo_privacy/(?!(?:get\.php|default\.png)$)">
    Require all denied
</LocationMatch>

<LocationMatch "^/plugins/piwigo_privacy/default\.png$">
    <IfModule mod_headers.c>
        Header always set Cache-Control "private, no-store"
        Header always set X-Content-Type-Options "nosniff"
    </IfModule>
</LocationMatch>
```

### Option B: Piwigo Webroot `.htaccess` (When `<VirtualHost>` Access Is Unavailable)

Place this in Piwigo's webroot `.htaccess` (requires **`AllowOverride FileInfo Limit`** and `mod_rewrite` enabled; Apache automatically strips subfolder prefixes inside directory `.htaccess` files):

```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^(?:(?:upload|galleries|local|install|include|tools|doc|template-extension)(?:/|$)|_data(?:/(?!combined/[^/]+\.(?:css|js)$)|$)) - [F,L,NC]
    RewriteRule ^i(?:\.php)?(?:/|$) - [F,L,NC]
    RewriteRule ^(?:install|upgrade|upgrade_feed)\.php(?:/|$) - [F,L,NC]
</IfModule>
```

> [!NOTE]
> **Bundled Plugin `.htaccess` Files & `AllowOverride`:** This plugin ships [`.htaccess`](.htaccess) (allowing only `get.php` and `default.png` in plugin root), [`include/.htaccess`](include/.htaccess), and [`tests/.htaccess`](tests/.htaccess) in dual Apache 2.2/2.4 syntax. They take effect only when Apache enables **`AllowOverride Limit`** (or `AuthConfig`/`All`) for the plugin directory; if your server runs with `AllowOverride None`, enforce the `<LocationMatch>` rules in Option A above.

---

## Custom Paths, Subfolders, Symlinks & Log Redaction

* **Renamed Plugin Directory (`plugins/piwigo_privacy-master/`):** PHP resolves renamed plugin directories automatically, but [piwigo-nginx-site](piwigo-nginx-site) hardcodes `/plugins/piwigo_privacy/` in **4 places** (marked `PLUGIN-DIR [1/4]` through `[4/4]`): `$pwg_get`, the plugin lockdown regex `location ~* ^/plugins/piwigo_privacy/...`, `location = /plugins/piwigo_privacy/default.png`, and `location = /plugins/piwigo_privacy/get.php`. Update **all 4** to match your directory name.
* **Custom In-Webroot `$conf['upload_dir']` or `$conf['data_location']`:** [piwigo-nginx-site](piwigo-nginx-site) gates the default `/upload/`, `/galleries/`, `/_data/i/`, and `/_data/` paths. If you configure a custom in-webroot `upload_dir` or `data_location`, you **must** add matching `^~` gatekeeper/lockdown blocks, update the `~*` fallback gatekeeper, and add matching `/_pwg_priv/` `internal; alias` blocks—otherwise Nginx will serve those custom directories statically without authentication.
* **Out-of-Webroot `$conf['upload_dir'] = '../upload'`:** By default, `piwigo_privacy` serves out-of-webroot uploads via verified PHP streaming (`MODE_PHP`). To use zero-copy Nginx delivery instead, set `$conf['piwigo_privacy_external_upload_prefix'] = '/_pwg_priv_ext/';` and uncomment the `location ^~ /_pwg_priv_ext/upload/` template in [piwigo-nginx-site](piwigo-nginx-site) (`MediaResponder` retains the leading `upload/` segment from `../upload/...`, redirecting to `/_pwg_priv_ext/upload/...`).
* **Subfolder Installations (e.g. `https://example.com/piwigo/`):** Set `set $pwg_prefix "/piwigo";` in [piwigo-nginx-site](piwigo-nginx-site) and prefix **every** annotated prefix (`^~`), exact (`=`), and root-anchored regex (`~* ^/...`) location—especially `/i.php`, `/i`, and the case-insensitive fallback gatekeeper regex. Leaving the regexes unprefixed can expose `/piwigo/i.php` directly to unauthenticated callers.
* **External Symlinks & `disable_symlinks`:** Both Nginx (`disable_symlinks on from=$document_root;`) and PHP (`PathAndUrlPolicy::assertRealFileContained()`) **fail closed** (`403`/`404`) on external symlinks inside `galleries/` or `upload/` (as well as multi-level `../../upload` paths and symlinked plugin directories under `disable_symlinks`). Use OS **bind mounts** (`mount --bind`) instead of symlinks for external media trees or shared plugin directories.
* **Access Log & Debug Log Token Redaction:** Nginx's default `combined` `access_log` format logs cleartext `?auth=` and `?pshare=` query tokens from `$request` and `$http_referer`. If your gallery uses notification keys (`?auth=`) or `Piwigo-private_share` (`?pshare=`), enable the `log_format piwigo_redacted` snippet in [piwigo-nginx-site](piwigo-nginx-site) inside your `http {}` block. Keep `$conf['piwigo_privacy_debug'] = false;` in production, as enabling it includes request URI context in denial logs.

---

## Configuration Options (`local/config/config.inc.php`)

| Config Key | Default | Description |
| :--- | :--- | :--- |
| `$conf['piwigo_privacy_redirect_header']` | `null` | Set `'X-Accel-Redirect'` to enable Nginx zero-copy mode. Any other value falls back cleanly to `MODE_PHP` (which still requires web-server perimeter blocking). |
| `$conf['piwigo_privacy_mode']` | Auto | Force `'nginx'` or `'php'`. |
| `$conf['piwigo_privacy_internal_prefix']` | `'/_pwg_priv/'` | Internal Nginx `location ^~ ... { internal; alias ...; }` prefix for in-root `upload/`, `galleries/`, `_data/i/`. |
| `$conf['piwigo_privacy_external_upload_prefix']` | `null` | Optional internal Nginx prefix (e.g. `'/_pwg_priv_ext/'`) for out-of-webroot `$conf['upload_dir'] = '../upload'` deployments (defaults to verified PHP streaming when `null`; see commented `/_pwg_priv_ext/upload/` template in `piwigo-nginx-site`). |
| `$conf['piwigo_privacy_rewrite_urls']` | `false` in Nginx, `true` in PHP | Override URL rewriting behavior (transparent interception requires `false`). |
| `$conf['piwigo_privacy_base_path']` | Auto from `SCRIPT_NAME` / `get_absolute_root_url` | Explicit URL base path for custom subpath reverse proxies (e.g. `'/piwigo/'`). |
| `$conf['piwigo_privacy_cache_control']` | `'private, max-age=300, must-revalidate'` | `Cache-Control` response header (always enforces `private` / `no-store`; never `public`). |
| `$conf['piwigo_privacy_corp']` | `'same-origin'` | `Cross-Origin-Resource-Policy` header (`'same-origin'`, `'same-site'`, etc.). |
| `$conf['piwigo_privacy_strip_metadata']` | `false` | Force stripping EXIF/IPTC metadata on all generated derivatives and on small raster originals served to **non-HD users** (`enabled_high = false`, guests, `?pshare=`). Note: Piwigo defaults to `enabled_high = 'true'` for user accounts; users with `enabled_high = true` continue receiving unmodified originals when accessing originals directly. |
| `$conf['piwigo_privacy_max_source_pixels']` | `100000000` | Pixel ceiling (100 MP default) rejecting image decompression bombs with `422`. |
| `$conf['piwigo_privacy_default_redirect']` | `false` | Redirect denied media requests (`302 Found`, `no-store`, with loop/XHR guards) to fallback image instead of `401`/`403`. |
| `$conf['piwigo_privacy_default_image']` | `default.png` | Custom fallback image URL when `piwigo_privacy_default_redirect` is enabled. |
| `$conf['piwigo_privacy_allow_whitespaces']` | `false` | Permit spaces in synchronized filenames while preserving `sync_chars_regex`. |
| `$conf['piwigo_privacy_allow_special_chars']` | `false` | Permit UTF-8 / special characters in filenames (traversal, Bidi overrides, dotfiles & control bytes stay unconditionally blocked). |
| `$conf['piwigo_privacy_log_denials']` | `false` | Log rejected media requests concisely via `$logger->debug()` / `error_log()`. |
| `$conf['piwigo_privacy_debug']` | `false` | Include request URI context in denial logs. Keep `false` in production and redact `?auth=`/`?pshare=` tokens in web-server access logs. |

---

## Development & Automated Verification

Composer dev dependencies are strictly for local/CI verification and are not shipped in production release archives (`.gitattributes` `export-ignore`):

```bash
composer install
composer lint           # php -l across every .php and .phpt file
composer phpstan        # PHPStan Level 10 (bleedingEdge + checkUninitializedProperties)
composer test           # Nette Tester suite (unit, security regression, subprocess E2E)
composer test:coverage  # PCOV >= 95.0% production statement coverage gate
```
