<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\HttpException;
use Tester\Assert;

define('PWG_PRIVACY_TESTING', true);
define('ACCESS_ADMINISTRATOR', 3);
define('ACCESS_GUEST', 1);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
define('PHPWG_VERSION', '16.5.0');

$root = create_test_temp_dir('pwg_priv_adm_');
mkdir($root . '/upload/2026/pwg_representative', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);
file_put_contents($root . '/upload/2026/vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
file_put_contents($root . '/_data/tmp/pwg_priv_0001.lock', 'lock1');
file_put_contents($root . '/_data/tmp/pwg_priv_abcd.lock', 'lock2');
define('PHPWG_ROOT_PATH', $root . '/');

$GLOBALS['pwg_event_handlers'] = [];
$GLOBALS['removed_handlers'] = [];
$GLOBALS['build_user_calls'] = [];
$GLOBALS['build_user_return'] = [
    'id' => 5,
    'level' => 2,
    'enabled_high' => 'false',
    'forbidden_categories' => '10',
    'need_update' => 'false',
    'image_access_type' => 'NOT IN',
    'image_access_list' => '',
];
$GLOBALS['conf'] = [
    'piwigo_privacy_mode' => 'php',
    'derivative_url_style' => 2,
    'enable_formats' => true,
    'file_ext' => ['jpg', 'png', 'svg', 'mp4', 'pdf'],
    'format_ext' => ['dng'],
    'data_location' => '_data/',
];
$GLOBALS['page'] = ['section' => 'categories'];
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => ''];
$GLOBALS['pwg_loaded_plugins'] = ['piwigo_privacy' => ['id' => 'piwigo_privacy', 'version' => '2.0.0']];

class PluginMaintain
{
    public function __construct(public string $plugin_id = '') {}
    public function install($v, &$e = []) {}
    public function activate($v, &$e = []) {}
    public function deactivate() {}
    public function uninstall() {}
    public function update($o, $n, &$e = []) {}
}
class Template
{
    public array $vars = [];
    public array $files = [];
    public function assign($tpl_var, mixed $value = null): void
    {
        if (is_array($tpl_var)) {
            $this->vars = array_merge($this->vars, $tpl_var);
        } else {
            $this->vars[(string) $tpl_var] = $value;
        }
    }
    public function set_filename(string $handle, string $filename): bool { $this->files[$handle] = $filename; return true; }
    public function assign_var_from_handle(string $varname, string $handle): void { $this->vars[$varname] = $this->files[$handle] ?? ''; }
    public function get_template_vars(?string $varname = null): mixed { return $varname === null ? $this->vars : ($this->vars[$varname] ?? null); }
}
class pwg_image
{
    public static function get_library(?string $library = null, ?string $ext = null): string|false
    {
        if (array_key_exists('pwg_image_lib_override', $GLOBALS)) {
            return $GLOBALS['pwg_image_lib_override'];
        }
        return 'gd';
    }
    public static function get_rotation_angle(string $source_filepath): int { return 0; }
    public static function get_rotation_code_from_angle(int $angle): int { return 0; }
    public static function get_rotation_angle_from_code(int|string $code): int { return 0; }
}

$GLOBALS['check_status_calls'] = [];
function check_status(int $lvl): void
{
    $GLOBALS['check_status_calls'][] = $lvl;
    if (!empty($GLOBALS['deny_check_status'])) {
        throw new \RuntimeException('check_status denied');
    }
}
function is_admin(): bool { return ($GLOBALS['user']['id'] ?? 2) === 1; }
function is_a_guest(): bool { return ($GLOBALS['user']['id'] ?? 2) === 2; }
function is_autorize_status(int $lvl): bool { return true; }
function get_root_url(): string { return '/piwigo/'; }
function get_absolute_root_url(bool $s = true): string { return is_string($GLOBALS['abs_root_override'] ?? null) ? $GLOBALS['abs_root_override'] : 'https://gallery.example.com/piwigo/'; }
function build_user(int $uid, bool $useCache = true): array
{
    $GLOBALS['build_user_calls'][] = [$uid, $useCache];
    return $GLOBALS['build_user_return'];
}
function add_event_handler(string $event, callable|string $func, int $priority = 50): bool
{
    $GLOBALS['pwg_event_handlers'][$event][$priority][] = $func;
    return true;
}
function remove_event_handler(string $event, callable|string $func, int $priority = 50): bool
{
    $GLOBALS['removed_handlers'][] = [$event, $func];
    return true;
}
function url_is_remote(string $u): bool
{
    if (!empty($GLOBALS['throw_url_is_remote'])) {
        throw new \RuntimeException('simulated internal failure');
    }
    return str_starts_with($u, 'http://') || str_starts_with($u, 'https://');
}
function get_src_image_url_protection_handler(string $u, mixed $i): string { return $u; }
function get_element_url_protection_handler(string $u, mixed $i): string { return $u; }

require_once __DIR__ . '/../main.inc.php';
require_once __DIR__ . '/../maintain.class.php';

// Helper to create a real small JPEG containing an APP1 EXIF marker with a GPS/camera tag
$createExifJpeg = static function (string $destPath, int $w = 200, int $h = 150): void {
    $im = imagecreatetruecolor($w, $h);
    ob_start();
    imagejpeg($im, null, 85);
    $raw = (string) ob_get_clean();
    $exifPayload = "Exif\x00\x00SecretCamGPS_40.4168N_3.7038W";
    $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
    file_put_contents($destPath, substr($raw, 0, 2) . $app1 . substr($raw, 2));
};

// 1. Admin menu registration & hyphenated route rewrite (ISM-009)
$_SERVER['SCRIPT_NAME'] = '/piwigo/plugins/piwigo_privacy-master/get.php';
$menu = pwg_privacy_admin_menu([]);
Assert::count(1, $menu);
Assert::same('Piwigo Privacy', $menu[0]['NAME']);
Assert::contains('/piwigo/admin.php?page=plugin&section=piwigo_privacy-master%2Fadmin.php', $menu[0]['URL']);

$_GET['page'] = 'plugin-piwigo_privacy-master';
pwg_privacy_loc_begin_admin();
Assert::same('plugin', $_GET['page']);
Assert::same('piwigo_privacy-master/admin.php', $_GET['section']);
unset($_SERVER['SCRIPT_NAME'], $_GET['page'], $_GET['section']);

// 2. admin.php assigns MODE_PHP warning flag, root-relative PWG_PRIVACY_ROOT_URL, and template path
$template = new Template();
$_SERVER['SCRIPT_NAME'] = '/piwigo/admin.php';
$GLOBALS['conf']['piwigo_privacy_base_path'] = '/piwigo/';
require __DIR__ . '/../admin.php';
Assert::true($template->vars['PWG_PRIVACY_IS_PHP_MODE']);
Assert::same('php', $template->vars['PWG_PRIVACY_MODE']);
Assert::same('/piwigo/', $template->vars['PWG_PRIVACY_ROOT_URL']);
Assert::same('16.5.0', $template->vars['PWG_PRIVACY_PIWIGO_VERSION']);
Assert::contains('admin.tpl', $template->vars['ADMIN_CONTENT']);

// 3. pwg_privacy_on_init removes protection handlers and prepares session cache limiter
$_SERVER['SCRIPT_NAME'] = '/piwigo/action.php';
$GLOBALS['page'] = ['section' => 'pshare', 'pshare_key' => str_repeat('ShareKey99', 3)];
$_GET['auth'] = str_repeat('AuthKey888', 3);
pwg_privacy_on_init();
Assert::contains(['get_src_image_url', 'get_src_image_url_protection_handler'], $GLOBALS['removed_handlers']);
Assert::contains(['get_element_url', 'get_element_url_protection_handler'], $GLOBALS['removed_handlers']);

// 4. SEC-020: pwg_privacy_on_section_init works via $tokens[0]==='pshare' BEFORE $page['section'] is set!
$GLOBALS['removed_handlers'] = [];
$GLOBALS['page'] = ['section' => 'categories']; // pshare_section_init hasn't run yet at priority 30!
$GLOBALS['tokens'] = ['pshare', str_repeat('ShareKey99', 3), 'download', 'f12'];
$_SERVER['REQUEST_URI'] = '/piwigo/pshare/ShareKey99ShareKey99ShareKey99/download/f12';
ini_set('session.save_path', sys_get_temp_dir());
@session_start();
Assert::same(PHP_SESSION_ACTIVE, session_status());
pwg_privacy_on_section_init();
Assert::notSame(PHP_SESSION_ACTIVE, session_status()); // session lock released on /download/f12!
Assert::contains(['get_src_image_url', 'get_src_image_url_protection_handler'], $GLOBALS['removed_handlers']);
Assert::contains(['get_element_url', 'get_element_url_protection_handler'], $GLOBALS['removed_handlers']);

// SEC-020: Non-pshare $tokens does NOT remove handlers
$GLOBALS['removed_handlers'] = [];
$GLOBALS['tokens'] = ['categories'];
$_SERVER['REQUEST_URI'] = '/piwigo/index.php?/categories';
pwg_privacy_on_section_init();
Assert::same([], $GLOBALS['removed_handlers']);

// Restore pshare $page for hook tests below
$GLOBALS['page'] = ['section' => 'pshare', 'pshare_key' => str_repeat('ShareKey99', 3)];

// 5. Non-photo element URL & PDF/SVG loc_end_picture rewriting + ?pshare= + ?auth= (PWG-003)
$elOut = pwg_privacy_plugin_replace_element_url('/piwigo/upload/2026/video.mp4', ['id' => 55, 'path' => './upload/2026/video.mp4']);
Assert::contains('img_id=55', $elOut);
Assert::contains('pshare=' . $GLOBALS['page']['pshare_key'], $elOut);
Assert::contains('auth=' . $_GET['auth'], $elOut);

$template->assign('current', ['id' => 88, 'path' => '/piwigo/upload/2026/doc.pdf']);
pwg_privacy_on_end_picture();
$updatedCurrent = $template->get_template_vars('current');
Assert::contains('img_id=88&file=upload%2F2026%2Fdoc.pdf', $updatedCurrent['path']);

// ws_add_methods registers get_element_url handler cleanly
$GLOBALS['pwg_event_handlers'] = [];
pwg_privacy_on_ws_add_methods();
Assert::true(isset($GLOBALS['pwg_event_handlers']['get_element_url'][30]));

// 6. maintain.class.php lifecycle + uninstall lock cleanup
$maint = new piwigo_privacy_maintain('piwigo_privacy');
$errors = [];
$maint->install('2.0.0', $errors);
$maint->activate('2.0.0', $errors);
$maint->update('1.0.1', '2.0.0', $errors);
$maint->deactivate();
$maint->uninstall();
Assert::false(is_file($root . '/_data/tmp/pwg_priv_0001.lock'));
Assert::false(is_file($root . '/_data/tmp/pwg_priv_abcd.lock'));

// 7. SEC-002: pwg_privacy_resolve_action_rel_path succeeds in-root and throws HttpException on missing file or escaping symlink!
$resolvedRel = pwg_privacy_resolve_action_rel_path($root . '/upload/2026/vector.svg', $root . '/', pwg_privacy_get_config(true));
Assert::same('./upload/2026/vector.svg', $resolvedRel);

Assert::exception(
    static fn () => pwg_privacy_resolve_action_rel_path($root . '/upload/2026/missing.svg', $root . '/', pwg_privacy_get_config()),
    HttpException::class,
    null,
    404
);

$outsideSecret = create_test_temp_dir('pwg_adm_outside_') . '/db_secret.php';
file_put_contents($outsideSecret, 'TOP_SECRET_DB_CREDS');
$escapingLink = $root . '/upload/2026/escape_link.svg';
symlink($outsideSecret, $escapingLink);
Assert::exception(
    static fn () => pwg_privacy_resolve_action_rel_path($escapingLink, $root . '/', pwg_privacy_get_config()),
    HttpException::class,
    null,
    403
);

// SEC-002: pwg_privacy_harden_action_download fails closed on escaping symlink (403) and missing file (404) WITHOUT disclosing $file!
$file = $escapingLink;
$element_info = ['id' => 12, 'path' => './upload/2026/escape_link.svg', 'file' => 'escape_link.svg'];
ob_start();
pwg_privacy_harden_action_download();
$symErrBody = ob_get_clean();
Assert::same('Forbidden', $symErrBody);
Assert::notContains($outsideSecret, (string) $symErrBody);

$missingFile = $root . '/upload/2026/definitely_missing_secret_path.svg';
$file = $missingFile;
ob_start();
pwg_privacy_harden_action_download();
$missErrBody = ob_get_clean();
Assert::same('Not Found', $missErrBody);
Assert::notContains($missingFile, (string) $missErrBody);

// Valid local file serves cleanly for admin
$file = $root . '/upload/2026/vector.svg';
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'vector.svg'];
$_GET['download'] = '1';
ob_start();
pwg_privacy_harden_action_download();
$svgBody = ob_get_clean();
Assert::same('<svg xmlns="http://www.w3.org/2000/svg"/>', $svgBody);

// 8. Additional main.inc.php hook branches: picture_pictures_data, derivative/src hooks, object $infos, ../upload action path, remote skip
$pics = [
    ['id' => 77, 'element_url' => '/piwigo/upload/2026/vector.svg'],
    'non_array_skipped',
];
$rewrittenPics = pwg_privacy_plugin_replace_picture($pics);
Assert::contains('img_id=77', $rewrittenPics[0]['element_url']);
Assert::same('not_array', pwg_privacy_plugin_replace_picture('not_array'));

$imgObj = (object) ['id' => 77];
$derivOut = pwg_privacy_plugin_replace_derivative_url('/piwigo/_data/i/upload/2026/pic-me.jpg', 'me', $imgObj);
Assert::contains('img_id=77', $derivOut);
Assert::same('/unchanged', pwg_privacy_plugin_replace_derivative_url('/unchanged', null, null));

$srcOut = pwg_privacy_plugin_replace_url('/piwigo/upload/2026/pic.jpg', $imgObj);
Assert::contains('img_id=77', $srcOut);
$elObjOut = pwg_privacy_plugin_replace_element_url('/piwigo/upload/2026/pic.pdf', $imgObj);
Assert::contains('img_id=77', $elObjOut);

// Nginx mode with no pshare/auth tokens returns early across hooks
$GLOBALS['conf']['piwigo_privacy_mode'] = 'nginx';
$GLOBALS['page'] = ['section' => 'categories'];
unset($_GET['auth'], $_GET['download']);
pwg_privacy_get_config(true);
Assert::same($pics, pwg_privacy_plugin_replace_picture($pics));
Assert::same('/u', pwg_privacy_plugin_replace_element_url('/u', $imgObj));
Assert::same('/u', pwg_privacy_plugin_replace_derivative_url('/u', 'me', $imgObj));
Assert::same('/u', pwg_privacy_plugin_replace_url('/u', $imgObj));
pwg_privacy_on_ws_add_methods();
pwg_privacy_on_section_init();

// Non-hyphenated plugin menu & loc_begin_admin no-op
$_SERVER['SCRIPT_NAME'] = '/piwigo/plugins/piwigo_privacy2/get.php';
$menuStd = pwg_privacy_admin_menu([]);
Assert::contains('page=plugin-piwigo_privacy2', $menuStd[0]['URL']);
pwg_privacy_loc_begin_admin();
unset($_SERVER['SCRIPT_NAME']);

// Remote $file in pwg_privacy_harden_action_download returns cleanly; ../upload resolves in pwg_privacy_resolve_action_rel_path
$file = 'https://cdn.example.com/remote.jpg';
pwg_privacy_harden_action_download();

$extRoot = create_test_temp_dir('pwg_adm_ext_');
mkdir($extRoot . '/piwigo/upload', 0755, true);
mkdir($extRoot . '/piwigo/galleries', 0755, true);
mkdir($extRoot . '/upload/2026', 0755, true);
file_put_contents($extRoot . '/upload/2026/ext.jpg', 'EXT');
$extCfg = PiwigoPrivacy\Config::fromPiwigoConf(['upload_dir' => '../upload']);
Assert::same('../upload/2026/ext.jpg', pwg_privacy_resolve_action_rel_path($extRoot . '/upload/2026/ext.jpg', $extRoot . '/piwigo/', $extCfg));

// Dynamic class_alias in maintain.class.php when mounted under hyphenated folder name
$_SERVER['SCRIPT_NAME'] = '/plugins/piwigo_privacy-custom/get.php';
require __DIR__ . '/../maintain.class.php';
Assert::true(class_exists('piwigo_privacy_custom_maintain', false));
unset($_SERVER['SCRIPT_NAME']);

// 9. SEC-001 & SEC-035: user_init on action.php (including ACTION.PHP casing) rebuilds bypassed/null/stale user_cache
Assert::false(pwg_privacy_is_action_script());
$_SERVER['SCRIPT_NAME'] = '/piwigo/ACTION.PHP';
Assert::true(pwg_privacy_is_action_script());
$GLOBALS['user'] = ['id' => 5, 'level' => 2, 'enabled_high' => 'false', 'forbidden_categories' => null, 'need_update' => 'true'];
$GLOBALS['page'] = ['user_use_cache' => false];
$GLOBALS['build_user_calls'] = [];
pwg_privacy_on_user_init();
Assert::same([[5, true]], $GLOBALS['build_user_calls']);
Assert::same('10', $GLOBALS['user']['forbidden_categories']);
Assert::true($GLOBALS['page']['user_use_cache']);

// Non-action script does not rebuild cache in pwg_privacy_on_user_init
$_SERVER['SCRIPT_NAME'] = '/piwigo/index.php';
$GLOBALS['build_user_calls'] = [];
$GLOBALS['page'] = ['user_use_cache' => false];
pwg_privacy_on_user_init();
Assert::same([], $GLOBALS['build_user_calls']);

// Admin skips cache rebuild on action.php
$_SERVER['SCRIPT_NAME'] = '/piwigo/action.php';
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true'];
$GLOBALS['build_user_calls'] = [];
pwg_privacy_on_user_init();
Assert::same([], $GLOBALS['build_user_calls']);
unset($_SERVER['SCRIPT_NAME']);

// 10. SEC-001: pwg_privacy_harden_action_download fails closed for non-admins on bypassed/null/stale cache, empty allowlist, level mismatch, or image_access_list block
$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
unset($GLOBALS['conf']['piwigo_privacy_base_path']);
pwg_privacy_get_config(true);
$file = $root . '/upload/2026/vector.svg';
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'vector.svg', 'level' => 0];

$sec001Cases = [
    'user_use_cache=false' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => ''],
        ['user_use_cache' => false],
        $element_info,
    ],
    'null forbidden_categories' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => null],
        ['user_use_cache' => true],
        $element_info,
    ],
    'stale need_update=true' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'need_update' => 'true'],
        ['user_use_cache' => true],
        $element_info,
    ],
    'empty IN allowlist' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'IN', 'image_access_list' => ''],
        ['user_use_cache' => true],
        $element_info,
    ],
    'zero sentinel IN allowlist' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'IN', 'image_access_list' => '0'],
        ['user_use_cache' => true],
        $element_info,
    ],
    'level exceeds user level' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => ''],
        ['user_use_cache' => true],
        ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'vector.svg', 'level' => 8],
    ],
    'IN allowlist excludes image id' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'IN', 'image_access_list' => '99'],
        ['user_use_cache' => true],
        $element_info,
    ],
    'NOT IN denylist excludes image id' => [
        ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => '12'],
        ['user_use_cache' => true],
        $element_info,
    ],
];
foreach ($sec001Cases as $label => [$uCase, $pCase, $elCase]) {
    $GLOBALS['user'] = $uCase;
    $GLOBALS['page'] = $pCase;
    $element_info = $elCase;
    ob_start();
    pwg_privacy_harden_action_download();
    $denyOut = ob_get_clean();
    Assert::same('Forbidden', $denyOut, 'Failed SEC-001 denial case: ' . $label);
}

// Positive SEC-001: Warm-cache authorized non-admin user CAN download allowed file via action.php
$GLOBALS['user'] = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '10', 'need_update' => 'false'];
$GLOBALS['page'] = ['user_use_cache' => true];
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'vector.svg', 'level' => 4];
ob_start();
pwg_privacy_harden_action_download();
Assert::same('<svg xmlns="http://www.w3.org/2000/svg"/>', ob_get_clean());

// 11. SEC-003: action.php strips EXIF/GPS metadata on part=e and high-res part=r for non-HD users, preserving raw bytes for HD admin!
$exifJpg = $root . '/upload/2026/small_exif.jpg';
$createExifJpeg($exifJpg, 200, 150);
Assert::contains('SecretCamGPS', (string) file_get_contents($exifJpg));

$GLOBALS['conf']['piwigo_privacy_strip_metadata'] = true;
$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
pwg_privacy_get_config(true);

$GLOBALS['user'] = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'need_update' => 'false'];
$GLOBALS['page'] = ['user_use_cache' => true];
$file = $exifJpg;
$element_info = ['id' => 20, 'path' => './upload/2026/small_exif.jpg', 'file' => 'small_exif.jpg', 'width' => 200, 'height' => 150, 'level' => 0];
$_GET['part'] = 'e';
$_GET['download'] = '1';
ob_start();
pwg_privacy_harden_action_download();
$strippedBytes = (string) ob_get_clean();
Assert::true(str_starts_with($strippedBytes, "\xFF\xD8\xFF"));
Assert::notContains('SecretCamGPS', $strippedBytes);
Assert::true(is_file($root . '/_data/i/upload/2026/small_exif-stripped.jpg'));

// SEC-003: Also strips when show_exif=false even if piwigo_privacy_strip_metadata=false
@unlink($root . '/_data/i/upload/2026/small_exif-stripped.jpg');
$GLOBALS['conf']['piwigo_privacy_strip_metadata'] = false;
$GLOBALS['conf']['show_exif'] = false;
pwg_privacy_get_config(true);
ob_start();
pwg_privacy_harden_action_download();
$strippedNoExifBytes = (string) ob_get_clean();
Assert::true(str_starts_with($strippedNoExifBytes, "\xFF\xD8\xFF"));
Assert::notContains('SecretCamGPS', $strippedNoExifBytes);

// SEC-003: High-res part=r representative (small TIFF rep) ALSO strips EXIF for non-HD user!
$repExifJpg = $root . '/upload/2026/pwg_representative/small_scan.jpg';
$createExifJpeg($repExifJpg, 200, 150);
$file = $repExifJpg;
$element_info = ['id' => 21, 'path' => './upload/2026/small_scan.tif', 'file' => 'small_scan.tif', 'width' => 200, 'height' => 150, 'representative_ext' => 'jpg', 'level' => 0];
$_GET['part'] = 'r';
ob_start();
pwg_privacy_harden_action_download();
$strippedRepBytes = (string) ob_get_clean();
Assert::true(str_starts_with($strippedRepBytes, "\xFF\xD8\xFF"));
Assert::notContains('SecretCamGPS', $strippedRepBytes);
Assert::true(is_file($root . '/_data/i/upload/2026/pwg_representative/small_scan-stripped.jpg'));

// Positive SEC-003: HD Admin receives unmodified original EXIF-bearing JPEG!
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => ''];
$file = $exifJpg;
$element_info = ['id' => 20, 'path' => './upload/2026/small_exif.jpg', 'file' => 'small_exif.jpg', 'width' => 200, 'height' => 150, 'level' => 0];
$_GET['part'] = 'e';
ob_start();
pwg_privacy_harden_action_download();
$adminOrigBytes = (string) ob_get_clean();
Assert::contains('SecretCamGPS', $adminOrigBytes);
unset($_GET['part'], $_GET['download']);

// 12. SEC-038: pwg_privacy_get_config() fingerprint invalidates on all 4 newly added config keys
$GLOBALS['conf']['piwigo_privacy_allow_whitespaces'] = false;
$GLOBALS['conf']['piwigo_privacy_allow_special_chars'] = false;
$GLOBALS['conf']['sync_chars_regex'] = '/^[a-zA-Z0-9-_.]+$/';
$GLOBALS['conf']['derivatives_strip_metadata_threshold'] = 256000;
$c0 = pwg_privacy_get_config(true);
Assert::false($c0->allowWhitespaces);
Assert::false($c0->allowSpecialChars);
Assert::same(256000, $c0->stripMetadataThreshold);

$GLOBALS['conf']['piwigo_privacy_allow_whitespaces'] = true;
Assert::true(pwg_privacy_get_config()->allowWhitespaces);
$GLOBALS['conf']['piwigo_privacy_allow_special_chars'] = true;
Assert::true(pwg_privacy_get_config()->allowSpecialChars);
$GLOBALS['conf']['sync_chars_regex'] = '/^[a-z0-9]+$/';
Assert::same('/^[a-z0-9]+$/', pwg_privacy_get_config()->syncCharsRegex);
$GLOBALS['conf']['derivatives_strip_metadata_threshold'] = 512000;
Assert::same(512000, pwg_privacy_get_config()->stripMetadataThreshold);

// 13. pwg_privacy_harden_action_download error catch branches (non-HD format 403 & disallowed serveFile ext 403) + loc_end_picture guards
$GLOBALS['conf']['piwigo_privacy_mode'] = 'nginx';
pwg_privacy_get_config(true);
$GLOBALS['user'] = ['id' => 5, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => ''];
$GLOBALS['page'] = ['user_use_cache' => true];
$template->assign('current', 'not_an_array');
pwg_privacy_on_end_picture();
$template->assign('current', ['id' => 88, 'path' => '/piwigo/upload/2026/doc.pdf']);
pwg_privacy_on_end_picture(); // rewriteUrls=false in nginx mode -> early return

// Non-HD user requesting part=f in pwg_privacy_harden_action_download hits HD catch block
$_GET['part'] = 'f';
ob_start();
pwg_privacy_harden_action_download();
$hdDenyBody = ob_get_clean();
Assert::same('Forbidden', $hdDenyBody);
unset($_GET['part']);

// Disallowed extension in pwg_privacy_harden_action_download catches HttpException from serveFile cleanly
$badExtFile = $root . '/upload/2026/blocked.exe';
file_put_contents($badExtFile, 'MZ');
$file = $badExtFile;
$element_info = ['id' => 12, 'path' => './upload/2026/blocked.exe', 'file' => 'blocked.exe', 'level' => 0];
ob_start();
pwg_privacy_harden_action_download();
$errBody = ob_get_clean();
Assert::same('Forbidden', $errBody);

// SEC-001: Guest denied with 401 Access Denied when guest_access=false
$GLOBALS['conf']['guest_access'] = false;
pwg_privacy_get_config(true);
$GLOBALS['user'] = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => ''];
$file = $root . '/upload/2026/vector.svg';
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'vector.svg', 'level' => 0];
ob_start();
pwg_privacy_harden_action_download();
Assert::same('Access Denied', ob_get_clean());
$GLOBALS['conf']['guest_access'] = true;

// SEC-002: Remote sandboxed URL (.svg) still returns early cleanly with aligned sandbox CSP list
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => ''];
$file = 'https://cdn.example.com/remote.svg';
pwg_privacy_harden_action_download();

// SEC-003: Inline (non-download) stripped part=e preserves filename & corrupt JPEG fails closed with 500 (never raw fallback!)
$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
$GLOBALS['conf']['piwigo_privacy_strip_metadata'] = true;
pwg_privacy_get_config(true);
$GLOBALS['user'] = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'need_update' => 'false'];
$GLOBALS['page'] = ['user_use_cache' => true];
$_GET['part'] = 'e';
unset($_GET['download']);
$file = $exifJpg;
$element_info = ['id' => 20, 'path' => './upload/2026/small_exif.jpg', 'file' => 'small_exif.jpg', 'width' => 200, 'height' => 150, 'level' => 0];
ob_start();
pwg_privacy_harden_action_download();
Assert::notContains('SecretCamGPS', (string) ob_get_clean());

$corruptJpg = $root . '/upload/2026/corrupt_exif.jpg';
file_put_contents($corruptJpg, 'NOT_A_VALID_JPEG_DATA');
$file = $corruptJpg;
$element_info = ['id' => 22, 'path' => './upload/2026/corrupt_exif.jpg', 'file' => 'corrupt_exif.jpg', 'width' => 200, 'height' => 150, 'level' => 0];
ob_start();
pwg_privacy_harden_action_download();
$corruptOut = (string) ob_get_clean();
Assert::same('Unprocessable Content', $corruptOut);
Assert::notContains('NOT_A_VALID_JPEG_DATA', $corruptOut);
unset($_GET['part']);

// SEC-035: Subprocess verifying user_init neutralizes action.php session_cache_limiter('public') on ACTION.PHP before gallery_locked!
$mainIncReal = realpath(__DIR__ . '/../main.inc.php');
$adminPhpReal = realpath(__DIR__ . '/../admin.php');
$maintainPhpReal = realpath(__DIR__ . '/../maintain.class.php');
$runAdmSub = static function (string $snippet): string {
    $script = tempnam(sys_get_temp_dir(), 'pwg_adm_sub_');
    Assert::type('string', $script);
    file_put_contents($script, "<?php\n" . $snippet);
    try {
        $cmd = [PHP_BINARY];
        $env = $_ENV;
        $covOut = getenv('PWG_COV_OUT_DIR');
        $covPrepend = getenv('PWG_COV_PREPEND');
        if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
            $cmd[] = '-d';
            $cmd[] = 'pcov.enabled=1';
            $cmd[] = '-d';
            $cmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
            $cmd[] = '-d';
            $cmd[] = 'auto_prepend_file=' . $covPrepend;
            $env['PWG_COV_OUT_DIR'] = $covOut;
            $env['PWG_COV_PREPEND'] = $covPrepend;
        }
        $cmd[] = $script;
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        Assert::type('resource', $proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::same(0, proc_close($proc), $err);
        return $out;
    } finally {
        @unlink($script);
    }
};

$sec035Snippet = 'define("PHPWG_ROOT_PATH","./"); define("EVENT_HANDLER_PRIORITY_NEUTRAL",50); '
    . 'session_cache_limiter("public"); '
    . '$_SERVER["SCRIPT_NAME"] = "/piwigo/ACTION.PHP"; '
    . 'function add_event_handler($e,$f,$p=50){} function is_admin(){return true;} '
    . 'require ' . var_export($mainIncReal, true) . '; '
    . 'pwg_privacy_on_user_init(); '
    . 'pwg_privacy_on_init(); '
    . 'echo "LIM=" . session_cache_limiter();';
Assert::same('LIM=', $runAdmSub($sec035Snippet));

// Direct access to main.inc.php, admin.php, and maintain.class.php without PHPWG_ROOT_PATH fails closed immediately
Assert::same('Hacking attempt!', $runAdmSub('require ' . var_export($mainIncReal, true) . ';'));
Assert::same('Hacking attempt!', $runAdmSub('require ' . var_export($adminPhpReal, true) . ';'));
Assert::same('Hacking attempt!', $runAdmSub('require ' . var_export($maintainPhpReal, true) . ';'));

// admin.php: check_status(ACCESS_ADMINISTRATOR) enforcement, derivative_url_style fallback/unknown, graphicsLibrary='none'/'unavailable', non-Template $template
$GLOBALS['check_status_calls'] = [];
$GLOBALS['deny_check_status'] = true;
Assert::exception(
    static function () use ($adminPhpReal): void {
        $template = new Template();
        require $adminPhpReal;
    },
    \RuntimeException::class,
    'check_status denied'
);
Assert::same([ACCESS_ADMINISTRATOR], $GLOBALS['check_status_calls']);
$GLOBALS['deny_check_status'] = false;

// derivative_url_style missing/non-scalar -> fallback 0; unknown integer -> raw string; graphicsLibrary='none' when get_library() returns false/''
$savedDerivStyle = $GLOBALS['conf']['derivative_url_style'];
unset($GLOBALS['conf']['derivative_url_style']);
$GLOBALS['pwg_image_lib_override'] = false;
$template = new Template();
require $adminPhpReal;
Assert::same('0 — Auto (static when cached, i.php when uncached)', $template->vars['PWG_PRIVACY_DERIV_STYLE']);
Assert::same('none', $template->vars['PWG_PRIVACY_GFX_LIB']);

$GLOBALS['conf']['derivative_url_style'] = ['non-scalar'];
$GLOBALS['pwg_image_lib_override'] = '';
$template = new Template();
require $adminPhpReal;
Assert::same('0 — Auto (static when cached, i.php when uncached)', $template->vars['PWG_PRIVACY_DERIV_STYLE']);
Assert::same('none', $template->vars['PWG_PRIVACY_GFX_LIB']);

$GLOBALS['conf']['derivative_url_style'] = 99;
unset($GLOBALS['pwg_image_lib_override']);
$template = new Template();
require $adminPhpReal;
Assert::same('99', $template->vars['PWG_PRIVACY_DERIV_STYLE']);
Assert::same('gd', $template->vars['PWG_PRIVACY_GFX_LIB']);
$GLOBALS['conf']['derivative_url_style'] = $savedDerivStyle;

// Non-Template $template does not crash or get mutated
$template = new \stdClass();
require $adminPhpReal;
Assert::same([], get_object_vars($template));
$template = new Template();

// admin.php subprocess without pwg_image class yields PWG_PRIVACY_GFX_LIB='unavailable'
$unavailRoot = create_test_temp_dir('pwg_adm_unavail_');
$unavailSnippet = 'define("PHPWG_ROOT_PATH", ' . var_export($unavailRoot . '/', true) . '); '
    . 'define("ACCESS_ADMINISTRATOR", 3); define("EVENT_HANDLER_PRIORITY_NEUTRAL", 50); '
    . 'function check_status($l){} function add_event_handler($e,$f,$p=50){} '
    . 'class Template { public array $vars = []; public function assign($k,$v=null){$this->vars = is_array($k) ? array_merge($this->vars,$k) : $this->vars + [$k=>$v];} public function set_filename($h,$f){return true;} public function assign_var_from_handle($v,$h){} } '
    . '$conf = ["piwigo_privacy_mode"=>"php"]; $template = new Template(); '
    . 'require ' . var_export($mainIncReal, true) . '; '
    . 'require ' . var_export($adminPhpReal, true) . '; '
    . 'echo $template->vars["PWG_PRIVACY_GFX_LIB"];';
Assert::same('unavailable', $runAdmSub($unavailSnippet));

// maintain.class.php: uninstall() preserves non-pwg_priv_*.lock files, handles missing _data/tmp, and honors custom data_location
$savedDataLoc = $GLOBALS['conf']['data_location'];
file_put_contents($root . '/_data/tmp/pwg_priv_deadbeef.lock', 'lock');
file_put_contents($root . '/_data/tmp/other.lock', 'keep-other-lock');
file_put_contents($root . '/_data/tmp/pwg_priv_keep.txt', 'keep-txt');
file_put_contents($root . '/_data/tmp/session_cache.dat', 'keep-dat');
$maint->uninstall();
Assert::false(is_file($root . '/_data/tmp/pwg_priv_deadbeef.lock'));
Assert::true(is_file($root . '/_data/tmp/other.lock'));
Assert::true(is_file($root . '/_data/tmp/pwg_priv_keep.txt'));
Assert::true(is_file($root . '/_data/tmp/session_cache.dat'));

$GLOBALS['conf']['data_location'] = 'missing_data_dir/';
$maint->uninstall();
Assert::false(is_dir($root . '/missing_data_dir'));

mkdir($root . '/custom_data/tmp', 0755, true);
file_put_contents($root . '/custom_data/tmp/pwg_priv_cust.lock', 'cust-lock');
file_put_contents($root . '/custom_data/tmp/keep.txt', 'cust-keep');
file_put_contents($root . '/_data/tmp/pwg_priv_untouched.lock', 'untouched');
$GLOBALS['conf']['data_location'] = './custom_data/';
$maint->uninstall();
Assert::false(is_file($root . '/custom_data/tmp/pwg_priv_cust.lock'));
Assert::true(is_file($root . '/custom_data/tmp/keep.txt'));
Assert::true(is_file($root . '/_data/tmp/pwg_priv_untouched.lock'));
$GLOBALS['conf']['data_location'] = $savedDataLoc;

// pwg_privacy_on_section_init recognizes /download/f12 URI path AND $_GET['download'] parameter
$GLOBALS['page'] = ['section' => 'categories'];
$GLOBALS['tokens'] = ['pshare', str_repeat('ShareKey99', 3)];
$_SERVER['REQUEST_URI'] = '/piwigo/pshare/' . str_repeat('ShareKey99', 3) . '/download/f12';
@session_start();
pwg_privacy_on_section_init();
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

$_SERVER['REQUEST_URI'] = '/piwigo/index.php?/pshare/' . str_repeat('ShareKey99', 3);
$_GET['download'] = '1';
@session_start();
Assert::same(PHP_SESSION_ACTIVE, session_status());
pwg_privacy_on_section_init();
Assert::notSame(PHP_SESSION_ACTIVE, session_status());
unset($_GET['download']);

// pwg_privacy_on_end_picture ignores non-object $template cleanly
$savedTpl = $GLOBALS['template'];
$GLOBALS['template'] = null;
pwg_privacy_on_end_picture();
$GLOBALS['template'] = $savedTpl;

// pwg_privacy_harden_action_download: HD admin part=f format download, HEAD method, download filename fallback, no-path root URL, partial element_info, and Throwable 500
mkdir($root . '/upload/2026/pwg_format', 0755, true);
$fmtFile = $root . '/upload/2026/pwg_format/vector.dng';
file_put_contents($fmtFile, 'DNG_RAW_BYTES');

$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
unset($GLOBALS['conf']['piwigo_privacy_base_path']);
pwg_privacy_get_config(true);

$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => ''];
$GLOBALS['abs_root_override'] = 'https://gallery.example.com';
$file = $fmtFile;
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'level' => 0];
$_GET['part'] = 'f';
$_GET['download'] = '1';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
pwg_privacy_harden_action_download();
Assert::same('DNG_RAW_BYTES', ob_get_clean());

$_SERVER['REQUEST_METHOD'] = 'HEAD';
ob_start();
pwg_privacy_harden_action_download();
Assert::same('', ob_get_clean());
unset($_GET['part'], $_GET['download'], $_SERVER['REQUEST_METHOD']);

// pwg_privacy_harden_action_download in MODE_NGINX emits no body (X-Accel-Redirect path) and decodes HTML entities in download filename
$GLOBALS['conf']['piwigo_privacy_mode'] = 'nginx';
$GLOBALS['conf']['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';
pwg_privacy_get_config(true);
$file = $root . '/upload/2026/vector.svg';
$element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'report &amp; &#039;2026&#039;.svg', 'level' => 0];
$_GET['download'] = '1';
ob_start();
pwg_privacy_harden_action_download();
Assert::same('', ob_get_clean());
unset($_GET['download']);
$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
unset($GLOBALS['conf']['piwigo_privacy_redirect_header']);
pwg_privacy_get_config(true);

// Non-admin with partial $element_info (no 'level'/'id') accesses allowed vector.svg cleanly
$GLOBALS['user'] = ['id' => 5, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => ''];
$GLOBALS['page'] = ['user_use_cache' => true];
$file = $root . '/upload/2026/vector.svg';
$element_info = ['path' => './upload/2026/vector.svg'];
ob_start();
pwg_privacy_harden_action_download();
Assert::same('<svg xmlns="http://www.w3.org/2000/svg"/>', ob_get_clean());

// Unexpected Throwable inside pwg_privacy_harden_action_download returns safe 500 without leaking exception detail
$GLOBALS['throw_url_is_remote'] = true;
ob_start();
pwg_privacy_harden_action_download();
Assert::same('Internal Server Error', ob_get_clean());
$GLOBALS['throw_url_is_remote'] = false;
unset($GLOBALS['abs_root_override']);

// pwg_privacy_resolve_action_rel_path fails closed when upload dir is an external symlink outside rootPath
$symBaseRoot = create_test_temp_dir('pwg_adm_symbase_');
$symTargetUp = create_test_temp_dir('pwg_adm_symup_');
file_put_contents($symTargetUp . '/in_sym.jpg', 'SYM');
symlink($symTargetUp, $symBaseRoot . '/upload');
Assert::exception(
    static fn () => pwg_privacy_resolve_action_rel_path($symTargetUp . '/in_sym.jpg', $symBaseRoot . '/', pwg_privacy_get_config()),
    HttpException::class,
    'Access Denied',
    403
);

// Real HTTP wire verification via php -S for main.inc.php headers:
// - pwg_privacy_harden_action_download() in MODE_NGINX (X-Accel-Redirect + HTML-entity decoded Content-Disposition)
// - pwg_privacy_on_init() Referrer-Policy: same-origin (on ?auth= and pshare, absent otherwise)
// - pwg_privacy_on_section_init() via $_GET['download'] (Referrer-Policy, Cache-Control, Vary, X-Content-Type-Options)
$wireRouter = $root . '/wire_router.php';
$wireScript = <<<'PHP'
<?php
define('PWG_PRIVACY_TESTING', true);
define('ACCESS_ADMINISTRATOR', 3);
define('ACCESS_GUEST', 1);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
define('PHPWG_ROOT_PATH', __DIR__ . '/');
$conf = [
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'file_ext' => ['jpg', 'png', 'svg'],
    'data_location' => '_data/',
];
$page = ['section' => 'categories'];
$user = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => ''];
function add_event_handler($e, $f, $p = 50) { return true; }
function remove_event_handler($e, $f, $p = 50) { return true; }
function is_admin() { return true; }
function is_a_guest() { return false; }
function get_root_url() { return '/piwigo/'; }
function get_absolute_root_url($s = true) { return 'https://gallery.example.com/piwigo/'; }
require_once __MAIN_INC__;

$case = $_GET['case'] ?? '';
if ($case === 'nginx_download') {
    $file = __DIR__ . '/upload/2026/vector.svg';
    $element_info = ['id' => 12, 'path' => './upload/2026/vector.svg', 'file' => 'report &amp; &#039;2026&#039;.svg', 'level' => 0];
    pwg_privacy_harden_action_download();
    exit;
}
if ($case === 'on_init_auth') {
    pwg_privacy_on_init();
    echo 'OK';
    exit;
}
if ($case === 'on_init_plain') {
    pwg_privacy_on_init();
    echo 'OK';
    exit;
}
if ($case === 'section_download') {
    $tokens = ['pshare', str_repeat('ShareKey99', 3)];
    pwg_privacy_on_section_init();
    echo 'OK';
    exit;
}
PHP;
file_put_contents($wireRouter, str_replace('__MAIN_INC__', var_export($mainIncReal, true), $wireScript));

$sockProbe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
Assert::notSame(false, $sockProbe, (string) $errstr);
$sockAddr = stream_socket_get_name($sockProbe, false);
Assert::type('string', $sockAddr);
fclose($sockProbe);
$port = (int) substr($sockAddr, (int) strrpos($sockAddr, ':') + 1);

$srvProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $wireRouter],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
    $srvPipes,
    $root
);
Assert::type('resource', $srvProc);
try {
    $ready = false;
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        $c = @stream_socket_client('tcp://127.0.0.1:' . $port, $e1, $e2, 0.2);
        if (is_resource($c)) {
            fclose($c);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    Assert::true($ready, 'php -S wire test server failed to start');

    $httpGet = static function (string $path) use ($port): array {
        $fp = stream_socket_client('tcp://127.0.0.1:' . $port, $e1, $e2, 2.0);
        Assert::type('resource', $fp);
        fwrite($fp, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
        $raw = (string) stream_get_contents($fp);
        fclose($fp);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $statusLine = array_shift($lines) ?: '';
        $headers = [];
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        return ['status' => $statusLine, 'headers' => $headers, 'body' => $body];
    };

    $resNginx = $httpGet('/?case=nginx_download&download=1');
    Assert::same('/_pwg_priv/upload/2026/vector.svg', $resNginx['headers']['x-accel-redirect'] ?? null);
    Assert::same(
        "attachment; filename=\"report & '2026'.svg\"; filename*=UTF-8''report%20%26%20%272026%27.svg",
        $resNginx['headers']['content-disposition'] ?? null
    );
    Assert::same('', $resNginx['body']);

    $resAuthInit = $httpGet('/?case=on_init_auth&auth=' . str_repeat('AuthKey888', 3));
    Assert::same('same-origin', $resAuthInit['headers']['referrer-policy'] ?? null);

    $resPlainInit = $httpGet('/?case=on_init_plain');
    Assert::false(isset($resPlainInit['headers']['referrer-policy']));

    $resSecDl = $httpGet('/?case=section_download&download=1');
    Assert::same('same-origin', $resSecDl['headers']['referrer-policy'] ?? null);
    Assert::same('private, no-store, no-cache, must-revalidate', $resSecDl['headers']['cache-control'] ?? null);
    Assert::same('Cookie, X-PIWIGO-API', $resSecDl['headers']['vary'] ?? null);
    Assert::same('nosniff', $resSecDl['headers']['x-content-type-options'] ?? null);
} finally {
    proc_terminate($srvProc);
    fclose($srvPipes[2]);
    proc_close($srvProc);
}

