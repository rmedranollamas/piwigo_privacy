<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\HttpException;
use Tester\Assert;

define('IMAGES_TABLE', 'piwigo_images');
define('IMG_3XLARGE_DEF', true);

// Add 3xlarge into ImageStdParams map for testing quality cap.
$p3xl = new DerivativeParams(SizingParams::classic(2232, 1674));
$p3xl->type = IMG_3XLARGE;
$p3xl->last_mod_time = 1700000000;
ImageStdParams::$type_map[IMG_3XLARGE] = $p3xl;

// Register a valid IMG_CUSTOM size.
$cu = new DerivativeParams(SizingParams::classic(320, 240));
$cuTokens = [];
$cu->add_url_tokens($cuTokens);
ImageStdParams::$custom[implode('_', $cuTokens)] = time();

$GLOBALS['db_updates'] = [];
function single_update(string $table, array $datas, array $where): void
{
    $GLOBALS['db_updates'][] = ['table' => $table, 'datas' => $datas, 'where' => $where];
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
    public static function get_library(?string $library = null, ?string $ext = null): string|false { return 'mock'; }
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
        file_put_contents($path, 'FAKEJPEG:' . $this->w . 'x' . $this->h . ':q' . $this->writtenQuality);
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
$root = sys_get_temp_dir() . '/pwg_priv_dg_' . bin2hex(random_bytes(4));
mkdir($root . '/upload/2026/01/pwg_representative', 0755, true);
mkdir($root . '/_data/i/upload/2026/01', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);

$makeTestJpeg = static function (int $w, int $h): string {
    $im = imagecreate($w, $h);
    Assert::notSame(false, $im);
    imagecolorallocate($im, 16, 32, 64);
    ob_start();
    imagejpeg($im, null, 50);
    return (string) ob_get_clean();
};
$largeJpegBytes = $makeTestJpeg(2400, 1800);
$repJpegBytes = $makeTestJpeg(640, 360);

$srcImgPath = $root . '/upload/2026/01/photo.jpg';
$repImgPath = $root . '/upload/2026/01/pwg_representative/vid.jpg';
file_put_contents($srcImgPath, $largeJpegBytes);
file_put_contents($repImgPath, $repJpegBytes);
touch($srcImgPath, 1700000005);
touch($repImgPath, 1700000005);

register_shutdown_function(static function () use ($root): void {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($root);
});

// 2. Generation test: 3XLARGE quality capped at 75, EXIF stripped when show_exif=false, atomic temp extension preserved (.jpg).
pwg_image::$ops = [];
pwg_image::$instances = 0;
$parsed3xl = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-3x.jpg', $cfg);
$res3xl = DerivativeGenerator::ensureGenerated(
    $parsed3xl,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::true($res3xl->generatedNow);
Assert::same('./_data/i/upload/2026/01/photo-3x.jpg', $res3xl->relPath);
Assert::true(is_file($root . '/_data/i/upload/2026/01/photo-3x.jpg'));

$writeOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'write'));
Assert::count(1, $writeOps);
Assert::contains('.tmp_', $writeOps[0][1]);
Assert::true(str_ends_with($writeOps[0][1], '.jpg')); // Extension preserved!
Assert::contains('strip', array_column(pwg_image::$ops, 0));
$qualityOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'quality'));
Assert::same(75, $qualityOps[0][1]); // 3XLARGE capped at 75!

// 3. Cache hit test: second call must NOT invoke pwg_image!
pwg_image::$ops = [];
pwg_image::$instances = 0;
$res3xlCached = DerivativeGenerator::ensureGenerated(
    $parsed3xl,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::false($res3xlCached->generatedNow);
Assert::same(0, pwg_image::$instances);

// 4. try_switch_source() test: generating medium cascades from cached 3xlarge instead of opening upload/2026/01/photo.jpg!
pwg_image::$ops = [];
$parsedMe = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-me.jpg', $cfg);
$resMe = DerivativeGenerator::ensureGenerated(
    $parsedMe,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::true($resMe->generatedNow);
$openOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'open'));
Assert::contains('photo-3x.jpg', $openOps[0][1]);

// 5. pwg_representative rotation=0 guard: never rotates poster or writes images.rotation to DB!
pwg_image::$ops = [];
$GLOBALS['db_updates'] = [];
pwg_image::$stubRotationAngle = 270;
$parsedRep = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/pwg_representative/vid-th.jpg', $cfg);
Assert::true($parsedRep->isRepresentativeSource);
DerivativeGenerator::ensureGenerated(
    $parsedRep,
    ['id' => 9, 'path' => './upload/2026/01/vid.mp4', 'width' => 1920, 'height' => 1080, 'rotation' => null, 'coi' => null],
    $root . '/',
    $cfg
);
Assert::count(0, $GLOBALS['db_updates']);
Assert::notContains('rotate', array_column(pwg_image::$ops, 0));

// 6. ISM-4.2: When $changes === 0 but EXIF stripping is required (show_exif=false / < threshold),
// strip() MUST execute and cache the stripped derivative instead of leaking the raw original!
@unlink($root . '/_data/i/upload/2026/01/photo-3x.jpg');
@unlink($root . '/_data/i/upload/2026/01/photo-me.jpg');
pwg_image::$ops = [];
$tinyImgFactory = static fn (string $p): object => new class($p) extends pwg_image {
    public int $w = 100;
    public int $h = 80;
};
$parsedCuPhoto = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-cu_s320x240.jpg', $cfg);
$resCuStripped = DerivativeGenerator::ensureGenerated(
    $parsedCuPhoto,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 100, 'height' => 80, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    $tinyImgFactory
);
Assert::false($resCuStripped->unchangedFallback);
Assert::true($resCuStripped->generatedNow);
Assert::same('./_data/i/upload/2026/01/photo-cu_s320x240.jpg', $resCuStripped->relPath);
Assert::contains('strip', array_column(pwg_image::$ops, 0));

// When show_exif=true, stripMetadata=false, and dSize >= threshold with $changes === 0, unchangedFallback applies.
@unlink($root . '/_data/i/upload/2026/01/photo-cu_s320x240.jpg');
$keepExifCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'show_exif' => true,
    'derivatives_strip_metadata_threshold' => 1000,
]);
$medImgFactory = static fn (string $p): object => new class($p) extends pwg_image {
    public int $w = 200;
    public int $h = 150;
};
$resCuNoop = DerivativeGenerator::ensureGenerated(
    $parsedCuPhoto,
    ['id' => 1, 'path' => './upload/2026/01/photo.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $keepExifCfg,
    $medImgFactory
);
Assert::true($resCuNoop->unchangedFallback);
Assert::false($resCuNoop->generatedNow);
Assert::same('./upload/2026/01/photo.jpg', $resCuNoop->relPath);

// 7. ISM-4.1: Anchored suffix replacement in trySwitchSource() prevents cross-image poisoning,
// preserves parent folder names containing '-me', and enables IMG_CUSTOM cascading.
$poisonSrc = $root . '/upload/2026/01/photo-me.jpg';
file_put_contents($poisonSrc, $largeJpegBytes);
touch($poisonSrc, 1700000005);
// Plant a cached '-la' derivative belonging to a DIFFERENT photo ('photo-la.jpg')!
$otherCached = $root . '/_data/i/upload/2026/01/photo-la-la.jpg';
file_put_contents($otherCached, 'PRIVATE_OTHER_PHOTO_BYTES');
touch($otherCached, 1700000010);

pwg_image::$ops = [];
$parsedPoisonTarget = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/photo-me-me.jpg', $cfg);
DerivativeGenerator::ensureGenerated(
    $parsedPoisonTarget,
    ['id' => 22, 'path' => './upload/2026/01/photo-me.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
$openPoisonOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'open'));
Assert::notContains('photo-la-la.jpg', $openPoisonOps[0][1]);
Assert::contains('photo-me.jpg', $openPoisonOps[0][1]);

// Folder containing '-me' and IMG_CUSTOM cascading from cached '-me':
mkdir($root . '/upload/2026/test-me', 0755, true);
mkdir($root . '/_data/i/upload/2026/test-me', 0755, true);
$dirSrc = $root . '/upload/2026/test-me/shot.jpg';
$dir3x = $root . '/_data/i/upload/2026/test-me/shot-3x.jpg';
file_put_contents($dirSrc, $largeJpegBytes);
file_put_contents($dir3x, 'CACHED_3X');
touch($dirSrc, 1700000005);
touch($dir3x, 1700000010);

pwg_image::$ops = [];
$parsedDirMe = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-me.jpg', $cfg);
DerivativeGenerator::ensureGenerated(
    $parsedDirMe,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
$openDirOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'open'));
Assert::contains('test-me/shot-3x.jpg', $openDirOps[0][1]);

@unlink($dir3x);
pwg_image::$ops = [];
$parsedDirCu = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-cu_s320x240.jpg', $cfg);
DerivativeGenerator::ensureGenerated(
    $parsedDirCu,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg
);
$openCuOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'open'));
Assert::contains('test-me/shot-me.jpg', $openCuOps[0][1]);

// 7. DerivativeResult explicit outcome inference on legacy calls
$resCached = new \PiwigoPrivacy\DerivativeResult('./_data/i/a.jpg', generatedNow: false);
Assert::same(\PiwigoPrivacy\DerivativeResult::OUTCOME_CACHED, $resCached->outcome);
$resGen = new \PiwigoPrivacy\DerivativeResult('./_data/i/a.jpg', generatedNow: true);
Assert::same(\PiwigoPrivacy\DerivativeResult::OUTCOME_GENERATED, $resGen->outcome);
$resFb = new \PiwigoPrivacy\DerivativeResult('./upload/a.jpg', generatedNow: false, unchangedFallback: true);
Assert::same(\PiwigoPrivacy\DerivativeResult::OUTCOME_SOURCE_FALLBACK, $resFb->outcome);

// 8. Custom derivative token formats (e exact square, 3-token crop) and BUG-023 / SEC-007 rejections
$cuExact = new DerivativeParams(SizingParams::square(180));
$cuExactTokens = [];
$cuExact->add_url_tokens($cuExactTokens);
ImageStdParams::$custom[implode('_', $cuExactTokens)] = time();
$parsedExact = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-cu_e180.jpg', $cfg);
Assert::same(1.0, $parsedExact->params->sizing->max_crop);

$cuCrop = new DerivativeParams(new SizingParams([600, 400], char_to_fraction('m'), [300, 200]));
$cuCropTokens = [];
$cuCrop->add_url_tokens($cuCropTokens);
$cropKey = implode('_', $cuCropTokens);
ImageStdParams::$custom[$cropKey] = time();
$parsedCrop = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/01/img-cu_' . $cropKey . '.jpg', $cfg);
Assert::same([600, 400], $parsedCrop->params->sizing->ideal_size);

foreach ([
    './_data/i/upload/2026/01/img-me_extra.jpg',          // BUG-023: trailing token on standard type
    './_data/i/upload/2026/01/img-cu_s320x240_extra.jpg', // BUG-023: trailing token on custom type
    './_data/i/upload/2026/01/img-cu_600x400.jpg',        // Incomplete custom crop tokens
    './_data/i/upload/2026/01/img-cu_600x400_Z_300x200.jpg', // Invalid crop fraction token
    './_data/i/upload/2026/01/img-cu_300x200_m_400x400.jpg', // min_size > ideal_size
    './_data/i/upload/2026/01/img-cu_s0x200.jpg',         // Zero dimension
    './_data/i/upload/2026/01/no_dash.jpg',               // Missing derivative suffix
] as $badDerivPath) {
    // Pre-register custom key if applicable so parser reaches parseCustomParams validation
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

// 9. Watermark scaling + xrepeat/yrepeat tiling (BUG-021 <= $dSize) + sharpen + COI crop
$wmFile = $root . '/upload/2026/wm.png';
file_put_contents($wmFile, 'WM_DATA');
$wmParams = ImageStdParams::get_watermark();
$wmParams->file = 'upload/2026/wm.png';
$wmParams->min_size = [100, 100];
$wmParams->xrepeat = 1;
$wmParams->yrepeat = 1;
$pSq = ImageStdParams::get_by_type(IMG_SQUARE);
$pSq->sharpen = 15.0;
$pSq->use_watermark = true;

pwg_image::$ops = [];
$parsedWm = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-sq.jpg', $cfg);
$wmRes = DerivativeGenerator::ensureGenerated(
    $parsedWm,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => 'abmn'],
    $root . '/',
    $cfg,
    static function (string $p): pwg_image {
        $img = new pwg_image($p);
        if (str_ends_with($p, 'wm.png')) {
            $img->w = 300; // Larger than 120x120 square -> triggers watermark downscale!
            $img->h = 200;
        }
        return $img;
    }
);
Assert::true($wmRes->generatedNow);
$composeOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'compose'));
Assert::true(count($composeOps) >= 1);
$cropOps = array_values(array_filter(pwg_image::$ops, static fn (array $o): bool => $o[0] === 'crop'));
Assert::count(1, $cropOps);
$wmParams->file = '';
$pSq->use_watermark = false;

// 10. Intermediate source fallback when opening cached intermediate throws (lines 298-309)
$badInterm = $root . '/_data/i/upload/2026/test-me/shot-xl.jpg';
file_put_contents($badInterm, 'CORRUPT_XL');
touch($badInterm, time() + 5);
@unlink($root . '/_data/i/upload/2026/test-me/shot-sm.jpg');
$parsedSmFallback = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/shot-sm.jpg', $cfg);
$smFallbackRes = DerivativeGenerator::ensureGenerated(
    $parsedSmFallback,
    ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $root . '/',
    $cfg,
    static function (string $p): pwg_image {
        if (str_ends_with($p, 'shot-xl.jpg')) {
            throw new \RuntimeException('Corrupt intermediate');
        }
        return new pwg_image($p);
    }
);
Assert::true($smFallbackRes->generatedNow);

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
        ['id' => 23, 'path' => './upload/2026/test-me/shot.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
        $root . '/',
        $tinyBudgetCfg
    ),
    HttpException::class,
    '%a?%exceed safety limit%a?%',
    422
);

// 12. SEC-009 & BUG-024: Real JPEG with TIFF/EXIF IFD0 Orientation=2 + Make tag triggers horizontal flip AND cached EXIF leak regeneration!
$imReal = imagecreatetruecolor(200, 150);
$rawGdJpg = $root . '/_data/tmp/base_gd.jpg';
imagejpeg($imReal, $rawGdJpg, 85);
$jpegBytes = (string) file_get_contents($rawGdJpg);

// Build minimal valid APP1 Exif header (little-endian 'II', IFD0 with Orientation=2 and Make="Cam")
$tiff = "II\x2a\x00\x08\x00\x00\x00"
    . "\x02\x00"                                 // 2 entries in IFD0
    . "\x0f\x01\x02\x00\x04\x00\x00\x00\x26\x00\x00\x00" // Tag 0x010F Make (ASCII, len 4, offset 38)
    . "\x12\x01\x03\x00\x01\x00\x00\x00\x02\x00\x00\x00" // Tag 0x0112 Orientation = 2 (SHORT)
    . "\x00\x00\x00\x00"                         // Next IFD = 0
    . "Cam\x00";                                 // Offset 38: "Cam\0"
$exifPayload = "Exif\x00\x00" . $tiff;
$app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
$exifJpgBytes = "\xFF\xD8" . $app1 . substr($jpegBytes, 2);

$exifSrc = $root . '/upload/2026/exif_orient2.jpg';
file_put_contents($exifSrc, $exifJpgBytes);
touch($exifSrc, 1700000005);

// Pre-seed cached derivative with unstripped EXIF bytes to verify cachedFileLeaksExif() forces regeneration!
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
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
);
Assert::true($regenRes->generatedNow);
if (function_exists('exif_read_data')) {
    $afterExif = @exif_read_data($staleExifDeriv, 'IFD0', true);
    Assert::false(isset($afterExif['IFD0']['Make']));
}

// 13. BUG-024: Mirrored EXIF Orientations 4 (flip v), 5 (270+h), 7 (90+h), and 1 (pwg_image::get_rotation_angle + single_update + rotate)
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
        $cfg,
        $orientCode === 1 ? null : static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
    );
    Assert::true($resO->generatedNow);
}
Assert::true(count($GLOBALS['db_updates']) >= 1);

// 14. Representative source derivative + mkgetdir() helper + trySwitchSource with rotation=1 and IMG_SQUARE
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

// trySwitchSource with rotation=1 (270 deg) + IMG_SQUARE candidate check + quality cap on IMG_3XLARGE when no strip needed
$keepExifCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'show_exif' => true,
    'piwigo_privacy_strip_metadata' => false,
    'derivatives_strip_metadata_threshold' => 0,
]);
$parsed3xCap = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/newsub/rot_big-3x.jpg', $keepExifCfg);
file_put_contents($root . '/upload/2026/test-me/rot_big.jpg', $jpegBytes);
$parsedRotSq = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/test-me/rot_big-sq.jpg', $keepExifCfg);
file_put_contents($root . '/_data/i/upload/2026/test-me/rot_big-xl.jpg', 'CACHED_XL');
touch($root . '/_data/i/upload/2026/test-me/rot_big-xl.jpg', time() + 10);
$resRotSq = DerivativeGenerator::ensureGenerated(
    $parsedRotSq,
    ['id' => 302, 'path' => './upload/2026/test-me/rot_big.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 1, 'coi' => null],
    $root . '/',
    $keepExifCfg
);
Assert::true($resRotSq->generatedNow);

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

if (!function_exists('trigger_change')) {
    function trigger_change(string $e, mixed $val, mixed ...$args): mixed
    {
        return $e === 'derivative_quality' ? 72 : $val;
    }
}
$extSub = create_test_temp_dir('pwg_dg_parent_');
mkdir($extSub . '/piwigo/upload', 0755, true);
mkdir($extSub . '/piwigo/galleries', 0755, true);
mkdir($extSub . '/piwigo/_data/tmp', 0755, true);
mkdir($extSub . '/upload/2026', 0755, true);
file_put_contents($extSub . '/upload/2026/parent_3x.jpg', $jpegBytes);

$parent3xCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'upload_dir' => '../upload',
    'show_exif' => true,
    'piwigo_privacy_strip_metadata' => false,
    'derivatives_strip_metadata_threshold' => 0,
]);
$parsedParent3x = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/parent_3x-3x.jpg', $parent3xCfg);
$resParent3x = DerivativeGenerator::ensureGenerated(
    $parsedParent3x,
    ['id' => 401, 'path' => '../upload/2026/parent_3x.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
    $extSub . '/piwigo/',
    $parent3xCfg
);
Assert::true($resParent3x->generatedNow);

// Direct open failure when switched === null rethrows cleanly (line 299)
@unlink($extSub . '/piwigo/_data/i/upload/2026/parent_3x-3x.jpg');
Assert::exception(
    static fn () => DerivativeGenerator::ensureGenerated(
        $parsedParent3x,
        ['id' => 401, 'path' => '../upload/2026/parent_3x.jpg', 'width' => 4000, 'height' => 3000, 'rotation' => 0, 'coi' => null],
        $extSub . '/piwigo/',
        $parent3xCfg,
        static function (string $p): pwg_image { throw new \RuntimeException('Open fail'); }
    ),
    \RuntimeException::class,
    'Open fail'
);

// 16. SEC-014: Empty or dot-prefixed source stems (e.g. '-me.png' -> '.png', '.secret-me.png') MUST reject 400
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
file_put_contents($sec15Deriv, $exifJpgBytes); // Stale EXIF-leaking cached file
touch($sec15Deriv, time() + 10);
$parsedSec15 = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sec15-th.jpg', $stripForceCfg);

// 17a. write() returns false (as Piwigo pwg_image::write() can under imagick/ext_imagick)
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

// 17b. write() creates a 0-byte file without throwing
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

// 17c. write() throws after writing partial temp file -> rethrows and unlinks orphan .tmp_*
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
// plus positive cache-hit test on freshly GD-stripped JPEG (benign CREATOR: gd-jpeg COM banner)!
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

// IFD0 Artist (tag 0x013B)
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
        $stripForceCfg,
        static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
    );
    Assert::true($resMeta->generatedNow);
}
// Second call immediately after GD strip MUST be a cache hit (GD's own CREATOR: gd-jpeg COM banner does not loop!)
$resMetaCached = DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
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
// Insert chunk right before final 12-byte IEND chunk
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
        $stripForceCfg,
        static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
    );
    Assert::true($resPng->generatedNow);
    Assert::notContains('SecretAuthor', (string) file_get_contents($metaPngDeriv));
}
// Subsequent call hits clean PNG cache
$resPngCached = DerivativeGenerator::ensureGenerated(
    $parsedMetaPng,
    ['id' => 602, 'path' => './upload/2026/meta_png.png', 'width' => 80, 'height' => 60, 'rotation' => 0],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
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
            $stripForceCfg,
            static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
        );
        Assert::true($resWebpMeta->generatedNow);
    }
    $resWebpCached = DerivativeGenerator::ensureGenerated(
        $parsedMetaWebp,
        ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg,
        static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
    );
    Assert::false($resWebpCached->generatedNow);
}

// 19. SEC-016: ensureStrippedOriginal() enforces SAFE_RASTER_EXTS and applies EXIF orientation (Orientation=6 200x100 -> 100x200)
$badStripMedia = \PiwigoPrivacy\ResolvedMedia::forStrippedOriginal(
    './upload/2026/vector.svg',
    './_data/i/upload/2026/vector-stripped.svg',
    ['id' => 610, 'path' => './upload/2026/vector.svg'],
    false
);
Assert::notNull($badStripMedia->parsedDerivative);
Assert::false($badStripMedia->parsedDerivative->isRepresentativeSource);
Assert::exception(
    static fn () => DerivativeGenerator::ensureStrippedOriginal(
        $badStripMedia->parsedDerivative,
        ['id' => 610, 'path' => './upload/2026/vector.svg'],
        $root . '/',
        $stripForceCfg
    ),
    HttpException::class,
    '%a?%Disallowed extension%a?%',
    403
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
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
);
Assert::true($resStripO6->generatedNow);
$strippedO6Full = $root . '/_data/i/upload/2026/small_orient6-stripped.jpg';
$o6Dims = getimagesize($strippedO6Full);
Assert::type('array', $o6Dims);
Assert::same(100, $o6Dims[0]); // Rotated from 200x100 -> 100x200!
Assert::same(200, $o6Dims[1]);
Assert::notContains('SecretCam', (string) file_get_contents($strippedO6Full));

// Re-seeding stripped cache with leaking XMP triggers regeneration in ensureStrippedOriginal()
file_put_contents($strippedO6Full, $xmpJpg);
touch($strippedO6Full, time() + 10);
$resStripO6Regen = DerivativeGenerator::ensureStrippedOriginal(
    $stripMediaO6->parsedDerivative,
    ['id' => 611, 'path' => './upload/2026/small_orient6.jpg', 'width' => 200, 'height' => 100, 'rotation' => 1],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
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

// Disk dimensions (200x150 = 30,000 px) exceed maxSourcePixels (10,000) even when DB claims 50x50!
$diskOverBudgetCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_max_source_pixels' => 10000,
    'picture_ext' => ['jpg', 'png', 'gif', 'webp'],
]);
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

// ResolvedMedia::forStrippedOriginal(..., isRepresentativeSource: true) propagates representative flag and checks representative disk dims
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
    // Minimal valid GIF89a with 2-color Global Color Table and $frames 1x1-coded image descriptors
    $gif = 'GIF89a' . pack('vvCCC', $w, $h, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF";
    for ($f = 0; $f < $frames; $f++) {
        // Graphic Control Extension (0x21 0xF9) + Image Descriptor (0x2C) with minimal LZW block
        $gif .= "\x21\xF9\x04\x04\x0A\x00\x00\x00";
        $gif .= "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x4C\x01\x00";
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

// Small 2-frame GIF (20x20x2 = 800 <= 2000) passes budget check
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

// Subprocess test verifying Imagick::pingImage() multi-frame + HEIC pixel budget enforcement (when ext-imagick is present)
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
        $stripForceCfg,
        static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
    );
    Assert::true($mRes->generatedNow);
    // Second call hits clean stripped cache
    $mResCached = DerivativeGenerator::ensureStrippedOriginal(
        $mMedia->parsedDerivative,
        ['id' => 620 + $mirrorOrient, 'path' => $mRel, 'width' => 200, 'height' => 100],
        $root . '/',
        $stripForceCfg,
        static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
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

// 23. Additional metadata-scanner & frame-counter edge cases (non-EXIF APP1, restart marker, >128B COM, GPS IFD,
// truncated/non-magic JPEG/PNG/WebP, GIF with Local Color Table, TIFF & GIF in fileHasMetadata, CLI mock DB budget)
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

// Truncated JPEG and non-JPEG bytes cached at .jpg hit cache without crashing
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

// >128B COM comment triggers regeneration
$longCom = str_repeat('C', 140);
$longComJpg = "\xFF\xD8\xFF\xFE" . pack('n', strlen($longCom) + 2) . $longCom . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $longComJpg);
touch($metaDerivPath, time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
)->generatedNow);

// JPEG with EXIF GPS sub-IFD (tag 0x8825) triggers exifReadDetectsMetadata() GPS check
$gpsTiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00"
    . "\x25\x88\x04\x00\x01\x00\x00\x00\x1a\x00\x00\x00" // Tag 0x8825 GPSInfo IFD pointer -> offset 26
    . "\x00\x00\x00\x00"
    . "\x01\x00"                                       // 1 entry in GPS IFD
    . "\x01\x00\x02\x00\x02\x00\x00\x00N\x00\x00\x00"  // GPSLatitudeRef = "N\0"
    . "\x00\x00\x00\x00";
$gpsPayload = "Exif\x00\x00" . $gpsTiff;
$gpsJpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen($gpsPayload) + 2) . $gpsPayload . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $gpsJpg);
touch($metaDerivPath, time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
)->generatedNow);

// Non-PNG & truncated PNG cached files, non-WebP cached file, cached GIF & cached TIFF in fileHasMetadata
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
    file_put_contents($metaWebpDeriv, 'NOT_WEBP');
    touch($metaWebpDeriv, time() + 20);
    Assert::false(DerivativeGenerator::ensureGenerated(
        $parsedMetaWebp,
        ['id' => 603, 'path' => './upload/2026/meta_webp.webp', 'width' => 80, 'height' => 60, 'rotation' => 0],
        $root . '/',
        $stripForceCfg
    )->generatedNow);
}

// Cached GIF (default arm) and cached TIFF ('tif' arm) in fileHasMetadata()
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

// GIF with Local Color Table (0x80) & truncated sub-block exercises LCT skip + truncated GIF termination
$gifLct = 'GIF89a' . pack('vvCCC', 20, 20, 0x80, 0, 0) . "\x00\x00\x00\xFF\xFF\xFF"
    . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0x80) . "\x00\x00\x00\xFF\xFF\xFF" . "\x02\x02\x4C\x01\x00"
    . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x05"; // Truncated sub-block
$gifLctPath = $root . '/upload/2026/anim_lct.gif';
file_put_contents($gifLctPath, $gifLct);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/anim_lct-th.gif', $animBudgetCfg),
    ['id' => 709, 'path' => './upload/2026/anim_lct.gif', 'width' => 20, 'height' => 20, 'rotation' => 0],
    $root . '/',
    $animBudgetCfg
)->generatedNow);

// CLI test-double with unreadable disk file still enforces DB pixel budget (422)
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

// 24. Additional coverage for GIF edge inputs, EXIF Orientation-only JPEG, rename() failure, watermark error cleanup,
// IMG_CUSTOM switch fallback sharpen, empty custom token, and trySwitchSource crop/watermark filtering
// 24a. JPEG misnamed as .gif (non-GIF8 header), truncated 0x2C descriptor, truncated 0x21 extension, unknown 0x99 block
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

// 24b. JPEG with benign IFD0 Orientation=1 only (exif_read_data returns array with NO PII tags) -> exifReadDetectsMetadata returns false
$orient1Tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00";
$orient1Jpg = "\xFF\xD8\xFF\xE1" . pack('n', strlen("Exif\x00\x00" . $orient1Tiff) + 2) . "Exif\x00\x00" . $orient1Tiff . substr($jpegBytes, 2);
file_put_contents($metaDerivPath, $orient1Jpg);
touch($metaDerivPath, time() + 25);
Assert::true(DerivativeGenerator::ensureGenerated(
    $parsedMetaJpg,
    ['id' => 601, 'path' => './upload/2026/meta_test.jpg', 'width' => 200, 'height' => 150, 'rotation' => 0],
    $root . '/',
    $stripForceCfg,
    static fn (string $p): \PiwigoPrivacy\GdImageAdapter => new \PiwigoPrivacy\GdImageAdapter($p)
)->generatedNow);

// 24c. writeAndPromoteTemp() rename() failure (destination path is a directory -> EISDIR -> 500 + temp unlinked)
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

// 24d. Watermark compose returning false on tile #2 + throwing while $wmImage is open (cleanupTransformResources)
$wmObj = ImageStdParams::get_watermark();
$wmObj->file = 'upload/2026/wm.png';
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
            /** @var int */
            private int $c;
            public function __construct(string $p, int &$c) { parent::__construct($p); $this->c = &$c; }
            public function compose(object $wm, int $x, int $y, int $op): bool { return (++$this->c) === 1; }
        };
    }
)->generatedNow);

// Also covers trySwitchSource cropped-target watermark skip ($useWatermark = true on IMG_SQUARE)
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/wm_edge-sq.jpg', $cfg),
    ['id' => 731, 'path' => './upload/2026/wm_edge.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);

// Throwing inside compose() exercises $wmImage cleanup in cleanupTransformResources()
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

// 24e. IMG_CUSTOM switched-source fallback to applyCustomSharpen (L333) + cropped candidate filtering (L1239, L1246, L1251) + empty token (L1285)
ImageStdParams::$custom['s80x60'] = time();
ImageStdParams::$custom['e100x80'] = time();
file_put_contents($root . '/upload/2026/sw_custom.jpg', $largeJpegBytes);
file_put_contents($root . '/_data/i/upload/2026/sw_custom-me.jpg', $jpegBytes);
touch($root . '/_data/i/upload/2026/sw_custom-me.jpg', time() + 20);
Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sw_custom-cu_s80x60.jpg', $cfg),
    ['id' => 732, 'path' => './upload/2026/sw_custom.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg,
    static function (string $p): pwg_image {
        if (str_contains($p, 'sw_custom-me.jpg')) {
            throw new \RuntimeException('corrupt intermediate');
        }
        return new pwg_image($p);
    }
)->generatedNow);

Assert::true(DerivativeGenerator::ensureGenerated(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/sw_custom-cu_e100x80.jpg', $cfg),
    ['id' => 732, 'path' => './upload/2026/sw_custom.jpg', 'width' => 2400, 'height' => 1800, 'rotation' => 0],
    $root . '/',
    $cfg
)->generatedNow);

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








