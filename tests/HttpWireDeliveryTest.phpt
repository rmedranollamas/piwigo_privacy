<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Tester\Assert;

if (!extension_loaded('gd')) {
    Tester\Environment::skip('GD extension is required');
}

// Create isolated temporary Piwigo root under tests/.sub_http_* so check_coverage.php maps get.php/main.inc.php cleanly.
$tmpPiwigo = __DIR__ . '/.sub_http_' . bin2hex(random_bytes(4));
mkdir($tmpPiwigo . '/include', 0755, true);
mkdir($tmpPiwigo . '/upload/2026/11', 0755, true);
mkdir($tmpPiwigo . '/plugins/piwigo_privacy', 0755, true);
mkdir($tmpPiwigo . '/_data/i/upload/2026/11', 0755, true);
mkdir($tmpPiwigo . '/_data/tmp', 0755, true);

copy(__DIR__ . '/../get.php', $tmpPiwigo . '/plugins/piwigo_privacy/get.php');
copy(__DIR__ . '/../main.inc.php', $tmpPiwigo . '/plugins/piwigo_privacy/main.inc.php');
symlink(realpath(__DIR__ . '/../include'), $tmpPiwigo . '/plugins/piwigo_privacy/include');

// Create real GD JPEGs with embedded APP1 TIFF/EXIF metadata (Make="SecretCam")
$createExifJpeg = static function (string $destPath, int $w, int $h): void {
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, 35, 95, 175);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
    ob_start();
    imagejpeg($im, null, 85);
    $raw = (string) ob_get_clean();

    $tiff = "II\x2a\x00\x08\x00\x00\x00"
        . "\x02\x00"
        . "\x0f\x01\x02\x00\x0a\x00\x00\x00\x26\x00\x00\x00"
        . "\x12\x01\x03\x00\x01\x00\x00\x00\x01\x00\x00\x00"
        . "\x00\x00\x00\x00"
        . "SecretCam\x00";
    $exifPayload = "Exif\x00\x00" . $tiff;
    $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
    file_put_contents($destPath, substr($raw, 0, 2) . $app1 . substr($raw, 2));
};

$createExifJpeg($tmpPiwigo . '/upload/2026/11/exif_small.jpg', 400, 300);
$createExifJpeg($tmpPiwigo . '/upload/2026/11/big_exif.jpg', 800, 600);
$createExifJpeg($tmpPiwigo . '/upload/2026/11/level4.jpg', 320, 240);
$createExifJpeg($tmpPiwigo . '/upload/2026/11/level8.jpg', 320, 240);

$pdfBytes = '%PDF-1.4' . "\n";
$block = str_repeat('0123456789ABCDEF', 1000); // 16000 bytes
while (strlen($pdfBytes) < 150000) {
    $pdfBytes .= $block;
}
$pdfBytes = substr($pdfBytes, 0, 150000);
file_put_contents($tmpPiwigo . '/upload/2026/11/manual.pdf', $pdfBytes);

// Sparse 32MB PDF to overflow loopback TCP buffers and exercise connection_aborted() (MediaResponder L848) on early disconnect
$hugeFp = fopen($tmpPiwigo . '/upload/2026/11/huge.pdf', 'wb');
Assert::notSame(false, $hugeFp);
fwrite($hugeFp, "%PDF-1.4\n");
ftruncate($hugeFp, 32 * 1024 * 1024);
fclose($hugeFp);

$bootstrapExport = var_export(realpath(__DIR__ . '/bootstrap.php'), true);
$sqliteHelperExport = var_export(realpath(__DIR__ . '/helpers/SqlitePiwigoDb.php'), true);

$mockCommon = <<<PHP
<?php
require_once {$sqliteHelperExport};

// Simulate Piwigo session_start() emitting legacy Expires/Pragma artifacts so MediaResponder::clearSessionCacheArtifacts() is verified over HTTP.
if (!headers_sent()) {
    header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
    header('Pragma: no-cache');
}

if (!function_exists('derivative_to_url')) {
    define('IMG_SQUARE', 'square');
    define('IMG_THUMB', 'thumb');
    define('IMG_XXSMALL', '2small');
    define('IMG_XSMALL', 'xsmall');
    define('IMG_SMALL', 'small');
    define('IMG_MEDIUM', 'medium');
    define('IMG_LARGE', 'large');
    define('IMG_XLARGE', 'xlarge');
    define('IMG_XXLARGE', 'xxlarge');
    define('IMG_3XLARGE', '3xlarge');
    define('IMG_4XLARGE', '4xlarge');
    define('IMG_CUSTOM', 'custom');
    define('ACCESS_GUEST', 1);

    function derivative_to_url(string \$t): string { return substr(\$t, 0, 2); }
    function size_to_url(array \$s): string { return \$s[0] === \$s[1] ? (string) \$s[0] : \$s[0] . 'x' . \$s[1]; }
    function char_to_fraction(string \$c): float { return (ord(\$c) - ord('a')) / 25; }
    function fraction_to_char(float \$f): string { return chr(ord('a') + (int) round(\$f * 25)); }
    function get_boolean(mixed \$v): bool { return \$v === true || \$v === 'true'; }

    final class SizingParams {
        public function __construct(public array \$ideal_size, public float \$max_crop = 0.0, public ?array \$min_size = null) {}
        public static function classic(int \$w, int \$h): self { return new self([\$w, \$h]); }
        public static function square(int \$w): self { return new self([\$w, \$w], 1.0, [\$w, \$w]); }
        public function add_url_tokens(array &\$tokens): void { \$tokens[] = 's' . size_to_url(\$this->ideal_size); }
        public function compute(array \$in_size, ?string \$coi, ?object &\$crop_rect, ?array &\$scale_size): void {
            \$crop_rect = null;
            \$scale_size = [\$in_size[0], \$in_size[1]];
            \$rw = \$in_size[0] / \$this->ideal_size[0];
            \$rh = \$in_size[1] / \$this->ideal_size[1];
            if (\$rw > 1 || \$rh > 1) {
                if (\$rw > \$rh) {
                    \$scale_size[0] = \$this->ideal_size[0];
                    \$scale_size[1] = (int) floor(1e-6 + \$in_size[1] / \$rw);
                } else {
                    \$scale_size[0] = (int) floor(1e-6 + \$in_size[0] / \$rh);
                    \$scale_size[1] = \$this->ideal_size[1];
                }
            } else {
                \$scale_size = null;
            }
        }
    }
    final class DerivativeParams {
        public string \$type = IMG_CUSTOM;
        public int \$last_mod_time = 0;
        public bool \$use_watermark = false;
        public float \$sharpen = 0.0;
        public function __construct(public SizingParams \$sizing) {}
        public function compute_final_size(array \$in_size): array {
            \$this->sizing->compute(\$in_size, null, \$c, \$s);
            return \$s ?? \$in_size;
        }
        public function max_width(): int { return (int) \$this->sizing->ideal_size[0]; }
        public function max_height(): int { return (int) \$this->sizing->ideal_size[1]; }
        public function is_identity(array \$in_size): bool {
            return \$in_size[0] <= \$this->sizing->ideal_size[0] && \$in_size[1] <= \$this->sizing->ideal_size[1];
        }
        public function will_watermark(array \$out_size): bool { return false; }
    }
    final class WatermarkParams {
        public string \$file = '';
        public array \$min_size = [500, 500];
        public int \$xpos = 50;
        public int \$ypos = 50;
        public int \$xrepeat = 0;
        public int \$yrepeat = 0;
        public int \$opacity = 100;
    }
    final class ImageStdParams {
        public static array \$type_map = [];
        public static array \$custom = [];
        public static int \$quality = 95;
        public static ?WatermarkParams \$watermark = null;
        public static function get_defined_type_map(): array {
            if (self::\$type_map === []) {
                \$defs = [
                    IMG_SQUARE  => new DerivativeParams(SizingParams::square(120)),
                    IMG_THUMB   => new DerivativeParams(SizingParams::classic(144, 144)),
                    IMG_MEDIUM  => new DerivativeParams(SizingParams::classic(792, 594)),
                    IMG_LARGE   => new DerivativeParams(SizingParams::classic(1008, 756)),
                    IMG_XXLARGE => new DerivativeParams(SizingParams::classic(1656, 1242)),
                ];
                foreach (\$defs as \$t => \$p) {
                    \$p->type = \$t;
                    \$p->last_mod_time = 1700000000;
                }
                self::\$type_map = \$defs;
            }
            return self::\$type_map;
        }
        public static function get_watermark(): WatermarkParams {
            return self::\$watermark ??= new WatermarkParams();
        }
    }
    final class SrcImage {
        private int \$flags = 0;
        public function __construct(public array \$i) {
            global \$conf;
            \$picExts = (is_array(\$conf ?? null) && isset(\$conf['picture_ext']) && is_array(\$conf['picture_ext']))
                ? \$conf['picture_ext']
                : ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            \$ext = strtolower(pathinfo((string) (\$i['path'] ?? ''), PATHINFO_EXTENSION));
            if (in_array(\$ext, \$picExts, true)) {
                \$this->flags = 1;
            }
        }
        public function is_original(): int { return \$this->flags; }
    }
    final class DerivativeImage {
        private bool \$same;
        public function __construct(string|DerivativeParams \$type, SrcImage \$src) {
            \$map = ImageStdParams::get_defined_type_map();
            \$p = is_string(\$type) ? (\$map[\$type] ?? \$map[IMG_MEDIUM]) : \$type;
            \$w = (int) (\$src->i['width'] ?? 0);
            \$h = (int) (\$src->i['height'] ?? 0);
            \$this->same = \$w > 0 && \$h > 0 && \$p->is_identity([\$w, \$h]);
        }
        public static function get_one(string \$t, SrcImage \$s): ?self { return new self(\$t, \$s); }
        public function same_as_source(): bool { return \$this->same; }
    }
}

\$db = new SqlitePiwigoDb();
\$db->installGlobalFunctions();
\$db->seedCategory(10, 'Public');
\$db->seedImage(55, './upload/2026/11/exif_small.jpg', 0, 400, 300);
\$db->linkImageCategory(55, 10);
\$db->seedImage(56, './upload/2026/11/big_exif.jpg', 0, 800, 600);
\$db->linkImageCategory(56, 10);
\$db->seedImage(57, './upload/2026/11/level4.jpg', 4, 320, 240);
\$db->linkImageCategory(57, 10);
\$db->seedImage(58, './upload/2026/11/level8.jpg', 8, 320, 240);
\$db->linkImageCategory(58, 10);
\$db->seedImage(59, './upload/2026/11/manual.pdf', 0, null, null);
\$db->linkImageCategory(59, 10);
\$db->seedImage(60, './upload/2026/11/huge.pdf', 0, null, null);
\$db->linkImageCategory(60, 10);

\$testMode = strtolower((string) (\$_SERVER['HTTP_X_TEST_MODE'] ?? 'php'));
\$conf = [
    'piwigo_privacy_mode' => \$testMode === 'nginx' ? 'nginx' : 'php',
    'piwigo_privacy_redirect_header' => \$testMode === 'nginx' ? 'X-Accel-Redirect' : null,
    'piwigo_privacy_strip_metadata' => true,
    'piwigo_privacy_default_redirect' => !empty(\$_SERVER['HTTP_X_TEST_DEFAULT_REDIRECT']),
    'piwigo_privacy_log_denials' => true,
    'data_location' => '_data/',
    'picture_ext' => ['jpg', 'png', 'webp'],
    'file_ext' => ['jpg', 'png', 'webp', 'pdf'],
    'gallery_locked' => false,
];

\$user = ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];

\$pwg_event_handlers = [];
function add_event_handler(string \$e, callable|string \$fn, int \$p = 50): void {
    \$GLOBALS['pwg_event_handlers'][\$e][\$p][] = \$fn;
}
function trigger_notify(string \$e, mixed ...\$a): void {
    if (empty(\$GLOBALS['pwg_event_handlers'][\$e])) {
        return;
    }
    ksort(\$GLOBALS['pwg_event_handlers'][\$e]);
    foreach (\$GLOBALS['pwg_event_handlers'][\$e] as \$list) {
        foreach (\$list as \$fn) {
            \$fn(...\$a);
        }
    }
}

if (!empty(\$_SERVER['HTTP_X_TEST_INACTIVE'])) {
    \$pwg_loaded_plugins = ['other_plugin' => ['id' => 'other_plugin']];
} else {
    \$pwg_loaded_plugins = ['piwigo_privacy' => ['id' => 'piwigo_privacy']];
    include_once PHPWG_ROOT_PATH . 'plugins/piwigo_privacy/main.inc.php';
}

function check_status(int \$lvl): void {}
function is_autorize_status(int \$lvl): bool { return true; }
function is_admin(): bool { return (int) (\$GLOBALS['user']['id'] ?? 2) === 1; }
function is_a_guest(): bool { return (int) (\$GLOBALS['user']['id'] ?? 2) === 2; }
function get_absolute_root_url(bool \$s = true): string { return '/'; }
function auth_key_login(string \$h, bool \$b = false): bool {
    if (\$h === 'pkid-20261116-useruser123456789012:usersecret') {
        \$GLOBALS['user'] = build_user(5);
        return true;
    }
    return false;
}
function build_user(int \$uid, bool \$c = true): array {
    if (\$uid === 5) {
        return ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
    }
    return ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '', 'image_access_type' => 'NOT IN', 'image_access_list' => ''];
}

trigger_notify('user_init');
PHP;

file_put_contents($tmpPiwigo . '/include/common.inc.php', $mockCommon);
file_put_contents($tmpPiwigo . '/include/functions_picture.inc.php', "<?php\n");

$routerCode = <<<'PHP'
<?php
$covPrepend = getenv('PWG_COV_PREPEND');
if (is_string($covPrepend) && $covPrepend !== '' && is_file($covPrepend)) {
    require_once $covPrepend;
}
if (!empty($_SERVER['HTTP_X_TEST_NON_REMOVABLE_OB'])) {
    ob_start(static fn (string $b): string => $b, 0, 0);
}
if (!empty($_SERVER['HTTP_X_TEST_IGNORE_ABORT'])) {
    ignore_user_abort(true);
}
chdir(__DIR__ . '/plugins/piwigo_privacy');
$_SERVER['SCRIPT_NAME'] = '/plugins/piwigo_privacy/get.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/plugins/piwigo_privacy/get.php';
require __DIR__ . '/plugins/piwigo_privacy/get.php';
PHP;
$routerPath = $tmpPiwigo . '/router.php';
file_put_contents($routerPath, $routerCode);

// Pick an ephemeral free TCP port cleanly
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
Assert::notSame(false, $probe, "Failed to bind ephemeral port: $errstr");
$boundName = stream_socket_get_name($probe, false);
fclose($probe);
Assert::type('string', $boundName);
$port = (int) substr($boundName, strrpos($boundName, ':') + 1);
Assert::true($port > 0);

$serverCmd = [
    PHP_BINARY,
    '-d', 'variables_order=EGPCS',
    '-d', 'display_errors=stderr',
];
$covOut = getenv('PWG_COV_OUT_DIR');
$covPrepend = getenv('PWG_COV_PREPEND');
$baseEnv = getenv();
$serverEnv = is_array($baseEnv) && $baseEnv !== [] ? $baseEnv : null;
if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
    $serverCmd[] = '-d';
    $serverCmd[] = 'opcache.enable=0';
    $serverCmd[] = '-d';
    $serverCmd[] = 'pcov.enabled=1';
    $serverCmd[] = '-d';
    $serverCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
    $serverCmd[] = '-d';
    $serverCmd[] = 'auto_prepend_file=' . $covPrepend;
    $serverEnv = is_array($serverEnv) ? $serverEnv : [];
    $serverEnv['PWG_COV_OUT_DIR'] = $covOut;
    $serverEnv['PWG_COV_PREPEND'] = $covPrepend;
}
$serverCmd[] = '-S';
$serverCmd[] = '127.0.0.1:' . $port;
$serverCmd[] = '-t';
$serverCmd[] = $tmpPiwigo;
$serverCmd[] = $routerPath;

$serverLog = $tmpPiwigo . '/_data/tmp/php_server.log';
$serverProc = proc_open(
    $serverCmd,
    [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
    $serverPipes,
    $tmpPiwigo,
    $serverEnv
);
Assert::type('resource', $serverProc);
fclose($serverPipes[0]);

register_shutdown_function(static function () use (&$serverProc, $tmpPiwigo): void {
    if (is_resource($serverProc)) {
        $status = proc_get_status($serverProc);
        if (!empty($status['running'])) {
            @proc_terminate($serverProc);
            usleep(100000);
            $status = proc_get_status($serverProc);
            if (!empty($status['running'])) {
                @proc_terminate($serverProc, 9);
            }
        }
        @proc_close($serverProc);
        $serverProc = null;
    }
    if (is_dir($tmpPiwigo)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpPiwigo, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                @unlink($entry->getPathname());
            } else {
                @rmdir($entry->getPathname());
            }
        }
        @rmdir($tmpPiwigo);
    }
});

// Poll TCP readiness
$ready = false;
for ($i = 0; $i < 150; $i++) {
    $sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $ce, $cs, 0.2);
    if (is_resource($sock)) {
        fclose($sock);
        $ready = true;
        break;
    }
    usleep(20000);
}
Assert::true($ready, 'php -S failed to become ready: ' . (string) @file_get_contents($serverLog));

$decodeChunked = static function (string $raw): string {
    $out = '';
    $pos = 0;
    $len = strlen($raw);
    while ($pos < $len) {
        $crlf = strpos($raw, "\r\n", $pos);
        if ($crlf === false) {
            break;
        }
        $hex = trim(explode(';', substr($raw, $pos, $crlf - $pos), 2)[0]);
        $chunkLen = hexdec($hex);
        $pos = $crlf + 2;
        if ($chunkLen === 0) {
            break;
        }
        $out .= substr($raw, $pos, (int) $chunkLen);
        $pos += (int) $chunkLen + 2;
    }
    return $out;
};

/**
 * @param array<string, string> $headers
 * @return array{statusLine: string, status: int, headers: array<string, string>, rawHeaders: list<string>, body: string}
 */
$httpRequest = static function (string $method, string $target, array $headers = []) use ($port, $decodeChunked): array {
    $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5.0);
    Assert::type('resource', $sock, "TCP connect failed: $errstr");
    stream_set_timeout($sock, 5);

    $req = "{$method} {$target} HTTP/1.1\r\n"
        . "Host: 127.0.0.1:{$port}\r\n"
        . "Connection: close\r\n";
    foreach ($headers as $k => $v) {
        $req .= "{$k}: {$v}\r\n";
    }
    $req .= "\r\n";
    fwrite($sock, $req);

    $raw = '';
    while (!feof($sock)) {
        $chunk = fread($sock, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    fclose($sock);

    $split = strpos($raw, "\r\n\r\n");
    Assert::notSame(false, $split, 'Malformed HTTP response: ' . $raw);
    $headerBlock = substr($raw, 0, $split);
    $body = substr($raw, $split + 4);

    $lines = explode("\r\n", $headerBlock);
    $statusLine = array_shift($lines);
    Assert::match('#^HTTP/1\.[01] (\d{3})\b#', $statusLine);
    preg_match('#^HTTP/1\.[01] (\d{3})\b#', $statusLine, $m);
    $status = (int) $m[1];

    $hdrMap = [];
    foreach ($lines as $line) {
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $name = strtolower(trim(substr($line, 0, $colon)));
            $val = trim(substr($line, $colon + 1));
            $hdrMap[$name] = $val;
        }
    }

    if (isset($hdrMap['transfer-encoding']) && str_contains(strtolower($hdrMap['transfer-encoding']), 'chunked')) {
        $body = $decodeChunked($body);
    }

    return [
        'statusLine' => $statusLine,
        'status' => $status,
        'headers' => $hdrMap,
        'rawHeaders' => $lines,
        'body' => $body,
    ];
};

$statusDiag = static function (array $res) use ($serverLog): string {
    $log = trim((string) @file_get_contents($serverLog));
    $bodySnippet = substr((string) ($res['body'] ?? ''), 0, 400);
    return sprintf(
        "statusLine=%s body=%s serverLog=%s",
        (string) ($res['statusLine'] ?? ''),
        json_encode($bodySnippet),
        $log !== '' ? $log : '<empty>'
    );
};

$userApiHdr = ['X-PIWIGO-API' => 'pkid-20261116-useruser123456789012:usersecret'];

// (a) Real JPEG with EXIF served through get.php -> real GD stripped original (200, EXIF stripped, session Expires/Pragma cleared)
$resStrip = $httpRequest('GET', '/upload/2026/11/exif_small.jpg', $userApiHdr);
Assert::same(200, $resStrip['status'], $statusDiag($resStrip));
Assert::same('image/jpeg', $resStrip['headers']['content-type'] ?? null);
Assert::same('private, max-age=300, must-revalidate', $resStrip['headers']['cache-control'] ?? null);
Assert::same('Cookie, X-PIWIGO-API', $resStrip['headers']['vary'] ?? null);
Assert::same('nosniff', $resStrip['headers']['x-content-type-options'] ?? null);
Assert::same('same-origin', $resStrip['headers']['cross-origin-resource-policy'] ?? null);
Assert::same('same-origin', $resStrip['headers']['referrer-policy'] ?? null);
Assert::false(isset($resStrip['headers']['expires']), 'Session Expires header must be stripped');
Assert::false(isset($resStrip['headers']['pragma']), 'Session Pragma header must be stripped');
Assert::true(isset($resStrip['headers']['etag']) && $resStrip['headers']['etag'] !== '');
Assert::same((string) strlen($resStrip['body']), $resStrip['headers']['content-length'] ?? null);
Assert::notContains('SecretCam', $resStrip['body']);

$stripImgInfo = getimagesizefromstring($resStrip['body']);
Assert::type('array', $stripImgInfo);
Assert::same(400, $stripImgInfo[0]);
Assert::same(300, $stripImgInfo[1]);
if (function_exists('exif_read_data')) {
    $afterExif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($resStrip['body']), 'IFD0', true);
    Assert::false(isset($afterExif['IFD0']['Make']));
}

// (b) Real derivative generation over HTTP (cli-server SAPI -> hits DerivativeGenerator non-CLI paths + real GD resize)
$resDeriv = $httpRequest('GET', '/i.php?/upload/2026/11/big_exif-th.jpg', $userApiHdr);
Assert::same(200, $resDeriv['status'], $statusDiag($resDeriv));
Assert::same('image/jpeg', $resDeriv['headers']['content-type'] ?? null);
Assert::notContains('SecretCam', $resDeriv['body']);
$derivInfo = getimagesizefromstring($resDeriv['body']);
Assert::type('array', $derivInfo);
Assert::same(144, $derivInfo[0]);
Assert::same(108, $derivInfo[1]);

$resAjax = $httpRequest('GET', '/i.php?/upload/2026/11/big_exif-th.jpg&ajaxload=true', $userApiHdr);
Assert::same(200, $resAjax['status'], $statusDiag($resAjax));
Assert::same('application/json; charset=utf-8', $resAjax['headers']['content-type'] ?? null);
$ajaxJson = json_decode($resAjax['body'], true);
Assert::same('/plugins/piwigo_privacy/get.php?img_id=56&file=_data%2Fi%2Fupload%2F2026%2F11%2Fbig_exif-th.jpg', $ajaxJson['url'] ?? null);

// (c) If-None-Match -> 304 Not Modified with empty body; HEAD -> 200 with matching Content-Length and empty body
$etag = $resStrip['headers']['etag'];
$res304 = $httpRequest('GET', '/upload/2026/11/exif_small.jpg', array_merge($userApiHdr, ['If-None-Match' => $etag]));
Assert::same(304, $res304['status'], $statusDiag($res304));
Assert::same('', $res304['body']);

$resHead = $httpRequest('HEAD', '/upload/2026/11/exif_small.jpg', $userApiHdr);
Assert::same(200, $resHead['status'], $statusDiag($resHead));
Assert::same((string) strlen($resStrip['body']), $resHead['headers']['content-length'] ?? null);
Assert::same('', $resHead['body']);

// (d) Multi-chunk >65536-byte file 200 full stream AND Range: bytes=60000-75000 -> 206 Partial Content
$resPdfFull = $httpRequest('GET', '/upload/2026/11/manual.pdf', $userApiHdr);
Assert::same(200, $resPdfFull['status'], $statusDiag($resPdfFull));
Assert::same('application/pdf', $resPdfFull['headers']['content-type'] ?? null);
Assert::same('bytes', $resPdfFull['headers']['accept-ranges'] ?? null);
Assert::same('150000', $resPdfFull['headers']['content-length'] ?? null);
Assert::contains('sandbox', $resPdfFull['headers']['content-security-policy'] ?? '');
Assert::same($pdfBytes, $resPdfFull['body']);

$resPdfRange = $httpRequest('GET', '/upload/2026/11/manual.pdf', array_merge($userApiHdr, ['Range' => 'bytes=60000-75000']));
Assert::same(206, $resPdfRange['status'], $statusDiag($resPdfRange));
Assert::same('bytes 60000-75000/150000', $resPdfRange['headers']['content-range'] ?? null);
Assert::same('15001', $resPdfRange['headers']['content-length'] ?? null);
Assert::same(substr($pdfBytes, 60000, 15001), $resPdfRange['body']);

// Early client disconnect during sparse 32MB stream (with ignore_user_abort=true) triggers connection_aborted() break cleanly
$earlySock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5.0);
Assert::type('resource', $earlySock);
fwrite($earlySock, "GET /upload/2026/11/huge.pdf HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nX-PIWIGO-API: pkid-20261116-useruser123456789012:usersecret\r\nX-Test-Ignore-Abort: 1\r\nConnection: close\r\n\r\n");
fread($earlySock, 512);
fclose($earlySock);
usleep(100000);

// (e) MODE_NGINX -> real X-Accel-Redirect header + empty body
$resNginx = $httpRequest('GET', '/upload/2026/11/manual.pdf', array_merge($userApiHdr, ['X-Test-Mode' => 'nginx']));
Assert::same(200, $resNginx['status'], $statusDiag($resNginx));
Assert::same('/_pwg_priv/upload/2026/11/manual.pdf', $resNginx['headers']['x-accel-redirect'] ?? null);
Assert::same('application/pdf', $resNginx['headers']['content-type'] ?? null);
Assert::same('', $resNginx['body']);

// (f) PUT / DELETE -> 405 Method Not Allowed with Allow: GET, HEAD
foreach (['PUT', 'DELETE'] as $badMethod) {
    $res405 = $httpRequest($badMethod, '/upload/2026/11/exif_small.jpg');
    Assert::same(405, $res405['status'], $statusDiag($res405));
    Assert::same('GET, HEAD', $res405['headers']['allow'] ?? null);
    Assert::same('Method Not Allowed', $res405['body']);
}

// (g) Auth failure (401 WWW-Authenticate / 403 / 302 Location) and inactive plugin (503)
$res401 = $httpRequest('GET', '/upload/2026/11/level4.jpg');
Assert::same(401, $res401['status'], $statusDiag($res401));
Assert::same('Piwigo realm="Piwigo"', $res401['headers']['www-authenticate'] ?? null);
Assert::same('Access Denied', $res401['body']);

$res403 = $httpRequest('GET', '/upload/2026/11/level8.jpg', $userApiHdr);
Assert::same(403, $res403['status'], $statusDiag($res403));
Assert::false(isset($res403['headers']['www-authenticate']));
Assert::same('Forbidden', $res403['body']);

$res302 = $httpRequest('GET', '/upload/2026/11/level4.jpg', ['X-Test-Default-Redirect' => '1']);
Assert::same(302, $res302['status'], $statusDiag($res302));
Assert::same('/plugins/piwigo_privacy/default.png', $res302['headers']['location'] ?? null);
Assert::same('', $res302['body']);

$res503 = $httpRequest('GET', '/upload/2026/11/exif_small.jpg', ['X-Test-Inactive' => '1']);
Assert::same(503, $res503['status'], $statusDiag($res503));
Assert::same('Service Unavailable', $res503['body']);

// (h) Non-removable output buffer in cli-server SAPI breaks drainOutputBuffers() cleanly without looping
$resNonRemovableOb = $httpRequest('GET', '/upload/2026/11/exif_small.jpg', array_merge($userApiHdr, ['X-Test-Non-Removable-Ob' => '1']));
Assert::same(200, $resNonRemovableOb['status'], $statusDiag($resNonRemovableOb));
Assert::same($resStrip['body'], $resNonRemovableOb['body']);

// Trailing lightweight request + brief settle so all prior requests finish double-shutdown .cov flushing before SIGTERM
$resTail = $httpRequest('HEAD', '/upload/2026/11/exif_small.jpg', $userApiHdr);
Assert::same(200, $resTail['status'], $statusDiag($resTail));
usleep(100000);

// Cleanly terminate php -S after all HTTP requests so any pending .cov files flush before Tester exits
$status = proc_get_status($serverProc);
if (!empty($status['running'])) {
    proc_terminate($serverProc);
}
proc_close($serverProc);
$serverProc = null;
