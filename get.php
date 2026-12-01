<?php
declare(strict_types=1);

// +-----------------------------------------------------------------------+
// | Piwigo-Privacy - keep your Piwigo content private                     |
// +-----------------------------------------------------------------------+
// | Copyright(C) 2017-2026 Yoni Jah / rmedranollamas                      |
// | GNU General Public License v2.0 or later                              |
// +-----------------------------------------------------------------------+

require_once __DIR__ . '/include/autoload.php';

if (PHP_SAPI !== 'cli') {
    @ini_set('zlib.output_compression', '0');
    ob_start();
}

define('PWG_PRIVACY_GATEKEEPER', true);

PiwigoPrivacy\Authenticator::prepareSessionHeaders();
$pwgPrivacyBootState = PiwigoPrivacy\Authenticator::scrubBootstrapSuperglobals(
    $_GET,
    $_POST,
    $_REQUEST,
    $_COOKIE,
    $_SERVER
);
$GLOBALS['pwg_privacy_stateless_auth'] = $pwgPrivacyBootState['statelessAuthKey'];

if (!defined('PHPWG_ROOT_PATH')) {
    $pwgRoot = '../../';
    $cwd = getcwd();
    if (!is_file(__DIR__ . '/../../include/common.inc.php')
        && (!is_string($cwd) || !is_file($cwd . '/../../include/common.inc.php'))
    ) {
        if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) {
            $candidateRoot = dirname($_SERVER['SCRIPT_FILENAME'], 3) . '/';
            if (is_file($candidateRoot . 'include/common.inc.php')) {
                $pwgRoot = $candidateRoot;
            }
        }
    }
    define('PHPWG_ROOT_PATH', $pwgRoot);
}

include_once PHPWG_ROOT_PATH . 'include/common.inc.php';
include_once PHPWG_ROOT_PATH . 'include/functions_picture.inc.php';

global $conf, $user, $pwg_loaded_plugins;
$confArr = is_array($conf) ? $conf : [];
if (!empty($GLOBALS['pwg_privacy_was_gallery_locked'])) {
    $confArr['gallery_locked'] = true;
}
if (!is_array($user)) {
    $user = [];
}

$pluginDirName = PiwigoPrivacy\Config::resolvePluginDirName(
    __DIR__,
    $_SERVER,
    is_array($pwg_loaded_plugins) ? $pwg_loaded_plugins : null,
    PHPWG_ROOT_PATH . 'plugins/'
);

$config = PiwigoPrivacy\Config::fromPiwigoConf($confArr, $pluginDirName);
defined('PWG_DERIVATIVE_DIR') or define('PWG_DERIVATIVE_DIR', $config->derivativeDir);

$responder = new PiwigoPrivacy\MediaResponder();
$absoluteRootUrl = PiwigoPrivacy\RequestParser::resolveBasePath($_SERVER, $config);
if ($config->basePath === null && function_exists('get_absolute_root_url')) {
    $pwgAbs = (string) get_absolute_root_url(false);
    if ($pwgAbs !== '' && preg_match('#/plugins/[^/]+/$#', $pwgAbs) !== 1) {
        $parsedPath = parse_url($pwgAbs, PHP_URL_PATH);
        $absoluteRootUrl = (is_string($parsedPath) && $parsedPath !== '')
            ? '/' . ltrim(rtrim($parsedPath, '/') . '/', '/')
            : '/';
    }
}

// Fail closed (503) if the plugin was deactivated in Piwigo Admin while web server rules still route here.
if (isset($pwg_loaded_plugins)
    && is_array($pwg_loaded_plugins)
    && (function_exists('load_plugins') || $pwg_loaded_plugins !== [])
    && !isset($pwg_loaded_plugins[$pluginDirName])
) {
    PiwigoPrivacy\Authenticator::releaseSessionLock(true, null);
    $responder->sendError(
        new PiwigoPrivacy\HttpException(503, 'Plugin inactive'),
        $config,
        $absoluteRootUrl
    );
    return;
}

PiwigoPrivacy\FrontController::handle(
    $_SERVER,
    $config,
    $user,
    PHPWG_ROOT_PATH,
    $responder,
    $absoluteRootUrl,
    null,
    $pwgPrivacyBootState['statelessAuthKey'],
    null
);
