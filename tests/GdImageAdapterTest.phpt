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

// Create real raster test images (JPEG, transparent PNG, GIF, BMP, WebP, watermark PNG).
$srcJpg = $root . '/upload/2026/sample.jpg';
$im = imagecreatetruecolor(120, 80);
$red = imagecolorallocate($im, 200, 30, 30);
imagefilledrectangle($im, 0, 0, 119, 79, $red);
imagejpeg($im, $srcJpg, 90);

$srcPng = $root . '/upload/2026/alpha.png';
$imPng = imagecreatetruecolor(100, 100);
imagealphablending($imPng, false);
imagesavealpha($imPng, true);
$trans = imagecolorallocatealpha($imPng, 0, 0, 255, 64);
imagefilledrectangle($imPng, 0, 0, 99, 99, $trans);
imagepng($imPng, $srcPng);

$wmPng = $root . '/themes/default/wm.png';
imagepng($imPng, $wmPng);

$srcGif = $root . '/upload/2026/anim.gif';
imagegif($im, $srcGif);

$srcBmp = $root . '/upload/2026/pic.bmp';
if (function_exists('imagebmp')) {
    imagebmp($im, $srcBmp);
}

$srcWebp = $root . '/upload/2026/photo.webp';
if (function_exists('imagewebp')) {
    imagewebp($im, $srcWebp, 85);
}

$badFile = $root . '/upload/2026/corrupt.jpg';
file_put_contents($badFile, 'NOT_A_VALID_JPEG_STREAM');

$txtFile = $root . '/upload/2026/notes.txt';
file_put_contents($txtFile, 'plain text');

// 1. supportsExtension checks
Assert::true(GdImageAdapter::supportsExtension('jpg'));
Assert::true(GdImageAdapter::supportsExtension('PNG'));
Assert::true(GdImageAdapter::supportsExtension('gif'));
Assert::true(GdImageAdapter::supportsExtension('bmp'));
Assert::same(function_exists('imagewebp'), GdImageAdapter::supportsExtension('webp'));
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

// 3. Transform operations on JPEG & alpha-preserving PNG
$adapter = new GdImageAdapter($srcJpg);
Assert::same(120, $adapter->get_width());
Assert::same(80, $adapter->get_height());
Assert::true($adapter->rotate(90));
Assert::same(80, $adapter->get_width());
Assert::same(120, $adapter->get_height());
Assert::true($adapter->flipHorizontal());
Assert::true($adapter->flipVertical());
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

$wmAdapter = new GdImageAdapter($wmPng);
Assert::true($adapter->compose($wmAdapter, 2, 2, 50));
Assert::true($adapter->compose($wmAdapter, 0, 0, 0));

$outJpg = $root . '/_data/tmp/out.jpg';
$outPng = $root . '/_data/tmp/out.png';
$outGif = $root . '/_data/tmp/out.gif';
$adapter->write($outJpg);
$adapter->write($outPng);
$adapter->write($outGif);
Assert::true(is_file($outJpg) && filesize($outJpg) > 0);
Assert::true(is_file($outPng) && filesize($outPng) > 0);
Assert::true(is_file($outGif) && filesize($outGif) > 0);

if (function_exists('imagebmp')) {
    $outBmp = $root . '/_data/tmp/out.bmp';
    $bmpAdapter = new GdImageAdapter($srcBmp);
    $bmpAdapter->resize(40, 30);
    $bmpAdapter->write($outBmp);
    Assert::true(is_file($outBmp) && filesize($outBmp) > 0);
    $bmpAdapter->destroy();
}

if (function_exists('imagewebp')) {
    $outWebp = $root . '/_data/tmp/out.webp';
    $webpAdapter = new GdImageAdapter($srcWebp);
    $webpAdapter->rotate(180);
    $webpAdapter->write($outWebp);
    Assert::true(is_file($outWebp) && filesize($outWebp) > 0);
    $webpAdapter->destroy();
}

// Unsupported write extension throws 415
Assert::exception(
    static fn () => $adapter->write($root . '/_data/tmp/out.xyz'),
    HttpException::class,
    '%a?%Unsupported derivative output format%a?%',
    415
);
$wmAdapter->destroy();
$adapter->destroy();

// 4. End-to-end real GD derivative & stripped-original generation (PWG-002 WebP + SEC-009)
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
    Assert::true(is_file($root . '/_data/i/upload/2026/photo-th.webp'));
}

// ensureStrippedOriginal generates cached copy in _data/i/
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
Assert::true(is_file($root . '/_data/i/upload/2026/sample-stripped.jpg'));
// Second call hits cache
$resStrip2 = DerivativeGenerator::ensureStrippedOriginal(
    $strippedParsed,
    ['id' => 11, 'path' => './upload/2026/sample.jpg', 'width' => 120, 'height' => 80],
    $root . '/',
    $cfg
);
Assert::false($resStrip2->generatedNow);

// 5. rotate(0), pwg_image-wrapped GdImage overlay in compose(), and post-destroy safe false/500 guards
$guardAdapter = new GdImageAdapter($srcJpg);
Assert::true($guardAdapter->rotate(0));
$rawGd = imagecreatetruecolor(10, 10);
$pwgWrappedOverlay = (object) ['image' => (object) ['image' => $rawGd]];
Assert::true($guardAdapter->compose($pwgWrappedOverlay, 1, 1, 80));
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

