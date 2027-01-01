<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\Config;
use Tester\Assert;

// SEC-06: explicit false must disable debug instead of enabling it via isset().
$cfgFalseDebug = Config::fromPiwigoConf([
    'piwigo_privacy_debug' => false,
    'derivative_url_style' => '2', // String '2' accepted without strict !== 1 lockout.
]);
Assert::false($cfgFalseDebug->debug);
Assert::same(Config::MODE_PHP, $cfgFalseDebug->mode);
Assert::null($cfgFalseDebug->redirectHeader);
Assert::true($cfgFalseDebug->rewriteUrls);

// Debug true enables debug flag.
$cfgDebugTrue = Config::fromPiwigoConf(['piwigo_privacy_debug' => true]);
Assert::true($cfgDebugTrue->debug);

// Redirect header implies Nginx mode and disables URL rewriting by default (Transparent Gatekeeper).
$cfgNginx = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
]);
Assert::same(Config::MODE_NGINX, $cfgNginx->mode);
Assert::same('X-Accel-Redirect', $cfgNginx->redirectHeader);
Assert::same('/_pwg_priv/', $cfgNginx->internalPrefix);
Assert::false($cfgNginx->rewriteUrls);

// CRLF injection attempts in config values fall back to safe defaults.
$cfgUnsafeHeaders = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_redirect_header' => "X-Accel\r\nEvil: 1",
    'piwigo_privacy_cache_control' => "private\r\nSet-Cookie: pwn=1",
    'piwigo_privacy_corp' => "same-origin\nBad: 1",
    'piwigo_privacy_internal_prefix' => "/bad\r\nprefix/",
]);
Assert::same('X-Accel-Redirect', $cfgUnsafeHeaders->redirectHeader);
Assert::same(Config::DEFAULT_CACHE_CONTROL, $cfgUnsafeHeaders->cacheControl);
Assert::same(Config::DEFAULT_CORP, $cfgUnsafeHeaders->corp);
Assert::same('/_pwg_priv/', $cfgUnsafeHeaders->internalPrefix);

// Custom data_location leading dot in directory name is preserved cleanly.
$cfgData = Config::fromPiwigoConf(['data_location' => './.pwg_data/']);
Assert::same('.pwg_data/', $cfgData->dataLocation);
Assert::same('.pwg_data/i/', $cfgData->derivativeDir);

// ISM-6.1: Consistent boolean normalization across string/int Piwigo DB config values.
$cfgStrings = Config::fromPiwigoConf([
    'piwigo_privacy_debug' => 'false',
    'piwigo_privacy_default_redirect' => '0',
    'piwigo_privacy_strip_metadata' => 'no',
    'piwigo_privacy_log_denials' => 'off',
    'piwigo_privacy_allow_whitespaces' => 'true',
    'piwigo_privacy_allow_special_chars' => '1',
    'show_exif' => 'false',
    'enable_formats' => 'true',
    'guest_access' => 'false',
]);
Assert::false($cfgStrings->debug);
Assert::false($cfgStrings->defaultRedirect);
Assert::false($cfgStrings->stripMetadata);
Assert::false($cfgStrings->logDenials);
Assert::true($cfgStrings->allowWhitespaces);
Assert::true($cfgStrings->allowSpecialChars);
Assert::false($cfgStrings->showExif);
Assert::true($cfgStrings->enableFormats);
Assert::false($cfgStrings->guestAccess);

// ISM-5.1 & ISM-5.3: Default format_ext and parent ../upload_dir root resolution.
Assert::contains('dng', $cfgStrings->formatExt);
Assert::contains('cr2', $cfgStrings->formatExt);

$cfgParentUpload = Config::fromPiwigoConf(['upload_dir' => '../photos']);
Assert::contains('photos', $cfgParentUpload->getAllowedMediaRoots(false));
Assert::contains('themes', $cfgParentUpload->getAllowedMediaRoots(true));
Assert::contains('photos/', $cfgParentUpload->getDirectMediaPrefixes());

$realBases = $cfgParentUpload->getAllowedRealBaseDirs('/var/www/piwigo', true, true);
Assert::contains('/var/www/piwigo/../photos', $realBases);
Assert::contains('/var/www/piwigo/_data/i', $realBases);
Assert::contains('/var/www/piwigo/themes', $realBases);
Assert::contains('/var/www/piwigo/plugins', $realBases);

// SEC-012: sanitizePrivateCacheControl strips public and s-maxage, preserves no-store, and prepends private
$cfgPublicStrip = Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'public, max-age=600, s-maxage=3600']);
Assert::same('private, max-age=600', $cfgPublicStrip->cacheControl);

$cfgOnlyPublic = Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'public, s-maxage=120']);
Assert::same(Config::DEFAULT_CACHE_CONTROL, $cfgOnlyPublic->cacheControl);

$cfgNoStore = Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'no-store, no-cache']);
Assert::same('no-store, no-cache', $cfgNoStore->cacheControl);

// DEP-001: X-Sendfile and X-LiteSpeed-Location are rejected and fall back to MODE_PHP
$cfgSendfile = Config::fromPiwigoConf(['piwigo_privacy_redirect_header' => 'X-Sendfile']);
Assert::same(Config::MODE_PHP, $cfgSendfile->mode);
Assert::null($cfgSendfile->redirectHeader);

// Custom sync_chars_regex validation, basePath, externalUploadPrefix, maxSourcePixels, upload_dir='', mime_types_for_ext
if (!function_exists('safe_unserialize')) {
    function safe_unserialize(string $s): mixed { return @unserialize($s); }
}
$cfgEdge = Config::fromPiwigoConf([
    'sync_chars_regex' => '[invalid-regex',
    'piwigo_privacy_base_path' => 'gallery',
    'piwigo_privacy_external_upload_prefix' => '_ext_up',
    'piwigo_privacy_max_source_pixels' => -5,
    'upload_dir' => '',
    'picture_ext' => serialize(['JPG', 'WebP', ['nested_ignored']]),
    'mime_types_for_ext' => [
        'VTT' => ['text/vtt'],
        'CUSTOM' => 'application/x-custom',
    ],
]);
Assert::same('/^[a-zA-Z0-9-_.]+$/', $cfgEdge->syncCharsRegex);
Assert::same('/gallery/', $cfgEdge->basePath);
Assert::same('/_ext_up/', $cfgEdge->externalUploadPrefix);
Assert::same(Config::DEFAULT_MAX_SOURCE_PIXELS, $cfgEdge->maxSourcePixels);
Assert::null($cfgEdge->uploadDir);
Assert::same(['jpg', 'webp'], $cfgEdge->pictureExt);
Assert::same('text/vtt', $cfgEdge->mimeTypesByExt['vtt']);
Assert::same('application/x-custom', $cfgEdge->mimeTypesByExt['custom']);

// DUP-019: Config::toBool handles null, int/float, unrecognized strings, and non-scalars deterministically
Assert::true(Config::toBool(null, true));
Assert::false(Config::toBool(0));
Assert::true(Config::toBool(1));
Assert::true(Config::toBool('unknown_token', true));
Assert::false(Config::toBool(['arr'], false));

// DUP-002 / ISM-009: resolvePluginDirName resolves symlinked plugin directories via $loadedPlugins
$symRoot = create_test_temp_dir('pwg_cfg_sym_');
$realPlugin = $symRoot . '/real_checkout_dir';
$pluginsDir = $symRoot . '/piwigo/plugins';
mkdir($realPlugin, 0755, true);
mkdir($pluginsDir, 0755, true);
@symlink($realPlugin, $pluginsDir . '/piwigo_privacy_mounted');
if (is_link($pluginsDir . '/piwigo_privacy_mounted')) {
    Assert::same(
        'piwigo_privacy_mounted',
        Config::resolvePluginDirName($realPlugin, [], ['piwigo_privacy_mounted' => ['id' => 'piwigo_privacy_mounted']], $pluginsDir)
    );
}
Assert::same(
    'custom_mount',
    Config::resolvePluginDirName($realPlugin, ['SCRIPT_NAME' => '/plugins/custom_mount/get.php'])
);

// Custom data_location in getAllowedMediaRoots + PWG_DERIVATIVE_DIR constant handling
$cfgCustomData = Config::fromPiwigoConf(['data_location' => 'custom_data/']);
Assert::contains('custom_data', $cfgCustomData->getAllowedMediaRoots(false));

define('PWG_DERIVATIVE_DIR', './_custom_derivs/');
$cfgDerivConst = Config::fromPiwigoConf([]);
Assert::same('_custom_derivs/', $cfgDerivConst->derivativeDir);
Assert::contains('_custom_derivs', $cfgDerivConst->getAllowedMediaRoots(false));

// Shared autoload.php ignores non-PiwigoPrivacy, empty, null-byte, and traversal class names safely (covers include/autoload.php L14)
$beforeLoaders = spl_autoload_functions();
require_once __DIR__ . '/../include/autoload.php';
$afterLoaders = spl_autoload_functions();
$pluginLoader = end($afterLoaders);
Assert::true(count($afterLoaders) === count($beforeLoaders) + 1 && $pluginLoader instanceof \Closure);
$pluginLoader('UnrelatedVendor\\MissingClass');
$pluginLoader('PiwigoPrivacy\\');
$pluginLoader('PiwigoPrivacy\\..\\EvilClass');
$pluginLoader("PiwigoPrivacy\\Bad\0Class");
$pluginLoader('PiwigoPrivacy\\NonExistentClass');
Assert::false(class_exists('UnrelatedVendor\\MissingClass'));
Assert::false(class_exists('PiwigoPrivacy\\'));
Assert::false(class_exists('PiwigoPrivacy\\..\\EvilClass'));
Assert::false(class_exists("PiwigoPrivacy\\Bad\0Class"));

// SEC-034: Cache-Control tokenization (field-qualified private=, x-private, no-store-custom, quoted s-maxage, unclosed quotes)
Assert::same(
    'private, private="Set-Cookie", max-age=3600',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'private="Set-Cookie", max-age=3600'])->cacheControl
);
Assert::same(
    'private, private="Set-Cookie, Authorization", max-age=60',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'private="Set-Cookie, Authorization", max-age=60'])->cacheControl
);
Assert::same(
    'private, private="a\\"b", max-age=60',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'private="a\\"b", max-age=60'])->cacheControl
);
Assert::same(
    'private, x-private, max-age=3600',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'x-private, max-age=3600'])->cacheControl
);
Assert::same(
    'private, no-store-custom, max-age=3600',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'no-store-custom, max-age=3600'])->cacheControl
);
Assert::same(
    'private, max-age=60',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'public, s-maxage="3600", max-age=60'])->cacheControl
);
Assert::same(
    'PRIVATE, max-age=120',
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'PRIVATE, max-age=120'])->cacheControl
);
Assert::same(
    Config::DEFAULT_CACHE_CONTROL,
    Config::fromPiwigoConf(['piwigo_privacy_cache_control' => 'private="unclosed, max-age=60'])->cacheControl
);

// SEC-034: CORP allowlist
Assert::same('same-origin', Config::fromPiwigoConf(['piwigo_privacy_corp' => 'same-origin'])->corp);
Assert::same('same-site', Config::fromPiwigoConf(['piwigo_privacy_corp' => 'SAME-SITE'])->corp);
Assert::same('cross-origin', Config::fromPiwigoConf(['piwigo_privacy_corp' => 'cross-origin'])->corp);
Assert::same(Config::DEFAULT_CORP, Config::fromPiwigoConf(['piwigo_privacy_corp' => 'unsafe-none'])->corp);

// SEC-034: Path prefixes reject ?, #, \, .., whitespace; defaultImage rejects \
foreach (['/_pwg?x=1', '/_pwg#frag', '/_pwg\\evil', '/_pwg/../etc', '/_pwg priv/'] as $badPrefix) {
    $badPrefixCfg = Config::fromPiwigoConf([
        'piwigo_privacy_internal_prefix' => $badPrefix,
        'piwigo_privacy_external_upload_prefix' => $badPrefix,
        'piwigo_privacy_base_path' => $badPrefix,
    ]);
    Assert::same('/_pwg_priv/', $badPrefixCfg->internalPrefix);
    Assert::null($badPrefixCfg->externalUploadPrefix);
    Assert::null($badPrefixCfg->basePath);
}
Assert::null(Config::fromPiwigoConf(['piwigo_privacy_default_image' => '/\\evil.com/denied.png'])->defaultImage);
Assert::same(
    'themes/default/denied.png',
    Config::fromPiwigoConf(['piwigo_privacy_default_image' => 'themes/default/denied.png'])->defaultImage
);

// Additional Config coercion edge cases: invalid mode, explicit rewriteUrls overrides, negative/non-numeric thresholds, dot upload_dir, serialized mime_types_for_ext
$cfgInvalidMode = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'apache',
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_rewrite_urls' => true,
    'derivatives_strip_metadata_threshold' => -42,
    'data_location' => './',
    'upload_dir' => '..',
    'mime_types_for_ext' => serialize(['VTT' => ['text/vtt'], 'bad' => []]),
]);
Assert::same(Config::MODE_NGINX, $cfgInvalidMode->mode);
Assert::true($cfgInvalidMode->rewriteUrls);
Assert::same(0, $cfgInvalidMode->stripMetadataThreshold);
Assert::same('_data/', $cfgInvalidMode->dataLocation);
Assert::same(['upload/', 'galleries/'], $cfgInvalidMode->getDirectMediaPrefixes());
Assert::same('text/vtt', $cfgInvalidMode->mimeTypesByExt['vtt']);
Assert::false(isset($cfgInvalidMode->mimeTypesByExt['bad']));

$cfgPhpNoRewrite = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_rewrite_urls' => false,
    'derivatives_strip_metadata_threshold' => 'not-a-number',
]);
Assert::same(Config::MODE_PHP, $cfgPhpNoRewrite->mode);
Assert::null($cfgPhpNoRewrite->redirectHeader);
Assert::false($cfgPhpNoRewrite->rewriteUrls);
Assert::same(256000, $cfgPhpNoRewrite->stripMetadataThreshold);
Assert::same('piwigo_privacy', Config::resolvePluginDirName('/'));
Assert::same('fallback_dir', Config::resolvePluginDirName('/opt/plugins/fallback_dir'));

