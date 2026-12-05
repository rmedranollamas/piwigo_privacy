<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

check_status(ACCESS_ADMINISTRATOR);

global $conf, $template;

$config = pwg_privacy_get_config();
$rootUrl = PiwigoPrivacy\RequestParser::resolveBasePath($_SERVER, $config);
if ($config->basePath === null && function_exists('get_absolute_root_url')) {
    $pwgAbs = get_absolute_root_url(false);
    if ($pwgAbs !== '' && preg_match('#/plugins/[^/]+/$#', $pwgAbs) !== 1) {
        $parsedPath = parse_url($pwgAbs, PHP_URL_PATH);
        $rootUrl = (is_string($parsedPath) && $parsedPath !== '')
            ? '/' . ltrim(rtrim($parsedPath, '/') . '/', '/')
            : '/';
    }
}

$graphicsLibrary = 'unavailable';
PiwigoPrivacy\DerivativeGenerator::ensureImageLibraryLoaded((string) constant('PHPWG_ROOT_PATH'));
if (class_exists('pwg_image', false)) {
    $lib = pwg_image::get_library();
    $graphicsLibrary = is_string($lib) && $lib !== '' ? $lib : 'none';
}

$derivStyleMap = [
    0 => '0 — Auto (static when cached, i.php when uncached)',
    1 => '1 — Static (_data/i/...)',
    2 => '2 — Dynamic Script (i.php?/upload/...)',
];
$rawStyle = is_array($conf) && isset($conf['derivative_url_style']) && is_scalar($conf['derivative_url_style'])
    ? (int) $conf['derivative_url_style']
    : 0;

if ($template instanceof Template) {
    $template->assign([
        'PWG_PRIVACY_MODE' => $config->mode,
        'PWG_PRIVACY_IS_PHP_MODE' => $config->mode === PiwigoPrivacy\Config::MODE_PHP,
        'PWG_PRIVACY_PLUGIN_DIR' => $config->pluginDirName,
        'PWG_PRIVACY_REDIRECT_HEADER' => $config->redirectHeader ?? 'None (PHP Streaming)',
        'PWG_PRIVACY_INTERNAL_PREFIX' => $config->internalPrefix,
        'PWG_PRIVACY_DEFAULT_REDIRECT' => $config->defaultRedirect,
        'PWG_PRIVACY_REWRITE_URLS' => $config->rewriteUrls ? 'Enabled' : 'Disabled (Transparent Gatekeeper)',
        'PWG_PRIVACY_DERIV_STYLE' => $derivStyleMap[$rawStyle] ?? (string) $rawStyle,
        'PWG_PRIVACY_CACHE_CONTROL' => $config->cacheControl,
        'PWG_PRIVACY_PHP_VERSION' => PHP_VERSION,
        'PWG_PRIVACY_PIWIGO_VERSION' => defined('PHPWG_VERSION') ? (string) constant('PHPWG_VERSION') : 'unknown',
        'PWG_PRIVACY_GFX_LIB' => $graphicsLibrary,
        'PWG_PRIVACY_API_KEY_SUPPORT' => function_exists('auth_key_login') ? 'Supported (Piwigo 16 X-PIWIGO-API)' : 'Legacy Session Only',
        'PWG_PRIVACY_PSHARE_SUPPORT' => defined('PSHARE_KEYS_TABLE') ? 'Active (Integrated)' : 'Not Installed',
        'PWG_PRIVACY_FORMATS_SUPPORT' => $config->enableFormats ? 'Enabled' : 'Disabled',
        'PWG_PRIVACY_STRIP_META' => $config->stripMetadata ? 'Forced on all derivatives & small originals' : 'Piwigo default (strip below threshold / when EXIF hidden)',
        'PWG_PRIVACY_ROOT_URL' => rtrim($rootUrl, '/') . '/',
    ]);

    $template->set_filename('piwigo_privacy_admin', __DIR__ . '/admin.tpl');
    $template->assign_var_from_handle('ADMIN_CONTENT', 'piwigo_privacy_admin');
}
