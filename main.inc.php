<?php
declare(strict_types=1);

/*
Plugin Name: piwigo_privacy
Version: 2.0.0
Description: Keep your Piwigo gallery media private with Nginx X-Accel-Redirect, full i.php derivative access control, and Piwigo 16 support.
Plugin URI: https://github.com/rmedranollamas/piwigo_privacy
Author: Yoni Jah / rmedranollamas
Author URI: https://github.com/rmedranollamas/piwigo_privacy
Has Settings: true
*/

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/include/autoload.php';

/**
 * Resolves the active plugin folder name accurately across symlinks and non-default checkouts.
 */
function pwg_privacy_get_plugin_dir(): string
{
    $loadedPlugins = isset($GLOBALS['pwg_loaded_plugins']) && is_array($GLOBALS['pwg_loaded_plugins'])
        ? $GLOBALS['pwg_loaded_plugins']
        : null;
    $pluginsPath = defined('PHPWG_PLUGINS_PATH') ? (string) constant('PHPWG_PLUGINS_PATH') : null;

    return PiwigoPrivacy\Config::resolvePluginDirName(__DIR__, $_SERVER, $loadedPlugins, $pluginsPath);
}

/**
 * Returns the memoized normalized Config object for the current $conf state.
 */
function pwg_privacy_get_config(bool $refresh = false): PiwigoPrivacy\Config
{
    static $cachedConfig = null;
    static $cachedFingerprint = null;

    global $conf;
    $confArr = is_array($conf) ? $conf : [];
    $pluginDir = pwg_privacy_get_plugin_dir();

    $fingerprint = md5(serialize([
        $pluginDir,
        $confArr['piwigo_privacy_redirect_header'] ?? null,
        $confArr['piwigo_privacy_mode'] ?? null,
        $confArr['piwigo_privacy_internal_prefix'] ?? null,
        $confArr['piwigo_privacy_external_upload_prefix'] ?? null,
        $confArr['piwigo_privacy_rewrite_urls'] ?? null,
        $confArr['piwigo_privacy_default_redirect'] ?? null,
        $confArr['piwigo_privacy_default_image'] ?? null,
        $confArr['piwigo_privacy_strip_metadata'] ?? null,
        $confArr['piwigo_privacy_cache_control'] ?? null,
        $confArr['piwigo_privacy_corp'] ?? null,
        $confArr['piwigo_privacy_debug'] ?? null,
        $confArr['piwigo_privacy_log_denials'] ?? null,
        $confArr['piwigo_privacy_base_path'] ?? null,
        $confArr['piwigo_privacy_max_source_pixels'] ?? null,
        $confArr['gallery_locked'] ?? null,
        $confArr['upload_dir'] ?? null,
        $confArr['data_location'] ?? null,
        $confArr['derivative_dir'] ?? null,
        $confArr['guest_access'] ?? null,
        $confArr['show_exif'] ?? null,
        $confArr['enable_formats'] ?? null,
        $confArr['picture_ext'] ?? null,
        $confArr['file_ext'] ?? null,
        $confArr['format_ext'] ?? null,
        $confArr['mime_types_for_ext'] ?? null,
    ]));

    if (!$refresh && $cachedConfig instanceof PiwigoPrivacy\Config && $cachedFingerprint === $fingerprint) {
        return $cachedConfig;
    }

    $cachedConfig = PiwigoPrivacy\Config::fromPiwigoConf($confArr, $pluginDir);
    $cachedFingerprint = $fingerprint;
    return $cachedConfig;
}

/**
 * Extracts active stateless media-view tokens (?pshare= and notification ?auth=) when safe.
 *
 * @return array{pshare: ?string, auth: ?string}
 */
function pwg_privacy_get_active_tokens(): array
{
    global $page;

    $pshare = null;
    if (is_array($page)
        && ($page['section'] ?? '') === 'pshare'
        && isset($page['pshare_key'])
        && is_string($page['pshare_key'])
        && preg_match(PiwigoPrivacy\RequestParser::PSHARE_KEY_REGEX, $page['pshare_key']) === 1
    ) {
        $pshare = $page['pshare_key'];
    }

    // Only propagate 30-character notification auth keys (never API keys containing secrets).
    $auth = null;
    if (isset($_GET['auth'])
        && is_string($_GET['auth'])
        && preg_match('/^[a-zA-Z0-9]{30}$/', $_GET['auth']) === 1
    ) {
        $auth = $_GET['auth'];
    }

    return ['pshare' => $pshare, 'auth' => $auth];
}

if (!defined('PWG_PRIVACY_GATEKEEPER')) {
    $pwgPrivacyPriority = defined('EVENT_HANDLER_PRIORITY_NEUTRAL') ? (int) constant('EVENT_HANDLER_PRIORITY_NEUTRAL') - 20 : 30;
    $pwgPrivacyLatePriority = defined('EVENT_HANDLER_PRIORITY_NEUTRAL') ? (int) constant('EVENT_HANDLER_PRIORITY_NEUTRAL') + 10 : 60;

    add_event_handler('get_admin_plugin_menu_links', 'pwg_privacy_admin_menu');
    add_event_handler('loc_begin_admin', 'pwg_privacy_loc_begin_admin', 1);
    add_event_handler('init', 'pwg_privacy_on_init', 1);
    add_event_handler('loc_end_section_init', 'pwg_privacy_on_section_init', 30);
    add_event_handler('get_derivative_url', 'pwg_privacy_plugin_replace_derivative_url', $pwgPrivacyPriority);
    add_event_handler('get_src_image_url', 'pwg_privacy_plugin_replace_url', $pwgPrivacyPriority);
    add_event_handler('get_element_url', 'pwg_privacy_plugin_replace_element_url', $pwgPrivacyPriority);
    add_event_handler('picture_pictures_data', 'pwg_privacy_plugin_replace_picture', $pwgPrivacyPriority);
    add_event_handler('loc_end_picture', 'pwg_privacy_on_end_picture', $pwgPrivacyLatePriority);
    add_event_handler('ws_add_methods', 'pwg_privacy_on_ws_add_methods', 70);
    add_event_handler('loc_action_before_http_headers', 'pwg_privacy_harden_action_download');
} else {
    add_event_handler('user_init', 'pwg_privacy_gatekeeper_user_init', 1);
}

/**
 * Early user_init listener during get.php bootstrap so stateless X-PIWIGO-API / ?auth=
 * requests authenticate before common.inc.php's gallery_locked check, and non-admin
 * requests defer gallery_locked to MediaResponder (with Cache-Control: private, no-store).
 */
function pwg_privacy_gatekeeper_user_init(): void
{
    global $conf;

    $statelessAuth = isset($GLOBALS['pwg_privacy_stateless_auth']) && is_string($GLOBALS['pwg_privacy_stateless_auth'])
        ? $GLOBALS['pwg_privacy_stateless_auth']
        : null;

    PiwigoPrivacy\Authenticator::handleEarlyUserInit($_SERVER, $statelessAuth);

    if (is_array($conf) && PiwigoPrivacy\Config::toBool($conf['gallery_locked'] ?? false)) {
        $isAdmin = function_exists('is_admin') ? (bool) is_admin() : false;
        if (!$isAdmin) {
            $GLOBALS['pwg_privacy_was_gallery_locked'] = true;
            $conf['gallery_locked'] = false;
        }
    }
}

/**
 * Registers the Admin -> Plugins configuration & diagnostics link.
 *
 * @param array<int, array<string, string>> $menu
 * @return array<int, array<string, string>>
 */
function pwg_privacy_admin_menu($menu)
{
    $dir = pwg_privacy_get_plugin_dir();
    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $url = !str_contains($dir, '-')
        ? $rootUrl . 'admin.php?page=plugin-' . rawurlencode($dir)
        : $rootUrl . 'admin.php?page=plugin&section=' . rawurlencode($dir . '/admin.php');

    $menu[] = [
        'NAME' => 'Piwigo Privacy',
        'URL' => $url,
    ];
    return $menu;
}

/**
 * Rewrites hyphenated plugin admin route parameters before Piwigo's admin router splits on '-'.
 */
function pwg_privacy_loc_begin_admin(): void
{
    $dir = pwg_privacy_get_plugin_dir();
    if (!str_contains($dir, '-')) {
        return;
    }

    if (isset($_GET['page']) && is_string($_GET['page']) && $_GET['page'] === 'plugin-' . $dir) {
        $_GET['page'] = 'plugin';
        $_GET['section'] = $dir . '/admin.php';
    }
}

/**
 * Early init hook (SEC-020, SEC-005, ISM-008):
 * - Neutralizes session cache-limiter & public caching on action.php before early exits
 * - Sets Referrer-Policy: same-origin on pshare views
 * - Disables redundant core original_url_protection handlers when privacy/pshare handles delivery
 */
function pwg_privacy_on_init(): void
{
    global $page;

    $scriptName = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
    $scriptFile = isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : '';
    if (basename($scriptName) === 'action.php' || basename($scriptFile) === 'action.php') {
        PiwigoPrivacy\Authenticator::prepareSessionHeaders();
        if (!headers_sent()) {
            if (function_exists('header_remove')) {
                @header_remove('Expires');
                @header_remove('Pragma');
            }
            @header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
            @header('Vary: Cookie, X-PIWIGO-API');
            @header('X-Content-Type-Options: nosniff');
        }
    }

    $isPshare = is_array($page) && ($page['section'] ?? '') === 'pshare';
    if ($isPshare && !headers_sent()) {
        @header('Referrer-Policy: same-origin');
    }

    $config = pwg_privacy_get_config();
    if (($isPshare || $config->rewriteUrls) && function_exists('remove_event_handler')) {
        if (function_exists('get_src_image_url_protection_handler')) {
            remove_event_handler('get_src_image_url', 'get_src_image_url_protection_handler');
        }
        if (function_exists('get_element_url_protection_handler')) {
            remove_event_handler('get_element_url', 'get_element_url_protection_handler');
        }
    }
}

/**
 * Releases PHP session lock and marks private cache control on /pshare/<key>/download routes.
 */
function pwg_privacy_on_section_init(): void
{
    global $page;

    if (!is_array($page) || ($page['section'] ?? '') !== 'pshare') {
        return;
    }

    $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    $uriPath = parse_url($uri, PHP_URL_PATH);
    $isDownload = isset($_GET['download'])
        || (is_string($uriPath) && preg_match('#/download/?$#', $uriPath) === 1);

    if ($isDownload) {
        PiwigoPrivacy\Authenticator::releaseSessionLock(false, null);
        if (!headers_sent()) {
            if (function_exists('header_remove')) {
                @header_remove('Expires');
                @header_remove('Pragma');
            }
            @header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
            @header('Vary: Cookie, X-PIWIGO-API');
        }
    }
}

/**
 * Replaces Cache-Control: public in core action.php, enforces HD restrictions on
 * representatives/formats via AccessVerifier, and delegates local delivery directly
 * to MediaResponder in both MODE_NGINX and MODE_PHP.
 */
function pwg_privacy_harden_action_download(): void
{
    global $file, $element_info, $user;

    PiwigoPrivacy\Authenticator::releaseSessionLock();

    if (function_exists('header_remove') && !headers_sent()) {
        @header_remove('Expires');
        @header_remove('Pragma');
    }

    $config = pwg_privacy_get_config();
    $rootPath = defined('PHPWG_ROOT_PATH') ? (string) constant('PHPWG_ROOT_PATH') : './';
    $responder = new PiwigoPrivacy\MediaResponder();
    $absoluteRootUrl = PiwigoPrivacy\RequestParser::resolveBasePath($_SERVER, $config);

    $isAdmin = function_exists('is_admin') ? (bool) is_admin() : false;
    $userArr = is_array($user) ? $user : [];
    $enabledHigh = $isAdmin || PiwigoPrivacy\AccessVerifier::isHighResEnabled($userArr);
    $part = isset($_GET['part']) && is_string($_GET['part']) ? $_GET['part'] : '';
    $parentDir = is_string($file) ? basename(dirname($file)) : '';
    $hasFormatParam = isset($_GET['format']);
    $denyStatus = (function_exists('is_a_guest') && is_a_guest()) ? 401 : 403;

    try {
        PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(
            $enabledHigh,
            $part,
            $parentDir,
            $hasFormatParam,
            is_array($element_info) ? $element_info : null,
            $denyStatus
        );
    } catch (PiwigoPrivacy\HttpException $e) {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper($_SERVER['REQUEST_METHOD'])
            : 'GET';
        $responder->sendError($e, $config, $absoluteRootUrl, $method);
        if (!defined('PWG_PRIVACY_TESTING')) {
            exit();
        }
        return;
    }

    $ext = is_string($file) ? PiwigoPrivacy\PathAndUrlPolicy::extension($file) : '';
    if (!headers_sent()) {
        @header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
        @header('Vary: Cookie, X-PIWIGO-API');
        @header('X-Content-Type-Options: nosniff');
        @header('Cross-Origin-Resource-Policy: ' . $config->corp);
        @header('Referrer-Policy: same-origin');
        if (in_array($ext, ['svg', 'svgz', 'html', 'htm', 'xml', 'pdf'], true)) {
            @header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
    }

    if (!is_string($file)
        || $file === ''
        || (function_exists('url_is_remote') && url_is_remote($file))
        || PiwigoPrivacy\PathAndUrlPolicy::isExternalOrSchemeUrl($file)
    ) {
        return;
    }

    $relPath = pwg_privacy_resolve_action_rel_path($file, $rootPath, $config);
    if ($relPath === null) {
        return;
    }

    $isFormat = ($part === 'f' || $parentDir === 'pwg_format' || $hasFormatParam);
    $allowedExts = $isFormat
        ? array_values(array_unique(array_merge($config->formatExt, $config->fileExt)))
        : null;

    $downloadName = null;
    $forceAttachment = isset($_GET['download']);
    if ($forceAttachment) {
        $downloadName = is_array($element_info) && isset($element_info['file']) && is_string($element_info['file'])
            ? htmlspecialchars_decode($element_info['file'])
            : basename($relPath);
    }

    try {
        $responder->serveFile(
            $relPath,
            $rootPath,
            $config,
            $_SERVER,
            true,
            $allowedExts,
            $downloadName,
            $forceAttachment
        );
    } catch (PiwigoPrivacy\HttpException $e) {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper($_SERVER['REQUEST_METHOD'])
            : 'GET';
        $responder->sendError($e, $config, $absoluteRootUrl, $method);
    }

    if (!defined('PWG_PRIVACY_TESTING')) {
        exit();
    }
}

/**
 * Resolves a verified local $file path inside PHPWG_ROOT_PATH or custom upload_dir to a gallery-relative path.
 */
function pwg_privacy_resolve_action_rel_path(string $file, string $rootPath, PiwigoPrivacy\Config $config): ?string
{
    $allowedRoots = $config->getAllowedRealBaseDirs($rootPath, includeDerivativeDir: false, includeThemesAndPlugins: false);
    if ($allowedRoots === []) {
        return null;
    }

    try {
        $realFile = PiwigoPrivacy\PathAndUrlPolicy::assertRealFileContained($file, $allowedRoots);
    } catch (PiwigoPrivacy\HttpException) {
        return null;
    }

    $realRoot = @realpath($rootPath);
    if ($realRoot !== false) {
        $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (str_starts_with($realFile, $rootPrefix)) {
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($realFile, strlen($rootPrefix)));
            return './' . ltrim($rel, '/');
        }
    }

    if ($config->uploadDir !== null && str_starts_with($config->uploadDir, '../')) {
        $realUpload = @realpath(PiwigoPrivacy\PathAndUrlPolicy::joinRoot($rootPath, $config->uploadDir));
        if ($realUpload !== false) {
            $upPrefix = rtrim($realUpload, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (str_starts_with($realFile, $upPrefix)) {
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($realFile, strlen($upPrefix)));
                return rtrim($config->uploadDir, '/') . '/' . ltrim($rel, '/');
            }
        }
    }

    return null;
}

/**
 * Rewrites ONLY $image['element_url'] when URL rewriting or pshare/auth tokens apply
 * without ever proxying/mutating SrcImage.
 *
 * @param mixed $picture
 * @return mixed
 */
function pwg_privacy_plugin_replace_picture($picture)
{
    if (!is_array($picture)) {
        return $picture;
    }

    $config = pwg_privacy_get_config();
    $tokens = pwg_privacy_get_active_tokens();
    if (!$config->rewriteUrls && $tokens['pshare'] === null && $tokens['auth'] === null) {
        return $picture;
    }

    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $absRoot = function_exists('get_absolute_root_url') ? (string) get_absolute_root_url(false) : '';

    foreach ($picture as &$image) {
        if (!is_array($image)) {
            continue;
        }
        if (isset($image['element_url']) && is_string($image['element_url']) && isset($image['id'])) {
            $image['element_url'] = PiwigoPrivacy\UrlRewriter::transformGalleryUrl(
                $image['element_url'],
                $image['id'],
                $config,
                $rootUrl,
                $absRoot,
                $tokens['pshare'],
                $tokens['auth']
            );
        }
    }
    unset($image);

    return $picture;
}

/**
 * Rewrites core non-photo element URLs (get_element_url hook used in ws.php & picture pages).
 *
 * @param string $url
 * @param mixed $infos
 * @return string
 */
function pwg_privacy_plugin_replace_element_url($url, $infos)
{
    $config = pwg_privacy_get_config();
    $tokens = pwg_privacy_get_active_tokens();
    if (!$config->rewriteUrls && $tokens['pshare'] === null && $tokens['auth'] === null) {
        return (string) $url;
    }

    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $absRoot = function_exists('get_absolute_root_url') ? (string) get_absolute_root_url(false) : '';
    $imageId = null;
    if (is_array($infos) && isset($infos['id'])) {
        $imageId = $infos['id'];
    } elseif (is_object($infos) && property_exists($infos, 'id')) {
        $imageId = $infos->id;
    }

    return PiwigoPrivacy\UrlRewriter::transformGalleryUrl(
        (string) $url,
        $imageId,
        $config,
        $rootUrl,
        $absRoot,
        $tokens['pshare'],
        $tokens['auth']
    );
}

/**
 * Updates PDF/SVG $current['path'] on picture pages after count_pdf_pages() runs (PWG-003).
 */
function pwg_privacy_on_end_picture(): void
{
    global $template;

    if (!is_object($template) || !method_exists($template, 'get_template_vars') || !method_exists($template, 'assign')) {
        return;
    }

    $current = $template->get_template_vars('current');
    if (!is_array($current) || !isset($current['path']) || !is_string($current['path']) || !isset($current['id'])) {
        return;
    }

    $config = pwg_privacy_get_config();
    $tokens = pwg_privacy_get_active_tokens();
    if (!$config->rewriteUrls && $tokens['pshare'] === null && $tokens['auth'] === null) {
        return;
    }

    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $absRoot = function_exists('get_absolute_root_url') ? (string) get_absolute_root_url(false) : '';

    $current['path'] = PiwigoPrivacy\UrlRewriter::transformGalleryUrl(
        $current['path'],
        $current['id'],
        $config,
        $rootUrl,
        $absRoot,
        $tokens['pshare'],
        $tokens['auth']
    );
    $template->assign('current', $current);
}

/**
 * Ensures ws.php non-photo element URLs use pwg_privacy rewriting even if late-loaded.
 */
function pwg_privacy_on_ws_add_methods(): void
{
    $config = pwg_privacy_get_config();
    if (!$config->rewriteUrls) {
        return;
    }

    if (function_exists('add_event_handler')) {
        add_event_handler('get_element_url', 'pwg_privacy_plugin_replace_element_url', 30);
    }
}

/**
 * @param string $url
 * @param mixed $params
 * @param mixed $image
 * @return string
 */
function pwg_privacy_plugin_replace_derivative_url($url, $params, $image)
{
    if ($params === null && $image === null) {
        return (string) $url;
    }
    $config = pwg_privacy_get_config();
    $tokens = pwg_privacy_get_active_tokens();
    if (!$config->rewriteUrls && $tokens['pshare'] === null && $tokens['auth'] === null) {
        return (string) $url;
    }

    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $absRoot = function_exists('get_absolute_root_url') ? (string) get_absolute_root_url(false) : '';
    $imageId = is_object($image) && property_exists($image, 'id') ? $image->id : null;

    return PiwigoPrivacy\UrlRewriter::transformGalleryUrl(
        (string) $url,
        $imageId,
        $config,
        $rootUrl,
        $absRoot,
        $tokens['pshare'],
        $tokens['auth']
    );
}

/**
 * @param string $url
 * @param mixed $image
 * @return string
 */
function pwg_privacy_plugin_replace_url($url, $image)
{
    $config = pwg_privacy_get_config();
    $tokens = pwg_privacy_get_active_tokens();
    if (!$config->rewriteUrls && $tokens['pshare'] === null && $tokens['auth'] === null) {
        return (string) $url;
    }

    $rootUrl = function_exists('get_root_url') ? (string) get_root_url() : './';
    $absRoot = function_exists('get_absolute_root_url') ? (string) get_absolute_root_url(false) : '';
    $imageId = is_object($image) && property_exists($image, 'id') ? $image->id : null;

    return PiwigoPrivacy\UrlRewriter::transformGalleryUrl(
        (string) $url,
        $imageId,
        $config,
        $rootUrl,
        $absRoot,
        $tokens['pshare'],
        $tokens['auth']
    );
}
