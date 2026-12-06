<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Tester\Assert;

// Spins up an isolated temporary Piwigo filesystem tree around the real get.php entrypoint
// and executes real PHP subprocesses to verify bootstrap ordering & exit behavior.
$tmpPiwigo = __DIR__ . '/.sub_pwg_' . bin2hex(random_bytes(4));
mkdir($tmpPiwigo . '/include', 0755, true);
mkdir($tmpPiwigo . '/upload/2026/11', 0755, true);
mkdir($tmpPiwigo . '/plugins/piwigo_privacy', 0755, true);

copy(__DIR__ . '/../get.php', $tmpPiwigo . '/plugins/piwigo_privacy/get.php');
symlink(realpath(__DIR__ . '/../include'), $tmpPiwigo . '/plugins/piwigo_privacy/include');
file_put_contents($tmpPiwigo . '/upload/2026/11/sample.jpg', 'IMGDATA');
file_put_contents($tmpPiwigo . '/upload/2026/11/level4.jpg', 'LVL4DATA');
file_put_contents($tmpPiwigo . '/upload/2026/11/level8.jpg', 'LVL8DATA');

$symlinkedPluginTarget = __DIR__ . '/.sub_sym_' . bin2hex(random_bytes(4));
mkdir($symlinkedPluginTarget, 0755, true);
copy(__DIR__ . '/../get.php', $symlinkedPluginTarget . '/get.php');
symlink(realpath(__DIR__ . '/../include'), $symlinkedPluginTarget . '/include');
symlink($symlinkedPluginTarget, $tmpPiwigo . '/plugins/piwigo_privacy_sym');

mkdir($tmpPiwigo . '/_data/i/upload/2026/11', 0755, true);
file_put_contents($tmpPiwigo . '/_data/i/upload/2026/11/sample-me.jpg', 'CACHED_ME');
touch($tmpPiwigo . '/upload/2026/11/sample.jpg', 1700000001);
touch($tmpPiwigo . '/_data/i/upload/2026/11/sample-me.jpg', 1700000010);

$mockCommon = <<<'PHP'
<?php
// SEC-011 canary: non-GET/HEAD requests MUST be rejected with 405 BEFORE common.inc.php is ever included!
if (isset($_SERVER['REQUEST_METHOD'])) {
    $mCanary = strtoupper(trim((string) $_SERVER['REQUEST_METHOD']));
    if ($mCanary !== '' && $mCanary !== 'GET' && $mCanary !== 'HEAD') {
        fwrite(STDERR, 'FAIL:DISALLOWED_METHOD_REACHED_COMMON:' . $mCanary);
        exit(98);
    }
}
// SEC-011: Verify get.php scrubbed $_GET/$_POST/$_REQUEST and non-string/lang $_COOKIE BEFORE common.inc.php.
if (!empty($_ENV['ASSERT_SCRUBBED'])) {
    if ($_GET !== [] || $_POST !== [] || $_REQUEST !== [] || isset($_COOKIE['lang']) || isset($_COOKIE['pwg_remember'])) {
        fwrite(STDERR, 'FAIL:SUPERGLOBALS_NOT_SCRUBBED');
        exit(97);
    }
}
if (!empty($_ENV['MOCK_COMMON_EARLY_EXIT'])) {
    ob_start();
    echo 'STRAY_COMMON_HTML';
    exit(0);
}
// Verify get.php neutralized session_cache_limiter BEFORE common.inc.php runs session_start().
if (session_cache_limiter() !== '') {
    fwrite(STDERR, 'FAIL:session_cache_limiter=' . session_cache_limiter());
    exit(99);
}
if (!empty($_ENV['FORCE_SCRIPT_NAME'])) {
    $_SERVER['SCRIPT_NAME'] = $_ENV['FORCE_SCRIPT_NAME'];
}
define('IMAGES_TABLE', 'piwigo_images');
define('CATEGORIES_TABLE', 'piwigo_categories');
define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
define('ACCESS_GUEST', 1);
define('IMG_MEDIUM', 'medium');
define('IMG_CUSTOM', 'custom');

$conf = [
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'data_location' => '_data/',
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp'],
    'gallery_locked' => !empty($_ENV['MOCK_GALLERY_LOCKED']),
];
$user = !empty($_ENV['MOCK_NON_ARRAY_USER'])
    ? null
    : (!empty($_ENV['MOCK_COOKIE_USER'])
        ? ['id' => 5, 'level' => 4, 'enabled_high' => 'true']
        : ['id' => 2, 'level' => 0, 'enabled_high' => 'false']);

$pwg_event_handlers = [];
function add_event_handler(string $e, callable|string $fn, int $p = 50): void {
    $GLOBALS['pwg_event_handlers'][$e][$p][] = $fn;
}
function trigger_notify(string $e, mixed ...$a): void {
    if (empty($GLOBALS['pwg_event_handlers'][$e])) {
        return;
    }
    ksort($GLOBALS['pwg_event_handlers'][$e]);
    foreach ($GLOBALS['pwg_event_handlers'][$e] as $list) {
        foreach ($list as $fn) {
            $fn(...$a);
        }
    }
}
if (!empty($_ENV['MOCK_PLUGIN_INACTIVE'])) {
    $pwg_loaded_plugins = ['other_plugin' => ['id' => 'other_plugin']];
} else {
    $pwg_loaded_plugins = [
        'piwigo_privacy' => ['id' => 'piwigo_privacy'],
        'piwigo_privacy_sym' => ['id' => 'piwigo_privacy_sym'],
    ];
    if (is_file(PHPWG_ROOT_PATH . 'plugins/piwigo_privacy/main.inc.php')) {
        include_once PHPWG_ROOT_PATH . 'plugins/piwigo_privacy/main.inc.php';
    }
}

function check_status(int $lvl): void {}
function is_autorize_status(int $lvl): bool { return true; }
function is_admin(): bool { return (is_array($GLOBALS['user']) ? ($GLOBALS['user']['id'] ?? 2) : 2) === 1; }
function is_a_guest(): bool { return (is_array($GLOBALS['user']) ? ($GLOBALS['user']['id'] ?? 2) : 2) === 2; }
function get_boolean(mixed $v): bool { return $v === true || $v === 'true'; }
function get_absolute_root_url(bool $s = true): string {
    if (!empty($_ENV['MOCK_ROOT_URL_NO_PATH'])) {
        return 'https://gallery.example.com';
    }
    if (!empty($_ENV['MOCK_SUBPATH_ROOT'])) {
        return 'https://gallery.example.com/piwigo/';
    }
    if (str_starts_with(PHPWG_ROOT_PATH, '../')) {
        return '/';
    }
    return '/plugins/piwigo_privacy_sym/';
}
function pwg_db_real_escape_string(string $s): string { return addslashes($s); }
function derivative_to_url(string $t): string { return substr($t, 0, 2); }
function auth_key_login(string $h, bool $b = false): bool {
    if ($h === 'pkid-20261116-abcdef12345678901234:validsecret') {
        $GLOBALS['user']['id'] = 1;
        return true;
    }
    if ($h === 'pkid-20261116-useruser123456789012:usersecret' || $h === 'notifkey1234567890abcdef123456') {
        $GLOBALS['user']['id'] = 5;
        return true;
    }
    return false;
}
function build_user(int $uid, bool $c = true): array {
    if ($uid === 1) {
        return ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
    }
    return ['id' => $uid, 'level' => 4, 'enabled_high' => 'true', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
}
function get_sql_condition_FandF(array $f, ?string $p = null): string { return ''; }
function pwg_query(string $q): array {
    if (str_contains($q, 'FROM `piwigo_images`')) {
        if (str_contains($q, 'level4.jpg')) {
            return [['id' => 56, 'path' => './upload/2026/11/level4.jpg', 'width' => 500, 'height' => 400, 'level' => 4]];
        }
        if (str_contains($q, 'level8.jpg')) {
            return [['id' => 57, 'path' => './upload/2026/11/level8.jpg', 'width' => 500, 'height' => 400, 'level' => 8]];
        }
        return [['id' => 55, 'path' => './upload/2026/11/sample.jpg', 'width' => 500, 'height' => 400, 'level' => 0]];
    }
    return [['1' => 1]];
}
function pwg_db_fetch_assoc(array &$rows): array|false {
    $r = array_shift($rows);
    return $r ?? false;
}
final class SizingParams {
    public function __construct(public array $ideal_size, public float $max_crop = 0.0, public ?array $min_size = null) {}
    public static function classic(int $w, int $h): self { return new self([$w, $h]); }
}
final class DerivativeParams {
    public string $type = IMG_MEDIUM;
    public int $last_mod_time = 0;
    public bool $use_watermark = false;
    public float $sharpen = 0.0;
    public function __construct(public SizingParams $sizing) {}
}
final class ImageStdParams {
    public static array $custom = [];
    public static int $quality = 95;
    public static function get_defined_type_map(): array { return [IMG_MEDIUM => new DerivativeParams(SizingParams::classic(792, 594))]; }
}
final class SrcImage {
    public function __construct(public array $i) {}
    public function is_original(): int { return 1; }
}
final class DerivativeImage {
    public static function get_one(string $t, SrcImage $s): self { return new self(); }
    public function same_as_source(): bool { return true; }
}

// Emulate Piwigo user.inc.php:143 + common.inc.php:316 gallery_locked exit!
trigger_notify('user_init');
if ($conf['gallery_locked'] && !is_admin()) {
    echo 'RAW_COMMON_HTML_LOCKED';
    exit;
}
PHP;

copy(__DIR__ . '/../main.inc.php', $tmpPiwigo . '/plugins/piwigo_privacy/main.inc.php');
file_put_contents($tmpPiwigo . '/include/common.inc.php', $mockCommon);
file_put_contents($tmpPiwigo . '/include/functions_picture.inc.php', "<?php\n");

register_shutdown_function(static function () use ($tmpPiwigo, $symlinkedPluginTarget): void {
    @unlink($tmpPiwigo . '/_data/i/upload/2026/11/sample-me.jpg');
    @rmdir($tmpPiwigo . '/_data/i/upload/2026/11');
    @rmdir($tmpPiwigo . '/_data/i/upload/2026');
    @rmdir($tmpPiwigo . '/_data/i/upload');
    @rmdir($tmpPiwigo . '/_data/i');
    @rmdir($tmpPiwigo . '/_data');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy_sym');
    @unlink($symlinkedPluginTarget . '/include');
    @unlink($symlinkedPluginTarget . '/get.php');
    @rmdir($symlinkedPluginTarget);
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/include');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/get.php');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/main.inc.php');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/scrub_wrapper.php');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/auth_wrapper.php');
    @unlink($tmpPiwigo . '/plugins/piwigo_privacy/nonremovable_ob_wrapper.php');
    @rmdir($tmpPiwigo . '/plugins/piwigo_privacy');
    @rmdir($tmpPiwigo . '/plugins');
    @unlink($tmpPiwigo . '/upload/2026/11/sample.jpg');
    @unlink($tmpPiwigo . '/upload/2026/11/level4.jpg');
    @unlink($tmpPiwigo . '/upload/2026/11/level8.jpg');
    @rmdir($tmpPiwigo . '/upload/2026/11');
    @rmdir($tmpPiwigo . '/upload/2026');
    @rmdir($tmpPiwigo . '/upload');
    @unlink($tmpPiwigo . '/include/common.inc.php');
    @unlink($tmpPiwigo . '/include/functions_picture.inc.php');
    @rmdir($tmpPiwigo . '/include');
    @rmdir($tmpPiwigo);
});

$runGet = static function (array $envOverrides, ?string $cwd = null, ?string $scriptPath = null) use ($tmpPiwigo): array {
    $pluginGetDir = $cwd ?? ($tmpPiwigo . '/plugins/piwigo_privacy');
    $cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'display_errors=stderr'];
    $covOut = getenv('PWG_COV_OUT_DIR');
    $covPrepend = getenv('PWG_COV_PREPEND');
    $childEnv = array_merge($_ENV, $envOverrides);
    if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
        $cmd[] = '-d';
        $cmd[] = 'pcov.enabled=1';
        $cmd[] = '-d';
        $cmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
        $cmd[] = '-d';
        $cmd[] = 'auto_prepend_file=' . $covPrepend;
        $childEnv['PWG_COV_OUT_DIR'] = $covOut;
        $childEnv['PWG_COV_PREPEND'] = $covPrepend;
    }
    $cmd[] = $scriptPath ?? 'get.php';
    $proc = proc_open(
        $cmd,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $pluginGetDir,
        $childEnv
    );
    Assert::type('resource', $proc);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
};

// 1. Valid X-PIWIGO-API request succeeds without triggering session_cache_limiter bug or fatal errors.
$scriptFilename = $tmpPiwigo . '/plugins/piwigo_privacy/get.php';
$resOk = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
]);
Assert::same(0, $resOk['code'], $resOk['stderr']);
Assert::same('', $resOk['stderr']);
Assert::same('', $resOk['stdout']);

// 2. Direct hit to /plugins/piwigo_privacy/get.php rejects cleanly ("Bad Request") with NO fatal mysqli error.
$resDirect = $runGet([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
]);
Assert::same(0, $resDirect['code'], $resDirect['stderr']);
Assert::same('Bad Request', $resDirect['stdout']);
Assert::same('', $resDirect['stderr']);

// 3. ISM-1.1: Non-admin X-PIWIGO-API user (level=4) accesses level-4 photo cleanly, denied 403 on level-8 photo.
$resNonAdminOk = $runGet([
    'REQUEST_URI' => '/upload/2026/11/level4.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-useruser123456789012:usersecret',
]);
Assert::same(0, $resNonAdminOk['code'], $resNonAdminOk['stderr']);
Assert::same('', $resNonAdminOk['stdout']);

$resNonAdminDeny = $runGet([
    'REQUEST_URI' => '/upload/2026/11/level8.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-useruser123456789012:usersecret',
]);
Assert::same(0, $resNonAdminDeny['code'], $resNonAdminDeny['stderr']);
Assert::same('Forbidden', $resNonAdminDeny['stdout']);

// 4. ISM-1.3: Invalid X-PIWIGO-API fails closed even when cookie user session is active.
$resApiPrecedence = $runGet([
    'REQUEST_URI' => '/upload/2026/11/level4.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_COOKIE_USER' => '1',
    'HTTP_X_PIWIGO_API' => 'pkid-invalid:bad',
]);
Assert::same(0, $resApiPrecedence['code'], $resApiPrecedence['stderr']);
Assert::same('Access Denied', $resApiPrecedence['stdout']);

// 5. ISM-1.4: Symlinked plugin directory outside Piwigo root works and emits clean root URL (never /plugins/piwigo_privacy_sym/).
$symScript = $tmpPiwigo . '/plugins/piwigo_privacy_sym/get.php';
$resSymlink = $runGet([
    'REQUEST_URI' => '/i.php?/upload/2026/11/sample-me.jpg&ajaxload=true',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'FORCE_SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'SCRIPT_FILENAME' => $symScript,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
], $tmpPiwigo . '/plugins/piwigo_privacy_sym', $symScript);
Assert::same(0, $resSymlink['code'], $resSymlink['stderr']);
Assert::same('', $resSymlink['stderr']);
Assert::same('{"url":"/_data/i/upload/2026/11/sample-me.jpg"}', $resSymlink['stdout']);

// 6. ISM-005 & SEC-038: Fail-closed 503 when plugin is deactivated; HEAD emits empty body!
$resInactive = $runGet([
    'REQUEST_URI' => '/piwigo/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_PLUGIN_INACTIVE' => '1',
    'MOCK_SUBPATH_ROOT' => '1',
]);
Assert::same(0, $resInactive['code'], $resInactive['stderr']);
Assert::same('Service Unavailable', $resInactive['stdout']);

$resInactiveHead = $runGet([
    'REQUEST_METHOD' => 'HEAD',
    'REQUEST_URI' => '/piwigo/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_PLUGIN_INACTIVE' => '1',
    'MOCK_SUBPATH_ROOT' => '1',
]);
Assert::same(0, $resInactiveHead['code'], $resInactiveHead['stderr']);
Assert::same('', $resInactiveHead['stdout']);

// 7. SEC-013 & SEC-033: gallery_locked allows admin X-PIWIGO-API and returns uniform 503 for invalid key, non-admin key, and guest.
$resLockedAdmin = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_GALLERY_LOCKED' => '1',
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
]);
Assert::same(0, $resLockedAdmin['code'], $resLockedAdmin['stderr']);
Assert::same('', $resLockedAdmin['stdout']);

$resLockedInvalidKey = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_GALLERY_LOCKED' => '1',
    'HTTP_X_PIWIGO_API' => 'pkid-invalid:bad',
]);
Assert::same(0, $resLockedInvalidKey['code'], $resLockedInvalidKey['stderr']);
Assert::same('Service Unavailable', $resLockedInvalidKey['stdout']);

$resLockedNonAdminKey = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_GALLERY_LOCKED' => '1',
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-useruser123456789012:usersecret',
]);
Assert::same(0, $resLockedNonAdminKey['code'], $resLockedNonAdminKey['stderr']);
Assert::same('Service Unavailable', $resLockedNonAdminKey['stdout']);

$resLockedGuest = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'FORCE_SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'SCRIPT_FILENAME' => $symScript,
    'MOCK_GALLERY_LOCKED' => '1',
], sys_get_temp_dir(), $symScript);
Assert::same(0, $resLockedGuest['code'], $resLockedGuest['stderr']);
Assert::same('Service Unavailable', $resLockedGuest['stdout']);

// 8. SEC-011: POST request rejected with 405 BEFORE common.inc.php is included (canary would exit 98 if reached).
$resPost = $runGet([
    'REQUEST_METHOD' => 'POST',
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
]);
Assert::same(0, $resPost['code'], $resPost['stderr']);
Assert::same('', $resPost['stderr']);
Assert::same('Method Not Allowed', $resPost['stdout']);

// 9. SEC-011: Pre-bootstrap shutdown guard catches stray exit/fatal inside common.inc.php and emits safe 500.
$resCommonExit = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_COMMON_EARLY_EXIT' => '1',
]);
Assert::same(0, $resCommonExit['code'], $resCommonExit['stderr']);
Assert::same('Internal Server Error', $resCommonExit['stdout']);

// 10. SEC-011: Array $_GET/$_COOKIE parameters and 'lang' cookie are scrubbed cleanly before common.inc.php runs.
file_put_contents($tmpPiwigo . '/plugins/piwigo_privacy/scrub_wrapper.php', <<<'PHP'
<?php
$_GET = ['filter' => ['nested'], 'mobile' => '1'];
$_POST = ['evil' => '1'];
$_REQUEST = ['filter' => ['nested']];
$_COOKIE = ['pwg_remember' => ['arr'], 'lang' => 'fr_FR', 'pwg_id' => 'sess'];
require __DIR__ . '/get.php';
PHP);
$resScrub = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'ASSERT_SCRUBBED' => '1',
], $tmpPiwigo . '/plugins/piwigo_privacy', 'scrub_wrapper.php');
Assert::same(0, $resScrub['code'], $resScrub['stderr']);
Assert::same('', $resScrub['stderr']);
Assert::same('', $resScrub['stdout']);

// 11. Stateless ?auth= notification key authenticates via gatekeeper user_init before gallery_locked and serves level-4 photo.
file_put_contents($tmpPiwigo . '/plugins/piwigo_privacy/auth_wrapper.php', <<<'PHP'
<?php
$_GET['auth'] = 'notifkey1234567890abcdef123456';
require __DIR__ . '/get.php';
PHP);
$resStatelessAuth = $runGet([
    'REQUEST_URI' => '/upload/2026/11/level4.jpg?auth=notifkey1234567890abcdef123456',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
], $tmpPiwigo . '/plugins/piwigo_privacy', 'auth_wrapper.php');
Assert::same(0, $resStatelessAuth['code'], $resStatelessAuth['stderr']);
Assert::same('', $resStatelessAuth['stderr']);
Assert::same('', $resStatelessAuth['stdout']);

// 12. Non-array $user from common.inc.php normalizes to [] and get_absolute_root_url() without path falls back cleanly to '/'.
$resNullUser = $runGet([
    'REQUEST_URI' => '/upload/2026/11/level4.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_NON_ARRAY_USER' => '1',
    'MOCK_ROOT_URL_NO_PATH' => '1',
]);
Assert::same(0, $resNullUser['code'], $resNullUser['stderr']);
Assert::same('', $resNullUser['stderr']);
Assert::same('Access Denied', $resNullUser['stdout']);

// 13. Non-array $user when plugin is inactive (user_init did not run) still normalizes $user = [] cleanly in get.php L91.
$resNullUserInactive = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_NON_ARRAY_USER' => '1',
    'MOCK_PLUGIN_INACTIVE' => '1',
    'MOCK_ROOT_URL_NO_PATH' => '1',
]);
Assert::same(0, $resNullUserInactive['code'], $resNullUserInactive['stderr']);
Assert::same('', $resNullUserInactive['stderr']);
Assert::same('Service Unavailable', $resNullUserInactive['stdout']);

// 14. PUT / DELETE / lowercase / whitespace-padded REQUEST_METHOD normalization before common.inc.php.
foreach (['PUT', 'DELETE', 'post', '  put  ', "\tdelete\n"] as $disallowedMethod) {
    $resDisallowed = $runGet([
        'REQUEST_METHOD' => $disallowedMethod,
        'REQUEST_URI' => '/upload/2026/11/sample.jpg',
        'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
        'SCRIPT_FILENAME' => $scriptFilename,
    ]);
    Assert::same(0, $resDisallowed['code'], $resDisallowed['stderr']);
    Assert::same('', $resDisallowed['stderr']);
    Assert::same('Method Not Allowed', $resDisallowed['stdout']);
}

foreach (['HEAD', '  head  '] as $headMethod) {
    $resHeadAjax = $runGet([
        'REQUEST_METHOD' => $headMethod,
        'REQUEST_URI' => '/i.php?/upload/2026/11/sample-me.jpg&ajaxload=true',
        'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
        'SCRIPT_FILENAME' => $scriptFilename,
        'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
    ]);
    Assert::same(0, $resHeadAjax['code'], $resHeadAjax['stderr']);
    Assert::same('', $resHeadAjax['stderr']);
    Assert::same('', $resHeadAjax['stdout']);

    $resHeadDeny = $runGet([
        'REQUEST_METHOD' => $headMethod,
        'REQUEST_URI' => '/upload/2026/11/level8.jpg',
        'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
        'SCRIPT_FILENAME' => $scriptFilename,
        'HTTP_X_PIWIGO_API' => 'pkid-20261116-useruser123456789012:usersecret',
    ]);
    Assert::same(0, $resHeadDeny['code'], $resHeadDeny['stderr']);
    Assert::same('', $resHeadDeny['stdout']);
}

$resPaddedGet = $runGet([
    'REQUEST_METHOD' => '  get  ',
    'REQUEST_URI' => '/i.php?/upload/2026/11/sample-me.jpg&ajaxload=true',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
]);
Assert::same(0, $resPaddedGet['code'], $resPaddedGet['stderr']);
Assert::same('{"url":"/_data/i/upload/2026/11/sample-me.jpg"}', $resPaddedGet['stdout']);

// 15. SCRIPT_FILENAME-based root discovery succeeds when BOTH __DIR__ and CWD are outside the Piwigo tree.
$resScriptFilenameRoot = $runGet([
    'REQUEST_URI' => '/i.php?/upload/2026/11/sample-me.jpg&ajaxload=true',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'FORCE_SCRIPT_NAME' => '/plugins/piwigo_privacy_sym/get.php',
    'SCRIPT_FILENAME' => $symScript,
    'HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:validsecret',
], sys_get_temp_dir(), $symScript);
Assert::same(0, $resScriptFilenameRoot['code'], $resScriptFilenameRoot['stderr']);
Assert::same('', $resScriptFilenameRoot['stderr']);
Assert::same('{"url":"/_data/i/upload/2026/11/sample-me.jpg"}', $resScriptFilenameRoot['stdout']);

// 16. Shutdown guard handles non-removable output buffer cleanly (get.php L54 break) without infinite loop.
file_put_contents($tmpPiwigo . '/plugins/piwigo_privacy/nonremovable_ob_wrapper.php', <<<'PHP'
<?php
ob_start(static fn (string $b): string => $b, 0, 0);
require __DIR__ . '/get.php';
PHP);
$resNonRemovableOb = $runGet([
    'REQUEST_URI' => '/upload/2026/11/sample.jpg',
    'SCRIPT_NAME' => '/plugins/piwigo_privacy/get.php',
    'SCRIPT_FILENAME' => $scriptFilename,
    'MOCK_COMMON_EARLY_EXIT' => '1',
], $tmpPiwigo . '/plugins/piwigo_privacy', 'nonremovable_ob_wrapper.php');
Assert::same(0, $resNonRemovableOb['code'], $resNonRemovableOb['stderr']);
Assert::same('Internal Server Error', $resNonRemovableOb['stdout']);

