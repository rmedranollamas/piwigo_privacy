# Changelog

## 2.0.0 — 2026 Modernization & Zero-Defect Security Release

### Security & Access-Control Fixes
* **Warm `user_cache` & early stateless bootstrap (`SEC-001`, `SEC-013`, `SEC-019`):** Rebuilds `build_user($id, true)` whenever `$page['user_use_cache'] === false` or cache metadata is missing, executes `X-PIWIGO-API` & `?auth=` authentication inside early `user_init` before Piwigo `gallery_locked` checks, unlinks empty cookieless session files, and strips any `Set-Cookie` headers on `get.php`.
* **Fail-closed plugin activation guard (`ISM-005`):** Returns `503 Service Unavailable` (`Cache-Control: private, no-store`) if `piwigo_privacy` is deactivated in Piwigo Admin while web server rules still route traffic to `get.php`.
* **Perimeter & containment hardening (`SEC-002`, `SEC-004`, `SEC-008`, `SEC-010`, `SEC-018`, `SEC-021`, `SEC-022`):**
  * Enforces OS `realpath()` directory-boundary containment via `PathAndUrlPolicy`, drops `/_pwg_priv/themes/` and `/_pwg_priv/plugins/` aliases (materializing all theme/plugin derivatives into `_data/i/`), blocks `plugins/*` derivatives when `guest_access = false`, and adds `.htaccess` + `CLI`-only guards on `include/` and `tests/`.
  * Hardens `piwigo-nginx-site` with `disable_symlinks on from=$document_root;`, `PATH_INFO` blocking (`.php/info`, `.inc.php/info`), `.bak`/`.sql`/`.phpt` blocking, and case-insensitive fallback rules.
  * Forces `Content-Disposition: attachment` + sandbox CSP in both `MODE_NGINX` and `MODE_PHP` for `.svg`, `.svgz`, `.html`, `.xml`, and active formats; hardens `action.php` early `'init'` headers and offloads local downloads directly through `AccessVerifier` + `MediaResponder`.
* **Small-original EXIF stripping (`SEC-009`) & pixel-bomb caps (`SEC-007`):** Transparently generates & caches metadata-stripped raster copies inside `_data/i/` for non-HD and `?pshare=` requests when EXIF stripping applies; enforces raster-only extension allowlists and configurable `piwigo_privacy_max_source_pixels` limits.
* **Empty ACL allowlist, timing-safe tokens & open-redirect/CRLF guards (`SEC-003`, `SEC-005`, `SEC-012`, `SEC-017`):** Handles empty `user['image_access_list']` safely, verifies `pshare` tokens with `hash_equals()` and blocks archive downloads (`.zip`) over `?pshare=` while allowing streamable video/audio/PDFs, strips `public`/`s-maxage` tokens from `Cache-Control`, and blocks protocol-relative `//` redirects.

### Architecture, Core Compatibility & Tooling
* **PHP 8.2–8.6 native `GdImageAdapter` & Piwigo 16/17 fidelity:** Eliminates PHP 8.5+ `imagedestroy()` deprecations, adds full GD WebP + alpha transparency + EXIF mirror flip (`2/4/5/7`) support, clamps future derivative `mtime`s, shards locks across 65,536 `LOCK_NB` buckets, and cleans lock files in `maintain.class.php::uninstall()`.
* **RFC 9110 streaming & ecosystem parity:** Implements 3-state `Range` parsing, UTC `DateTimeImmutable` HTTP-dates, strong `If-Range` checks, `svgz` `Content-Encoding: gzip`, `out-of-root` `../upload` streaming fallback, `piwigo-videojs` companion authorization (`.webm`, `.ogv`, `.mp4`, `.m4v`, `.vtt`, `.srt`, `-th_<digits>`), notification `?auth=` token propagation, `ws.php` non-photo `get_element_url` & picture `loc_end_picture` coverage, concrete `Version: 2.0.0`, and symlink/hyphen-safe plugin folder discovery.
* **Admin self-check & Nginx compatibility polish:** Allows comma-separated duplicate `X-Content-Type-Options: nosniff` tokens (and reports exact missing/invalid header names) in `admin.tpl`, allows `LocalFilesEditor` `/local/css/*.css` in `piwigo-nginx-site` while keeping non-CSS files and `/local/config/` denied, and documents webroot `auth.php` and symlink cleanup for v1.x upgrades.
* **Quality bar:** Enforces **PHPStan Level 10 (`bleedingEdge` + `checkUninitializedProperties`)** across PHP `8.2`–`8.6`, **>= 95% PCOV statement coverage**, Nette Tester checks in default and renamed checkout folders, and a real upstream Piwigo `16.5.0` + MariaDB + Nginx + PHP-FPM E2E CI pipeline.

## 1.0.1
* Initial Yoni Jah implementation (`get.php`, `SrcImageProxy`, Naive & Advanced Nginx modes).
