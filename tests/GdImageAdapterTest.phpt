<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\GdImageAdapter;
use PiwigoPrivacy\HttpException;
use Tester\Assert;

if (!extension_loaded('gd')) {
    Tester\Environment::skip('GD extension is required');
}

$root = create_test_temp_dir('pwg_priv_gd_');
mkdir($root . '/upload/2026', 0755, true);
mkdir($root . '/themes/default', 0755, true);
mkdir($root . '/_data/i/upload/2026', 0755, true);
mkdir($root . '/_data/tmp', 0755, true);

/**
 * Helper to inspect RGBA channel tuple at (x, y) on a GD image.
 *
 * @return array{red: int, green: int, blue: int, alpha: int}
 */
$rgbaAt = static function (\GdImage $im, int $x, int $y): array {
    $idx = imagecolorat($im, $x, $y);
    Assert::type('int', $idx);
    return imagecolorsforindex($im, $idx);
};

// Build a 120x80 4-quadrant image (TL=red, TR=green, BL=blue, BR=yellow) so rotate/flip/crop are observable.
$imQuad = imagecreatetruecolor(120, 80);
$cRed = imagecolorallocate($imQuad, 220, 20, 20);
$cGreen = imagecolorallocate($imQuad, 20, 220, 20);
$cBlue = imagecolorallocate($imQuad, 20, 20, 220);
$cYellow = imagecolorallocate($imQuad, 220, 220, 20);
imagefilledrectangle($imQuad, 0, 0, 59, 39, $cRed);
imagefilledrectangle($imQuad, 60, 0, 119, 39, $cGreen);
imagefilledrectangle($imQuad, 0, 40, 59, 79, $cBlue);
imagefilledrectangle($imQuad, 60, 40, 119, 79, $cYellow);

$rawQuadJpg = $root . '/_data/tmp/quad_raw.jpg';
imagejpeg($imQuad, $rawQuadJpg, 95);
$rawQuadBytes = (string) file_get_contents($rawQuadJpg);

// Embed real EXIF APP1 (IFD0 Make="SecretCamera" + GPSLatitudeRef="N") into the JPEG fixture.
$tiffExif = "II\x2a\x00\x08\x00\x00\x00"
    . "\x02\x00"
    . "\x0f\x01\x02\x00\x0d\x00\x00\x00\x26\x00\x00\x00" // 0x010F Make ("SecretCamera\0", len 13, offset 38)
    . "\x25\x88\x04\x00\x01\x00\x00\x00\x34\x00\x00\x00" // 0x8825 GPSInfo IFD pointer -> offset 52
    . "\x00\x00\x00\x00"
    . "SecretCamera\x00\x00"                             // 14 bytes (offset 38..51)
    . "\x01\x00"                                         // GPS IFD: 1 entry
    . "\x01\x00\x02\x00\x02\x00\x00\x00N\x00\x00\x00"    // GPSLatitudeRef = "N\0"
    . "\x00\x00\x00\x00";
$exifPayload = "Exif\x00\x00" . $tiffExif;
$srcJpg = $root . '/upload/2026/sample.jpg';
file_put_contents(
    $srcJpg,
    "\xFF\xD8\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload . substr($rawQuadBytes, 2)
);

if (function_exists('exif_read_data')) {
    $preExif = @exif_read_data($srcJpg, 'ANY_TAG', true);
    Assert::type('array', $preExif);
    Assert::same('SecretCamera', $preExif['IFD0']['Make'] ?? null);
    Assert::same('N', $preExif['GPS']['GPSLatitudeRef'] ?? null);
}

// Alpha-preserving PNG fixture (100x100 semi-transparent blue alpha=64).
$srcPng = $root . '/upload/2026/alpha.png';
$imPng = imagecreatetruecolor(100, 100);
imagealphablending($imPng, false);
imagesavealpha($imPng, true);
$transBlue = imagecolorallocatealpha($imPng, 0, 0, 255, 64);
imagefilledrectangle($imPng, 0, 0, 99, 99, $transBlue);
imagepng($imPng, $srcPng);

$wmPng = $root . '/themes/default/wm.png';
imagepng($imPng, $wmPng);

// GIF fixture with transparent left half and solid red right half (60x40).
$srcGif = $root . '/upload/2026/anim.gif';
$imGif = imagecreate(60, 40);
$gifBg = imagecolorallocate($imGif, 0, 0, 0);
imagecolortransparent($imGif, $gifBg);
$gifRed = imagecolorallocate($imGif, 240, 10, 10);
imagefilledrectangle($imGif, 0, 0, 29, 39, $gifBg);
imagefilledrectangle($imGif, 30, 0, 59, 39, $gifRed);
imagegif($imGif, $srcGif);

$srcBmp = $root . '/upload/2026/pic.bmp';
if (function_exists('imagebmp')) {
    imagebmp($imQuad, $srcBmp);
}

$srcWebp = $root . '/upload/2026/photo.webp';
if (function_exists('imagewebp')) {
    imagewebp($imQuad, $srcWebp, 85);
}

$badFile = $root . '/upload/2026/corrupt.jpg';
file_put_contents($badFile, 'NOT_A_VALID_JPEG_STREAM');

$txtFile = $root . '/upload/2026/notes.txt';
file_put_contents($txtFile, 'plain text');

// 1. supportsExtension checks (including AVIF check at GdImageAdapter L62)
Assert::true(GdImageAdapter::supportsExtension('jpg'));
Assert::true(GdImageAdapter::supportsExtension('PNG'));
Assert::true(GdImageAdapter::supportsExtension('gif'));
Assert::same(function_exists('imagecreatefrombmp') && function_exists('imagebmp'), GdImageAdapter::supportsExtension('bmp'));
Assert::same(function_exists('imagecreatefromwebp') && function_exists('imagewebp'), GdImageAdapter::supportsExtension('webp'));
Assert::same(function_exists('imagecreatefromavif') && function_exists('imageavif'), GdImageAdapter::supportsExtension('avif'));
Assert::false(GdImageAdapter::supportsExtension('svg'));

// 2. Open error handling (missing 404, unsupported 415, corrupt 422)
Assert::exception(
    static fn () => new GdImageAdapter($root . '/upload/2026/missing.jpg'),
    HttpException::class,
    'Image source file not found',
    404
);
Assert::exception(
    static fn () => new GdImageAdapter($txtFile),
    HttpException::class,
    'Unsupported GD image extension',
    415
);
Assert::exception(
    static fn () => new GdImageAdapter($badFile),
    HttpException::class,
    'Unable to decode GD image source',
    422
);

// 3. Transform operations + behavioral pixel/dimension/EXIF assertions on JPEG
$flipCheckSrc = $root . '/_data/tmp/flip_src.png';
imagepng($imQuad, $flipCheckSrc);
$flipAdapter = new GdImageAdapter($flipCheckSrc);
Assert::true($flipAdapter->flipHorizontal());
$flipHOut = $root . '/_data/tmp/flip_h.png';
$flipAdapter->write($flipHOut);
$reloadedFlipH = imagecreatefrompng($flipHOut);
Assert::type(\GdImage::class, $reloadedFlipH);
$tlAfterFlipH = $rgbaAt($reloadedFlipH, 10, 10); // Was TR green (20,220,20)
Assert::true($tlAfterFlipH['green'] > 190 && $tlAfterFlipH['red'] < 50);
Assert::true($flipAdapter->flipVertical());
$flipHVOut = $root . '/_data/tmp/flip_hv.png';
$flipAdapter->write($flipHVOut);
$reloadedFlipHV = imagecreatefrompng($flipHVOut);
Assert::type(\GdImage::class, $reloadedFlipHV);
$tlAfterFlipHV = $rgbaAt($reloadedFlipHV, 10, 10); // Was BR yellow (220,220,20)
Assert::true($tlAfterFlipHV['red'] > 190 && $tlAfterFlipHV['green'] > 190 && $tlAfterFlipHV['blue'] < 50);
$flipAdapter->destroy();

$adapter = new GdImageAdapter($srcJpg);
Assert::same(120, $adapter->get_width());
Assert::same(80, $adapter->get_height());
Assert::true($adapter->rotate(90)); // 90 deg CCW: TR green moves to TL
Assert::same(80, $adapter->get_width());
Assert::same(120, $adapter->get_height());
$rotOut = $root . '/_data/tmp/rot90.png';
$adapter->write($rotOut);
$rotDims = getimagesize($rotOut);
Assert::same([80, 120, IMAGETYPE_PNG], [$rotDims[0], $rotDims[1], $rotDims[2]]);
$reloadedRot = imagecreatefrompng($rotOut);
Assert::type(\GdImage::class, $reloadedRot);
$rotTl = $rgbaAt($reloadedRot, 10, 10);
Assert::true($rotTl['green'] > 180 && $rotTl['red'] < 60 && $rotTl['blue'] < 60);

Assert::true($adapter->crop(60, 80, 10, 10));
Assert::same(60, $adapter->get_width());
Assert::same(80, $adapter->get_height());
Assert::true($adapter->resize(30, 40));
Assert::same(30, $adapter->get_width());
Assert::same(40, $adapter->get_height());
Assert::same(0, $adapter->sharpen(0));
Assert::same(1, $adapter->sharpen(2.5));
Assert::true($adapter->strip());
Assert::true($adapter->set_compression_quality(120)); // Clamps safely

$outJpg = $root . '/_data/tmp/out.jpg';
$adapter->write($outJpg);
$outJpgDims = getimagesize($outJpg);
Assert::type('array', $outJpgDims);
Assert::same(30, $outJpgDims[0]);
Assert::same(40, $outJpgDims[1]);
Assert::same(IMAGETYPE_JPEG, $outJpgDims[2]);

// Real EXIF stripping verification on re-encoded JPEG
Assert::notContains('SecretCamera', (string) file_get_contents($outJpg));
Assert::notContains("\xFF\xE1", (string) file_get_contents($outJpg));
if (function_exists('exif_read_data')) {
    $postExif = @exif_read_data($outJpg, 'ANY_TAG', true);
    if (is_array($postExif)) {
        Assert::false(isset($postExif['IFD0']['Make']));
        Assert::false(isset($postExif['GPS']));
        Assert::false(isset($postExif['EXIF']));
    }
}

// Write failure 500 (GdImageAdapter L227) via non-existent destination directory
Assert::exception(
    static fn () => $adapter->write($root . '/_data/tmp/missing_subdir/out.jpg'),
    HttpException::class,
    '%a?%Failed to write GD derivative from sample.jpg%a?%',
    500
);

// AVIF support check (L40/62/221): run real AVIF round-trip if supported, otherwise assert graceful 415/500
if (function_exists('imageavif') && function_exists('imagecreatefromavif')) {
    $srcAvif = $root . '/upload/2026/photo.avif';
    imageavif($imQuad, $srcAvif, 80);
    $avifAdapter = new GdImageAdapter($srcAvif);
    Assert::same(120, $avifAdapter->get_width());
    Assert::same(80, $avifAdapter->get_height());
    $avifAdapter->resize(60, 40);
    $outAvif = $root . '/_data/tmp/out.avif';
    $avifAdapter->write($outAvif);
    $avifDims = getimagesize($outAvif);
    Assert::type('array', $avifDims);
    Assert::same(60, $avifDims[0]);
    Assert::same(40, $avifDims[1]);
    $avifAdapter->destroy();
} else {
    $fakeAvif = $root . '/upload/2026/photo.avif';
    file_put_contents($fakeAvif, 'AVIF_PLACEHOLDER');
    Assert::exception(
        static fn () => new GdImageAdapter($fakeAvif),
        HttpException::class,
        'Unsupported GD image extension',
        415
    );
    // Exercises GdImageAdapter L221 ('avif' => false) + L227 (500 throw)
    Assert::exception(
        static fn () => $adapter->write($root . '/_data/tmp/out.avif'),
        HttpException::class,
        '%a?%Failed to write GD derivative from sample.jpg%a?%',
        500
    );
}

// Unsupported write extension throws 415
Assert::exception(
    static fn () => $adapter->write($root . '/_data/tmp/out.xyz'),
    HttpException::class,
    '%a?%Unsupported derivative output format%a?%',
    415
);
$adapter->destroy();

// 4. Real pixel composition assertions in compose()
$baseComposePng = $root . '/_data/tmp/base_compose.png';
$imBase = imagecreatetruecolor(60, 60);
imagefilledrectangle($imBase, 0, 0, 59, 59, imagecolorallocate($imBase, 255, 0, 0));
imagepng($imBase, $baseComposePng);

$ovGreenPng = $root . '/_data/tmp/ov_green.png';
$imOv = imagecreatetruecolor(20, 20);
imagefilledrectangle($imOv, 0, 0, 19, 19, imagecolorallocate($imOv, 0, 255, 0));
imagepng($imOv, $ovGreenPng);

$compAdapter = new GdImageAdapter($baseComposePng);
$ovAdapter = new GdImageAdapter($ovGreenPng);
// Opacity 0 leaves pixels untouched
Assert::true($compAdapter->compose($ovAdapter, 10, 10, 0));
// Opacity 50 blends red (255,0,0) + green (0,255,0) -> (~127, ~127, 0) at (10..29, 10..29)
Assert::true($compAdapter->compose($ovAdapter, 10, 10, 50));
$outComposed = $root . '/_data/tmp/composed_50.png';
$compAdapter->write($outComposed);
$composedDims = getimagesize($outComposed);
Assert::same([60, 60, IMAGETYPE_PNG], [$composedDims[0], $composedDims[1], $composedDims[2]]);
$reloadedComp = imagecreatefrompng($outComposed);
Assert::type(\GdImage::class, $reloadedComp);
$outsidePx = $rgbaAt($reloadedComp, 2, 2);
Assert::same([255, 0, 0], [$outsidePx['red'], $outsidePx['green'], $outsidePx['blue']]);
$insidePx = $rgbaAt($reloadedComp, 20, 20);
Assert::true($insidePx['red'] >= 120 && $insidePx['red'] <= 135);
Assert::true($insidePx['green'] >= 120 && $insidePx['green'] <= 135);
Assert::same(0, $insidePx['blue']);

// Opacity 100 overwrites completely with green
Assert::true($compAdapter->compose($ovAdapter, 35, 35, 100));
$outComposed100 = $root . '/_data/tmp/composed_100.png';
$compAdapter->write($outComposed100);
$reloadedComp100 = imagecreatefrompng($outComposed100);
Assert::type(\GdImage::class, $reloadedComp100);
$fullOvPx = $rgbaAt($reloadedComp100, 40, 40);
Assert::same([0, 255, 0], [$fullOvPx['red'], $fullOvPx['green'], $fullOvPx['blue']]);
$ovAdapter->destroy();
$compAdapter->destroy();

// 5. Alpha-channel preservation & dimensions for PNG, WebP, GIF (including L38 imagecreatefromgif!)
$alphaAdapter = new GdImageAdapter($srcPng);
Assert::same(100, $alphaAdapter->get_width());
Assert::same(100, $alphaAdapter->get_height());
Assert::true($alphaAdapter->rotate(90));
Assert::true($alphaAdapter->crop(80, 80, 10, 10));
Assert::true($alphaAdapter->resize(40, 40));

$outPng = $root . '/_data/tmp/out_alpha.png';
$alphaAdapter->write($outPng);
$outPngDims = getimagesize($outPng);
Assert::same([40, 40, IMAGETYPE_PNG], [$outPngDims[0], $outPngDims[1], $outPngDims[2]]);
$reloadedAlphaPng = imagecreatefrompng($outPng);
Assert::type(\GdImage::class, $reloadedAlphaPng);
$pngAlphaPx = $rgbaAt($reloadedAlphaPng, 20, 20);
Assert::true($pngAlphaPx['alpha'] >= 58 && $pngAlphaPx['alpha'] <= 70);
Assert::true($pngAlphaPx['blue'] >= 245 && $pngAlphaPx['red'] <= 10 && $pngAlphaPx['green'] <= 10);

if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')) {
    $outAlphaWebp = $root . '/_data/tmp/out_alpha.webp';
    $alphaAdapter->write($outAlphaWebp);
    $webpAlphaDims = getimagesize($outAlphaWebp);
    Assert::same([40, 40, IMAGETYPE_WEBP], [$webpAlphaDims[0], $webpAlphaDims[1], $webpAlphaDims[2]]);

    // Re-open alpha WebP through GdImageAdapter and verify alpha preservation
    $webpAlphaAdapter = new GdImageAdapter($outAlphaWebp);
    Assert::true($webpAlphaAdapter->resize(24, 24));
    $outAlphaWebp2 = $root . '/_data/tmp/out_alpha_24.webp';
    $webpAlphaAdapter->write($outAlphaWebp2);
    $webp2Dims = getimagesize($outAlphaWebp2);
    Assert::same([24, 24, IMAGETYPE_WEBP], [$webp2Dims[0], $webp2Dims[1], $webp2Dims[2]]);
    $reloadedAlphaWebp = imagecreatefromwebp($outAlphaWebp2);
    Assert::type(\GdImage::class, $reloadedAlphaWebp);
    $webpAlphaPx = $rgbaAt($reloadedAlphaWebp, 12, 12);
    Assert::true($webpAlphaPx['alpha'] >= 50 && $webpAlphaPx['alpha'] <= 78);
    Assert::true($webpAlphaPx['blue'] >= 220);
    $webpAlphaAdapter->destroy();

    // Also test non-alpha WebP rotate + getimagesize
    $outWebp = $root . '/_data/tmp/out.webp';
    $webpAdapter = new GdImageAdapter($srcWebp);
    Assert::true($webpAdapter->rotate(180));
    $webpAdapter->write($outWebp);
    $webpDims = getimagesize($outWebp);
    Assert::same([120, 80, IMAGETYPE_WEBP], [$webpDims[0], $webpDims[1], $webpDims[2]]);
    $webpAdapter->destroy();
}
$alphaAdapter->destroy();

// GIF input arm (GdImageAdapter L38) + transparency & color preservation
$gifFlipAdapter = new GdImageAdapter($srcGif);
Assert::same(60, $gifFlipAdapter->get_width());
Assert::same(40, $gifFlipAdapter->get_height());
Assert::true($gifFlipAdapter->flipHorizontal());
$outGifFlipped = $root . '/_data/tmp/out_flipped.gif';
$gifFlipAdapter->write($outGifFlipped);
$gifFlippedDims = getimagesize($outGifFlipped);
Assert::same([60, 40, IMAGETYPE_GIF], [$gifFlippedDims[0], $gifFlippedDims[1], $gifFlippedDims[2]]);
$reloadedGifFlipped = imagecreatefromgif($outGifFlipped);
Assert::type(\GdImage::class, $reloadedGifFlipped);
$gifFlipLeftPx = $rgbaAt($reloadedGifFlipped, 10, 10);
$gifFlipRightPx = $rgbaAt($reloadedGifFlipped, 50, 10);
Assert::true($gifFlipLeftPx['red'] >= 220 && $gifFlipLeftPx['green'] <= 25 && $gifFlipLeftPx['blue'] <= 25);
Assert::same(127, $gifFlipRightPx['alpha']); // Transparent half flipped from left to right!
$gifFlipAdapter->destroy();

$gifAdapter = new GdImageAdapter($srcGif);
Assert::true($gifAdapter->resize(30, 20));
$outGif = $root . '/_data/tmp/out.gif';
$outGifPng = $root . '/_data/tmp/out_from_gif.png';
$gifAdapter->write($outGif);
$gifAdapter->write($outGifPng);
$gifDims = getimagesize($outGif);
Assert::same([30, 20, IMAGETYPE_GIF], [$gifDims[0], $gifDims[1], $gifDims[2]]);
$reloadedGif = imagecreatefromgif($outGif);
Assert::type(\GdImage::class, $reloadedGif);
$gifRightPx = $rgbaAt($reloadedGif, 25, 10);
Assert::true($gifRightPx['red'] >= 220 && $gifRightPx['green'] <= 25 && $gifRightPx['blue'] <= 25);
$reloadedGifPng = imagecreatefrompng($outGifPng);
Assert::type(\GdImage::class, $reloadedGifPng);
Assert::same(127, $rgbaAt($reloadedGifPng, 5, 10)['alpha']); // Alpha preserved through resize!
$gifAdapter->destroy();

if (function_exists('imagebmp')) {
    $outBmp = $root . '/_data/tmp/out.bmp';
    $bmpAdapter = new GdImageAdapter($srcBmp);
    Assert::true($bmpAdapter->resize(40, 30));
    $bmpAdapter->write($outBmp);
    $bmpDims = getimagesize($outBmp);
    Assert::same([40, 30, IMAGETYPE_BMP], [$bmpDims[0], $bmpDims[1], $bmpDims[2]]);
    $bmpAdapter->destroy();
}

// 6. End-to-end real GD derivative & stripped-original generation (WebP + EXIF stripping)
$cfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_strip_metadata' => true,
    'picture_ext' => ['jpg', 'png', 'gif', 'webp'],
]);

if (function_exists('imagewebp')) {
    $parsedWebp = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/photo-th.webp', $cfg);
    $resWebp = DerivativeGenerator::ensureGenerated(
        $parsedWebp,
        ['id' => 10, 'path' => './upload/2026/photo.webp', 'width' => 120, 'height' => 80, 'rotation' => 0],
        $root . '/',
        $cfg
    );
    Assert::true($resWebp->generatedNow);
    $derivWebpPath = $root . '/_data/i/upload/2026/photo-th.webp';
    Assert::true(is_file($derivWebpPath));
    $derivWebpDims = getimagesize($derivWebpPath);
    Assert::same([120, 80, IMAGETYPE_WEBP], [$derivWebpDims[0], $derivWebpDims[1], $derivWebpDims[2]]);
}

$strippedParsed = new PiwigoPrivacy\ParsedDerivative(
    postfix: 'stripped',
    type: 'stripped',
    params: new DerivativeParams(SizingParams::classic(120, 80)),
    srcRelPath: './upload/2026/sample.jpg',
    derivativeRelPath: './_data/i/upload/2026/sample-stripped.jpg',
    ext: '.jpg',
    isRepresentativeSource: false,
    isThemeOrPluginSource: false,
);
$resStrip = DerivativeGenerator::ensureStrippedOriginal(
    $strippedParsed,
    ['id' => 11, 'path' => './upload/2026/sample.jpg', 'width' => 120, 'height' => 80],
    $root . '/',
    $cfg
);
Assert::true($resStrip->generatedNow);
$strippedPath = $root . '/_data/i/upload/2026/sample-stripped.jpg';
Assert::true(is_file($strippedPath));
$strippedDims = getimagesize($strippedPath);
Assert::same([120, 80, IMAGETYPE_JPEG], [$strippedDims[0], $strippedDims[1], $strippedDims[2]]);
Assert::notContains('SecretCamera', (string) file_get_contents($strippedPath));
if (function_exists('exif_read_data')) {
    $strippedExif = @exif_read_data($strippedPath, 'ANY_TAG', true);
    if (is_array($strippedExif)) {
        Assert::false(isset($strippedExif['IFD0']['Make']));
        Assert::false(isset($strippedExif['GPS']));
    }
}
$resStrip2 = DerivativeGenerator::ensureStrippedOriginal(
    $strippedParsed,
    ['id' => 11, 'path' => './upload/2026/sample.jpg', 'width' => 120, 'height' => 80],
    $root . '/',
    $cfg
);
Assert::false($resStrip2->generatedNow);

// 7. rotate(0), pwg_image-wrapped GdImage overlay in compose() with pixel check, and post-destroy guards
$guardAdapter = new GdImageAdapter($baseComposePng);
Assert::true($guardAdapter->rotate(0));
$rawGd = imagecreatetruecolor(10, 10);
imagefilledrectangle($rawGd, 0, 0, 9, 9, imagecolorallocate($rawGd, 0, 0, 255));
$pwgWrappedOverlay = (object) ['image' => (object) ['image' => $rawGd]];
Assert::true($guardAdapter->compose($pwgWrappedOverlay, 4, 4, 100));
$wrappedOut = $root . '/_data/tmp/wrapped_compose.png';
$guardAdapter->write($wrappedOut);
$reloadedWrapped = imagecreatefrompng($wrappedOut);
Assert::type(\GdImage::class, $reloadedWrapped);
$wrappedPx = $rgbaAt($reloadedWrapped, 8, 8);
Assert::same([0, 0, 255], [$wrappedPx['red'], $wrappedPx['green'], $wrappedPx['blue']]);
Assert::false($guardAdapter->compose(new stdClass(), 0, 0, 50));

$guardAdapter->destroy();
Assert::same(0, $guardAdapter->get_width());
Assert::same(0, $guardAdapter->get_height());
Assert::false($guardAdapter->rotate(90));
Assert::false($guardAdapter->flipHorizontal());
Assert::false($guardAdapter->flipVertical());
Assert::false($guardAdapter->crop(10, 10, 0, 0));
Assert::false($guardAdapter->resize(10, 10));
Assert::same(0, $guardAdapter->sharpen(10));
Assert::false($guardAdapter->compose($pwgWrappedOverlay, 0, 0, 50));
Assert::exception(
    static fn () => $guardAdapter->write($root . '/_data/tmp/after_destroy.jpg'),
    HttpException::class,
    'GD image canvas missing',
    500
);
