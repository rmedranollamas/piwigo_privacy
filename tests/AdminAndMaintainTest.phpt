<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Tester\Assert;

define('PWG_PRIVACY_TESTING', true);
define('ACCESS_ADMINISTRATOR', 3);
define('ACCESS_GUEST', 1);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
define('PHPWG_VERSION', '16.5.0');
define('IMG_XXLARGE', 'xxlarge');
define('IMG_CUSTOM', 'custom');

$root = create_test_temp_dir('pwg_priv_adm_');
mkdir($root . '/upload/2026', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);
file_put_contents($root . '/upload/2026/vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
file_put_contents($root . '/_data/tmp/pwg_priv_0001.lock', 'lock1');
file_put_contents($root . '/_data/tmp/pwg_priv_abcd.lock', 'lock2');
define('PHPWG_ROOT_PATH', $root . '/');

$GLOBALS['pwg_event_handlers'] = [];
$GLOBALS['removed_handlers'] = [];
$GLOBALS['conf'] = [
    'piwigo_privacy_mode' => 'php',
    'derivative_url_style' => 2,
    'enable_formats' => true,
    'file_ext' => ['jpg', 'png', 'svg', 'mp4', 'pdf'],
    'format_ext' => ['dng'],
    'data_location' => '_data/',
];
$GLOBALS['page'] = ['section' => 'categories'];
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true'];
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
    public static function get_library(?string $library = null, ?string $ext = null): string|false { return 'gd'; }
}
final class SrcImage
{
    public function __construct(public array $i) {}
    public function is_original(): bool { return true; }
}
final class DerivativeImage
{
    public static function get_one($t, $s): self { return new self(); }
    public function same_as_source(): bool { return false; }
}

function check_status(int $lvl): void {}
function is_admin(): bool { return ($GLOBALS['user']['id'] ?? 2) === 1; }
function is_a_guest(): bool { return ($GLOBALS['user']['id'] ?? 2) === 2; }
function get_boolean(mixed $v): bool { return $v === true || $v === 'true'; }
function get_root_url(): string { return '/piwigo/'; }
function get_absolute_root_url(bool $s = true): string { return 'https://gallery.example.com/piwigo/'; }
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
function url_is_remote(string $u): bool { return str_starts_with($u, 'http://') || str_starts_with($u, 'https://'); }
function get_src_image_url_protection_handler(string $u, mixed $i): string { return $u; }
function get_element_url_protection_handler(string $u, mixed $i): string { return $u; }

require_once __DIR__ . '/../main.inc.php';
require_once __DIR__ . '/../maintain.class.php';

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

// 4. pwg_privacy_on_section_init handles /pshare/<key>/download cleanly
$_SERVER['REQUEST_URI'] = '/piwigo/pshare/ShareKey99ShareKey99ShareKey99/download';
pwg_privacy_on_section_init();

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

// 7. pwg_privacy_resolve_action_rel_path & pwg_privacy_harden_action_download offload check
$resolvedRel = pwg_privacy_resolve_action_rel_path($root . '/upload/2026/vector.svg', $root . '/', pwg_privacy_get_config(true));
Assert::same('./upload/2026/vector.svg', $resolvedRel);
Assert::null(pwg_privacy_resolve_action_rel_path($root . '/upload/2026/missing.svg', $root . '/', pwg_privacy_get_config()));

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

// 9. pwg_privacy_harden_action_download error catch branches (non-HD format 403 & disallowed serveFile ext 403) + loc_end_picture guards
$GLOBALS['user'] = ['id' => 5, 'level' => 0, 'enabled_high' => 'false'];
function is_admin_override_check(): bool { return false; }
$template->assign('current', 'not_an_array');
pwg_privacy_on_end_picture();
$template->assign('current', ['id' => 88, 'path' => '/piwigo/upload/2026/doc.pdf']);
pwg_privacy_on_end_picture(); // rewriteUrls=false in nginx mode -> early return

// Non-HD user requesting part=f in pwg_privacy_harden_action_download hits HD catch block (lines 302-310)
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
ob_start();
pwg_privacy_harden_action_download();
$errBody = ob_get_clean();
Assert::same('Forbidden', $errBody);


