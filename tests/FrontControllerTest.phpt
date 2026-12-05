<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\Config;
use PiwigoPrivacy\FrontController;
use Tester\Assert;

define('IMAGES_TABLE', 'piwigo_images');
define('CATEGORIES_TABLE', 'piwigo_categories');
define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
define('IMAGE_FORMAT_TABLE', 'piwigo_image_format');
define('PSHARE_KEYS_TABLE', 'piwigo_pshare_keys');
define('ACCESS_GUEST', 1);

$GLOBALS['fc_state'] = [
    'user' => ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''],
    'pshare_key' => str_repeat('ShareKey12', 3),
    'auth_key' => str_repeat('NotifAuth1', 3),
    'logs' => [],
];

$GLOBALS['logger'] = new class {
    public function debug(string $msg, string $cat = '', array $ctx = []): void
    {
        $GLOBALS['fc_state']['logs'][] = ['msg' => $msg, 'cat' => $cat, 'ctx' => $ctx];
    }
};

function is_admin(): bool { return false; }
function is_a_guest(): bool { return ($GLOBALS['fc_state']['user']['id'] ?? 2) === 2; }
function is_autorize_status(int $lvl): bool { return true; }
function pwg_db_real_escape_string(string $s): string { return addslashes($s); }
function auth_key_login(string $key, bool $byHeader = false): bool
{
    if ($key === $GLOBALS['fc_state']['auth_key']) {
        $GLOBALS['user'] = $GLOBALS['fc_state']['user'];
        return true;
    }
    return false;
}
function build_user(int $uid, bool $c = true): array { return $GLOBALS['fc_state']['user']; }
function get_sql_condition_FandF(array $f, ?string $p = null): string { return ''; }
function pwg_query(string $sql): array
{
    if (str_contains($sql, 'FROM `' . PSHARE_KEYS_TABLE . '`')) {
        return [['uuid' => $GLOBALS['fc_state']['pshare_key']]];
    }
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`')) {
        return [[
            'id' => 99,
            'path' => './upload/2026/a b/small #1.jpg',
            'width' => 400,
            'height' => 300,
            'rotation' => 0,
            'coi' => null,
            'level' => 0,
        ]];
    }
    return [['1' => 1]];
}
function pwg_db_fetch_assoc(array &$rows): array|false
{
    $r = array_shift($rows);
    return $r ?? false;
}

class FcImageDouble
{
    public string $library = 'gd';
    public int $w = 400;
    public int $h = 300;
    public function get_width(): int { return $this->w; }
    public function get_height(): int { return $this->h; }
    public function rotate(int $r): bool { return true; }
    public function crop(int $w, int $h, int $l, int $t): bool { $this->w = $w; $this->h = $h; return true; }
    public function resize(int $w, int $h): bool { $this->w = $w; $this->h = $h; return true; }
    public function sharpen(float|int $s): int { return 0; }
    public function compose(object $o, int $x, int $y, int $op): bool { return true; }
    public function strip(): bool { return true; }
    public function set_compression_quality(int $q): bool { return true; }
    public function write(string $p): void { file_put_contents($p, 'STRIPPED_OR_DERIV'); }
    public function destroy(): void {}
}

$root = create_test_temp_dir('pwg_priv_fc_');
mkdir($root . '/upload/2026/a b', 0755, true);
mkdir($root . '/themes/default', 0755, true);
mkdir($root . '/_data/i/upload/2026/a b', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);
file_put_contents($root . '/upload/2026/a b/small #1.jpg', 'RAW_SMALL_EXIF');
file_put_contents($root . '/themes/default/icon.png', 'ICON_BYTES');

$nginxCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_strip_metadata' => true,
    'piwigo_privacy_allow_special_chars' => true,
    'piwigo_privacy_debug' => true,
    'piwigo_privacy_log_denials' => true,
]);

// 1. Small original accessed by non-HD user with strip_metadata=true triggers KIND_STRIPPED_ORIGINAL -> serves from _data/i/!
$user = $GLOBALS['fc_state']['user'];
$GLOBALS['user'] = $user;
$rStrip = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg'],
    $nginxCfg,
    $user,
    $root . '/',
    $rStrip->createResponder(),
    '/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::same('/_pwg_priv/_data/i/upload/2026/a%20b/small%20%231-stripped.jpg', $rStrip->getHeader('X-Accel-Redirect'));
Assert::true(is_file($root . '/_data/i/upload/2026/a b/small #1-stripped.jpg'));

// 2. ajaxload=true preserves ?b=, ?pshare=, ?auth= and percent-encodes segments cleanly!
$userGuest = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
$GLOBALS['user'] = $userGuest;
$rAjax = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/upload/2026/a%20b/small%20%231-me.jpg&ajaxload=true&b=42&pshare=' . $GLOBALS['fc_state']['pshare_key'] . '&auth=' . $GLOBALS['fc_state']['auth_key']],
    $nginxCfg,
    $userGuest,
    $root . '/',
    $rAjax->createResponder(),
    'https://gallery.example.com/',
    static fn (string $p): object => new FcImageDouble(),
    $GLOBALS['fc_state']['auth_key'],
    false
);
Assert::same(200, $rAjax->status);
$decoded = json_decode($rAjax->body, true);
Assert::same(
    'https://gallery.example.com/_data/i/upload/2026/a%20b/small%20%231-me.jpg?b=42&pshare=' . $GLOBALS['fc_state']['pshare_key'] . '&auth=' . $GLOBALS['fc_state']['auth_key'],
    $decoded['url']
);

// 3. SEC-036: ajaxload=true under MODE_PHP (rewriteUrls=true) encodes '#' filename cleanly without fragment corruption & round-trips!
$phpCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_allow_special_chars' => true,
]);
$user = $GLOBALS['fc_state']['user'];
$GLOBALS['user'] = $user;
$rAjaxPhp = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/upload/2026/a%20b/small%20%231-me.jpg&ajaxload=true&b=99'],
    $phpCfg,
    $user,
    $root . '/',
    $rAjaxPhp->createResponder(),
    '/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::same(200, $rAjaxPhp->status);
$decodedPhp = json_decode($rAjaxPhp->body, true);
Assert::same(
    '/plugins/piwigo_privacy/get.php?img_id=99&file=_data%2Fi%2Fupload%2F2026%2Fa%20b%2Fsmall%20%231-me.jpg&b=99',
    $decodedPhp['url']
);
Assert::notContains('#', $decodedPhp['url']);
$roundtripPhp = \PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $decodedPhp['url']], $phpCfg);
Assert::same('./_data/i/upload/2026/a b/small #1-me.jpg', $roundtripPhp->normalizedPath);
Assert::same('99', $roundtripPhp->cacheBusterValue);

// 3b. SEC-012: API key header never leaks into ajaxload=true JSON even if a non-30-char ?auth= value is in REQUEST_URI
$rAjaxNoApiLeak = new FakeResponse();
$apiKeyLike = 'pkid-20261116-abcdef12345678901234:secretsecretsecretsecretsecretsecret1234';
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/upload/2026/a%20b/small%20%231-me.jpg&ajaxload=true&auth=' . rawurlencode($apiKeyLike)],
    $nginxCfg,
    $user,
    $root . '/',
    $rAjaxNoApiLeak->createResponder(),
    'https://gallery.example.com/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::same(200, $rAjaxNoApiLeak->status);
Assert::notContains('pkid-', $rAjaxNoApiLeak->body);
Assert::notContains('auth=', $rAjaxNoApiLeak->body);

// 4. KIND_DERIVATIVE_THEME materializes into _data/i/themes/... and serves via X-Accel-Redirect
$rTheme = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/themes/default/icon-th.png'],
    $nginxCfg,
    $user,
    $root . '/',
    $rTheme->createResponder(),
    '/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::same('/_pwg_priv/_data/i/themes/default/icon-th.png', $rTheme->getHeader('X-Accel-Redirect'));

// 5. Unexpected Throwable inside image factory returns safe 500 without leaking exception detail & logs sanitized denial
unlink($root . '/_data/i/upload/2026/a b/small #1-stripped.jpg');
$rErr = new FakeResponse();
$GLOBALS['fc_state']['logs'] = [];
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg', 'REMOTE_ADDR' => "192.0.2.10\r\nEvil: 1"],
    $nginxCfg,
    $user,
    $root . '/',
    $rErr->createResponder(),
    '/',
    static function (string $p): object { throw new \RuntimeException('db password secret'); }
);
Assert::same(500, $rErr->status);
Assert::same('Internal Server Error', $rErr->body);
Assert::notContains("\r", $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('uri=', $GLOBALS['fc_state']['logs'][0]['msg']);

// 5b. SEC-024: logDenial redacts auth= and pshare= query tokens (raw, &amp;, and percent-encoded inner query)
$GLOBALS['fc_state']['logs'] = [];
$secretAuth = 'SecretNotifToken1234567890ABCD';
$secretPshare = 'SecretPshareKey1234567890ABCDE';
$rRedact1 = new FakeResponse();
FrontController::handle(
    [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/upload/2026/a.jpg?auth=' . $secretAuth . '&pshare=' . $secretPshare . '&b=77',
        'REMOTE_ADDR' => '192.0.2.12',
    ],
    $nginxCfg,
    $user,
    $root . '/',
    $rRedact1->createResponder(),
    '/'
);
Assert::same(405, $rRedact1->status);
Assert::notContains($secretAuth, $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::notContains($secretPshare, $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('auth=[REDACTED]', $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('pshare=[REDACTED]', $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('&b=77', $GLOBALS['fc_state']['logs'][0]['msg']);

$GLOBALS['fc_state']['logs'] = [];
$rRedact2 = new FakeResponse();
FrontController::handle(
    [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=99&file=upload%2Fa.jpg%3Fpshare%3D' . $secretPshare . '%26auth%3D' . $secretAuth . '&amp;auth=' . $secretAuth,
    ],
    $nginxCfg,
    $user,
    $root . '/',
    $rRedact2->createResponder(),
    '/'
);
Assert::same(405, $rRedact2->status);
Assert::notContains($secretAuth, $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::notContains($secretPshare, $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('%3Fpshare%3D[REDACTED]', $GLOBALS['fc_state']['logs'][0]['msg']);
Assert::contains('%26auth%3D[REDACTED]', $GLOBALS['fc_state']['logs'][0]['msg']);

// 5c. SEC-033: During gallery_locked=true, invalid API keys and valid non-admin users BOTH receive uniform 503!
$lockedCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'gallery_locked' => true,
]);
$rLockedInvalidKey = new FakeResponse();
$uGuest = $userGuest;
$GLOBALS['user'] = $uGuest;
FrontController::handle(
    [
        'REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg',
        'HTTP_X_PIWIGO_API' => 'pkid-invalid:wrongsecret',
    ],
    $lockedCfg,
    $uGuest,
    $root . '/',
    $rLockedInvalidKey->createResponder(),
    '/'
);
Assert::same(503, $rLockedInvalidKey->status);
Assert::same('Service Unavailable', $rLockedInvalidKey->body);

$rLockedNonAdmin = new FakeResponse();
$uNonAdmin = $GLOBALS['fc_state']['user'];
$GLOBALS['user'] = $uNonAdmin;
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg'],
    $lockedCfg,
    $uNonAdmin,
    $root . '/',
    $rLockedNonAdmin->createResponder(),
    '/',
    null,
    $GLOBALS['fc_state']['auth_key'],
    false
);
Assert::same(503, $rLockedNonAdmin->status);
Assert::same('Service Unavailable', $rLockedNonAdmin->body);

// 6. Disallowed HTTP method POST -> 405 Method Not Allowed with Allow: GET, HEAD + debug logger
$r405 = new FakeResponse();
FrontController::handle(
    ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg', 'REMOTE_ADDR' => '192.0.2.11'],
    $nginxCfg,
    $user,
    $root . '/',
    $r405->createResponder(),
    '/'
);
Assert::same(405, $r405->status);
Assert::same('GET, HEAD', $r405->getHeader('Allow'));

// 7. ajaxload=true on theme derivative (no img_id) and MODE_NGINX rewriteUrls=true with custom basePath
$rAjaxThemePhp = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/themes/default/icon-th.png&ajaxload=true'],
    $phpCfg,
    $user,
    $root . '/',
    $rAjaxThemePhp->createResponder(),
    '/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::same('{"url":"/_data/i/themes/default/icon-th.png"}', $rAjaxThemePhp->body);

$basePathCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_rewrite_urls' => true,
    'piwigo_privacy_allow_special_chars' => true,
    'piwigo_privacy_base_path' => '/gallery/',
]);
$rAjaxBase = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/gallery/i.php?/upload/2026/a%20b/small%20%231-me.jpg&ajaxload=true'],
    $basePathCfg,
    $user,
    $root . '/',
    $rAjaxBase->createResponder(),
    '/gallery/',
    static fn (string $p): object => new FcImageDouble()
);
Assert::contains('"/gallery/99/_data/i/upload/2026/a%20b/small%20%231-me.jpg"', $rAjaxBase->body);

// 8. logDenials fallback when $logger is absent
$savedLogger = $GLOBALS['logger'];
unset($GLOBALS['logger']);
$prevErrLog = ini_set('error_log', $root . '/_data/tmp/err.log');
$rNoLogger = new FakeResponse();
FrontController::handle(
    ['REQUEST_METHOD' => 'DELETE', 'REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg'],
    $nginxCfg,
    $user,
    $root . '/',
    $rNoLogger->createResponder(),
    '/'
);
if (is_string($prevErrLog)) {
    ini_set('error_log', $prevErrLog);
}
$GLOBALS['logger'] = $savedLogger;
Assert::same(405, $rNoLogger->status);

// 9. ISM-004: Subprocess test verifying FrontController's shutdown guard catches uncatchable die()/exit() inside legacy image factories!
$dieScript = $root . '/_data/tmp/die_guard.php';
$autoloadPath = var_export(realpath(__DIR__ . '/../include/autoload.php'), true);
$rootExport = var_export($root . '/', true);
file_put_contents($dieScript, <<<PHP
<?php
require_once {$autoloadPath};
define('IMAGES_TABLE', 'piwigo_images');
define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
define('ACCESS_GUEST', 1);
define('IMG_MEDIUM', 'medium');
define('IMG_CUSTOM', 'custom');
function is_admin(): bool { return true; }
function is_a_guest(): bool { return false; }
function is_autorize_status(int \$l): bool { return true; }
function derivative_to_url(string \$t): string { return substr(\$t, 0, 2); }
final class SizingParams {
    public function __construct(public array \$ideal_size, public float \$max_crop = 0.0, public ?array \$min_size = null) {}
    public static function classic(int \$w, int \$h): self { return new self([\$w, \$h]); }
}
final class DerivativeParams {
    public string \$type = IMG_MEDIUM;
    public int \$last_mod_time = 0;
    public bool \$use_watermark = false;
    public float \$sharpen = 0.0;
    public function __construct(public SizingParams \$sizing) {}
}
final class ImageStdParams {
    public static array \$custom = [];
    public static int \$quality = 95;
    public static function get_defined_type_map(): array { return [IMG_MEDIUM => new DerivativeParams(SizingParams::classic(792, 594))]; }
}
\$r = {$rootExport};
\$cfg = PiwigoPrivacy\Config::fromPiwigoConf(['piwigo_privacy_redirect_header' => 'X-Accel-Redirect']);
\$u = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
ob_start();
echo 'STRAY_DIE_TEXT';
PiwigoPrivacy\FrontController::handle(
    ['REQUEST_URI' => '/i.php?/themes/default/icon-me.png'],
    \$cfg,
    \$u,
    \$r,
    new PiwigoPrivacy\MediaResponder(),
    '/',
    static function (string \$p): object { exit(0); }
);
PHP);

$dieCmd = [PHP_BINARY];
$covOut = getenv('PWG_COV_OUT_DIR');
$covPrepend = getenv('PWG_COV_PREPEND');
if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
    $dieCmd[] = '-d';
    $dieCmd[] = 'pcov.enabled=1';
    $dieCmd[] = '-d';
    $dieCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
    $dieCmd[] = '-d';
    $dieCmd[] = 'auto_prepend_file=' . $covPrepend;
}
$dieCmd[] = $dieScript;
$proc = proc_open($dieCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $_ENV);
Assert::type('resource', $proc);
$dieStdout = stream_get_contents($pipes[1]);
$dieStderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$dieRc = proc_close($proc);
Assert::same(0, $dieRc, (string) $dieStderr);
Assert::same('', $dieStderr);
Assert::same('Internal Server Error', $dieStdout);

// 10. Debug denial logging with missing REQUEST_URI logs uri=-
$GLOBALS['fc_state']['logs'] = [];
$rNoUri = new FakeResponse();
FrontController::handle(
    ['REQUEST_METHOD' => 'POST'],
    $nginxCfg,
    $user,
    $root . '/',
    $rNoUri->createResponder(),
    '/'
);
Assert::same(405, $rNoUri->status);
Assert::contains('uri=-', $GLOBALS['fc_state']['logs'][0]['msg']);
