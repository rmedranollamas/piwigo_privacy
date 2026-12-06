<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/helpers/SqlitePiwigoDb.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\AccessVerifier;
use PiwigoPrivacy\Authenticator;
use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\FrontController;
use PiwigoPrivacy\MediaResponder;
use PiwigoPrivacy\RequestParser;
use PiwigoPrivacy\UrlRewriter;
use Tester\Assert;

define('ACCESS_GUEST', 1);
define('ACCESS_ADMINISTRATOR', 3);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
define('PHPWG_ROOT_PATH', './');

$db = new SqlitePiwigoDb('piwigo_', '2026-12-06 12:00:00');
$db->installGlobalFunctions();

$conf = [
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'derivative_url_style' => 2,
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp', 'mp4'],
    'data_location' => '_data/',
];

$user = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => ''];
$page = ['errors' => [], 'infos' => [], 'warnings' => [], 'messages' => [], 'section' => 'categories'];
$pwg_event_handlers = [];
$logger = new class {
    public array $logs = [];
    public function debug(string $msg, string $cat = '', array $ctx = []): void { $this->logs[] = [$msg, $cat, $ctx]; }
};

class PluginMaintain
{
    public function __construct(public string $id = 'piwigo_privacy') {}
    public function install($v, &$e = []) {}
    public function activate($v, &$e = []) {}
    public function deactivate() {}
    public function uninstall() {}
    public function update($o, $n, &$e = []) {}
}

function check_status(int $lvl): void {}
function is_admin(): bool { return ($GLOBALS['user']['id'] ?? 2) === 1; }
function is_a_guest(): bool { return ($GLOBALS['user']['id'] ?? 2) === 2; }
function get_root_url(): string { return 'https://gallery.example.com/piwigo/'; }
function get_absolute_root_url(bool $s = true): string { return 'https://gallery.example.com/piwigo/'; }
function add_event_handler(string $e, callable|string $f, int $p = 50): bool
{
    $GLOBALS['pwg_event_handlers'][$e][$p][] = $f;
    return true;
}
function trigger_notify(string $e, mixed ...$args): void {}

$adminApiKey = 'pkid-20261116-abcdef12345678901234:secretsecretsecretsecretsecretsecret1234';
$userAuth30 = str_repeat('AuthUser99', 3);

function auth_key_login(string $key, bool $byHeader = false): bool
{
    global $adminApiKey, $userAuth30;
    if ($key === $adminApiKey) {
        $GLOBALS['user'] = [
            'id' => 1,
            'level' => 8,
            'enabled_high' => 'true',
            'forbidden_categories' => '',
            'need_update' => 'false',
        ];
        return true;
    }
    if ($key === $userAuth30) {
        $GLOBALS['user'] = [
            'id' => 5,
            'level' => 4,
            'enabled_high' => 'false',
            'forbidden_categories' => '20',
            'need_update' => 'false',
        ];
        return true;
    }
    return false;
}

function build_user(int $uid, bool $cache = true): array
{
    if ($uid === 1) {
        return ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => '', 'need_update' => 'false'];
    }
    if ($uid === 5) {
        return ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '20', 'need_update' => 'false'];
    }
    return ['id' => $uid, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '20', 'need_update' => 'false'];
}

class pwg_image
{
    public string $library = 'gd';
    public static function get_library(?string $library = null, ?string $ext = null): string|false { return 'gd'; }
    public static function get_rotation_angle(string $p): int { return 0; }
    public static function get_rotation_code_from_angle(int $a): int { return 0; }
    public static function get_rotation_angle_from_code(int|string $c): int { return 0; }
}

// Create temp root and real GD/EXIF JPEG fixtures.
$root = create_test_temp_dir('pwg_priv_e2e_');
mkdir($root . '/upload/2026/11/16/pwg_format', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);

$createExifJpeg = static function (string $destPath, int $w, int $h, string $markerTag): void {
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, 32, 110, 190);
    $fg = imagecolorallocate($im, 240, 210, 70);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
    imagefilledrectangle($im, (int) ($w / 4), (int) ($h / 4), (int) ($w * 3 / 4), (int) ($h * 3 / 4), $fg);
    ob_start();
    imagejpeg($im, null, 85);
    $raw = (string) ob_get_clean();
    $exifPayload = "Exif\x00\x00" . $markerTag;
    $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
    file_put_contents($destPath, substr($raw, 0, 2) . $app1 . substr($raw, 2));
};

$createExifJpeg($root . '/upload/2026/11/16/secret.jpg', 1200, 900, 'SecretE2EGPS_40.4168N');
$createExifJpeg($root . '/upload/2026/11/16/small.jpg', 320, 240, 'SmallExifSecret_99');
$createExifJpeg($root . '/upload/2026/11/16/multi.jpg', 400, 300, 'MultiCatSecret_77');
file_put_contents($root . '/upload/2026/11/16/pwg_format/secret.dng', 'DNGDATA');

// Seed real SQLite tables.
$db->seedCategory(10, 'Allowed Album');
$db->seedCategory(20, 'Forbidden Album');
$db->seedCategory(30, 'Public Secondary Album');

$db->seedImage(42, './upload/2026/11/16/secret.jpg', 4, 1200, 900, null, 0, null, 'secret.jpg');
$db->linkImageCategory(42, 10);
$db->seedFormat(42, 'dng');

$db->seedImage(43, './upload/2026/11/16/small.jpg', 0, 320, 240, null, 0, null, 'small.jpg');
$db->linkImageCategory(43, 10);

$db->seedImage(44, './upload/2026/11/16/multi.jpg', 0, 400, 300, null, 0, null, 'multi.jpg');
$db->linkImageCategories(44, [20, 30]); // In BOTH forbidden cat 20 AND allowed cat 30

$pshareKey = str_repeat('KeyAlpha12', 3);
$db->seedPshareKey($pshareKey, 42, '2026-12-07 00:00:00');

// 1. main.inc.php & maintain.class.php load cleanly with derivative_url_style = 2 (NO error, NO SrcImageProxy!).
require_once __DIR__ . '/../main.inc.php';
require_once __DIR__ . '/../maintain.class.php';

Assert::count(0, $page['errors']);
Assert::false(class_exists('SrcImageProxy', false));
Assert::true(isset($pwg_event_handlers['user_init'][1]));
Assert::true(isset($pwg_event_handlers['loc_action_before_http_headers']));
Assert::true(isset($pwg_event_handlers['get_derivative_url'][30]));
Assert::true(isset($pwg_event_handlers['get_src_image_url'][30]));
Assert::true(isset($pwg_event_handlers['picture_pictures_data'][30]));

// 2. UrlRewriter idempotency and Private Share propagation.
$pluginFolder = basename(dirname(__DIR__));
$phpCfg = Config::fromPiwigoConf(['piwigo_privacy_mode' => 'php'], $pluginFolder);
$uOnce = UrlRewriter::modifyUrl('https://gallery.example.com/piwigo/upload/2026/11/16/a+b.jpg', 42, $phpCfg, 'https://gallery.example.com/piwigo/');
Assert::same('https://gallery.example.com/piwigo/plugins/' . $pluginFolder . '/get.php?img_id=42&file=upload%2F2026%2F11%2F16%2Fa%2Bb.jpg', $uOnce);
Assert::same($uOnce, UrlRewriter::modifyUrl($uOnce, 42, $phpCfg, 'https://gallery.example.com/piwigo/'));

$customNginxRewriteCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_rewrite_urls' => true,
    'upload_dir' => './photos',
], $pluginFolder);
$uPhotos1 = UrlRewriter::modifyUrl('https://gallery.example.com/piwigo/photos/2026/a.jpg', 42, $customNginxRewriteCfg, 'https://gallery.example.com/piwigo/');
Assert::same('https://gallery.example.com/piwigo/42/photos/2026/a.jpg', $uPhotos1);
Assert::same($uPhotos1, UrlRewriter::modifyUrl($uPhotos1, 42, $customNginxRewriteCfg, 'https://gallery.example.com/piwigo/'));

$uDotDeriv = UrlRewriter::modifyUrl('././_data/i/upload/2026/img-me.jpg', 42, $phpCfg, './');
Assert::same('./plugins/' . $pluginFolder . '/get.php?img_id=42&file=_data%2Fi%2Fupload%2F2026%2Fimg-me.jpg', $uDotDeriv);
$parsedDotRoundtrip = RequestParser::parse(['REQUEST_URI' => '/' . substr($uDotDeriv, 2)], $phpCfg);
Assert::true($parsedDotRoundtrip->isDerivativeRequest);
Assert::same('./_data/i/upload/2026/img-me.jpg', $parsedDotRoundtrip->normalizedPath);

$parentPhpCfg = Config::fromPiwigoConf(['piwigo_privacy_mode' => 'php', 'upload_dir' => '../upload'], $pluginFolder);
$uParentOrig = UrlRewriter::modifyUrl('../upload/2026/a.jpg', 42, $parentPhpCfg, './');
$parsedParentRoundtrip = RequestParser::parse(['REQUEST_URI' => '/' . substr($uParentOrig, 2)], $parentPhpCfg);
Assert::same('./upload/2026/a.jpg', $parsedParentRoundtrip->normalizedPath);

Assert::same('https://gallery.example.com/piwigo/themes/modus/icon.png', UrlRewriter::modifyUrl('https://gallery.example.com/piwigo/themes/modus/icon.png', null, $phpCfg, 'https://gallery.example.com/piwigo/'));

$srcObj = new SrcImage(['id' => 42, 'path' => './upload/2026/11/16/a.jpg']);
$conf['piwigo_privacy_mode'] = 'php';
unset($conf['piwigo_privacy_redirect_header']);
$picData = ['current' => ['id' => 42, 'element_url' => $uOnce, 'src_image' => $srcObj]];
$picOut = pwg_privacy_plugin_replace_picture($picData);
Assert::same($srcObj, $picOut['current']['src_image']);
Assert::same($uOnce, $picOut['current']['element_url']);

$page['section'] = 'pshare';
$page['pshare_key'] = $pshareKey;
$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';
unset($conf['piwigo_privacy_mode']);
$pshareUrl = pwg_privacy_plugin_replace_derivative_url('https://gallery.example.com/piwigo/i.php?/upload/a-me.jpg', null, $srcObj);
Assert::same('https://gallery.example.com/piwigo/i.php?/upload/a-me.jpg&pshare=' . $pshareKey, $pshareUrl);
Assert::same($pshareUrl, UrlRewriter::appendPshareToken($pshareUrl, $pshareKey));

$pshareSrcNginx = pwg_privacy_plugin_replace_url('https://gallery.example.com/piwigo/upload/2026/11/16/a.jpg', $srcObj);
Assert::same('https://gallery.example.com/piwigo/upload/2026/11/16/a.jpg?pshare=' . $pshareKey, $pshareSrcNginx);
Assert::same('https://cdn.other.example/a.jpg', pwg_privacy_plugin_replace_url('https://cdn.other.example/a.jpg', $srcObj));

$picOutPshare = pwg_privacy_plugin_replace_picture([
    'current' => ['id' => 42, 'element_url' => 'https://gallery.example.com/piwigo/upload/2026/11/16/a.jpg', 'src_image' => $srcObj],
    'action' => ['id' => 42, 'element_url' => 'https://gallery.example.com/piwigo/action.php?id=42&part=e', 'src_image' => $srcObj],
]);
Assert::same('https://gallery.example.com/piwigo/upload/2026/11/16/a.jpg?pshare=' . $pshareKey, $picOutPshare['current']['element_url']);
Assert::same('https://gallery.example.com/piwigo/action.php?id=42&part=e', $picOutPshare['action']['element_url']);

// 3. Real End-to-End FrontController + SqlitePiwigoDb + real GdImageAdapter (NO E2EImageDouble!).
$runFc = static function (array $server, Config $cfg, array $userArr, ?callable $imageFactory = null, ?string $statelessAuthKey = null): FakeResponse {
    $resp = new FakeResponse();
    $u = $userArr;
    $GLOBALS['user'] = $u;
    FrontController::handle(
        $server,
        $cfg,
        $u,
        $GLOBALS['root'] . '/',
        $resp->createResponder(),
        'https://gallery.example.com/piwigo/',
        $imageFactory,
        $statelessAuthKey
    );
    return $resp;
};

session_save_path(sys_get_temp_dir());
@session_start();
Assert::same(PHP_SESSION_ACTIVE, session_status());

// 3a. Authorized user (via ?auth=30-char token) generates real resized medium derivative (792x594) with EXIF stripped & closes session lock!
$cfgNginx = Config::fromPiwigoConf($conf);
$resAjax = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => '/piwigo/i.php?/upload/2026/11/16/secret-me.jpg&ajaxload=true&auth=' . $userAuth30,
    ],
    $cfgNginx,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '20'],
    null,
    $userAuth30
);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());
Assert::same(200, $resAjax->status);
Assert::same(
    '{"url":"https://gallery.example.com/piwigo/_data/i/upload/2026/11/16/secret-me.jpg?auth=' . $userAuth30 . '"}',
    $resAjax->body
);
$derivFile = $root . '/_data/i/upload/2026/11/16/secret-me.jpg';
Assert::true(is_file($derivFile));
$derivInfo = getimagesize($derivFile);
Assert::type('array', $derivInfo);
Assert::same(792, $derivInfo[0]);
Assert::same(594, $derivInfo[1]);
Assert::same(IMAGETYPE_JPEG, $derivInfo[2]);
Assert::notContains('SecretE2EGPS_40.4168N', (string) file_get_contents($derivFile));

// 3b. Authorized user fetches cached derivative via Nginx X-Accel-Redirect
$resCachedNginx = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => '/piwigo/_data/i/upload/2026/11/16/secret-me.jpg',
        'HTTP_X_PIWIGO_API' => $adminApiKey,
    ],
    $cfgNginx,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false']
);
Assert::same('/_pwg_priv/_data/i/upload/2026/11/16/secret-me.jpg', $resCachedNginx->getHeader('X-Accel-Redirect'));

// 3c. Full PHP-streaming EXIF-stripping pipeline for non-HD user vs unmodified raw bytes for HD admin
$phpStripCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_strip_metadata' => true,
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp'],
    'data_location' => '_data/',
], $pluginFolder);

$smallUser = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '20', 'need_update' => 'false'];
$rewrittenSmallUrl = UrlRewriter::modifyUrl('https://gallery.example.com/piwigo/upload/2026/11/16/small.jpg', 43, $phpStripCfg, 'https://gallery.example.com/piwigo/');
$smallUriPathQuery = (string) parse_url($rewrittenSmallUrl, PHP_URL_PATH) . '?' . (string) parse_url($rewrittenSmallUrl, PHP_URL_QUERY);

$resSmallStripped = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => $smallUriPathQuery,
    ],
    $phpStripCfg,
    $smallUser
);
Assert::same(200, $resSmallStripped->status);
$smallSize = getimagesizefromstring($resSmallStripped->body);
Assert::type('array', $smallSize);
Assert::same(320, $smallSize[0]);
Assert::same(240, $smallSize[1]);
Assert::notContains('SmallExifSecret_99', $resSmallStripped->body);

$resSmallAdmin = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => $smallUriPathQuery,
    ],
    $phpStripCfg,
    ['id' => 1, 'level' => 8, 'enabled_high' => 'true', 'forbidden_categories' => '']
);
Assert::same(200, $resSmallAdmin->status);
Assert::contains('SmallExifSecret_99', $resSmallAdmin->body);

// 4. Real SQLite ACL denials & multi-category allowance:
// 4a. Guest denied 401 when guest_access=false
$guestDeniedCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'guest_access' => false,
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp'],
], $pluginFolder);
$resGuestDenied = $runFc(
    ['REQUEST_URI' => '/upload/2026/11/16/small.jpg'],
    $guestDeniedCfg,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '']
);
Assert::same(401, $resGuestDenied->status);

// 4b. Privacy-level denial: user level 2 < image level 4 -> 403
$resLevelDenied = $runFc(
    ['REQUEST_URI' => '/i.php?/upload/2026/11/16/secret-me.jpg'],
    $phpStripCfg,
    ['id' => 7, 'level' => 2, 'enabled_high' => 'false', 'forbidden_categories' => '']
);
Assert::same(403, $resLevelDenied->status);

// 4c. Forbidden-category denial: user with forbidden_categories='10' cannot access image in category 10 -> 403
$resCatDenied = $runFc(
    ['REQUEST_URI' => '/upload/2026/11/16/small.jpg'],
    $phpStripCfg,
    ['id' => 8, 'level' => 8, 'enabled_high' => 'false', 'forbidden_categories' => '10']
);
Assert::same(403, $resCatDenied->status);

// 4d. Multi-category allowance: image 44 in BOTH forbidden cat 20 AND allowed cat 30 -> allowed for user with forbidden_categories='20'!
$resMultiAllowed = $runFc(
    ['REQUEST_URI' => '/upload/2026/11/16/multi.jpg'],
    $phpStripCfg,
    $smallUser
);
Assert::same(200, $resMultiAllowed->status);
$multiSize = getimagesizefromstring($resMultiAllowed->body);
Assert::type('array', $multiSize);
Assert::same(400, $multiSize[0]);
Assert::same(300, $multiSize[1]);
Assert::notContains('MultiCatSecret_77', $resMultiAllowed->body);

// 5. Real pshare token flow (valid -> real thumbnail JPEG; expired at expire_on <= NOW() -> 401)
// Full pipeline: UrlRewriter::transformGalleryUrl -> RequestParser -> Authenticator -> AccessVerifier -> DerivativeGenerator -> MediaResponder
$sqUrl = UrlRewriter::transformGalleryUrl(
    'https://gallery.example.com/piwigo/i.php?/upload/2026/11/16/secret-sq.jpg',
    42,
    $phpStripCfg,
    'https://gallery.example.com/piwigo/',
    'https://gallery.example.com/piwigo/',
    $pshareKey,
    null
);
$sqPathQuery = (string) parse_url($sqUrl, PHP_URL_PATH) . '?' . (string) parse_url($sqUrl, PHP_URL_QUERY);
$resPshareValid = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => $sqPathQuery,
    ],
    $phpStripCfg,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '']
);
Assert::same(200, $resPshareValid->status);
$sqSize = getimagesizefromstring($resPshareValid->body);
Assert::type('array', $sqSize);
Assert::same(120, $sqSize[0]);
Assert::same(120, $sqSize[1]);
Assert::notContains('SecretE2EGPS_40.4168N', $resPshareValid->body);

// Advance simulated DB clock to exact expire_on timestamp -> expire_on > NOW() is FALSE -> 401!
$db->setNow('2026-12-07 00:00:00');
$resPshareExpired = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/' . $pluginFolder . '/get.php',
        'REQUEST_URI' => $sqPathQuery,
    ],
    $phpStripCfg,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '']
);
Assert::same(401, $resPshareExpired->status);

// 6. ISM-3.3: Dot-prefixed data_location (./.pwg_data/) preserves leading dot in ajaxload JSON URL!
$dotDataCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'data_location' => './.pwg_data/',
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp'],
]);
$resDot = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php',
        'REQUEST_URI' => '/piwigo/i.php?/upload/2026/11/16/secret-me.jpg&ajaxload=true',
        'HTTP_X_PIWIGO_API' => $adminApiKey,
    ],
    $dotDataCfg,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false']
);
Assert::same('{"url":"https://gallery.example.com/piwigo/.pwg_data/i/upload/2026/11/16/secret-me.jpg"}', $resDot->body);

// 7. ISM-4.4: Unexpected RuntimeException from image backend returns clean 500 with no-store headers.
$resErr = $runFc(
    [
        'SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php',
        'REQUEST_URI' => '/piwigo/i.php?/upload/2026/11/16/secret-th.jpg',
        'HTTP_X_PIWIGO_API' => $adminApiKey,
    ],
    $cfgNginx,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false'],
    static function (string $p): object { throw new \RuntimeException('Imagick corrupt JPEG'); }
);
Assert::same(500, $resErr->status);
Assert::same('Internal Server Error', $resErr->body);
Assert::contains('Cache-Control: private, no-store, no-cache, must-revalidate', $resErr->headers);

// 8. Invalid X-PIWIGO-API fails closed with 401!
$resBadKey = $runFc(
    [
        'REQUEST_URI' => '/upload/2026/11/16/secret.jpg',
        'HTTP_X_PIWIGO_API' => 'pkid-invalid:wrong',
    ],
    $cfgNginx,
    ['id' => 2, 'level' => 0, 'enabled_high' => 'false']
);
Assert::same(401, $resBadKey->status);

// 9. ISM-5.1: FrontController serves KIND_FORMAT (.dng) using format_ext even when absent from file_ext!
$fmtCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'enable_formats' => true,
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp'],
    'format_ext' => ['dng'],
]);
$resFmt = $runFc(
    [
        'REQUEST_URI' => '/upload/2026/11/16/pwg_format/secret.dng',
        'HTTP_X_PIWIGO_API' => $adminApiKey,
    ],
    $fmtCfg,
    ['id' => 1, 'level' => 8, 'enabled_high' => 'true']
);
Assert::same('/_pwg_priv/upload/2026/11/16/pwg_format/secret.dng', $resFmt->getHeader('X-Accel-Redirect'));

// 10. ISM-5.2, SEC-001, SEC-002: pwg_privacy_harden_action_download() enforces enabled_high, cold-cache fail-closed,
// and symlink containment exit WITHOUT falling through to core action.php ("LEAKED" must NEVER appear).
$mainIncPath = realpath(__DIR__ . '/../main.inc.php');
$runE2eSub = static function (string $snippet): string {
    $script = tempnam(sys_get_temp_dir(), 'pwg_e2e_sub_');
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
        $rc = proc_close($proc);
        Assert::same(0, $rc, $err);
        return $out;
    } finally {
        @unlink($script);
    }
};

foreach (['f', 'r'] as $part) {
    $snippet = 'define("PHPWG_ROOT_PATH","./"); define("EVENT_HANDLER_PRIORITY_NEUTRAL",50); define("IMG_XXLARGE","xxlarge"); '
        . '$conf=["piwigo_privacy_redirect_header"=>"X-Accel-Redirect"]; '
        . 'function add_event_handler($e,$f,$p=50){} function get_root_url(){return "./";} '
        . 'function is_admin(){return false;} function is_a_guest(){return false;} '
        . 'function get_boolean($v){return $v==="true"||$v===true;} '
        . 'final class SrcImage { public function __construct(public array $i){} public function is_original(){return 0;} } '
        . 'final class DerivativeImage { public static function get_one($t,$s){return new self();} public function same_as_source(){return false;} } '
        . 'require ' . var_export($mainIncPath, true) . '; '
        . '$user=["id"=>5,"level"=>4,"enabled_high"=>"false","forbidden_categories"=>""]; '
        . '$page=["user_use_cache"=>true]; '
        . '$element_info=["id"=>1,"path"=>"./upload/2026/scan.tif","file"=>"scan.tif","level"=>0]; '
        . '$_GET["part"]=' . var_export($part, true) . '; '
        . '$file=' . var_export($part === 'f' ? './upload/2026/pwg_format/scan.dng' : './upload/2026/pwg_representative/scan.png', true) . '; '
        . 'pwg_privacy_harden_action_download(); echo "LEAKED";';
    Assert::same('Forbidden', $runE2eSub($snippet));
}

// SEC-002 subprocess (no PWG_PRIVACY_TESTING): escaping symlink exits immediately with 403 Forbidden (never core @readfile fallback).
$outsideFile = sys_get_temp_dir() . '/pwg_e2e_outside_' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($outsideFile, 'SECRET_OUTSIDE_FILE');
$escapeLink = $root . '/upload/2026/11/16/escape.jpg';
symlink($outsideFile, $escapeLink);
$symSnippet = 'define("PHPWG_ROOT_PATH",' . var_export($root . '/', true) . '); define("EVENT_HANDLER_PRIORITY_NEUTRAL",50); '
    . '$conf=["piwigo_privacy_mode"=>"php"]; '
    . 'function add_event_handler($e,$f,$p=50){} function get_root_url(){return "./";} '
    . 'function is_admin(){return true;} function is_a_guest(){return false;} '
    . 'require ' . var_export($mainIncPath, true) . '; '
    . '$user=["id"=>1,"level"=>8,"enabled_high"=>"true","forbidden_categories"=>""]; '
    . '$element_info=["id"=>6,"path"=>"./upload/2026/11/16/escape.jpg","file"=>"escape.jpg","level"=>0]; '
    . '$_GET["part"]="e"; '
    . '$file=' . var_export($escapeLink, true) . '; '
    . 'pwg_privacy_harden_action_download(); echo "LEAKED";';
$symOut = $runE2eSub($symSnippet);
@unlink($outsideFile);
Assert::same('Forbidden', $symOut);
