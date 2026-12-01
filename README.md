# `piwigo_privacy` (2026 / v2.0.0)

Privacy and access-control gatekeeper plugin for **Piwigo 16+**, **PHP 8.2–8.5**, and **Nginx (`X-Accel-Redirect`)**.

Enforces Piwigo user, group, album, privacy-level, HD resolution (`enabled_high`), `Piwigo-private_share`, `pwg_format/`, `piwigo-videojs` companions, `piwigo_lounge`, and `X-PIWIGO-API` permissions on every media file—originals, `pwg_representative` posters, RAW/sidecar formats, and all `i.php` / `_data/i/` derivatives.

## Architecture Overview (v2.0.0)

`piwigo_privacy` operates in **strict two-mode delivery**:

1. **Nginx Zero-Copy Gatekeeper (`MODE_NGINX`, Recommended):**
   * Configured with `$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';` (or `$conf['piwigo_privacy_mode'] = 'nginx';`).
   * Nginx intercepts `/upload/`, `/galleries/`, `/_data/i/`, `/i.php`, and `/i` using regex-immune `^~` / exact script locations (with `disable_symlinks on`, `PATH_INFO` blocking, and case-insensitive extension/prefix hardening) and forwards them to [get.php](get.php).
   * [get.php](get.php) authenticates statelessly or via session cookie, verifies warm `user_cache` permissions (`SEC-001`), **closes or unlinks the PHP session lock immediately**, checks indexed ACLs + maintenance lock, generates missing/stale derivatives (including transparent EXIF-stripped copies in `_data/i/` for small originals), and hands delivery back to Nginx via `X-Accel-Redirect: /_pwg_priv/...` (`upload/`, `galleries/`, `_data/i/`).
   * Canonical Piwigo URLs stay untouched, making Web Services (`ws.php`), mobile apps, `piwigo-videojs`, `bootstrap_darkroom`, and **all** `$conf['derivative_url_style']` settings (`0` Auto, `1` Static, `2` `i.php`) work out of the box.
2. **Standalone PHP Mode (`MODE_PHP`, Fallback):**
   * Active whenever `piwigo_privacy_redirect_header` is unset (or set to any value other than `'X-Accel-Redirect'`).
   * Also used automatically for out-of-webroot `../upload` directories unless `$conf['piwigo_privacy_external_upload_prefix']` is configured.
   * Serves authorized files directly via PHP with RFC 9110 Byte-Ranges (`206`), strict `ETag`/`Last-Modified` (`304`), `HEAD`, `gzip`-encoded `.svgz`, forced `Content-Disposition: attachment` on active content, and zero buffering overhead (`X-Accel-Buffering: no`).
   * Displays an explicit reminder banner in *Admin -> Plugins -> Piwigo Privacy* recommending Nginx `X-Accel-Redirect`.

---

## Installation (Nginx + Piwigo 16)

1. Place this plugin in `plugins/piwigo_privacy` (directory names such as `piwigo_privacy-master` or symlinks are also resolved automatically). No Composer dependencies are required at runtime.
2. Activate **piwigo_privacy** in *Admin -> Plugins -> Manage*. All `$conf['derivative_url_style']` values (`0`, `1`, `2`) are supported.
   > [!IMPORTANT]
   > If you deactivate `piwigo_privacy` in Piwigo Admin while Nginx still routes `/upload/` to `get.php`, `get.php` **fails closed** with `503 Service Unavailable` (`Cache-Control: private, no-store`) until you either re-enable the plugin or remove the Nginx gatekeeper rules.
3. Configure `local/config/config.inc.php`:

```php
$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';
```

4. Apply the hardened server configuration in [piwigo-nginx-site](piwigo-nginx-site) (adjusting `server_name`, `root`, `/_pwg_priv/{upload,galleries,_data/i}` aliases, TLS certificates, and `$php_fpm_upstream`).
5. Visit *Admin -> Plugins -> Piwigo Privacy* and click **Run Perimeter Check** to verify anonymous blocks (`/local/`, `/_data/logs/`, `/admin/include/functions.php/info`, `/upload/`, `/i.php`) and authenticated `get.php` health.

> [!NOTE]
> **Upgrading from v1.x:** Legacy `auth.php` has been removed due to security flaws. Replace old v1.x `location /upload { internal; }` Nginx blocks with the updated [piwigo-nginx-site](piwigo-nginx-site) rules (which use `/_pwg_priv/` `internal;` aliases and `^~` interception, and no longer require `/_pwg_priv/themes/` or `/_pwg_priv/plugins/` because theme/plugin derivatives always materialize into `_data/i/`).

---

## Configuration Options (`local/config/config.inc.php`)

| Config Key | Default | Description |
| :--- | :--- | :--- |
| `$conf['piwigo_privacy_redirect_header']` | `null` | Set `'X-Accel-Redirect'` to enable Nginx zero-copy mode. Any other value falls back cleanly to `MODE_PHP`. |
| `$conf['piwigo_privacy_mode']` | Auto | Force `'nginx'` or `'php'`. |
| `$conf['piwigo_privacy_internal_prefix']` | `'/_pwg_priv/'` | Internal Nginx `location ^~ ... { internal; alias ...; }` prefix for in-root `upload/`, `galleries/`, `_data/i/`. |
| `$conf['piwigo_privacy_external_upload_prefix']` | `null` | Optional internal Nginx prefix for out-of-webroot `$conf['upload_dir'] = '../...'` deployments (defaults to verified PHP streaming when `null`). |
| `$conf['piwigo_privacy_rewrite_urls']` | `false` in Nginx, `true` in PHP | Override URL rewriting behavior (transparent interception requires `false`). |
| `$conf['piwigo_privacy_base_path']` | Auto from `SCRIPT_NAME` | Explicit URL base path for custom subpath reverse proxies (e.g. `'/piwigo/'`). |
| `$conf['piwigo_privacy_cache_control']` | `'private, max-age=300, must-revalidate'` | `Cache-Control` response header (always enforces `private` / `no-store`; never `public`). |
| `$conf['piwigo_privacy_corp']` | `'same-origin'` | `Cross-Origin-Resource-Policy` header (`'same-origin'`, `'same-site'`, etc.). |
| `$conf['piwigo_privacy_strip_metadata']` | `false` | Force stripping EXIF/IPTC metadata on all generated derivatives and small raster originals served via `get.php`. |
| `$conf['piwigo_privacy_max_source_pixels']` | `100000000` | Pixel ceiling (100 MP default) rejecting image decompression bombs with `422`. |
| `$conf['piwigo_privacy_default_redirect']` | `false` | Redirect denied media requests (`302 Found`, `no-store`, with loop/XHR guards) to fallback image instead of `401`/`403`. |
| `$conf['piwigo_privacy_default_image']` | `default.png` | Custom fallback image URL when `piwigo_privacy_default_redirect` is enabled. |
| `$conf['piwigo_privacy_allow_whitespaces']` | `false` | Permit spaces in synchronized filenames while preserving `sync_chars_regex`. |
| `$conf['piwigo_privacy_allow_special_chars']` | `false` | Permit UTF-8 / special characters in filenames (traversal, Bidi overrides, dotfiles & control bytes stay unconditionally blocked). |
| `$conf['piwigo_privacy_log_denials']` | `false` | Log rejected media requests concisely via `$logger->debug()` / `error_log()`. |
| `$conf['piwigo_privacy_debug']` | `false` | Include request URI context in denial logs. |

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
