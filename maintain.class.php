<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/include/autoload.php';

/**
 * Lifecycle manager for piwigo_privacy.
 * Works with all derivative_url_style settings (0=Auto, 1=Static, 2=i.php)
 * and non-standard plugin folder names via dynamic class_alias().
 */
if (!class_exists('piwigo_privacy_maintain', false)) {
    class piwigo_privacy_maintain extends PluginMaintain
    {
        /**
         * @param string $plugin_version
         * @param array<int, string> $errors
         * @return void
         */
        public function install($plugin_version, &$errors = array())
        {
        }

        /**
         * @param string $plugin_version
         * @param array<int, string> $errors
         * @return void
         */
        public function activate($plugin_version, &$errors = array())
        {
        }

        /**
         * @return void
         */
        public function deactivate()
        {
        }

        /**
         * Removes sharded derivative flock files from _data/tmp on uninstall.
         *
         * @return void
         */
        public function uninstall()
        {
            global $conf;
            $confArr = is_array($conf) ? $conf : [];
            $config = PiwigoPrivacy\Config::fromPiwigoConf($confArr);
            $rootPath = (string) constant('PHPWG_ROOT_PATH');
            $tmpDir = PiwigoPrivacy\PathAndUrlPolicy::joinRoot($rootPath, trim($config->dataLocation, '/') . '/tmp');
            $locks = @glob($tmpDir . '/pwg_priv_*.lock');
            if (is_array($locks)) {
                foreach ($locks as $lockFile) {
                    if (is_file($lockFile)) {
                        @unlink($lockFile);
                    }
                }
            }
        }

        /**
         * @param string $old_version
         * @param string $new_version
         * @param array<int, string> $errors
         * @return void
         */
        public function update($old_version, $new_version, &$errors = array())
        {
        }
    }
}

$pwgPrivacyLoaded = isset($GLOBALS['pwg_loaded_plugins']) && is_array($GLOBALS['pwg_loaded_plugins'])
    ? $GLOBALS['pwg_loaded_plugins']
    : null;
$pwgPrivacyPluginsRoot = defined('PHPWG_PLUGINS_PATH') ? (string) constant('PHPWG_PLUGINS_PATH') : null;
$pwgPrivacyResolvedDir = PiwigoPrivacy\Config::resolvePluginDirName(__DIR__, $_SERVER, $pwgPrivacyLoaded, $pwgPrivacyPluginsRoot);
$pwgPrivacyMaintainClass = str_replace('-', '_', $pwgPrivacyResolvedDir) . '_maintain';
if ($pwgPrivacyMaintainClass !== 'piwigo_privacy_maintain'
    && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $pwgPrivacyMaintainClass) === 1
    && !class_exists($pwgPrivacyMaintainClass, false)
) {
    class_alias('piwigo_privacy_maintain', $pwgPrivacyMaintainClass);
}