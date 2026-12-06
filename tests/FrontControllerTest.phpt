<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/helpers/SqlitePiwigoDb.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\Config;
use PiwigoPrivacy\FrontController;
use Tester\Assert;

if (!extension_loaded('gd')) {
    Tester\Environment::skip('GD extension is required');
}

define('ACCESS_GUEST', 1);

$db = new SqlitePiwigoDb();
$db->setNow('2026-12-06 12:00:00');
$db->installGlobalFunctions();

$GLOBALS['fc_state'] = [
    'user' => [
        'id' => 5,
        'level' => 4,
        'enabled_high' => 'false',
        'forbidden_categories' => '20',
        'image_access_type' => 'NOT IN',
        'image_access_list' => '104',
    ],
    'pshare_key' => str_repeat('ShareKey12', 3),
    'expired_pshare_key' => str_repeat('ExpiredKey', 3),
    'auth_key' => str_repeat('NotifAuth1', 3),
    'logs' => [],
];

$GLOBALS['logger'] = new class {
    public function debug(string $msg, string $cat = '', array $ctx = []): void
    {
        $GLOBALS['fc_state']['logs'][] = ['msg' => $msg, 'cat' => $cat, 'ctx' => $ctx];
    }
};

function is_admin(): bool { return (int) ($GLOBALS['user']['id'] ?? 2) === 1; }
function is_a_guest(): bool { return (int) ($GLOBALS['user']['id'] ?? 2) === 2; }
function is_autorize_status(int $lvl): bool { return true; }
function auth_key_login(string $key, bool $byHeader = false): bool
{
    if ($key === $GLOBALS['fc_state']['auth_key']) {
        $GLOBALS['user'] = $GLOBALS['fc_state']['user'];
        return true;
    }
    return false;
}
function build_user(int $uid, bool $c = true): array
{
    if ($uid === 5) {
        return $GLOBALS['fc_state']['user'];
    }
    return [
        'id' => $uid,
        'level' => 0,
        'enabled_high' => 'false',
        'forbidden_categories' => '',
        'image_access_type' => 'NOT IN',
        'image_access_list' => '',
    ];
}

// Helper to create a real GD JPEG with an embedded TIFF/EXIF APP1 segment (Make="SecretCam")
$createExifJpeg = static function (string $destPath, int $w = 400, int $h = 300): void {
    $im = imagecreatetruecolor($w, $h);
    $c = imagecolorallocate($im, 40, 120, 200);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $c);
    ob_start();
    imagejpeg($im, null, 85);
    $raw = (string) ob_get_clean();

    $tiff = "II\x2a\x00\x08\x00\x00\x00"
        . "\x02\x00"
        . "\x0f\x01\x02\x00\x0a\x00\x00\x00\x26\x00\x00\x00" // Tag 0x010F Make (ASCII, len 10, offset 38)
        . "\x12\x01\x03\x00\x01\x00\x00\x00\x01\x00\x00\x00" // Tag 0x0112 Orientation = 1
        . "\x00\x00\x00\x00"
        . "SecretCam\x00";
    $exifPayload = "Exif\x00\x00" . $tiff;
    $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
    file_put_contents($destPath, substr($raw, 0, 2) . $app1 . substr($raw, 2));
};

$createPng = static function (string $destPath, int $w = 240, int $h = 180): void {
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $col = imagecolorallocatealpha($im, 10, 180, 90, 30);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $col);
    imagepng($im, $destPath);
};

$root = create_test_temp_dir('pwg_priv_fc_');
mkdir($root . '/upload/2026/a b', 0755, true);
mkdir($root . '/themes/default', 0755, true);
mkdir($root . '/_data/i/upload/2026/a b', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);

$smallExifPath = $root . '/upload/2026/a b/small #1.jpg';
$createExifJpeg($smallExifPath, 400, 300);
$createExifJpeg($root . '/upload/2026/level4.jpg', 400, 300);
$createExifJpeg($root . '/upload/2026/level8.jpg', 400, 300);
$createExifJpeg($root . '/upload/2026/forbidden_cat.jpg', 400, 300);
$createExifJpeg($root . '/upload/2026/multi_cat.jpg', 400, 300);
$createExifJpeg($root . '/upload/2026/denied_list.jpg', 400, 300);
$createPng($root . '/themes/default/icon.png', 240, 180);

// Seed real SQLite schema with categories, images, ACL links, and pshare keys
$db->seedCategory(10, 'Public Album');
$db->seedCategory(20, 'Private Album');

$db->seedImage(99, './upload/2026/a b/small #1.jpg', 0, 400, 300);
$db->linkImageCategory(99, 10);

$db->seedImage(100, './upload/2026/level4.jpg', 4, 400, 300);
$db->linkImageCategory(100, 10);

$db->seedImage(101, './upload/2026/level8.jpg', 8, 400, 300);
$db->linkImageCategory(101, 10);

$db->seedImage(102, './upload/2026/forbidden_cat.jpg', 0, 400, 300);
$db->linkImageCategory(102, 20);

$db->seedImage(103, './upload/2026/multi_cat.jpg', 0, 400, 300);
$db->linkImageCategories(103, [20, 10]);

$db->seedImage(104, './upload/2026/denied_list.jpg', 0, 400, 300);
$db->linkImageCategory(104, 10);

$db->seedPshareKey($GLOBALS['fc_state']['pshare_key'], 99, '2026-12-31 23:59:59');
$db->seedPshareKey(str_repeat('ValidLvl4K', 3), 100, '2026-12-31 23:59:59');
$db->seedPshareKey($GLOBALS['fc_state']['expired_pshare_key'], 100, '2026-12-06 12:00:00'); // <= NOW()

$nginxCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_strip_metadata' => true,
    'piwigo_privacy_allow_special_chars' => true,
    'piwigo_privacy_debug' => true,
    'piwigo_privacy_log_denials' => true,
]);

// 1. Small original accessed by non-HD user with strip_metadata=true triggers KIND_STRIPPED_ORIGINAL -> real GdImageAdapter strips EXIF!
$user = $GLOBALS['fc_state']['user'];
$GLOBALS['user'] = $user;
$rStrip = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/a%20b/small%20%231.jpg'],
    $nginxCfg,
    $user,
    $root . '/',
    $rStrip->createResponder(),
    '/'
);
Assert::same('/_pwg_priv/_data/i/upload/2026/a%20b/small%20%231-stripped.jpg', $rStrip->getHeader('X-Accel-Redirect'));
$strippedFile = $root . '/_data/i/upload/2026/a b/small #1-stripped.jpg';
Assert::true(is_file($strippedFile));
$strippedBytes = (string) file_get_contents($strippedFile);
Assert::notContains('SecretCam', $strippedBytes);
$strippedInfo = getimagesize($strippedFile);
Assert::same(400, $strippedInfo[0]);
Assert::same(300, $strippedInfo[1]);
if (function_exists('exif_read_data')) {
    $srcExif = @exif_read_data($smallExifPath, 'IFD0', true);
    Assert::same('SecretCam', $srcExif['IFD0']['Make'] ?? null);
    $outExif = @exif_read_data($strippedFile, 'IFD0', true);
    Assert::false(isset($outExif['IFD0']['Make']));
}

// 2. ajaxload=true preserves ?b=, ?pshare=, ?auth=, generates real GD medium derivative, and percent-encodes segments cleanly!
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
    null,
    $GLOBALS['fc_state']['auth_key'],
    false
);
Assert::same(200, $rAjax->status);
$decoded = json_decode($rAjax->body, true);
Assert::same(
    'https://gallery.example.com/_data/i/upload/2026/a%20b/small%20%231-me.jpg?b=42&pshare=' . $GLOBALS['fc_state']['pshare_key'] . '&auth=' . $GLOBALS['fc_state']['auth_key'],
    $decoded['url']
);
$meDerivFile = $root . '/_data/i/upload/2026/a b/small #1-me.jpg';
Assert::true(is_file($meDerivFile));
Assert::notContains('SecretCam', (string) file_get_contents($meDerivFile));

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
    '/'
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
    'https://gallery.example.com/'
);
Assert::same(200, $rAjaxNoApiLeak->status);
Assert::notContains('pkid-', $rAjaxNoApiLeak->body);
Assert::notContains('auth=', $rAjaxNoApiLeak->body);

// 4. KIND_DERIVATIVE_THEME materializes real resized PNG via GdImageAdapter into _data/i/themes/... and serves via X-Accel-Redirect
$rTheme = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/i.php?/themes/default/icon-th.png'],
    $nginxCfg,
    $user,
    $root . '/',
    $rTheme->createResponder(),
    '/'
);
Assert::same('/_pwg_priv/_data/i/themes/default/icon-th.png', $rTheme->getHeader('X-Accel-Redirect'));
$themeThumb = $root . '/_data/i/themes/default/icon-th.png';
Assert::true(is_file($themeThumb));
$thumbSize = getimagesize($themeThumb);
Assert::same(144, $thumbSize[0]);
Assert::same(108, $thumbSize[1]);

// 5. Unexpected Throwable inside image factory returns safe 500 without leaking exception detail & logs sanitized denial
unlink($strippedFile);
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
    '/'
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
    '/gallery/'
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

// 9. ISM-004: Subprocess tests verifying FrontController's shutdown guard catches uncatchable die()/exit()
//    and handles non-removable output buffers (FrontController.php L56 break) cleanly!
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
    public function compute_final_size(array \$in): array { return \$in; }
}
final class ImageStdParams {
    public static array \$custom = [];
    public static int \$quality = 95;
    public static function get_defined_type_map(): array { return [IMG_MEDIUM => new DerivativeParams(SizingParams::classic(792, 594))]; }
}
\$r = {$rootExport};
\$cfg = PiwigoPrivacy\Config::fromPiwigoConf(['piwigo_privacy_redirect_header' => 'X-Accel-Redirect']);
\$u = ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
if (!empty(\$_ENV['NON_REMOVABLE_OB'])) {
    ob_start(static fn (string \$b): string => \$b, 0, 0);
} else {
    ob_start();
    echo 'STRAY_DIE_TEXT';
}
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

$runDieGuard = static function (array $envExtra = []) use ($dieScript): array {
    $dieCmd = [PHP_BINARY, '-d', 'variables_order=EGPCS'];
    $covOut = getenv('PWG_COV_OUT_DIR');
    $covPrepend = getenv('PWG_COV_PREPEND');
    $childEnv = array_merge($_ENV, $envExtra);
    if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
        $dieCmd[] = '-d';
        $dieCmd[] = 'pcov.enabled=1';
        $dieCmd[] = '-d';
        $dieCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
        $dieCmd[] = '-d';
        $dieCmd[] = 'auto_prepend_file=' . $covPrepend;
        $childEnv['PWG_COV_OUT_DIR'] = $covOut;
        $childEnv['PWG_COV_PREPEND'] = $covPrepend;
    }
    $dieCmd[] = $dieScript;
    $proc = proc_open($dieCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $childEnv);
    Assert::type('resource', $proc);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    return ['code' => $rc, 'stdout' => $stdout, 'stderr' => $stderr];
};

$dieRes = $runDieGuard();
Assert::same(0, $dieRes['code'], (string) $dieRes['stderr']);
Assert::same('', $dieRes['stderr']);
Assert::same('Internal Server Error', $dieRes['stdout']);

$nonRemovableRes = $runDieGuard(['NON_REMOVABLE_OB' => '1']);
Assert::same(0, $nonRemovableRes['code'], (string) $nonRemovableRes['stderr']);
Assert::same('', $nonRemovableRes['stderr']);
Assert::same('Internal Server Error', $nonRemovableRes['stdout']);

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

// 11. Real SQLite ACL/category/level/pshare denials & allowances flowing end-to-end through FrontController::handle()
$streamCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_strip_metadata' => true,
    'piwigo_privacy_allow_special_chars' => true,
]);

// 11a. User 5 (level=4, forbidden_categories='20', image_access_list='104') -> level4.jpg allowed (200, stripped JPEG)
$GLOBALS['user'] = $GLOBALS['fc_state']['user'];
$rLvl4Ok = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/level4.jpg'],
    $streamCfg,
    $GLOBALS['user'],
    $root . '/',
    $rLvl4Ok->createResponder(),
    '/'
);
Assert::same(200, $rLvl4Ok->status);
Assert::same('image/jpeg', $rLvl4Ok->getHeader('Content-Type'));
Assert::notContains('SecretCam', $rLvl4Ok->body);
$lvl4ImgInfo = getimagesizefromstring($rLvl4Ok->body);
Assert::same(400, $lvl4ImgInfo[0]);
Assert::same(300, $lvl4ImgInfo[1]);

// 11b. User 5 (level=4) -> level8.jpg denied 403
$rLvl8Deny = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/level8.jpg'],
    $streamCfg,
    $GLOBALS['user'],
    $root . '/',
    $rLvl8Deny->createResponder(),
    '/'
);
Assert::same(403, $rLvl8Deny->status);
Assert::same('Forbidden', $rLvl8Deny->body);

// 11c. User 5 -> forbidden_cat.jpg (only in category 20) denied 403
$rCatDeny = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/forbidden_cat.jpg'],
    $streamCfg,
    $GLOBALS['user'],
    $root . '/',
    $rCatDeny->createResponder(),
    '/'
);
Assert::same(403, $rCatDeny->status);

// 11d. User 5 -> multi_cat.jpg (in both forbidden cat 20 and allowed cat 10) ALLOWED 200
$rMultiCatOk = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/multi_cat.jpg'],
    $streamCfg,
    $GLOBALS['user'],
    $root . '/',
    $rMultiCatOk->createResponder(),
    '/'
);
Assert::same(200, $rMultiCatOk->status);
Assert::notContains('SecretCam', $rMultiCatOk->body);

// 11e. User 5 -> denied_list.jpg (excluded by image_access_list='104') denied 403
$rListDeny = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/denied_list.jpg'],
    $streamCfg,
    $GLOBALS['user'],
    $root . '/',
    $rListDeny->createResponder(),
    '/'
);
Assert::same(403, $rListDeny->status);

// 11f. Guest (id=2, level=0) -> level4.jpg denied 401; valid pshare allows small #1.jpg; expired pshare (<= NOW()) denied 401
$freshGuest = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
$GLOBALS['user'] = $freshGuest;
$rGuestDeny = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/level4.jpg'],
    $streamCfg,
    $freshGuest,
    $root . '/',
    $rGuestDeny->createResponder(),
    '/'
);
Assert::same(401, $rGuestDeny->status);
Assert::true($rGuestDeny->hasHeaderPrefix('WWW-Authenticate:'));

$freshGuestPshare = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
$GLOBALS['user'] = $freshGuestPshare;
$rGuestPshareOk = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/level4.jpg?pshare=' . str_repeat('ValidLvl4K', 3)],
    $streamCfg,
    $freshGuestPshare,
    $root . '/',
    $rGuestPshareOk->createResponder(),
    '/'
);
Assert::same(200, $rGuestPshareOk->status);
Assert::notContains('SecretCam', $rGuestPshareOk->body);

$freshGuestExpired = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
$GLOBALS['user'] = $freshGuestExpired;
$rGuestPshareExpired = new FakeResponse();
FrontController::handle(
    ['REQUEST_URI' => '/upload/2026/level4.jpg?pshare=' . $GLOBALS['fc_state']['expired_pshare_key']],
    $streamCfg,
    $freshGuestExpired,
    $root . '/',
    $rGuestPshareExpired->createResponder(),
    '/'
);
Assert::same(401, $rGuestPshareExpired->status);
