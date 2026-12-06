<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\DerivativeResult;
use PiwigoPrivacy\GdImageAdapter;
use PiwigoPrivacy\HttpException;
use Tester\Assert;

if (!extension_loaded('gd')) {
    Tester\Environment::skip('GD extension is required');
}

define('IMAGES_TABLE', 'piwigo_images');
define('IMG_3XLARGE_DEF', true);

// Add 3xlarge into ImageStdParams map for testing quality cap.
$p3xl = new DerivativeParams(SizingParams::classic(2232, 1674));
$p3xl->type = IMG_3XLARGE;
$p3xl->last_mod_time = 1700000000;
ImageStdParams::$type_map[IMG_3XLARGE] = $p3xl;

// Register valid IMG_CUSTOM sizes.
$cu = new DerivativeParams(SizingParams::classic(320, 240));
$cuTokens = [];
$cu->add_url_tokens($cuTokens);
ImageStdParams::$custom[implode('_', $cuTokens)] = time();

$GLOBALS['db_updates'] = [];
function single_update(string $table, array $datas, array $where): void
{
    $GLOBALS['db_updates'][] = ['table' => $table, 'datas' => $datas, 'where' => $where];
}

$GLOBALS['trigger_change_calls'] = [];
$GLOBALS['override_derivative_quality'] = null;
function trigger_change(string $e, mixed $val, mixed ...$args): mixed
{
    $GLOBALS['trigger_change_calls'][] = [$e, $val, $args];
    if ($e === 'derivative_quality' && $GLOBALS['override_derivative_quality'] !== null) {
        return $GLOBALS['override_derivative_quality'];
    }
    return $val;
}

class pwg_image
{
    public static int $stubRotationAngle = 270;
    public static array $ops = [];
    public string $library = 'gd';
    public int $w = 4000;
    public int $h = 3000;
    public int $writtenQuality = 95;
    public static int $instances = 0;

    public function __construct(public string $srcPath)
    {
        self::$instances++;
        self::$ops[] = ['open', $srcPath];
    }

    public static function get_library(?string $library = null, ?string $ext = null): string|false
    {
        if ($ext !== null && GdImageAdapter::supportsExtension($ext)) {
            return 'gd';
        }
        return $ext === null ? 'gd' : 'mock';
    }

    public static function get_rotation_angle(string $path): int { return self::$stubRotationAngle; }
    public static function get_rotation_code_from_angle(int $angle): int { return match ($angle) { 90 => 3, 180 => 2, 270 => 1, default => 0 }; }
    public static function get_rotation_angle_from_code(int|string $code): int { return match ((int) $code) { 1 => 270, 2 => 180, 3 => 90, default => 0 }; }
    public function get_width(): int { return $this->w; }
    public function get_height(): int { return $this->h; }
    public function rotate(int $r): bool { self::$ops[] = ['rotate', $r]; [$this->w, $this->h] = $r % 180 !== 0 ? [$this->h, $this->w] : [$this->w, $this->h]; return true; }
    public function crop(int $w, int $h, int $l, int $t): bool { self::$ops[] = ['crop', $w, $h, $l, $t]; $this->w = $w; $this->h = $h; return true; }
    public function resize(int $w, int $h): bool { self::$ops[] = ['resize', $w, $h]; $this->w = $w; $this->h = $h; return true; }
    public function sharpen(float|int $s): int { self::$ops[] = ['sharpen', $s]; return 1; }
    public function compose(object $wm, int $x, int $y, int $op): bool { self::$ops[] = ['compose', $x, $y, $op]; return true; }
    public function strip(): bool { self::$ops[] = ['strip']; return true; }
    public function set_compression_quality(int $q): bool { $this->writtenQuality = $q; self::$ops[] = ['quality', $q]; return true; }
    public function write(string $path): bool
    {
        self::$ops[] = ['write', $path];
        file_put_contents($path, 'MOCK_NON_GD:' . $this->w . 'x' . $this->h . ':q' . $this->writtenQuality);
        return true;
    }
    public function destroy(): void { self::$ops[] = ['destroy']; }
}

$cfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'show_exif' => false,
]);

// 1. Parsing tests: custom valid, custom unregistered 403, custom empty token cu_ -> 400 (no PHP 8 warning!).
$parsedCu = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-cu_s320x240.jpg', $cfg);
Assert::same(IMG_CUSTOM, $parsedCu->type);
Assert::same('./upload/2026/01/img.jpg', $parsedCu->srcRelPath);

Assert::exception(
    static fn () => DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-cu_s999x999.jpg', $cfg),
    HttpException::class,
    null,
    403
);
Assert::exception(
    static fn () => DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-cu_.jpg', $cfg),
    HttpException::class,
    null,
    400
);

// Build temp gallery root.
$root = create_test_temp_dir('pwg_priv_dg_');
mkdir($root . '/upload/2026/01/pwg_representative', 0755, true);
mkdir($root . '/_data/i/upload/2026/01', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);

/**
 * Generates a real JPEG (optionally with solid/quadrant colors and EXIF Make/GPS/Orientation).
 */
$makeTestJpeg = static function (int $w, int $h, int $quality = 80, bool $quadrants = false): string {
    $im = imagecreatetruecolor($w, $h);
    Assert::type(\GdImage::class, $im);
    if ($quadrants) {
        $hw = (int) floor($w / 2);
        $hh = (int) floor($h / 2);
        imagefilledrectangle($im, 0, 0, $hw - 1, $hh - 1, imagecolorallocate($im, 220, 20, 20));
        imagefilledrectangle($im, $hw, 0, $w - 1, $hh - 1, imagecolorallocate($im, 20, 220, 20));
        imagefilledrectangle($im, 0, $hh, $hw - 1, $h - 1, imagecolorallocate($im, 20, 20, 220));
        imagefilledrectangle($im, $hw, $hh, $w - 1, $h - 1, imagecolorallocate($im, 220, 220, 20));
    } else {
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 210, 30, 30));
    }
    ob_start();
    imagejpeg($im, null, $quality);
    return (string) ob_get_clean();
};

$embedExif = static function (string $jpegBytes, string $make = 'SecretCam', int $orientation = 1): string {
    $makePadded = $make . "\x00";
    if (strlen($makePadded) % 2 !== 0) {
        $makePadded .= "\x00";
    }
    $makeLen = strlen($make) + 1;
    $tiff = "II\x2a\x00\x08\x00\x00\x00"
        . "\x03\x00"
        . "\x0f\x01\x02\x00" . pack('V', $makeLen) . pack('V', 50)
        . "\x12\x01\x03\x00\x01\x00\x00\x00" . pack('v', $orientation) . "\x00\x00"
        . "\x25\x88\x04\x00\x01\x00\x00\x00" . pack('V', 50 + strlen($makePadded))
        . "\x00\x00\x00\x00"
        . $makePadded
        . "\x01\x00"
        . "\x01\x00\x02\x00\x02\x00\x00\x00N\x00\x00\x00"
        . "\x00\x00\x00\x00";
    $payload = "Exif\x00\x00" . $tiff;
    return "\xFF\xD8\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpegBytes, 2);
};

$largeJpegBytes = $makeTestJpeg(2400, 1800, 75);
$largeExifJpegBytes = $embedExif($largeJpegBytes, 'SecretCam3XL', 1);
$repJpegBytes = $embedExif($makeTestJpeg(640, 360, 80), 'RepCam', 6);

$srcImgPath = $root . '/upload/2026/01/photo.jpg';
$repImgPath = $root . '/upload/2026/01/pwg_representative/vid.jpg';
file_put_contents($srcImgPath, $largeExifJpegBytes);
file_put_contents($repImgPath, $repJpegBytes);
touch($srcImgPath, 1700000005);
touch($repImgPath, 1700000005);

// 2. Real GD generation test: 3XLARGE quality capped at 75, real dimensions 2232x1674, EXIF stripped when show_exif=false.
$GLOBALS['trigger_change_calls'] = [];
$parsed3xl = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-3x.jpg', $cfg);
$res3xl = DerivativeGenerator::ensureGenerated(
    $parsed3xl,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::true($res3xl->generatedNow);
Assert::same('./_data/i/upload/2026/01/photo-3x.jpg', $res3xl->relPath);
$out3xlPath = $root . '/_data/i/upload/2026/01/photo-3x.jpg';
Assert::true(is_file($out3xlPath));
$dims3xl = getimagesize($out3xlPath);
Assert::same([2232, 1674, IMAGETYPE_JPEG], [$dims3xl[0], $dims3xl[1], $dims3xl[2]]);
Assert::notContains('SecretCam3XL', (string) file_get_contents($out3xlPath));
if (function_exists('exif_read_data')) {
    $exif3xl = @exif_read_data($out3xlPath, 'ANY_TAG', true);
    if (is_array($exif3xl)) {
        Assert::false(isset($exif3xl['IFD0']['Make']));
        Assert::false(isset($exif3xl['GPS']));
    }
}
$qCalls3xl = array_values(array_filter(
    $GLOBALS['trigger_change_calls'],
    static fn (array $c): bool => $c[0] === 'derivative_quality'
));
Assert::count(1, $qCalls3xl);
Assert::same(75, $qCalls3xl[0][1]); // 3XLARGE capped at 75!
Assert::same([], glob($root . '/_data/i/upload/2026/01/.tmp_*') ?: []);

// 3. Cache hit test: second call must NOT invoke GdImageAdapter!
$openedSpy = [];
$gdSpyFactory = static function (string $p) use (&$openedSpy): GdImageAdapter {
    $openedSpy[] = $p;
    return new GdImageAdapter($p);
};
$res3xlCached = DerivativeGenerator::ensureGenerated(
    $parsed3xl,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $gdSpyFactory
);
Assert::false($res3xlCached->generatedNow);
Assert::same([], $openedSpy);

// 4. trySwitchSource() test with real GD: generating medium cascades from cached 3xlarge (2232x1674) -> 792x594!
$openedSpy = [];
$parsedMe = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-me.jpg', $cfg);
$resMe = DerivativeGenerator::ensureGenerated(
    $parsedMe,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $gdSpyFactory
);
Assert::true($resMe->generatedNow);
Assert::count(1, $openedSpy);
Assert::contains('photo-3x.jpg', $openedSpy[0]);
$dimsMe = getimagesize($root . '/_data/i/upload/2026/01/photo-me.jpg');
Assert::same([792, 594, IMAGETYPE_JPEG], [$dimsMe[0], $dimsMe[1], $dimsMe[2]]);

// 5. pwg_representative rotation=0 guard with real GD: Orientation=6 EXIF on poster MUST NOT rotate poster (stays 144x81) or write DB!
$GLOBALS['db_updates'] = [];
$parsedRep = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/pwg_representative/vid-th.jpg', $cfg);
Assert::true($parsedRep->isRepresentativeSource);
$resRep = DerivativeGenerator::ensureGenerated(
    $parsedRep,
    ['id' => 9, 'path' => './upload/2026/01/vid.mp4', 'width' => 1920, 'height' => 1080, 'rotation' => null, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::true($resRep->generatedNow);
Assert::count(0, $GLOBALS['db_updates']);
$outRepPath = $root . '/_data/i/upload/2026/01/pwg_representative/vid-th.jpg';
$dimsRep = getimagesize($outRepPath);
Assert::same([144, 81, IMAGETYPE_JPEG], [$dimsRep[0], $dimsRep[1], $dimsRep[2]]); // Landscape, NOT rotated!
Assert::notContains('RepCam', (string) file_get_contents($outRepPath));

// 6. ISM-4.2: When $changes === 0 but EXIF stripping is required (show_exif=false / < threshold),
// real GD strip() executes and caches stripped derivative instead of leaking the raw original!
$tinyExifSrc = $root . '/upload/2026/01/tiny_exif.jpg';
file_put_contents($tinyExifSrc, $embedExif($makeTestJpeg(100, 80, 85), 'TinySecretCam', 1));
touch($tinyExifSrc, 1700000005);
$parsedCuTiny = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/tiny_exif-cu_s320x240.jpg', $cfg);
$resCuStripped = DerivativeGenerator::ensureGenerated(
    $parsedCuTiny,
    ['id' => 2, 'path' => './upload/2026/01/tiny_exif.jpg', 'width' => 100, 'height' => 80, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::false($resCuStripped->unchangedFallback);
Assert::true($resCuStripped->generatedNow);
Assert::same('./_data/i/upload/2026/01/tiny_exif-cu_s320x240.jpg', $resCuStripped->relPath);
$tinyOutPath = $root . '/_data/i/upload/2026/01/tiny_exif-cu_s320x240.jpg';
$tinyOutDims = getimagesize($tinyOutPath);
Assert::same([100, 80, IMAGETYPE_JPEG], [$tinyOutDims[0], $tinyOutDims[1], $tinyOutDims[2]]);
Assert::notContains('TinySecretCam', (string) file_get_contents($tinyOutPath));

// When show_exif=true, stripMetadata=false, and dSize >= threshold with $changes === 0, unchangedFallback applies.
$med200Src = $root . '/upload/2026/01/med_200.jpg';
file_put_contents($med200Src, $makeTestJpeg(200, 150, 85));
touch($med200Src, 1700000005);
$keepExifCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'show_exif' => true,
    'derivatives_strip_metadata_threshold' => 1000,
]);
$parsedCuMed = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/med_200-cu_s320x240.jpg', $keepExifCfg);
$resCuNoop = DerivativeGenerator::ensureGenerated(
    $parsedCuMed,
    ['id' => 3, 'path' => './upload/2026/01/med_200.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $keepExifCfg
);
Assert::true($resCuNoop->unchangedFallback);
Assert::false($resCuNoop->generatedNow);
Assert::same('./upload/2026/01/med_200.jpg', $resCuNoop->relPath);

// 7. ISM-4.1: Anchored suffix replacement in trySwitchSource() prevents cross-image poisoning,
// preserves parent folder names containing '-me', and enables IMG_CUSTOM cascading with real GD!
$poisonSrc = $root . '/upload/2026/01/photo-me.jpg';
file_put_contents($poisonSrc, $largeJpegBytes);
touch($poisonSrc, 1700000005);
$otherCached = $root . '/_data/i/upload/2026/01/photo-la-la.jpg';
file_put_contents($otherCached, $makeTestJpeg(800, 600, 75));
touch($otherCached, 1700000010);

$openedSpy = [];
$parsedPoisonTarget = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-me-me.jpg', $cfg);
$resPoison = DerivativeGenerator::ensureGenerated(
    $parsedPoisonTarget,
    ['id' => 22, 'path' => './upload/2026/01/photo-me.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $gdSpyFactory
);
Assert::true($resPoison->generatedNow);
Assert::notContains('photo-la-la.jpg', $openedSpy[0]);
Assert::contains('photo-me.jpg', $openedSpy[0]);
$poisonDims = getimagesize($root . '/_data/i/upload/2026/01/photo-me-me.jpg');
Assert::same([792, 594, IMAGETYPE_JPEG], [$poisonDims[0], $poisonDims[1], $poisonDims[2]]);

// Folder containing '-me' and real IMG_CUSTOM cascading from cached '-me':
mkdir($root . '/upload/2026/test-me', 0755, true);
mkdir($root . '/_data/i/upload/2026/test-me', 0755, true);
$dirSrc = $root . '/upload/2026/test-me/shot.jpg';
file_put_contents($dirSrc, $largeJpegBytes);
touch($dirSrc, 1700000005);

// Generate real shot-3x.jpg first
$parsedDir3x = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-3x.jpg', $cfg);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedDir3x,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
)->generatedNow);

$openedSpy = [];
$parsedDirMe = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-me.jpg', $cfg);
DerivativeGenerator::ensureGenerated(
    $parsedDirMe,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $gdSpyFactory
);
Assert::contains('test-me/shot-3x.jpg', $openedSpy[0]);
$dirMeDims = getimagesize($root . '/_data/i/upload/2026/test-me/shot-me.jpg');
Assert::same([792, 594, IMAGETYPE_JPEG], [$dirMeDims[0], $dirMeDims[1], $dirMeDims[2]]);

@unlink($root . '/_data/i/upload/2026/test-me/shot-3x.jpg');
$openedSpy = [];
$parsedDirCu = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-cu_s320x240.jpg', $cfg);
DerivativeGenerator::ensureGenerated(
    $parsedDirCu,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $gdSpyFactory
);
Assert::contains('test-me/shot-me.jpg', $openedSpy[0]);
$dirCuDims = getimagesize($root . '/_data/i/upload/2026/test-me/shot-cu_s320x240.jpg');
Assert::same([320, 240, IMAGETYPE_JPEG], [$dirCuDims[0], $dirCuDims[1], $dirCuDims[2]]);

// DerivativeResult explicit outcome inference on legacy calls
$resCached = new DerivativeResult('./_data/i/a.jpg', generatedNow: false);
Assert::same(DerivativeResult::OUTCOME_CACHED, $resCached->outcome);
$resGen = new DerivativeResult('./_data/i/a.jpg', generatedNow: true);
Assert::same(DerivativeResult::OUTCOME_GENERATED, $resGen->outcome);
$resFb = new DerivativeResult('./upload/a.jpg', generatedNow: false, unchangedFallback: true);
Assert::same(DerivativeResult::OUTCOME_SOURCE_FALLBACK, $resFb->outcome);

// 8. Custom derivative token formats (e exact square, 3-token crop) with real GD output + BUG-023 / SEC-007 rejections
$cuExact = new DerivativeParams(SizingParams::square(180));
$cuExactTokens = [];
$cuExact->add_url_tokens($cuExactTokens);
ImageStdParams::$custom[implode('_', $cuExactTokens)] = time();
$parsedExact = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-cu_e180.jpg', $cfg);
Assert::same(1.0, $parsedExact->params->sizing->max_crop);
$resExact = DerivativeGenerator::ensureGenerated(
    $parsedExact,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
);
Assert::true($resExact->generatedNow);
$exactDims = getimagesize($root . '/_data/i/upload/2026/test-me/shot-cu_e180.jpg');
Assert::same([180, 180, IMAGETYPE_JPEG], [$exactDims[0], $exactDims[1], $exactDims[2]]);

$cuCrop = new DerivativeParams(new SizingParams([600, 400], char_to_fraction('m'), [300, 200]));
$cuCropTokens = [];
$cuCrop->add_url_tokens($cuCropTokens);
$cropKey = implode('_', $cuCropTokens);
ImageStdParams::$custom[$cropKey] = time();
$parsedCrop = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-cu_' . $cropKey . '.jpg', $cfg);
Assert::same([600, 400], $parsedCrop->params->sizing->ideal_size);
$resCrop = DerivativeGenerator::ensureGenerated(
    $parsedCrop,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
);
Assert::true($resCrop->generatedNow);
$cropDims = getimagesize($root . '/_data/i/upload/2026/test-me/shot-cu_' . $cropKey . '.jpg');
Assert::same([533, 400, IMAGETYPE_JPEG], [$cropDims[0], $cropDims[1], $cropDims[2]]);

foreach ([
    './_data/i/upload/2026/01/img-me_extra.jpg',
    './_data/i/upload/2026/01/img-cu_s320x240_extra.jpg',
    './_data/i/upload/2026/01/img-cu_600x400.jpg',
    './_data/i/upload/2026/01/img-cu_600x400_Z_300x200.jpg',
    './_data/i/upload/2026/01/img-cu_300x200_m_400x400.jpg',
    './_data/i/upload/2026/01/img-cu_s0x200.jpg',
    './_data/i/upload/2026/01/no_dash.jpg',
] as $badDerivPath) {
    if (str_contains($badDerivPath, '-cu_')) {
        $k = substr(basename($badDerivPath, '.jpg'), strpos(basename($badDerivPath, '.jpg'), '-cu_') + 4);
        ImageStdParams::$custom[$k] = time();
    }
    Assert::exception(
        static fn () => DerivativeGenerator::parseRequestPath($badDerivPath, $cfg),
        HttpException::class,
        null,
        400
    );
}
Assert::exception(
    static fn () => DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-me.svg', $cfg),
    HttpException::class,
    '%a?%Disallowed extension%a?%',
    403
);

// 9. Real GD Watermark scaling + xrepeat/yrepeat tiling + sharpen + COI crop with pixel-level verification!
$wmFile = $root . '/upload/2026/wm.png';
$imWmBig = imagecreatetruecolor(300, 200);
imagefilledrectangle($imWmBig, 0, 0, 299, 199, imagecolorallocate($imWmBig, 20, 230, 20));
imagepng($imWmBig, $wmFile);

// 400x200 solid red source so green watermark effect and square COI crop (400x200 -> 200x200 -> 120x120) are verifiable
$wmSrcPath = $root . '/upload/2026/test-me/shot_wm.jpg';
file_put_contents($wmSrcPath, $makeTestJpeg(400, 200, 90));
touch($wmSrcPath, 1700000005);

$wmParams = ImageStdParams::get_watermark();
$wmParams->file = 'upload/2026/wm.png';
$wmParams->min_size = [100, 100];
$wmParams->xrepeat = 1;
$wmParams->yrepeat = 1;
$wmParams->opacity = 80;
$pSq = ImageStdParams::get_by_type(IMG_SQUARE);
$pSq->sharpen = 15.0;
$pSq->use_watermark = true;

$parsedWmSq = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot_wm-sq.jpg', $cfg);
$wmRes = DerivativeGenerator::ensureGenerated(
    $parsedWmSq,
    ['id' => 24, 'path' => './upload/2026/test-me/shot_wm.jpg', 'width' => 400, 'height' => 200, 'rotation' => 0, 'coi' => 'abmn'],
    $root . '/',
    $cfg
);
Assert::true($wmRes->generatedNow);
$wmSqOut = $root . '/_data/i/upload/2026/test-me/shot_wm-sq.jpg';
$wmSqDims = getimagesize($wmSqOut);
Assert::same([120, 120, IMAGETYPE_JPEG], [$wmSqDims[0], $wmSqDims[1], $wmSqDims[2]]);
$reloadedWmSq = imagecreatefromjpeg($wmSqOut);
Assert::type(\GdImage::class, $reloadedWmSq);
// Watermark was downscaled from 300x200 to 120x80 centered at (0, 20) -> center (60, 60) is green-tinted, top strip (60, 5) is red!
$wmSqCenter = imagecolorsforindex($reloadedWmSq, (int) imagecolorat($reloadedWmSq, 60, 60));
$wmSqTop = imagecolorsforindex($reloadedWmSq, (int) imagecolorat($reloadedWmSq, 60, 5));
Assert::true($wmSqCenter['green'] > 140 && $wmSqCenter['red'] < 90);
Assert::true($wmSqTop['red'] > 160 && $wmSqTop['green'] < 70);

// Real tiled watermark on IMG_MEDIUM (792x594) with small 60x40 green watermark PNG -> verifies tile pixels!
$wmSmallFile = $root . '/upload/2026/wm_small.png';
$imWmSmall = imagecreatetruecolor(60, 40);
imagefilledrectangle($imWmSmall, 0, 0, 59, 39, imagecolorallocate($imWmSmall, 20, 230, 20));
imagepng($imWmSmall, $wmSmallFile);
$wmParams->file = 'upload/2026/wm_small.png';
$wmParams->xrepeat = 1;
$wmParams->yrepeat = 1;
$wmParams->xpos = 50;
$wmParams->ypos = 50;
$wmParams->opacity = 80;
$pMe = ImageStdParams::get_by_type(IMG_MEDIUM);
$pMe->use_watermark = true;

$wmTileSrc = $root . '/upload/2026/test-me/shot_tile.jpg';
file_put_contents($wmTileSrc, $makeTestJpeg(1200, 900, 85));
touch($wmTileSrc, 1700000005);
$wmTileRes = DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot_tile-me.jpg', $cfg),
    ['id' => 25, 'path' => './upload/2026/test-me/shot_tile.jpg', 'width' => 1200, 'height' => 900, 'rotation' => 0],
    $root . '/',
    $cfg
);
Assert::true($wmTileRes->generatedNow);
$wmTileOut = $root . '/_data/i/upload/2026/test-me/shot_tile-me.jpg';
$wmTileDims = getimagesize($wmTileOut);
Assert::same([792, 594, IMAGETYPE_JPEG], [$wmTileDims[0], $wmTileDims[1], $wmTileDims[2]]);
$reloadedTile = imagecreatefromjpeg($wmTileOut);
Assert::type(\GdImage::class, $reloadedTile);
// Center (x=366..426, y=277..317) AND tile (+90, +70 -> 456..516, 347..387) must both be green-tinted; corner (10,10) stays red!
$tileCenterPx = imagecolorsforindex($reloadedTile, (int) imagecolorat($reloadedTile, 396, 297));
$tileOffsetPx = imagecolorsforindex($reloadedTile, (int) imagecolorat($reloadedTile, 486, 367));
$tileCornerPx = imagecolorsforindex($reloadedTile, (int) imagecolorat($reloadedTile, 10, 10));
Assert::true($tileCenterPx['green'] > 140);
Assert::true($tileOffsetPx['green'] > 140);
Assert::true($tileCornerPx['red'] > 160 && $tileCornerPx['green'] < 70);

// Reset watermark & square sharpen for subsequent tests
$wmParams->file = '';
$pSq->use_watermark = false;
$pSq->sharpen = 0.0;
$pMe->use_watermark = false;

// 10. Intermediate source fallback when opening cached intermediate throws (lines 321-336)
$badInterm = $root . '/_data/i/upload/2026/test-me/shot-xl.jpg';
file_put_contents($badInterm, 'CORRUPT_XL');
touch($badInterm, time() + 5);
@unlink($root . '/_data/i/upload/2026/test-me/shot-sm.jpg');
$parsedSmFallback = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-sm.jpg', $cfg);
$smFallbackRes = DerivativeGenerator::ensureGenerated(
    $parsedSmFallback,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::true($smFallbackRes->generatedNow);
$smFallbackDims = getimagesize($root . '/_data/i/upload/2026/test-me/shot-sm.jpg');
Assert::same([576, 432, IMAGETYPE_JPEG], [$smFallbackDims[0], $smFallbackDims[1], $smFallbackDims[2]]);

// 11. SEC-007: Decompression bomb exceeding maxSourcePixels throws 422
$tinyBudgetCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_max_source_pixels' => 1000,
]);
@unlink($root . '/_data/i/upload/2026/test-me/shot-th.jpg');
$parsedBomb = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-th.jpg', $tinyBudgetCfg);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedBomb,
        ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
        $root . '/',
        $tinyBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// 12. SEC-009 & BUG-024: Real JPEG with TIFF/EXIF IFD0 Orientation=2 + Make tag triggers horizontal flip AND cached EXIF leak regeneration!
$jpegBytes = $makeTestJpeg(200, 150, 85, quadrants: true);
$tiffOrient2 = "II\x2a\x00\x08\x00\x00\x00"
    . "\x02\x00"
    . "\x0f\x01\x02\x00\x04\x00\x00\x00\x26\x00\x00\x00"
    . "\x12\x01\x03\x00\x01\x00\x00\x00\x02\x00\x00\x00"
    . "\x00\x00\x00\x00"
    . "Cam\x00";
$exifPayload2 = "Exif\x00\x00" . $tiffOrient2;
$exifJpgBytes = "\xFF\xD8\xFF\xE1" . pack('n', strlen($exifPayload2) + 2) . $exifPayload2 . substr($jpegBytes, 2);

$exifSrc = $root . '/upload/2026/exif_orient2.jpg';
file_put_contents($exifSrc, $exifJpgBytes);
touch($exifSrc, 1700000005);

$staleExifDeriv = $root . '/_data/i/upload/2026/exif_orient2-th.jpg';
file_put_contents($staleExifDeriv, $exifJpgBytes);
touch($staleExifDeriv, time() + 10);

$stripForceCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_strip_metadata' => true,
]);
$parsedExif = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/exif_orient2-th.jpg', $stripForceCfg);
$regenRes = DerivativeGenerator::ensureGenerated(
    $parsedExif,
    ['id' => 99, 'path' => './upload/2026/exif_orient2.jpg', 'width' => null, 'height' => null, 'coi' => null],
    $root . '/',
    $stripForceCfg
);
Assert::true($regenRes->generatedNow);
$o2Dims = getimagesize($staleExifDeriv);
Assert::same([144, 108, IMAGETYPE_JPEG], [$o2Dims[0], $o2Dims[1], $o2Dims[2]]);
// Orientation=2 flipped horizontally: original TR green is now TL!
$o2Gd = imagecreatefromjpeg($staleExifDeriv);
Assert::type(\GdImage::class, $o2Gd);
$o2Tl = imagecolorsforindex($o2Gd, (int) imagecolorat($o2Gd, 15, 15));
Assert::true($o2Tl['green'] > 160 && $o2Tl['red'] < 70);
if (function_exists('exif_read_data')) {
    $afterExif = @exif_read_data($staleExifDeriv, 'IFD0', true);
    Assert::false(isset($afterExif['IFD0']['Make']));
}

// 13. BUG-024: Mirrored EXIF Orientations 4 (flip v), 5 (270+h), 7 (90+h), and 1 (pwg_image::get_rotation_angle + single_update + rotate) with real GD!
$GLOBALS['db_updates'] = [];
foreach ([4, 5, 7, 1] as $orientCode) {
    $tiffO = "II\x2a\x00\x08\x00\x00\x00\x01\x00"
        . "\x12\x01\x03\x00\x01\x00\x00\x00" . pack('v', $orientCode) . "\x00\x00"
        . "\x00\x00\x00\x00";
    $payloadO = "Exif\x00\x00" . $tiffO;
    $bytesO = "\xFF\xD8\xFF\xE1" . pack('n', strlen($payloadO) + 2) . $payloadO . substr($jpegBytes, 2);
    $srcO = $root . '/upload/2026/orient_' . $orientCode . '.jpg';
    file_put_contents($srcO, $bytesO);
    $parsedO = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/orient_' . $orientCode . '-th.jpg', $cfg);
    $resO = DerivativeGenerator::ensureGenerated(
        $parsedO,
        ['id' => 200 + $orientCode, 'path' => './upload/2026/orient_' . $orientCode . '.jpg', 'width' => 200, 'height' => 150, 'coi' => null],
        $root . '/',
        $cfg
    );
    Assert::true($resO->generatedNow);
    $dimsO = getimagesize($root . '/_data/i/upload/2026/orient_' . $orientCode . '-th.jpg');
    if (in_array($orientCode, [5, 7, 1], true)) {
        // 5/7 rotate 270/90 deg, and 1 uses pwg_image::$stubRotationAngle=270 -> portrait 108x144
        Assert::same([108, 144, IMAGETYPE_JPEG], [$dimsO[0], $dimsO[1], $dimsO[2]]);
    } else {
        Assert::same([144, 108, IMAGETYPE_JPEG], [$dimsO[0], $dimsO[1], $dimsO[2]]);
    }
}
Assert::true(count($GLOBALS['db_updates']) >= 1);

// 14. Representative source derivative + mkgetdir() helper + trySwitchSource with rotation=1 and IMG_SQUARE (real GD)
if (!function_exists('mkgetdir')) {
    define('MKGETDIR_DEFAULT', 7);
    define('MKGETDIR_DIE_ON_ERROR', 4);
    function mkgetdir(string $d, int $flags = 7): bool { return is_dir($d) || @mkdir($d, 0755, true); }
}
mkdir($root . '/upload/2026/pwg_representative', 0755, true);
file_put_contents($root . '/upload/2026/pwg_representative/clip.jpg', $jpegBytes);
$parsedRepD = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/pwg_representative/clip-sq.jpg', $cfg);
$resRepD = DerivativeGenerator::ensureGenerated(
    $parsedRepD,
    ['id' => 301, 'path' => './upload/2026/clip.mp4', 'representative_ext' => 'jpg', 'width' => 1920, 'height' => 1080],
    $root . '/',
    $cfg
);
Assert::true($resRepD->generatedNow);
$repSqDims = getimagesize($root . '/_data/i/upload/2026/pwg_representative/clip-sq.jpg');
Assert::same([120, 120, IMAGETYPE_JPEG], [$repSqDims[0], $repSqDims[1], $repSqDims[2]]);

// trySwitchSource with rotation=1 (270 deg) + IMG_SQUARE candidate check using real GD -xl intermediate
$keepExifCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'show_exif' => true,
    'piwigo_privacy_strip_metadata' => false,
    'derivatives_strip_metadata_threshold' => 0,
]);
file_put_contents($root . '/upload/2026/test-me/rot_big.jpg', $largeJpegBytes);
touch($root . '/upload/2026/test-me/rot_big.jpg', 1700000005);
// Generate real rot_big-xl.jpg first (with rotation=1 -> 918x1224)
$parsedRotXl = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/rot_big-xl.jpg', $keepExifCfg);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedRotXl,
    ['id' => 302, 'path' => './upload/2026/test-me/rot_big.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 1, 'coi' => null],
    $root . '/',
    $keepExifCfg
)->generatedNow);

$parsedRotSq = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/rot_big-sq.jpg', $keepExifCfg);
$resRotSq = DerivativeGenerator::ensureGenerated(
    $parsedRotSq,
    ['id' => 302, 'path' => './upload/2026/test-me/rot_big.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 1, 'coi' => null],
    $root . '/',
    $keepExifCfg
);
Assert::true($resRotSq->generatedNow);
$rotSqDims = getimagesize($root . '/_data/i/upload/2026/test-me/rot_big-sq.jpg');
Assert::same([120, 120, IMAGETYPE_JPEG], [$rotSqDims[0], $rotSqDims[1], $rotSqDims[2]]);
// Second call under $keepExifCfg (show_exif=true, stripMetadata=false) hits cachedFileLeaksExif() L910
Assert::false(DerivativeGenerator::ensureGenerated(
    $parsedRotSq,
    ['id' => 302, 'path' => './upload/2026/test-me/rot_big.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 1, 'coi' => null],
    $root . '/',
    $keepExifCfg
)->generatedNow);

// 15. Remaining parseRequestPath error branches, trigger_change quality filter on 3XL, ../upload source resolution, and non-switched open failure
$cuTiny = new DerivativeParams(SizingParams::classic(10, 10));
$cuTinyTok = [];
$cuTiny->add_url_tokens($cuTinyTok);
ImageStdParams::$custom[implode('_', $cuTinyTok)] = time();

foreach ([
    './upload/2026/not_in_deriv_dir.jpg',
    './_data/i/upload/2026/missing_ext',
    './_data/i/upload/2026/empty_suffix-.jpg',
    './_data/i/upload/2026/unknown-zz.jpg',
    './_data/i/upload/2026/empty_custom-cu.jpg',
    './_data/i/upload/2026/tiny-cu_s10.jpg',
] as $badP) {
    Assert::exception(
        static fn () => DerivativeGenerator::parseRequestPath($badP, $cfg),
        HttpException::class,
        null,
        400
    );
}

$extSub = create_test_temp_dir('pwg_dg_parent_');
mkdir($extSub . '/piwigo/upload', 0755, true);
mkdir($extSub . '/piwigo/galleries', 0755, true);
mkdir($extSub . '/piwigo/_data/tmp', 0755, true);
mkdir($extSub . '/upload/2026', 0755, true);
file_put_contents($extSub . '/upload/2026/parent_3x.jpg', $largeJpegBytes);

$parent3xCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'upload_dir' => '../upload',
    'show_exif' => true,
    'piwigo_privacy_strip_metadata' => false,
    'derivatives_strip_metadata_threshold' => 0,
]);
$GLOBALS['override_derivative_quality'] = 72;
$parsedParent3x = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/parent_3x-3x.jpg', $parent3xCfg);
$resParent3x = DerivativeGenerator::ensureGenerated(
    $parsedParent3x,
    ['id' => 401, 'path' => '../upload/2026/parent_3x.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
    $extSub . '/piwigo/',
    $parent3xCfg
);
$GLOBALS['override_derivative_quality'] = null;
Assert::true($resParent3x->generatedNow);
$p3xDims = getimagesize($extSub . '/piwigo/_data/i/upload/2026/parent_3x-3x.jpg');
Assert::same([2232, 1674, IMAGETYPE_JPEG], [$p3xDims[0], $p3xDims[1], $p3xDims[2]]);

// Direct open failure when switched === null rethrows cleanly (line 325)
@unlink($extSub . '/piwigo/_data/i/upload/2026/parent_3x-3x.jpg');
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedParent3x,
        ['id' => 401, 'path' => '../upload/2026/parent_3x.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0, 'coi' => null],
        $extSub . '/piwigo/',
        $parent3xCfg,
        static function (string $p): pwg_image { throw new \RuntimeException('Open fail'); }
    ),
    \RuntimeException::class,
    'Open fail'
);

// 16. SEC-014: Empty or dot-prefixed source stems MUST reject 400
foreach ([
    './_data/i/themes/default/-me.png',
    './_data/i/themes/default/.secret-me.png',
    './_data/i/upload/2026/-th.jpg',
    './_data/i/upload/2026/.hidden-th.jpg',
] as $dotStemDeriv) {
    Assert::exception(
        static fn () => DerivativeGenerator::parseRequestPath($dotStemDeriv, $cfg),
        HttpException::class,
        null,
        400
    );
}

// 17. SEC-015: writeAndPromoteTemp() fails closed (500) on false return, 0-byte write, or exception,
// never serves stale/EXIF-leaking cached files, and leaves zero orphan .tmp_* files!
$sec15Src = $root . '/upload/2026/sec15.jpg';
file_put_contents($sec15Src, $exifJpgBytes);
touch($sec15Src, 1700000005);
$sec15Deriv = $root . '/_data/i/upload/2026/sec15-th.jpg';
file_put_contents($sec15Deriv, $exifJpgBytes);
touch($sec15Deriv, time() + 10);
$parsedSec15 = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sec15-th.jpg', $stripForceCfg);

Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedSec15,
        ['id' => 501, 'path' => './upload/2026/sec15.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg,
        static fn (string $p): object => new class($p) extends pwg_image {
            public function write(string $path): bool
            {
                file_put_contents($path, 'PARTIAL');
                return false;
            }
        }
    ),
    HttpException::class,
    '%a?%Failed to write derivative%a?%',
    500
);
Assert::same([], glob($root . '/_data/i/upload/2026/.tmp_*') ?: []);

Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedSec15,
        ['id' => 501, 'path' => './upload/2026/sec15.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg,
        static fn (string $p): object => new class($p) extends pwg_image {
            public function write(string $path): bool
            {
                file_put_contents($path, '');
                return true;
            }
        }
    ),
    HttpException::class,
    '%a?%Failed to write derivative%a?%',
    500
);
Assert::same([], glob($root . '/_data/i/upload/2026/.tmp_*') ?: []);

Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedSec15,
        ['id' => 501, 'path' => './upload/2026/sec15.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg,
        static fn (string $p): object => new class($p) extends pwg_image {
            public function write(string $path): bool
            {
                file_put_contents($path, 'ORPHAN_PARTIAL');
                throw new \RuntimeException('Disk full mid-write');
            }
        }
    ),
    \RuntimeException::class,
    'Disk full mid-write'
);
Assert::same([], glob($root . '/_data/i/upload/2026/.tmp_*') ?: []);

// 18. SEC-016: Comprehensive cached metadata detection (JPEG XMP, IPTC APP13, non-GD COM, IFD0 Artist; PNG tEXt/eXIf; WebP EXIF/XMP)
$cleanGdJpgSrc = $root . '/upload/2026/meta_test.jpg';
file_put_contents($cleanGdJpgSrc, $jpegBytes);
touch($cleanGdJpgSrc, 1700000005);
$parsedMetaJpg = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/meta_test-th.jpg', $stripForceCfg);
$metaDerivPath = $root . '/_data/i/upload/2026/meta_test-th.jpg';

$xmpPayload = "http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta>GPS:37.77,-122.41</x:xmpmeta>";
$xmpJpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen($xmpPayload) + 2) . $xmpPayload . substr($jpegBytes, 2);

$iptcPayload = "Photoshop 3.0\x008BIM\x04\x04\x00\x00\x00\x00";
$iptcJpg = "\xFF\xD8\xFF\xED" . pack('n', strlen($iptcPayload) + 2) . $iptcPayload . substr($jpegBytes, 2);

$comPayload = 'Secret photographer GPS note';
$comJpg = "\xFF\xD8\xFF\xFE" . pack('n', strlen($comPayload) + 2) . $comPayload . substr($jpegBytes, 2);

$artistTiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00"
    . "\x3b\x01\x02\x00\x06\x00\x00\x00\x1a\x00\x00\x00"
    . "\x00\x00\x00\x00"
    . "Alice\x00";
$artistPayload = "Exif\x00\x00" . $artistTiff;
$artistJpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen($artistPayload) + 2) . $artistPayload . substr($jpegBytes, 2);

foreach ([$xmpJpg, $iptcJpg, $comJpg, $artistJpg] as $leakingJpg) {
    file_put_contents($metaDerivPath, $leakingJpg);
    touch($metaDerivPath, time() + 10);
    $resMeta = DerivativeGenerator::ensureGenerated(
        $parsedMetaJpg,
        ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    );
    Assert::true($resMeta->generatedNow);
}
$resMetaCached = DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
);
Assert::false($resMetaCached->generatedNow);

// PNG tEXt and eXIf chunk detection & regeneration
$pngIm = imagecreatetruecolor(80, 60);
ob_start();
imagepng($pngIm);
$cleanPngBytes = (string) ob_get_clean();
$makePngChunk = static function (string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
};
$pngWithText = substr($cleanPngBytes, 0, -12) . $makePngChunk('tEXt', "Author\x00SecretAuthor") . substr($cleanPngBytes, -12);
$pngWithExif = substr($cleanPngBytes, 0, -12) . $makePngChunk('eXIf', "MM\x00\x2a\x00\x00\x00\x08") . substr($cleanPngBytes, -12);

$pngSrcPath = $root . '/upload/2026/meta_png.png';
file_put_contents($pngSrcPath, $pngWithText);
touch($pngSrcPath, 1700000005);
$parsedMetaPng = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/meta_png-th.png', $stripForceCfg);
$metaPngDeriv = $root . '/_data/i/upload/2026/meta_png-th.png';

foreach ([$pngWithText, $pngWithExif] as $leakingPng) {
    file_put_contents($metaPngDeriv, $leakingPng);
    touch($metaPngDeriv, time() + 10);
    $resPng = DerivativeGenerator::ensureGenerated(
        $parsedMetaPng,
        ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    );
    Assert::true($resPng->generatedNow);
    Assert::notContains('SecretAuthor', (string) file_get_contents($metaPngDeriv));
}
$resPngCached = DerivativeGenerator::ensureGenerated(
    $parsedMetaPng,
    ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
);
Assert::false($resPngCached->generatedNow);

// WebP EXIF and XMP chunk detection & regeneration
if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')) {
    ob_start();
    imagewebp($pngIm, null, 80);
    $cleanWebpBytes = (string) ob_get_clean();
    $appendWebpChunk = static function (string $webp, string $fourCc, string $payload): string {
        $pad = (strlen($payload) & 1) === 1 ? "\x00" : '';
        $chunk = $fourCc . pack('V', strlen($payload)) . $payload . $pad;
        $body = substr($webp, 8) . $chunk;
        return 'RIFF' . pack('V', strlen($body)) . $body;
    };
    $webpWithExif = $appendWebpChunk($cleanWebpBytes, 'EXIF', "Exif\x00\x00SecretWebp");
    $webpWithXmp = $appendWebpChunk($cleanWebpBytes, 'XMP ', '<x:xmpmeta>SecretXmp</x:xmpmeta>');

    $webpSrcPath = $root . '/upload/2026/meta_webp.webp';
    file_put_contents($webpSrcPath, $cleanWebpBytes);
    touch($webpSrcPath, 1700000005);
    $parsedMetaWebp = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/meta_webp-th.webp', $stripForceCfg);
    $metaWebpDeriv = $root . '/_data/i/upload/2026/meta_webp-th.webp';

    foreach ([$webpWithExif, $webpWithXmp] as $leakingWebp) {
        file_put_contents($metaWebpDeriv, $leakingWebp);
        touch($metaWebpDeriv, time() + 10);
        $resWebpMeta = DerivativeGenerator::ensureGenerated(
            $parsedMetaWebp,
            ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
            $root . '/',
            $stripForceCfg
        );
        Assert::true($resWebpMeta->generatedNow);
    }
    $resWebpCached = DerivativeGenerator::ensureGenerated(
        $parsedMetaWebp,
        ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    );
    Assert::false($resWebpCached->generatedNow);
}

// 19. SEC-016: ensureStrippedOriginal() enforces SAFE_RASTER_EXTS, pixel budget, and applies EXIF orientation (Orientation=6 200x100 -> 100x200)
foreach (['./upload/2026/vector.svg', './upload/2026/page.html'] as $unsafeStripRel) {
    $badStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
        $unsafeStripRel,
        './_data/i/upload/2026/' . basename($unsafeStripRel) . '-stripped',
        ['id' => 610, 'path' => $unsafeStripRel],
        false
    );
    Assert::notNull($badStripMedia->parsedDerivative);
    Assert::exception(
        static fn () => DerivativeGenerator::ensureStrippedOriginal(
            $badStripMedia->parsedDerivative,
            ['id' => 610, 'path' => $unsafeStripRel],
            $root . '/',
            $stripForceCfg
        ),
        HttpException::class,
        '%a?%Disallowed extension%a?%',
        403
    );
}

// ensureStrippedOriginal() pixel budget rejection on oversized real JPEG (200x150 = 30,000 > 10,000)
$diskOverBudgetCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_max_source_pixels' => 10000,
    'piwigo_privacy_strip_metadata' => true,
    'picture_ext' => ['jpg', 'png', 'gif', 'webp'],
]);
$overStripSrc = $root . '/upload/2026/strip_over.jpg';
file_put_contents($overStripSrc, $jpegBytes);
$overStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/strip_over.jpg',
    './_data/i/upload/2026/strip_over-stripped.jpg',
    ['id' => 612, 'path' => './upload/2026/strip_over.jpg', 'width' => 50, 'height' => 50],
    false
);
Assert::notNull($overStripMedia->parsedDerivative);
Assert::exception(
    static fn () => DerivativeGenerator::ensureStrippedOriginal(
        $overStripMedia->parsedDerivative,
        ['id' => 612, 'path' => './upload/2026/strip_over.jpg', 'width' => 50, 'height' => 50],
        $root . '/',
        $diskOverBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// Landscape 200x100 JPEG with EXIF Orientation=6 (90° CW -> rotation code 1 = 270° CCW in GD) + Make="SecretCam"
$landIm = imagecreatetruecolor(200, 100);
ob_start();
imagejpeg($landIm, null, 85);
$landJpg = (string) ob_get_clean();
$tiffOrient6 = "II\x2a\x00\x08\x00\x00\x00\x02\x00"
    . "\x0f\x01\x02\x00\x0a\x00\x00\x00\x26\x00\x00\x00"
    . "\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"
    . "\x00\x00\x00\x00"
    . "SecretCam\x00";
$orient6Payload = "Exif\x00\x00" . $tiffOrient6;
$orient6Jpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen($orient6Payload) + 2) . $orient6Payload . substr($landJpg, 2);

$orient6Path = $root . '/upload/2026/small_orient6.jpg';
file_put_contents($orient6Path, $orient6Jpg);
touch($orient6Path, 1700000005);

$stripMediaO6 = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/small_orient6.jpg',
    './_data/i/upload/2026/small_orient6-stripped.jpg',
    ['id' => 611, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1],
    false
);
Assert::notNull($stripMediaO6->parsedDerivative);
$resStripO6 = DerivativeGenerator::ensureStrippedOriginal(
    $stripMediaO6->parsedDerivative,
    ['id' => 611, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1],
    $root . '/',
    $stripForceCfg
);
Assert::true($resStripO6->generatedNow);
$strippedO6Full = $root . '/_data/i/upload/2026/small_orient6-stripped.jpg';
$o6Dims = getimagesize($strippedO6Full);
Assert::same([100, 200, IMAGETYPE_JPEG], [$o6Dims[0], $o6Dims[1], $o6Dims[2]]);
Assert::notContains('SecretCam', (string) file_get_contents($strippedO6Full));

file_put_contents($strippedO6Full, $xmpJpg);
touch($strippedO6Full, time() + 10);
$resStripO6Regen = DerivativeGenerator::ensureStrippedOriginal(
    $stripMediaO6->parsedDerivative,
    ['id' => 611, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1],
    $root . '/',
    $stripForceCfg
);
Assert::true($resStripO6Regen->generatedNow);

// 20. SEC-017: Fail-closed 422 on unknown/corrupt headers, disk dims exceeding budget despite smaller DB dims,
// representative isRepresentativeSource propagation, animated GIF/WebP frame budgets, and Imagick::pingImage() subprocess!
$corruptHeicCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'picture_ext' => ['jpg', 'png', 'gif', 'webp', 'heic'],
]);
$corruptSrc = $root . '/upload/2026/unreadable.heic';
file_put_contents($corruptSrc, 'NOT_A_VALID_HEIC_HEADER');
$parsedCorrupt = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/unreadable-th.heic', $corruptHeicCfg);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedCorrupt,
        ['id' => 701, 'path' => './upload/2026/unreadable.heic', 'width' => null, 'height' => null],
        $root . '/',
        $corruptHeicCfg
    ),
    HttpException::class,
    '%a?%Unable to determine source image dimensions%a?%',
    422
);

$diskMismatchSrc = $root . '/upload/2026/disk_big.jpg';
file_put_contents($diskMismatchSrc, $jpegBytes); // Real 200x150 = 30,000 px
$parsedDiskMismatch = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/disk_big-th.jpg', $diskOverBudgetCfg);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedDiskMismatch,
        ['id' => 702, 'path' => './upload/2026/disk_big.jpg', 'width' => 50, 'height' => 50, 'rotation' => 0],
        $root . '/',
        $diskOverBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

$repStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/pwg_representative/clip.jpg',
    './_data/i/upload/2026/pwg_representative/clip-stripped.jpg',
    ['id' => 703, 'path' => './upload/2026/clip.tif', 'width' => 50, 'height' => 50],
    false,
    false,
    false,
    true
);
Assert::notNull($repStripMedia->parsedDerivative);
Assert::true($repStripMedia->parsedDerivative->isRepresentativeSource);
Assert::exception(
    static fn () => DerivativeGenerator::ensureStrippedOriginal(
        $repStripMedia->parsedDerivative,
        ['id' => 703, 'path' => './upload/2026/clip.tif', 'width' => 50, 'height' => 50],
        $root . '/',
        $diskOverBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// Multi-frame animated GIF budget enforcement (20x20 per frame = 400 px, 10 frames = 4000 px > 2000 limit!)
$makeAnimGif = static function (int $w, int $h, int $frames): string {
    $im = imagecreate($w, $h);
    Assert::type(\GdImage::class, $im);
    $bg = imagecolorallocate($im, 10, 40, 200);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
    ob_start();
    imagegif($im);
    $single = (string) ob_get_clean();
    $packed = ord($single[10]);
    $gctSize = (($packed & 0x80) !== 0) ? 3 * (1 << (($packed & 0x07) + 1)) : 0;
    $descPos = 13 + $gctSize;
    $header = substr($single, 0, $descPos);
    $frameBlock = substr($single, $descPos, -1); // excludes trailing 0x3B
    $gif = $header;
    for ($f = 0; $f < $frames; $f++) {
        $gif .= "\x21\xF9\x04\x04\x0A\x00\x00\x00" . $frameBlock;
    }
    return $gif . "\x3B";
};
$animBudgetCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_max_source_pixels' => 2000,
    'picture_ext' => ['jpg', 'png', 'gif', 'webp'],
]);
$animGifBig = $root . '/upload/2026/anim_big.gif';
file_put_contents($animGifBig, $makeAnimGif(20, 20, 10));
$parsedAnimGifBig = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_big-th.gif', $animBudgetCfg);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedAnimGifBig,
        ['id' => 704, 'path' => './upload/2026/anim_big.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
        $root . '/',
        $animBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// Animated GIF also rejected in ensureStrippedOriginal()!
$animStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/anim_big.gif',
    './_data/i/upload/2026/anim_big-stripped.gif',
    ['id' => 704, 'path' => './upload/2026/anim_big.gif', 'width' => 20, 'height' => 20],
    false
);
Assert::notNull($animStripMedia->parsedDerivative);
Assert::exception(
    static fn () => DerivativeGenerator::ensureStrippedOriginal(
        $animStripMedia->parsedDerivative,
        ['id' => 704, 'path' => './upload/2026/anim_big.gif', 'width' => 20, 'height' => 20],
        $root . '/',
        $animBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// Small 2-frame GIF (20x20x2 = 800 <= 2000) passes budget check with real GD
$animGifOk = $root . '/upload/2026/anim_ok.gif';
file_put_contents($animGifOk, $makeAnimGif(20, 20, 2));
$parsedAnimGifOk = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_ok-th.gif', $animBudgetCfg);
$resAnimGifOk = DerivativeGenerator::ensureGenerated(
    $parsedAnimGifOk,
    ['id' => 705, 'path' => './upload/2026/anim_ok.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $animBudgetCfg
);
Assert::true($resAnimGifOk->generatedNow);
$gifOkDims = getimagesize($root . '/_data/i/upload/2026/anim_ok-th.gif');
Assert::same([20, 20, IMAGETYPE_GIF], [$gifOkDims[0], $gifOkDims[1], $gifOkDims[2]]);

// Multi-frame animated WebP (ANMF chunks exceeding pixel budget: 80x60 = 4800 px x 3 frames = 14400 > 10000)
if (function_exists('imagewebp')) {
    ob_start();
    imagewebp($pngIm, null, 80);
    $baseWebp = (string) ob_get_clean();
    $anmfChunk = 'ANMF' . pack('V', 4) . "\x00\x00\x00\x00";
    $animWebpBody = substr($baseWebp, 8) . $anmfChunk . $anmfChunk . $anmfChunk;
    $animWebp = 'RIFF' . pack('V', strlen($animWebpBody)) . $animWebpBody;
    $animWebpPath = $root . '/upload/2026/anim_big.webp';
    file_put_contents($animWebpPath, $animWebp);
    $parsedAnimWebp = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_big-th.webp', $diskOverBudgetCfg);
    Assert::exception(
        static fn () => DerivativeGenerator::ensureGenerated(
            $parsedAnimWebp,
            ['id' => 706, 'path' => './upload/2026/anim_big.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
            $root . '/',
            $diskOverBudgetCfg
        ),
        HttpException::class,
        '%a?%exceed safety limit%a?%',
        422
    );
}

// Subprocess test verifying Imagick::pingImage() multi-frame + HEIC pixel budget enforcement
if (!class_exists(\Imagick::class, false)) {
    $imScript = $root . '/_data/tmp/imagick_budget_test.php';
    $autoloadExport = var_export(realpath(__DIR__ . '/../include/autoload.php'), true);
    $rootExport = var_export($root . '/', true);
    file_put_contents($imScript, <<<PHP
<?php
declare(strict_types=1);
require_once {$autoloadExport};
define('IMG_THUMB', 'thumb');
define('IMG_CUSTOM', 'custom');
function derivative_to_url(string \$t): string { return substr(\$t, 0, 2); }
final class SizingParams {
    public function __construct(public array \$ideal_size, public float \$max_crop = 0.0, public ?array \$min_size = null) {}
    public static function classic(int \$w, int \$h): self { return new self([\$w, \$h]); }
}
final class DerivativeParams {
    public string \$type = IMG_THUMB;
    public int \$last_mod_time = 0;
    public bool \$use_watermark = false;
    public float \$sharpen = 0.0;
    public function __construct(public SizingParams \$sizing) {}
}
final class ImageStdParams {
    public static array \$custom = [];
    public static int \$quality = 95;
    public static function get_defined_type_map(): array { return [IMG_THUMB => new DerivativeParams(SizingParams::classic(144, 144))]; }
}

class Imagick {
    public static int \$w = 1000;
    public static int \$h = 1000;
    public static int \$frames = 5;
    public static string \$mode = 'ok';
    public function pingImage(string \$p): bool {
        if (self::\$mode === 'throw') { throw new \RuntimeException('ping fail'); }
        return self::\$mode === 'ok';
    }
    public function getImageWidth(): int { return self::\$w; }
    public function getImageHeight(): int { return self::\$h; }
    public function getNumberImages(): int { return self::\$frames; }
    public function clear(): bool { return true; }
}

\$cfg = PiwigoPrivacy\Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_max_source_pixels' => 2_000_000,
    'picture_ext' => ['heic'],
]);
\$parsed = PiwigoPrivacy\DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/unreadable-th.heic', \$cfg);
\$out = [];
foreach (['ok', 'false', 'throw'] as \$m) {
    Imagick::\$mode = \$m;
    try {
        PiwigoPrivacy\DerivativeGenerator::ensureGenerated(
            \$parsed,
            ['id' => 707, 'path' => './upload/2026/unreadable.heic', 'width' => 100, 'height' => 100],
            {$rootExport},
            \$cfg
        );
        \$out[] = 'UNEXPECTED_PASS';
    } catch (PiwigoPrivacy\HttpException \$e) {
        \$out[] = \$e->statusCode . ':' . \$e->getMessage();
    }
}
echo implode('|', \$out);
PHP);
    $imCmd = [PHP_BINARY];
    $covOut = getenv('PWG_COV_OUT_DIR');
    $covPrepend = getenv('PWG_COV_PREPEND');
    if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
        $imCmd[] = '-d';
        $imCmd[] = 'pcov.enabled=1';
        $imCmd[] = '-d';
        $imCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
        $imCmd[] = '-d';
        $imCmd[] = 'auto_prepend_file=' . $covPrepend;
    }
    $imCmd[] = $imScript;
    $proc = proc_open($imCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $_ENV);
    Assert::type('resource', $proc);
    $imOut = (string) stream_get_contents($pipes[1]);
    $imErr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $imRc = proc_close($proc);
    Assert::same(0, $imRc, $imErr);
    Assert::same(
        '422:Source image dimensions exceed safety limit|422:Unable to determine source image dimensions|422:Unable to determine source image dimensions',
        $imOut
    );
}

// 21. SEC-016: ensureStrippedOriginal() mirrored EXIF orientations (2 = flip h, 4 = flip v) & cache hit
foreach ([2, 4] as $mirrorOrient) {
    $tiffM = "II\x2a\x00\x08\x00\x00\x00\x01\x00"
        . "\x12\x01\x03\x00\x01\x00\x00\x00" . pack('v', $mirrorOrient) . "\x00\x00"
        . "\x00\x00\x00\x00";
    $mPayload = "Exif\x00\x00" . $tiffM;
    $mBytes = "\xFF\xD8\xFF\xE1" . pack('n', strlen($mPayload) + 2) . $mPayload . substr($landJpg, 2);
    $mRel = './upload/2026/small_mirror_' . $mirrorOrient . '.jpg';
    $mDerivRel = './_data/i/upload/2026/small_mirror_' . $mirrorOrient . '-stripped.jpg';
    file_put_contents($root . substr($mRel, 1), $mBytes);
    $mMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
        $mRel,
        $mDerivRel,
        ['id' => 620 + $mirrorOrient, 'path' => $mRel, 'width' => 200, 'height' => 100],
        false
    );
    Assert::notNull($mMedia->parsedDerivative);
    $mRes = DerivativeGenerator::ensureStrippedOriginal(
        $mMedia->parsedDerivative,
        ['id' => 620 + $mirrorOrient, 'path' => $mRel, 'width' => 200, 'height' => 100],
        $root . '/',
        $stripForceCfg
    );
    Assert::true($mRes->generatedNow);
    $mResCached = DerivativeGenerator::ensureStrippedOriginal(
        $mMedia->parsedDerivative,
        ['id' => 620 + $mirrorOrient, 'path' => $mRel, 'width' => 200, 'height' => 100],
        $root . '/',
        $stripForceCfg
    );
    Assert::false($mResCached->generatedNow);
}

// 22. Partial pwg_image stub (missing rotation static methods) falls back cleanly to EXIF/match orientation
$partialScript = $root . '/_data/tmp/partial_pwg_image_test.php';
$autoloadExport2 = var_export(realpath(__DIR__ . '/../include/autoload.php'), true);
$rootExport2 = var_export($root . '/', true);
file_put_contents($partialScript, <<<PHP
<?php
declare(strict_types=1);
require_once {$autoloadExport2};
final class SizingParams {
    public function __construct(public array \$ideal_size, public float \$max_crop = 0.0, public ?array \$min_size = null) {}
    public static function classic(int \$w, int \$h): self { return new self([\$w, \$h]); }
}
final class DerivativeParams {
    public string \$type = 'stripped';
    public int \$last_mod_time = 0;
    public bool \$use_watermark = false;
    public float \$sharpen = 0.0;
    public function __construct(public SizingParams \$sizing) {}
}
final class ImageStdParams { public static int \$quality = 90; }
class pwg_image { public static function get_library(?string \$l = null, ?string \$e = null): string { return 'gd'; } }

\$cfg = PiwigoPrivacy\Config::fromPiwigoConf(['piwigo_privacy_mode' => 'nginx', 'piwigo_privacy_strip_metadata' => true]);
\$m1 = PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/small_orient6.jpg',
    './_data/i/upload/2026/small_orient6_partial_exif-stripped.jpg',
    ['id' => 630, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100],
    false
);
PiwigoPrivacy\DerivativeGenerator::ensureStrippedOriginal(\$m1->parsedDerivative, ['id' => 630, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100], {$rootExport2}, \$cfg);
\$d1 = getimagesize({$rootExport2} . '_data/i/upload/2026/small_orient6_partial_exif-stripped.jpg');

\$m2 = PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/small_orient6.jpg',
    './_data/i/upload/2026/small_orient6_partial_code-stripped.jpg',
    ['id' => 631, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1],
    false
);
PiwigoPrivacy\DerivativeGenerator::ensureStrippedOriginal(\$m2->parsedDerivative, ['id' => 631, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1], {$rootExport2}, \$cfg);
\$d2 = getimagesize({$rootExport2} . '_data/i/upload/2026/small_orient6_partial_code-stripped.jpg');
echo \$d1[0] . 'x' . \$d1[1] . ',' . \$d2[0] . 'x' . \$d2[1];
PHP);
$pCmd = [PHP_BINARY];
$covOut2 = getenv('PWG_COV_OUT_DIR');
$covPrepend2 = getenv('PWG_COV_PREPEND');
if (is_string($covOut2) && $covOut2 !== '' && is_string($covPrepend2) && is_file($covPrepend2)) {
    $pCmd[] = '-d';
    $pCmd[] = 'pcov.enabled=1';
    $pCmd[] = '-d';
    $pCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
    $pCmd[] = '-d';
    $pCmd[] = 'auto_prepend_file=' . $covPrepend2;
}
$pCmd[] = $partialScript;
$pProc = proc_open($pCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pPipes, null, $_ENV);
Assert::type('resource', $pProc);
$pOut = (string) stream_get_contents($pPipes[1]);
$pErr = (string) stream_get_contents($pPipes[2]);
fclose($pPipes[1]);
fclose($pPipes[2]);
Assert::same(0, proc_close($pProc), $pErr);
Assert::same('100x200,100x200', $pOut);

// 23. Metadata-scanner & frame-counter edge cases (including loop exhaustions L996/L1027/L671/L674, fopen fails L952/L1006/L653, >65536 GIF sub-blocks L627)
$vendorApp1 = "VendorCustom\x00" . str_repeat('V', 50);
$benignSpecialJpg = "\xFF\xD8\xFF\xD0\xFF\xE1" . pack('n', strlen($vendorApp1) + 2) . $vendorApp1 . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $benignSpecialJpg);
touch($metaDerivPath, time() + 20);
Assert::false(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

// JPEG marker loop exhaustion (>256 benign APP0 markers -> hits L996)
$manyApp0Jpg = "\xFF\xD8" . str_repeat("\xFF\xE0\x00\x02", 256) . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $manyApp0Jpg);
touch($metaDerivPath, time() + 20);
Assert::false(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

// Unreadable cached JPEG (chmod 0000) -> isFreshCacheFile passes stat, jpegHasMetadataMarkers hits @fopen === false (L952)
chmod($metaDerivPath, 0000);
try {
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaJpg,
        ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
} finally {
    @chmod($metaDerivPath, 0644);
}

foreach (['NOT_A_JPEG', "\xFF\xD8\xFF\xE0\x00", "\xFF\xD8\xFF\xE0\x00\x01"] as $oddJpg) {
    file_put_contents($metaDerivPath, $oddJpg);
    touch($metaDerivPath, time() + 20);
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaJpg,
        ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
}

$longCom = str_repeat('C', 140);
$longComJpg = "\xFF\xD8\xFF\xFE" . pack('n', strlen($longCom) + 2) . $longCom . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $longComJpg);
touch($metaDerivPath, time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

$gpsTiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00"
    . "\x25\x88\x04\x00\x01\x00\x00\x00\x1a\x00\x00\x00"
    . "\x00\x00\x00\x00"
    . "\x01\x00"
    . "\x01\x00\x02\x00\x02\x00\x00\x00N\x00\x00\x00"
    . "\x00\x00\x00\x00";
$gpsPayload = "Exif\x00\x00" . $gpsTiff;
$gpsJpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen($gpsPayload) + 2) . $gpsPayload . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $gpsJpg);
touch($metaDerivPath, time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

// PNG chunk loop exhaustion (512 benign gAMA chunks -> hits L1027) and chmod 0000 fopen fail (L1006)
$manyPngChunks = "\x89PNG\r\n\x1A\n" . str_repeat($makePngChunk('gAMA', ''), 512) . substr($cleanPngBytes, -12);
file_put_contents($metaPngDeriv, $manyPngChunks);
touch($metaPngDeriv, time() + 20);
Assert::false(DerivativeGenerator::ensureGenerated(
    $parsedMetaPng,
    ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

chmod($metaPngDeriv, 0000);
try {
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaPng,
        ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
} finally {
    @chmod($metaPngDeriv, 0644);
}

foreach (['NOT_PNG', "\x89PNG\r\n\x1A\n\x00\x00"] as $oddPng) {
    file_put_contents($metaPngDeriv, $oddPng);
    touch($metaPngDeriv, time() + 20);
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaPng,
        ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
}
if (isset($metaWebpDeriv, $parsedMetaWebp)) {
    // WebP 256 benign JUNK chunks -> scanWebpChunks exits loop normally (L671/L674)
    $manyWebpBody = 'WEBP' . str_repeat("JUNK\x00\x00\x00\x00", 256);
    file_put_contents($metaWebpDeriv, 'RIFF' . pack('V', strlen($manyWebpBody)) . $manyWebpBody);
    touch($metaWebpDeriv, time() + 20);
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaWebp,
        ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);

    // WebP chmod 0000 -> scanWebpChunks fopen fail (L653)
    chmod($metaWebpDeriv, 0000);
    try {
        Assert::false(DerivativeGenerator::ensureGenerated(
            $parsedMetaWebp,
            ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
            $root . '/',
            $stripForceCfg
        )->generatedNow);
    } finally {
        @chmod($metaWebpDeriv, 0644);
    }

    file_put_contents($metaWebpDeriv, 'NOT_WEBP');
    touch($metaWebpDeriv, time() + 20);
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaWebp,
        ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
}

$gifStripCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_strip_metadata' => true,
    'picture_ext' => ['jpg', 'png', 'gif', 'webp', 'tif'],
]);
file_put_contents($root . '/_data/i/upload/2026/anim_ok-th.gif', file_get_contents($animGifOk));
touch($root . '/_data/i/upload/2026/anim_ok-th.gif', time() + 20);
Assert::false(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_ok-th.gif', $gifStripCfg),
    ['id' => 705, 'path' => './upload/2026/anim_ok.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $gifStripCfg
)->generatedNow);

file_put_contents($root . '/upload/2026/sample.tif', $gpsTiff);
file_put_contents($root . '/_data/i/upload/2026/sample-th.tif', 'NOT_A_TIFF');
touch($root . '/_data/i/upload/2026/sample-th.tif', time() + 20);
Assert::false(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sample-th.tif', $gifStripCfg),
    ['id' => 708, 'path' => './upload/2026/sample.tif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $gifStripCfg
)->generatedNow);

$gifLct = 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF"
    . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0x80) . "\x00\x00\x00\xFF\xFF\xFF" . "\x02\x02\x4C\x01\x00"
    . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x05";
$gifLctPath = $root . '/upload/2026/anim_lct.gif';
file_put_contents($gifLctPath, $gifLct);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_lct-th.gif', $animBudgetCfg),
    ['id' => 709, 'path' => './upload/2026/anim_lct.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $animBudgetCfg,
    static fn (string $p): pwg_image => new pwg_image($p)
)->generatedNow);

// Synthetic valid GIF with >65536 minimal 1-byte sub-blocks in a Comment Extension -> covers skipGifSubBlocks() L627!
$gifManySubBlocks = 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF"
    . "\x21\xFE" . str_repeat("\x01\x00", 65537) . "\x00"
    . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x4C\x01\x00\x3B";
file_put_contents($root . '/upload/2026/many_subblocks.gif', $gifManySubBlocks);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/many_subblocks-th.gif', $animBudgetCfg),
    ['id' => 711, 'path' => './upload/2026/many_subblocks.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $animBudgetCfg,
    static fn (string $p): pwg_image => new pwg_image($p)
)->generatedNow);

// CLI test-double with unreadable disk file still enforces DB pixel budget (422) and allows null/small DB dims (L483, L1205)
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedCorrupt,
        ['id' => 710, 'path' => './upload/2026/unreadable.heic', 'width' => 50000, 'height' => 50000],
        $root . '/',
        $corruptHeicCfg,
        static fn (string $p): pwg_image => new pwg_image($p)
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedCorrupt,
    ['id' => 710, 'path' => './upload/2026/unreadable.heic', 'width' => null, 'height' => null],
    $root . '/',
    $corruptHeicCfg,
    static fn (string $p): pwg_image => new pwg_image($p)
)->generatedNow);

// Valid TIFF source without custom $imageFactory routes through resolveImageFactory() pwg_image fallback (L1115)
$validTiff = "II\x2a\x00\x08\x00\x00\x00\x03\x00"
    . "\x00\x01\x04\x00\x01\x00\x00\x00\x64\x00\x00\x00"
    . "\x01\x01\x04\x00\x01\x00\x00\x00\x50\x00\x00\x00"
    . "\x02\x01\x03\x00\x01\x00\x00\x00\x08\x00\x00\x00"
    . "\x00\x00\x00\x00";
file_put_contents($root . '/upload/2026/valid_non_gd.tif', $validTiff);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/valid_non_gd-th.tif', $gifStripCfg),
    ['id' => 712, 'path' => './upload/2026/valid_non_gd.tif', 'width' => 100, 'height' => 80, 'rotation' => 0],
    $root . '/',
    $gifStripCfg
)->generatedNow);

// 24. Additional coverage for GIF edge inputs, EXIF Orientation-only JPEG, rename() failure, watermark error cleanup,
// IMG_CUSTOM switch fallback sharpen, empty custom token, and trySwitchSource crop/min_size/watermark filtering
$gifCases = [
    'fake_jpg.gif' => $makeTestJpeg(20, 20),
    'trunc_desc.gif' => 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF\x2C\x00\x00",
    'trunc_ext.gif' => 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF\x21\xF9\x04",
    'unk_blk.gif' => 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF\x99",
];
foreach ($gifCases as $idx => $gBytes) {
    $gRel = './upload/2026/' . $idx;
    $gDeriv = './_data/i/upload/2026/' . substr($idx, 0, -4) . '-th.gif';
    file_put_contents($root . substr($gRel, 1), $gBytes);
    Assert::true(DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath($gDeriv, $animBudgetCfg),
        ['id' => 720, 'path' => $gRel, 'width' => 20, 'height' => 20, 'rotation' => 0],
        $root . '/',
        $animBudgetCfg,
        static fn (string $p): pwg_image => new pwg_image($p)
    )->generatedNow);
}

$orient1Tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00";
$orient1Jpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen("Exif\x00\x00" . $orient1Tiff) + 2) . "Exif\x00\x00" . $orient1Tiff . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $orient1Jpg);
touch($metaDerivPath, time() + 25);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg
)->generatedNow);

// writeAndPromoteTemp() rename() failure (destination path is a directory -> EISDIR -> 500 + temp unlinked)
$dirCollisionDeriv = $root . '/_data/i/upload/2026/rename_fail-th.jpg';
mkdir($dirCollisionDeriv, 0755, true);
file_put_contents($root . '/upload/2026/rename_fail.jpg', $jpegBytes);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/rename_fail-th.jpg', $cfg),
        ['id' => 730, 'path' => './upload/2026/rename_fail.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $cfg
    ),
    HttpException::class,
    '%a?%Failed to move derivative into place%a?%',
    500
);
Assert::same([], glob($root . '/_data/i/upload/2026/.tmp_*') ?: []);

// 24d. Tiled watermark compose returning false on tile #2 (covers L843-844!) + throwing while $wmImage is open
$wmObj = ImageStdParams::get_watermark();
$wmObj->file = 'upload/2026/wm_small.png'; // 60x40 small watermark so tiling fits inside 792x594!
$wmObj->min_size = [100, 100];
$wmObj->xrepeat = 2;
$wmObj->yrepeat = 2;
$wmObj->xpos = 50;
$wmObj->ypos = 50;
$wmObj->opacity = 50;
$meParams = ImageStdParams::get_defined_type_map()[IMG_MEDIUM];
$sqParams = ImageStdParams::get_defined_type_map()[IMG_SQUARE];
$meParams->use_watermark = true;
$sqParams->use_watermark = true;

file_put_contents($root . '/upload/2026/wm_edge.jpg', $largeJpegBytes);
$composeCalls = 0;
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/wm_edge-me.jpg', $cfg),
    ['id' => 731, 'path' => './upload/2026/wm_edge.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg,
    static function (string $p) use (&$composeCalls): pwg_image {
        return new class($p, $composeCalls) extends pwg_image {
            private int $c;
            public function __construct(string $p, int &$c)
            {
                parent::__construct($p);
                $this->c = &$c;
                if (str_ends_with($p, 'wm_small.png')) {
                    $this->w = 60;
                    $this->h = 40;
                }
            }
            public function compose(object $wm, int $x, int $y, int $op): bool { return (++$this->c) === 1; }
        };
    }
)->generatedNow);
Assert::true($composeCalls >= 2); // Call 1 succeeded (main), subsequent tile calls failed and broke inner loop (L843-844)

// Also covers trySwitchSource cropped-target watermark skip ($useWatermark = true on IMG_SQUARE)
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/wm_edge-sq.jpg', $cfg),
    ['id' => 731, 'path' => './upload/2026/wm_edge.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);

@unlink($root . '/_data/i/upload/2026/wm_edge-me.jpg');
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/wm_edge-me.jpg', $cfg),
        ['id' => 731, 'path' => './upload/2026/wm_edge.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
        $root . '/',
        $cfg,
        static fn (string $p): pwg_image => new class($p) extends pwg_image {
            public function compose(object $wm, int $x, int $y, int $op): bool { throw new \RuntimeException('wm boom'); }
        }
    ),
    \RuntimeException::class,
    'wm boom'
);
$meParams->use_watermark = false;
$sqParams->use_watermark = false;
$wmObj->file = '';

// 24e. IMG_CUSTOM switched-source fallback sharpen (L333) + cropped candidate filtering (L1240, L1247, L1252) + empty token (L1286)
ImageStdParams::$custom['s80x60'] = time();
ImageStdParams::$custom['s80'] = time();
ImageStdParams::$custom['e100x80'] = time();
ImageStdParams::$custom['200x150_d_100x150'] = time();

file_put_contents($root . '/upload/2026/sw_custom.jpg', $largeJpegBytes);
file_put_contents($root . '/_data/i/upload/2026/sw_custom-me.jpg', $jpegBytes);
touch($root . '/_data/i/upload/2026/sw_custom-me.jpg', time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sw_custom-cu_s80x60.jpg', $cfg),
    ['id' => 732, 'path' => './upload/2026/sw_custom.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg,
    static function (string $p): GdImageAdapter {
        if (str_contains($p, 'sw_custom-me.jpg')) {
            throw new \RuntimeException('corrupt intermediate');
        }
        return new GdImageAdapter($p);
    }
)->generatedNow);

Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sw_custom-cu_e100x80.jpg', $cfg),
    ['id' => 732, 'path' => './upload/2026/sw_custom.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);
$cuE100Dims = getimagesize($root . '/_data/i/upload/2026/sw_custom-cu_e100x80.jpg');
Assert::same([100, 80, IMAGETYPE_JPEG], [$cuE100Dims[0], $cuE100Dims[1], $cuE100Dims[2]]);

// trySwitchSource crop mismatch skip (L1240): IMG_CUSTOM s80 (max_crop=0) on 400x400 image inspects IMG_SQUARE (120x120, max_crop=1)
file_put_contents($root . '/upload/2026/crop_mismatch.jpg', $makeTestJpeg(400, 400, 80));
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/crop_mismatch-cu_s80.jpg', $cfg),
    ['id' => 733, 'path' => './upload/2026/crop_mismatch.jpg', 'width' => 400, 'height' => 400, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);

// trySwitchSource < min_size skip (L1252): IMG_CUSTOM 200x150_d_100x150 on 800x200 image inspects IMG_XXSMALL (240x60 < minH 150)
file_put_contents($root . '/upload/2026/min_size_skip.jpg', $makeTestJpeg(800, 200, 80));
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/min_size_skip-cu_200x150_d_100x150.jpg', $cfg),
    ['id' => 734, 'path' => './upload/2026/min_size_skip.jpg', 'width' => 800, 'height' => 200, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);
$minSkipDims = getimagesize($root . '/_data/i/upload/2026/min_size_skip-cu_200x150_d_100x150.jpg');
Assert::same([200, 56, IMAGETYPE_JPEG], [$minSkipDims[0], $minSkipDims[1], $minSkipDims[2]]);

Assert::exception(
    static fn () => DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sw_custom-cu__s80x60.jpg', $cfg),
    HttpException::class,
    '%a?%Empty custom sizing parameter%a?%',
    400
);

// 24f. ensureImageLibraryLoaded() loads admin/include/image.class.php when pwg_image is absent (L147)
$libRoot = $root . '/lib_load_root';
mkdir($libRoot . '/admin/include', 0755, true);
file_put_contents($libRoot . '/admin/include/image.class.php', "<?php class pwg_image { public static function get_library(): string { return 'gd'; } }\n");
$libScript = $root . '/_data/tmp/lib_load_test.php';
$libRootExport = var_export($libRoot . '/', true);
file_put_contents($libScript, "<?php\nrequire_once {$autoloadExport2};\nPiwigoPrivacy\\DerivativeGenerator::ensureImageLibraryLoaded({$libRootExport});\necho class_exists('pwg_image', false) ? 'LOADED' : 'MISSING';\n");
$libCmd = [PHP_BINARY];
if (is_string($covOut2) && $covOut2 !== '' && is_string($covPrepend2) && is_file($covPrepend2)) {
    $libCmd[] = '-d';
    $libCmd[] = 'pcov.enabled=1';
    $libCmd[] = '-d';
    $libCmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
    $libCmd[] = '-d';
    $libCmd[] = 'auto_prepend_file=' . $covPrepend2;
}
$libCmd[] = $libScript;
$libProc = proc_open($libCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $libPipes, null, $_ENV);
Assert::type('resource', $libProc);
$libOut = (string) stream_get_contents($libPipes[1]);
$libErr = (string) stream_get_contents($libPipes[2]);
fclose($libPipes[1]);
fclose($libPipes[2]);
Assert::same(0, proc_close($libProc), $libErr);
Assert::same('LOADED', $libOut);

// 25. Remaining directory/lock/mtime edge cases (L194, L275, L867, L874, L1082)
// 25a. ensureDir failure 500 in both ensureGenerated (L275) and ensureStrippedOriginal (L194)
mkdir($root . '/upload/2026/blocked_cache', 0755, true);
file_put_contents($root . '/upload/2026/blocked_cache/pic.jpg', $jpegBytes);
file_put_contents($root . '/_data/i/upload/2026/blocked_cache', 'FILE_BLOCKING_DIR');
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/blocked_cache/pic-th.jpg', $cfg),
        ['id' => 740, 'path' => './upload/2026/blocked_cache/pic.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $cfg
    ),
    HttpException::class,
    '%a?%Could not create derivative cache directory%a?%',
    500
);
$blockedStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/blocked_cache/pic.jpg',
    './_data/i/upload/2026/blocked_cache/pic-stripped.jpg',
    ['id' => 740, 'path' => './upload/2026/blocked_cache/pic.jpg', 'width' => 200, 'height' => 150],
    false
);
Assert::notNull($blockedStripMedia->parsedDerivative);
Assert::exception(
    static fn () => DerivativeGenerator::ensureStrippedOriginal(
        $blockedStripMedia->parsedDerivative,
        ['id' => 740, 'path' => './upload/2026/blocked_cache/pic.jpg', 'width' => 200, 'height' => 150],
        $root . '/',
        $stripForceCfg
    ),
    HttpException::class,
    '%a?%Could not create derivative cache directory%a?%',
    500
);

// 25b. acquireDerivativeLock() temp dir creation failure 500 (L867) & lock file open failure 500 (L874)
mkdir($root . '/bad_data', 0755, true);
file_put_contents($root . '/bad_data/tmp', 'BLOCKING_TMP_FILE');
$badDataCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'data_location' => 'bad_data/',
]);
file_put_contents($root . '/upload/2026/lock_dir_fail.jpg', $jpegBytes);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath('./bad_data/i/upload/2026/lock_dir_fail-th.jpg', $badDataCfg),
        ['id' => 741, 'path' => './upload/2026/lock_dir_fail.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $badDataCfg
    ),
    HttpException::class,
    '%a?%Could not create derivative temp directory%a?%',
    500
);

file_put_contents($root . '/upload/2026/lock_open_fail.jpg', $jpegBytes);
$lockOpenFailRel = './_data/i/upload/2026/lock_open_fail-th.jpg';
$lockOpenFailPath = $root . '/_data/tmp/pwg_priv_' . substr(sha1($lockOpenFailRel), 0, 4) . '.lock';
mkdir($lockOpenFailPath, 0755, true);
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        DerivativeGenerator::parseRequestPath($lockOpenFailRel, $cfg),
        ['id' => 742, 'path' => './upload/2026/lock_open_fail.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
        $root . '/',
        $cfg
    ),
    HttpException::class,
    '%a?%Could not open derivative lock file%a?%',
    500
);
@rmdir($lockOpenFailPath);

// 25c. writeAndPromoteTemp() mtime clamping when source mtime is in the future (L1082)
$futureSrc = $root . '/upload/2026/future_mtime.jpg';
file_put_contents($futureSrc, $jpegBytes);
$futureMtime = time() + 3600;
touch($futureSrc, $futureMtime);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/future_mtime-th.jpg', $cfg),
    ['id' => 743, 'path' => './upload/2026/future_mtime.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);
$futureDerivMtime = filemtime($root . '/_data/i/upload/2026/future_mtime-th.jpg');
Assert::type('int', $futureDerivMtime);
Assert::true($futureDerivMtime >= $futureMtime);

// 26. REAL multi-process flock(LOCK_EX | LOCK_NB) concurrency tests!
// 26a. Contention + retry -> child generates derivative and unlocks -> parent acquires lock, hits post-lock cache recheck (L271 & L191) without regenerating!
$lockHitSrc = $root . '/upload/2026/lock_hit.jpg';
file_put_contents($lockHitSrc, $jpegBytes);
touch($lockHitSrc, 1700000005);
$lockHitRel = './_data/i/upload/2026/lock_hit-th.jpg';
$lockHitDest = $root . '/_data/i/upload/2026/lock_hit-th.jpg';
$lockHitLockFile = $root . '/_data/tmp/pwg_priv_' . substr(sha1($lockHitRel), 0, 4) . '.lock';

$childGenScript = $root . '/_data/tmp/flock_hit_child.php';
file_put_contents($childGenScript, <<<'PHP'
<?php
declare(strict_types=1);
$lockFile = $argv[1];
$destFile = $argv[2];
$srcJpg = $argv[3];
$fp = fopen($lockFile, 'c+b');
if ($fp === false || !flock($fp, LOCK_EX)) {
    fwrite(STDERR, "Failed to lock\n");
    exit(1);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
usleep(250_000);
$im = imagecreatefromjpeg($srcJpg);
imagejpeg($im, $destFile, 85);
touch($destFile, time() + 5);
flock($fp, LOCK_UN);
fclose($fp);
PHP);

$procHit = proc_open(
    [PHP_BINARY, $childGenScript, $lockHitLockFile, $lockHitDest, $lockHitSrc],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipesHit
);
Assert::type('resource', $procHit);
fclose($pipesHit[0]);
$readyHit = fgets($pipesHit[1]);
Assert::same("LOCKED\n", $readyHit);

$spyCallsHit = 0;
$resLockHit = DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath($lockHitRel, $cfg),
    ['id' => 750, 'path' => './upload/2026/lock_hit.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $cfg,
    static function (string $p) use (&$spyCallsHit): GdImageAdapter {
        $spyCallsHit++;
        return new GdImageAdapter($p);
    }
);
$errHit = (string) stream_get_contents($pipesHit[2]);
fclose($pipesHit[1]);
fclose($pipesHit[2]);
Assert::same(0, proc_close($procHit), $errHit);
Assert::false($resLockHit->generatedNow);
Assert::same(DerivativeResult::OUTCOME_CACHED, $resLockHit->outcome);
Assert::same(0, $spyCallsHit); // Post-lock cache-hit recheck (L271) skipped regeneration!

// Same multi-process flock contention + post-lock cache-hit recheck for ensureStrippedOriginal() (L191)!
$lockStripSrc = $root . '/upload/2026/lock_strip.jpg';
file_put_contents($lockStripSrc, $jpegBytes);
touch($lockStripSrc, 1700000005);
$lockStripRel = './_data/i/upload/2026/lock_strip-stripped.jpg';
$lockStripDest = $root . '/_data/i/upload/2026/lock_strip-stripped.jpg';
$lockStripLockFile = $root . '/_data/tmp/pwg_priv_' . substr(sha1($lockStripRel), 0, 4) . '.lock';

$procStripHit = proc_open(
    [PHP_BINARY, $childGenScript, $lockStripLockFile, $lockStripDest, $lockStripSrc],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipesStripHit
);
Assert::type('resource', $procStripHit);
fclose($pipesStripHit[0]);
Assert::same("LOCKED\n", fgets($pipesStripHit[1]));

$lockStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/lock_strip.jpg',
    $lockStripRel,
    ['id' => 751, 'path' => './upload/2026/lock_strip.jpg', 'width' => 200, 'height' => 150],
    false
);
Assert::notNull($lockStripMedia->parsedDerivative);
$spyCallsStripHit = 0;
$resStripLockHit = DerivativeGenerator::ensureStrippedOriginal(
    $lockStripMedia->parsedDerivative,
    ['id' => 751, 'path' => './upload/2026/lock_strip.jpg', 'width' => 200, 'height' => 150],
    $root . '/',
    $stripForceCfg,
    static function (string $p) use (&$spyCallsStripHit): GdImageAdapter {
        $spyCallsStripHit++;
        return new GdImageAdapter($p);
    }
);
$errStripHit = (string) stream_get_contents($pipesStripHit[2]);
fclose($pipesStripHit[1]);
fclose($pipesStripHit[2]);
Assert::same(0, proc_close($procStripHit), $errStripHit);
Assert::false($resStripLockHit->generatedNow);
Assert::same(DerivativeResult::OUTCOME_CACHED, $resStripLockHit->outcome);
Assert::same(0, $spyCallsStripHit); // Post-lock cache-hit recheck (L191) skipped regeneration!

// 26b. Contention timeout -> child holds exclusive lock past 15s deadline -> parent throws 503 Derivative generation busy (L879-883)!
$lockTimeoutSrc = $root . '/upload/2026/lock_timeout.jpg';
file_put_contents($lockTimeoutSrc, $jpegBytes);
$lockTimeoutRel = './_data/i/upload/2026/lock_timeout-th.jpg';
$lockTimeoutLockFile = $root . '/_data/tmp/pwg_priv_' . substr(sha1($lockTimeoutRel), 0, 4) . '.lock';

$childHoldScript = $root . '/_data/tmp/flock_hold_child.php';
file_put_contents($childHoldScript, <<<'PHP'
<?php
declare(strict_types=1);
$fp = fopen($argv[1], 'c+b');
if ($fp === false || !flock($fp, LOCK_EX)) {
    fwrite(STDERR, "Failed to lock\n");
    exit(1);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
// Hold lock until parent closes stdin pipe
stream_get_contents(STDIN);
flock($fp, LOCK_UN);
fclose($fp);
PHP);

$procTimeout = proc_open(
    [PHP_BINARY, $childHoldScript, $lockTimeoutLockFile],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipesTimeout
);
Assert::type('resource', $procTimeout);
try {
    Assert::same("LOCKED\n", fgets($pipesTimeout[1]));
    Assert::exception(
        static fn () => DerivativeGenerator::ensureGenerated(
            DerivativeGenerator::parseRequestPath($lockTimeoutRel, $cfg),
            ['id' => 752, 'path' => './upload/2026/lock_timeout.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
            $root . '/',
            $cfg
        ),
        HttpException::class,
        'Derivative generation busy',
        503
    );
} finally {
    fclose($pipesTimeout[0]);
    fclose($pipesTimeout[1]);
    fclose($pipesTimeout[2]);
    proc_close($procTimeout);
}
