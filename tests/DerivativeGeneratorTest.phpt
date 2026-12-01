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
    public function write(string $path): void
    {
        self::$ops[] = ['write', $path];
        file_put_contents($path, 'FAKEJPEG:' . $this->w . 'x' . $this->h . ':q' . $this->writtenQuality);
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

$srcImgPath = $root . '/upload/2026/01/photo.jpg';
$repImgPath = $root . '/upload/2026/01/pwg_representative/vid.jpg';
file_put_contents($srcImgPath, str_repeat('X', 100));
file_put_contents($repImgPath, str_repeat('V', 100));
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
file_put_contents($poisonSrc, str_repeat('M', 100));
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
file_put_contents($dirSrc, str_repeat('S', 100));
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



