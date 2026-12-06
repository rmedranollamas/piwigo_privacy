<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/helpers/SqlitePiwigoDb.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\AccessVerifier;
use PiwigoPrivacy\AuthenticatedPrincipal;
use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\DerivativeResult;
use PiwigoPrivacy\HttpException;
use PiwigoPrivacy\ParsedDerivative;
use PiwigoPrivacy\RequestParser;
use PiwigoPrivacy\ResolvedMedia;
use Tester\Assert;

define('ACCESS_GUEST', 1);

$conf = [
    'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    'file_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'tif', 'pdf', 'svg'],
    'enable_formats' => true,
    'upload_dir' => '../upload',
];

$db = new SqlitePiwigoDb('piwigo_', '2026-12-06 12:00:00');
$db->installGlobalFunctions();

$GLOBALS['av_state'] = [
    'is_admin' => false,
    'is_guest' => true,
    'guest_access' => true,
];
$GLOBALS['user'] = [
    'id' => 2,
    'level' => 0,
    'enabled_high' => 'false',
    'forbidden_categories' => '10',
    'image_access_type' => 'NOT IN',
    'image_access_list' => '',
];

function check_status(int $level): void
{
    throw new RuntimeException('check_status must not be called in AccessVerifier!');
}

function is_autorize_status(int $accessType): bool
{
    if ($accessType >= ACCESS_GUEST && $GLOBALS['av_state']['is_guest']) {
        return (bool) $GLOBALS['av_state']['guest_access'];
    }
    return true;
}

function is_admin(): bool
{
    return (bool) $GLOBALS['av_state']['is_admin'];
}

function is_a_guest(): bool
{
    return (bool) $GLOBALS['av_state']['is_guest'];
}

// Seed base categories and images in real SQLite
$db->seedCategory(1, 'Public');
$db->seedCategory(10, 'Private', 'private');
$db->seedCategory(11, 'Private2', 'private');

$db->seedImage(101, './galleries/pub/README', level: 0, width: 100, height: 100, representativeExt: 'txt');
$db->linkImageCategories(101, [1]);

$db->seedImage(102, './galleries/priv/secret.jpg', level: 0, width: 4000, height: 3000);
$db->linkImageCategories(102, [10]); // forbidden category 10
$db->seedFormat(102, 'dng', formatId: 8);

$db->seedImage(103, './upload/2026/11/vid.mp4', level: 0, width: 3840, height: 2160, representativeExt: 'jpg');
$db->linkImageCategories(103, [1]);

$db->seedImage(104, './upload/2026/11/vid.other.mp4', level: 0, width: 3840, height: 2160, representativeExt: 'jpg');
$db->linkImageCategories(104, [10]);

$db->seedImage(105, './upload/2026/11/scan.tif', level: 0, width: 5000, height: 4000, representativeExt: 'png');
$db->linkImageCategories(105, [1]);

$db->seedImage(106, './upload/2026/11/lounge_orphan.jpg', level: 0, width: 4000, height: 3000);
// 106 intentionally has ZERO category rows (lounge / orphan!)

$db->seedImage(107, './upload/2026/11/small_ok.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(107, [1]);
$db->seedFormat(107, 'dng', formatId: 9);

$db->seedImage(108, './upload/2026/11/photo_lvl4.jpg', level: 4, width: 1200, height: 800);
$db->linkImageCategories(108, [1]);

$db->seedImage(109, './upload/2026/11/clip.tif', level: 0, width: 5000, height: 4000, representativeExt: 'jpg');
$db->linkImageCategories(109, [10]);

$db->seedImage(110, './upload/2026/11/clip.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(110, [1]);

$db->seedImage(111, '../upload/2026/11/parent_photo.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(111, [1]);
$db->seedFormat(111, 'dng', formatId: 10);

$db->seedPshareKey(str_repeat('ShareKey12', 3), 102, '2026-12-06 13:00:00');
$db->seedPshareKey(str_repeat('OldKey1234', 3), 102, '2026-12-06 11:59:59');
$db->seedPshareKey(str_repeat('TiffShare1', 3), 105, null);

$tmpRoot = create_test_temp_dir('pwg_priv_av_');
mkdir($tmpRoot . '/themes/modus', 0755, true);
mkdir($tmpRoot . '/plugins/piwigo_privacy', 0755, true);
file_put_contents($tmpRoot . '/themes/modus/icon.png', 'pngdata');
file_put_contents($tmpRoot . '/plugins/piwigo_privacy/default.png', 'pngdata');

$cfg = Config::fromPiwigoConf($conf);

// SEC-03 #1: Dotless README in public gallery cannot grant access to private image or sibling files.
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/secret.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// SEC-03 #2: Prefix collision vid.other.jpg (forbidden image 104) MUST NOT match vid.mp4 (public 103).
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid.other.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// Public video pwg_representative poster (103) IS allowed for non-HD guests!
$repVid = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_REPRESENTATIVE, $repVid->kind);
Assert::same('./upload/2026/11/pwg_representative/vid.jpg', $repVid->serveRelPath);

// Section 5.1: Public 4K MP4 video playback IS allowed for non-HD users (enabled_high = false)!
$origVid = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/vid.mp4'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $origVid->kind);

// SEC-03 #3: Full-resolution 5000x4000 TIFF representative PNG blocked for enabled_high = false!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/scan.png'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// High-res original blocked for guest -> 401; for logged-in non-HD user -> 403!
$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['user']['id'] = 5;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/scan.png'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);

// Small original (800x600 <= XXLARGE 1656x1242) IS allowed for non-HD user!
$smallOrig = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/small_ok.jpg', $smallOrig->serveRelPath);

// Explicit image privacy level 4 blocked for level-0 user -> 403.
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/photo_lvl4.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);

// Multiple Formats (pwg_format/) blocked without enabled_high, allowed WITH enabled_high!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/small_ok.dng'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['user']['enabled_high'] = 'true';
$fmtRes = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/small_ok.dng'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_FORMAT, $fmtRes->kind);
Assert::same('./upload/2026/11/pwg_format/small_ok.dng', $fmtRes->serveRelPath);

// ARCH-05: Lounge / Orphan (106) fails for non-admin, SUCCEEDS for Admin!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/lounge_orphan.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['av_state']['is_admin'] = true;
$adminLounge = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/lounge_orphan.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/lounge_orphan.jpg', $adminLounge->serveRelPath);

// Private Share: guest can view IMG_MEDIUM of forbidden image 102 with valid key, NOT IMG_XXLARGE and NOT expired key!
$GLOBALS['av_state']['is_admin'] = false;
$GLOBALS['av_state']['is_guest'] = true;
$GLOBALS['user']['id'] = 2;
$GLOBALS['user']['enabled_high'] = 'false';

$pshareMed = AccessVerifier::verify(
    RequestParser::parse([
        'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('ShareKey12', 3),
    ], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::true($pshareMed->grantedViaPshare);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/i.php?/galleries/priv/secret-xx.jpg&pshare=' . str_repeat('ShareKey12', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('OldKey1234', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// Real SQLite NOW() boundary check: expire_on <= NOW() is denied, expire_on > NOW() is allowed!
$db->seedPshareKey(str_repeat('EqBoundKey', 3), 102, '2026-12-06 12:00:00'); // == NOW()
$db->seedPshareKey(str_repeat('GtBoundKey', 3), 102, '2026-12-06 12:00:01'); // +1s > NOW()
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('EqBoundKey', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);
$gtKeyOk = AccessVerifier::verify(
    RequestParser::parse([
        'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('GtBoundKey', 3),
    ], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::true($gtKeyOk->grantedViaPshare);
// Advance simulated DB clock by 1 second -> same key hits expire_on === NOW() and is denied!
$db->setNow('2026-12-06 12:00:01');
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('GtBoundKey', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);
$db->setNow('2026-12-06 12:00:00');

// pshare explicitly blocked on pwg_format/ (allowPshare: false) even with a valid non-expired token on image 102!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/galleries/priv/pwg_format/secret.dng?pshare=' . str_repeat('ShareKey12', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// Derivative fallback protection: non-HD user cannot bypass HD limit via unchangedFallback to large source.
$secretRow = ['id' => 102, 'path' => './galleries/priv/secret.jpg', 'level' => 0, 'width' => 4000, 'height' => 3000, 'representative_ext' => null];
$mediaFallback = new ResolvedMedia(
    kind: ResolvedMedia::KIND_DERIVATIVE,
    serveRelPath: './_data/i/galleries/priv/secret-me.jpg',
    elementInfo: $secretRow,
    parsedDerivative: DerivativeGenerator::parseRequestPath('./_data/i/galleries/priv/secret-me.jpg', $cfg),
    enabledHigh: false,
);
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted(
        $mediaFallback,
        new DerivativeResult('./galleries/priv/secret.jpg', false, unchangedFallback: true)
    ),
    HttpException::class,
    null,
    401
);

// Small original unchangedFallback with enabledHigh=false IS permitted (exercises L352 no-op fallthrough exit)
$smallMediaFallback = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/small_ok-me.jpg', $cfg),
    ['id' => 107, 'path' => './upload/2026/11/small_ok.jpg', 'level' => 0, 'width' => 800, 'height' => 600, 'representative_ext' => null],
    enabledHigh: false,
);
AccessVerifier::assertDerivativeFallbackPermitted(
    $smallMediaFallback,
    new DerivativeResult('./upload/2026/11/small_ok.jpg', false, unchangedFallback: true)
);

// Theme derivative succeeds without DB row, while piwigo_privacy plugin internal image derivative is blocked (403).
$themeMedia = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/icon-sq.png'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE_THEME, $themeMedia->kind);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/piwigo_privacy/default-sq.png'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);

// ISM-1.2: guest_access=false blocks regular level=0 guest access with 401 (no check_status exit!),
// while STILL allowing login-page theme derivatives AND valid ?pshare= links!
$GLOBALS['av_state']['guest_access'] = false;
$GLOBALS['av_state']['is_guest'] = true;
$GLOBALS['av_state']['is_admin'] = false;
$privCfg = Config::fromPiwigoConf(array_merge($conf, ['guest_access' => false]));

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $privCfg),
        $privCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

$themeOnPriv = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/icon-sq.png'], $privCfg),
    $privCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE_THEME, $themeOnPriv->kind);

$pshareOnPriv = AccessVerifier::verify(
    RequestParser::parse([
        'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('ShareKey12', 3),
    ], $privCfg),
    $privCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::true($pshareOnPriv->grantedViaPshare);

$GLOBALS['av_state']['guest_access'] = true;

// ISM-4.3: Representative fallback protection blocks unchangedFallback on 5000x4000 TIFF representative!
$repParsed = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/pwg_representative/scan-me.png', $cfg);
$repFallbackMedia = new ResolvedMedia(
    kind: ResolvedMedia::KIND_DERIVATIVE,
    serveRelPath: './_data/i/upload/2026/11/pwg_representative/scan-me.png',
    elementInfo: ['id' => 105, 'path' => './upload/2026/11/scan.tif', 'level' => 0, 'width' => 5000, 'height' => 4000, 'representative_ext' => 'png'],
    parsedDerivative: $repParsed,
    enabledHigh: false,
);
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted(
        $repFallbackMedia,
        new DerivativeResult('./upload/2026/11/pwg_representative/scan.png', false, unchangedFallback: true)
    ),
    HttpException::class,
    null,
    401
);

// ISM-4.3: Direct pwg_representative/scan.png with pshare on 5000x4000 TIFF blocked (> IMG_MEDIUM).
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/upload/2026/11/pwg_representative/scan.png?pshare=' . str_repeat('TiffShare1', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// ISM-5.4: Same-stem sibling collision (forbidden clip.tif before public clip.mp4) still authorizes clip.mp4!
$clipRes = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/clip.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(110, (int) $clipRes->elementInfo['id']);

// ISM-5.4: Per-image image_access_list ACLs enforced via ic.image_id.
$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['user']['id'] = 5;
$GLOBALS['user']['image_access_list'] = '107';
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['user']['image_access_list'] = '';

// Multi-category image ACL: image in BOTH forbidden (10) and authorized (1) categories -> ALLOWED;
// image ONLY in forbidden categories (10, 11) -> 403!
$db->seedImage(401, './upload/2026/11/multicat_ok.jpg', level: 0, width: 640, height: 480);
$db->linkImageCategories(401, [10, 1]);
$db->seedFormat(401, 'dng', formatId: 11);

$db->seedImage(402, './upload/2026/11/multicat_priv.jpg', level: 0, width: 640, height: 480);
$db->linkImageCategories(402, [10, 11]);

$GLOBALS['user']['forbidden_categories'] = '10,11';
$multiCatOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/multicat_ok.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(401, (int) $multiCatOk->elementInfo['id']);

$GLOBALS['user']['enabled_high'] = 'true';
$multiCatFmtOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/multicat_ok.dng'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(401, (int) $multiCatFmtOk->elementInfo['id']);
$GLOBALS['user']['enabled_high'] = 'false';

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/multicat_priv.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['user']['forbidden_categories'] = '10';

// SQL LIKE wildcard characters (`%`, `_`) in pwg_representative/ and pwg_format/ filenames must NOT leak siblings!
$wildCfg = Config::fromPiwigoConf(array_merge($conf, ['piwigo_privacy_allow_special_chars' => true]));
$db->seedImage(410, './upload/2026/11/wild_1.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(410, [10]); // forbidden
$db->seedImage(411, './upload/2026/11/wildX1.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(411, [1]);  // public wildcard decoy

$db->seedImage(412, './upload/2026/11/pct%test.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(412, [10]); // forbidden
$db->seedImage(413, './upload/2026/11/pctANYtest.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(413, [1]);  // public wildcard decoy

$db->seedImage(414, './upload/2026/11/pub%ok_2.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(414, [1]);  // public
$db->seedImage(415, './upload/2026/11/pubXYZokA2.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(415, [10]); // forbidden decoy

$db->seedImage(416, './upload/2026/11/fmt_1.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(416, [10]);
$db->seedFormat(416, 'dng', formatId: 12);
$db->seedImage(417, './upload/2026/11/fmtX1.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(417, [1]);
$db->seedFormat(417, 'dng', formatId: 13);

$db->seedImage(418, './upload/2026/11/fmt%test.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(418, [10]);
$db->seedFormat(418, 'dng', formatId: 14);
$db->seedImage(419, './upload/2026/11/fmtANYtest.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(419, [1]);
$db->seedFormat(419, 'dng', formatId: 15);

$db->seedImage(420, './upload/2026/11/fmt%pub_2.jpg', level: 0, width: 800, height: 600);
$db->linkImageCategories(420, [1]);
$db->seedFormat(420, 'dng', formatId: 16);

$GLOBALS['user']['enabled_high'] = 'true';
foreach ([
    '/upload/2026/11/pwg_representative/wild_1.jpg',
    '/upload/2026/11/pwg_representative/pct%25test.jpg',
    '/upload/2026/11/pwg_format/fmt_1.dng',
    '/upload/2026/11/pwg_format/fmt%25test.dng',
] as $wildcardForbiddenUri) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $wildcardForbiddenUri], $wildCfg),
            $wildCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
$pubWildRep = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/pub%25ok_2.jpg'], $wildCfg),
    $wildCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(414, (int) $pubWildRep->elementInfo['id']);
Assert::contains('pub\\\\%ok\\\\_2.', implode("\n", $db->getQueryLog()));

$pubWildFmt = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/fmt%25pub_2.dng'], $wildCfg),
    $wildCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(420, (int) $pubWildFmt->elementInfo['id']);
$GLOBALS['user']['enabled_high'] = 'false';

// ISM-5.3: Parent ../upload/2026/11/pwg_format/parent_photo.dng resolves and preserves '../' prefix!
$GLOBALS['user']['enabled_high'] = 'true';
$parentFmt = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/parent_photo.dng'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('../upload/2026/11/pwg_format/parent_photo.dng', $parentFmt->serveRelPath);

// SEC-013: gallery_locked blocks non-admin with 503 (including valid pshare!) and permits admin
$lockedCfg = Config::fromPiwigoConf(['gallery_locked' => true]);
$GLOBALS['av_state']['is_admin'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $lockedCfg),
        $lockedCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%locked%a?%',
    503
);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('ShareKey12', 3)], $lockedCfg),
        $lockedCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%locked%a?%',
    503
);
$GLOBALS['av_state']['is_admin'] = true;
$adminLockedOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $lockedCfg),
    $lockedCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $adminLockedOk->kind);
$GLOBALS['av_state']['is_admin'] = false;

// SEC-003: Empty IN allowlist fails closed immediately without querying SQL
$emptyInPrincipal = new AuthenticatedPrincipal(
    userId: 5,
    isAdmin: false,
    isGuest: false,
    statusAuthorized: true,
    level: 4,
    enabledHigh: false,
    forbiddenCategories: '',
    imageAccessType: 'IN',
    imageAccessList: '',
    permissionCacheVerified: true,
);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg),
        $cfg,
        $emptyInPrincipal,
        $tmpRoot
    ),
    HttpException::class,
    'Access Denied',
    403
);

// Formats disabled (403) & non-HD format denied (403)
$noFmtCfg = Config::fromPiwigoConf(['enable_formats' => false]);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/parent_photo.dng'], $noFmtCfg),
        $noFmtCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Formats disabled',
    403
);
$GLOBALS['user']['enabled_high'] = 'false';
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/parent_photo.dng'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);

// DEP-007, SEC-017, BUG-017: pshare permits streamable .mp4 & <= IMG_MEDIUM custom derivative, blocks .zip & large original!
$db->seedImage(120, './upload/2026/11/archive.zip', level: 8, representativeExt: 'jpg');
$db->seedImage(122, './upload/2026/11/priv_vid.mp4', level: 8, width: 1920, height: 1080, representativeExt: 'jpg');
$db->seedImage(123, './upload/2026/11/priv_small.jpg', level: 8, width: 400, height: 300);
$db->seedPshareKey(str_repeat('ZipShare12', 3), 120, null);
$db->seedPshareKey(str_repeat('VidShare12', 3), 122, null);
$db->seedPshareKey(str_repeat('SmlShare12', 3), 123, null);

$zipCfg = Config::fromPiwigoConf([
    'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    'file_ext' => ['jpg', 'png', 'mp4', 'zip', 'webm', 'vtt'],
    'piwigo_privacy_strip_metadata' => true,
]);
$GLOBALS['av_state']['is_guest'] = true;
$GLOBALS['user']['id'] = 2;

$pshareVid = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/priv_vid.mp4?pshare=' . str_repeat('VidShare12', 3)], $zipCfg),
    $zipCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $pshareVid->kind);
Assert::true($pshareVid->grantedViaPshare);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/archive.zip?pshare=' . str_repeat('ZipShare12', 3)], $zipCfg),
        $zipCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%non-streamable%a?%',
    401
);

// Small original via pshare with strip_metadata=true -> KIND_STRIPPED_ORIGINAL
$pshareSmall = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/priv_small.jpg?pshare=' . str_repeat('SmlShare12', 3)], $zipCfg),
    $zipCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_STRIPPED_ORIGINAL, $pshareSmall->kind);

// Large original via pshare -> 401
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/galleries/priv/secret.jpg?pshare=' . str_repeat('ShareKey12', 3)], $zipCfg),
        $zipCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%limited to medium%a?%',
    401
);

// BUG-017: IMG_CUSTOM within IMG_MEDIUM bounds permitted via pshare
$cuSmall = new DerivativeParams(SizingParams::classic(300, 200));
$cuSmallTok = [];
$cuSmall->add_url_tokens($cuSmallTok);
ImageStdParams::$custom[implode('_', $cuSmallTok)] = time();
$pshareCustomOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/i.php?/galleries/priv/secret-cu_s300x200.jpg&pshare=' . str_repeat('ShareKey12', 3)], $zipCfg),
    $zipCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::true($pshareCustomOk->grantedViaPshare);

// DEP-006: piwigo-videojs companion .webm, .vtt, and -th_5.jpg scrubber thumbnail inside pwg_representative/
$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['user']['id'] = 5;
foreach (['vid.webm', 'vid.vtt', 'vid-th_5.jpg'] as $vjsCompanion) {
    $vjsRes = AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/' . $vjsCompanion], $zipCfg),
        $zipCfg,
        $GLOBALS['user'],
        $tmpRoot
    );
    Assert::same(103, (int) $vjsRes->elementInfo['id']);
}

// SEC-008: plugins/* derivative requires authentication when guestAccess=false; missing file returns 404 to admin/authenticated user vs 403 to guest on themes/
mkdir($tmpRoot . '/plugins/other_plugin', 0755, true);
file_put_contents($tmpRoot . '/plugins/other_plugin/logo.png', 'LOGO');
file_put_contents($tmpRoot . '/outside_secret.png', 'SECRET');
@symlink($tmpRoot . '/outside_secret.png', $tmpRoot . '/themes/modus/escape.png');
@symlink($tmpRoot . '/outside_secret.png', $tmpRoot . '/plugins/other_plugin/escape.png');

$noGuestCfg = Config::fromPiwigoConf(['guest_access' => false]);
$GLOBALS['av_state']['is_guest'] = true;
$GLOBALS['av_state']['guest_access'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $noGuestCfg),
        $noGuestCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/default/nonexistent-sq.png'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Access Denied',
    403
);

// Authenticated non-admin vs admin with guestAccess=false on plugins/* missing file -> 404 (not 403)
$authPluginP = new AuthenticatedPrincipal(5, false, false, true, 0, false, '', 'NOT IN', '', true);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/missing-sq.png'], $noGuestCfg),
        $noGuestCfg,
        $authPluginP,
        $tmpRoot
    ),
    HttpException::class,
    null,
    404
);
$adminPluginP = new AuthenticatedPrincipal(1, true, false, true, 8, true, '', 'NOT IN', '', true);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/missing-sq.png'], $noGuestCfg),
        $noGuestCfg,
        $adminPluginP,
        $tmpRoot
    ),
    HttpException::class,
    null,
    404
);

// Real filesystem symlink escape inside themes/ and plugins/* -> 403!
if (is_link($tmpRoot . '/themes/modus/escape.png')) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/escape-sq.png'], $cfg),
            $cfg,
            $authPluginP,
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
if (is_link($tmpRoot . '/plugins/other_plugin/escape.png')) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/escape-sq.png'], $cfg),
            $cfg,
            $authPluginP,
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}

$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['av_state']['guest_access'] = true;

// PWG-007: Null DB width/height resolved from disk via @getimagesize()
mkdir($tmpRoot . '/upload/2026/11', 0755, true);
$imSmallDisk = imagecreatetruecolor(200, 150);
imagejpeg($imSmallDisk, $tmpRoot . '/upload/2026/11/null_dims.jpg', 80);
$db->seedImage(121, './upload/2026/11/null_dims.jpg', level: 0);
$db->linkImageCategories(121, [1]);
$nullDimsMedia = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/null_dims.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot . '/'
);
Assert::same(ResolvedMedia::KIND_STRIPPED_ORIGINAL, $nullDimsMedia->kind);

// Action.php helper assertActionDownloadResolutionPermitted
AccessVerifier::assertActionDownloadResolutionPermitted(true, 'f', 'pwg_format', true, null, 403);
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(false, 'f', '', false, null, 403),
    HttpException::class,
    null,
    403
);
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
        false,
        'r',
        'pwg_representative',
        false,
        ['id' => 105, 'path' => './upload/2026/11/scan.tif', 'width' => 5000, 'height' => 4000],
        403
    ),
    HttpException::class,
    null,
    403
);

// Additional AccessVerifier branches: statusAuthorized=false, permissionCacheVerified=false, missing original/rep/format, non-HD large original, fallback checks, NFD/NFC
$unauthStatusPrincipal = new AuthenticatedPrincipal(
    userId: 2, isAdmin: false, isGuest: true, statusAuthorized: false, level: 0,
    enabledHigh: false, forbiddenCategories: '', imageAccessType: 'NOT IN', imageAccessList: '', permissionCacheVerified: true
);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $unauthStatusPrincipal, $tmpRoot),
    HttpException::class,
    null,
    401
);

$unverifiedCachePrincipal = new AuthenticatedPrincipal(
    userId: 5, isAdmin: false, isGuest: false, statusAuthorized: true, level: 4,
    enabledHigh: false, forbiddenCategories: '', imageAccessType: 'NOT IN', imageAccessList: '', permissionCacheVerified: false
);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $unverifiedCachePrincipal, $tmpRoot),
    HttpException::class,
    null,
    403
);

$db->updateImage(108, ['width' => 4000, 'height' => 3000]);
$GLOBALS['user']['level'] = 4;
foreach ([
    '/upload/2026/11/does_not_exist.jpg',
    '/upload/2026/11/pwg_representative/does_not_exist.jpg',
    '/upload/2026/11/pwg_format/does_not_exist.dng',
    '/upload/2026/11/pwg_representative/scan.png',
    '/upload/2026/11/photo_lvl4.jpg',
] as $deniedUri) {
    Assert::exception(
        static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => $deniedUri], $cfg), $cfg, $GLOBALS['user'], $tmpRoot),
        HttpException::class,
        null,
        403
    );
}

// Top-level pwg_representative/ and pwg_format/ with no gallery parent directory return null from buildSiblingPrefixQuery() (L944/L1056/L1116)
$repRootCfg = Config::fromPiwigoConf(['upload_dir' => 'pwg_representative']);
foreach (['/pwg_representative/orphan.jpg', '/_data/i/pwg_representative/orphan-sq.jpg'] as $orphanRepUri) {
    Assert::exception(
        static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => $orphanRepUri], $repRootCfg), $repRootCfg, $GLOBALS['user'], $tmpRoot),
        HttpException::class,
        null,
        403
    );
}
$fmtRootCfg = Config::fromPiwigoConf(['upload_dir' => 'pwg_format', 'enable_formats' => true]);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/pwg_format/orphan.dng'], $fmtRootCfg), $fmtRootCfg, $GLOBALS['user'], $tmpRoot),
    HttpException::class,
    null,
    403
);

// assertDerivativeFallbackPermitted: theme blocked (403), enabledHigh allowed, video poster allowed
$themeFallbackMedia = ResolvedMedia::forThemeDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/themes/default/icon-sq.png', $cfg)
);
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted($themeFallbackMedia, new DerivativeResult('./themes/default/icon.png', false, unchangedFallback: true)),
    HttpException::class,
    null,
    403
);
$hdMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/scan-me.jpg', $cfg),
    $secretRow,
    enabledHigh: true
);
AccessVerifier::assertDerivativeFallbackPermitted($hdMedia, new DerivativeResult('./galleries/priv/secret.jpg', false, unchangedFallback: true));

$vidRepMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/pwg_representative/vid-me.jpg', $cfg),
    ['id' => 103, 'path' => './upload/2026/11/vid.mp4', 'level' => 0, 'width' => 3840, 'height' => 2160, 'representative_ext' => 'jpg'],
    enabledHigh: false
);
AccessVerifier::assertDerivativeFallbackPermitted($vidRepMedia, new DerivativeResult('./upload/2026/11/pwg_representative/vid.jpg', false, unchangedFallback: true));

// BUG-018: Unicode NFD in request matches NFC in DB via Normalizer
if (class_exists(\Normalizer::class)) {
    $utfCfg = Config::fromPiwigoConf(['piwigo_privacy_allow_special_chars' => true]);
    $db->seedImage(125, "./upload/2026/11/caf\u{00E9}.jpg", level: 0, width: 400, height: 300);
    $db->linkImageCategories(125, [1]);
    $nfdUri = '/upload/2026/11/' . rawurlencode("cafe\u{0301}.jpg");
    $nfcResolved = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => $nfdUri], $utfCfg), $utfCfg, $GLOBALS['user'], $tmpRoot);
    Assert::same(125, (int) $nfcResolved->elementInfo['id']);
}

// Representative derivative (ok + missing), pshare fallback check, and self-dir symlink block (SEC-008, L700)
$repDerivOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/11/pwg_representative/vid-sq.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE, $repDerivOk->kind);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/11/pwg_representative/missing_rep-sq.jpg'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Access Denied',
    403
);

$pshareFallbackMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/galleries/priv/secret-me.jpg', $cfg),
    $secretRow,
    enabledHigh: false,
    grantedViaPshare: true
);
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted(
        $pshareFallbackMedia,
        new DerivativeResult('./galleries/priv/secret.jpg', false, unchangedFallback: true)
    ),
    HttpException::class,
    null,
    403
);

// Symlinked self-plugin directory where realpath(plugins/<self>) resolves inside plugins/ AND inside piwigo_privacy's own dir (L700)!
$selfRepoReal = realpath(__DIR__ . '/..');
Assert::type('string', $selfRepoReal);
$selfRoot = create_test_temp_dir('pwg_priv_self_');
@symlink(dirname($selfRepoReal), $selfRoot . '/plugins');
if (is_link($selfRoot . '/plugins') && is_file($selfRepoReal . '/default.png')) {
    $customDirCfg = Config::fromPiwigoConf($conf, 'non_matching_plugin_dir');
    $repoDirName = basename($selfRepoReal);
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/' . $repoDirName . '/default-sq.png'], $customDirCfg),
            $customDirCfg,
            $authPluginP,
            $selfRoot
        ),
        HttpException::class,
        'Access denied to plugin internals',
        403
    );
}

// Small TIFF representative (400x300) accessed with strip_metadata=true -> KIND_STRIPPED_ORIGINAL
$db->seedImage(126, './upload/2026/11/small_scan.tif', level: 0, width: 400, height: 300, representativeExt: 'png');
$db->linkImageCategories(126, [1]);
$smallTiffRep = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/small_scan.png'], $zipCfg),
    $zipCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_STRIPPED_ORIGINAL, $smallTiffRep->kind);

// Empty ImageStdParams::$type_map fallback in resolveLargestEnabledType()
$savedMap = ImageStdParams::$type_map;
ImageStdParams::$type_map = [];
Assert::same(IMG_4XLARGE, AccessVerifier::resolveLargestEnabledType());
ImageStdParams::$type_map = $savedMap;

// Theme derivative with extension excluded from Config::$pictureExt throws 403
$narrowPicCfg = Config::fromPiwigoConf(['picture_ext' => ['jpg']]);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/icon-sq.png'], $narrowPicCfg),
        $narrowPicCfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);

// =========================================================================
// PR 1 Security Regression & Legitimate-Use Tests
// =========================================================================

// INFO-001: Verify pshare query uses strict expire_on > NOW() (never >= NOW())
$pshareSqls = array_values(array_filter(
    $db->getQueryLog(),
    static fn (string $sql): bool => str_contains($sql, PSHARE_KEYS_TABLE)
));
Assert::true($pshareSqls !== []);
$lastPshareSql = $pshareSqls[count($pshareSqls) - 1];
Assert::contains('expire_on > NOW()', $lastPshareSql);
Assert::notContains('expire_on >= NOW()', $lastPshareSql);

// SEC-004: Case-sensitive pwg_representative matching (filename, parent dir, scrubber, format) & canonical ParsedDerivative
$GLOBALS['av_state']['is_admin'] = false;
$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['user'] = [
    'id' => 5,
    'level' => 4,
    'enabled_high' => 'false',
    'forbidden_categories' => '10',
    'image_access_type' => 'NOT IN',
    'image_access_list' => '',
];
$db->seedImage(201, './upload/2026/pubdir/caseitem.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(201, [1]);
$db->seedImage(202, './upload/2026/pubdir/CaseItem.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(202, [10]); // forbidden!

foreach ([
    '/upload/2026/pubdir/pwg_representative/CaseItem.jpg',
    '/upload/2026/pubdir/pwg_representative/CaseItem.webm',
    '/upload/2026/pubdir/pwg_representative/CaseItem-th_1.jpg',
    '/upload/2026/PubDir/pwg_representative/caseitem.jpg',
    '/upload/2026/PubDir/pwg_representative/caseitem.webm',
    '/upload/2026/PubDir/pwg_representative/caseitem-th_1.jpg',
    '/upload/2026/pubdir/pwg_representative/caseitem.JPG',
    '/upload/2026/pubdir/pwg_representative/caseitem.WEBM',
    '/_data/i/upload/2026/PubDir/pwg_representative/caseitem-sq.jpg',
    '/upload/2026/11/pwg_format/Small_Ok.dng',
] as $mixedCaseUri) {
    $mixedCfg = Config::fromPiwigoConf([
        'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        'file_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'webm', 'vtt', 'dng'],
        'enable_formats' => true,
    ]);
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $mixedCaseUri], $mixedCfg),
            $mixedCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403,
        'Expected 403 for mixed-case URI: ' . $mixedCaseUri
    );
}

// Positive SEC-004: Exact-case representative & companion derivative succeed with canonical source path
$exactRepOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/pubdir/pwg_representative/caseitem.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/pubdir/pwg_representative/caseitem.jpg', $exactRepOk->serveRelPath);

$companionDeriv = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/pubdir/pwg_representative/caseitem-th_2-sq.jpg'], $cfg),
    $cfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/pubdir/pwg_representative/caseitem-th_2.jpg', $companionDeriv->parsedDerivative?->srcRelPath);

// SEC-004: NFC/NFD gallery derivative canonicalization + exact-match priority over colliding NFC sibling
if (class_exists(\Normalizer::class)) {
    $utfCfg = Config::fromPiwigoConf(['piwigo_privacy_allow_special_chars' => true]);
    $nfdDerivUri = '/_data/i/upload/2026/11/' . rawurlencode("cafe\u{0301}-me.jpg");
    $nfcDeriv = AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => $nfdDerivUri], $utfCfg),
        $utfCfg,
        $GLOBALS['user'],
        $tmpRoot
    );
    Assert::same("./upload/2026/11/caf\u{00E9}.jpg", $nfcDeriv->parsedDerivative?->srcRelPath);
    Assert::same("./_data/i/upload/2026/11/caf\u{00E9}-me.jpg", $nfcDeriv->parsedDerivative?->derivativeRelPath);

    // Colliding private NFD DB row + public NFC DB row: requesting NFD MUST fail closed (403), NEVER fall back to public NFC!
    $db->seedImage(203, "./upload/2026/11/cafe\u{0301}.jpg", level: 0, width: 400, height: 300);
    $db->linkImageCategories(203, [10]);
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $nfdDerivUri], $utfCfg),
            $utfCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
    $db->deleteImage(203);
}

// SEC-005: Non-picture_ext high-res originals (.tif, .heic, .dng, .cr3, .avif, .jxl, .raf, etc.) blocked for non-HD users, allowed for HD!
$hdrExts = ['tif', 'heic', 'dng', 'cr3', 'raf', 'pef', 'srw', '3fr', 'iiq', 'x3f', 'mrw', 'raw', 'avif', 'jxl', 'bmp', 'jp2'];
$hdrCfg = Config::fromPiwigoConf([
    'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    'file_ext' => array_merge(['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mp3', 'pdf'], $hdrExts),
]);
foreach ($hdrExts as $i => $ext) {
    Assert::true(AccessVerifier::isHighResRepSourceExt($ext), 'Expected high-res rep ext: ' . $ext);
    $rowId = 220 + $i;
    $db->seedImage($rowId, './upload/2026/11/raw_' . $ext . '.' . $ext, level: 0, width: 5000, height: 4000, representativeExt: 'jpg');
    $db->linkImageCategories($rowId, [1]);
}
$GLOBALS['user']['enabled_high'] = 'false';
foreach (['tif', 'heic', 'dng', 'cr3', 'avif', 'jxl', 'raf'] as $ext) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/raw_' . $ext . '.' . $ext], $hdrCfg),
            $hdrCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/raw_' . $ext . '.jpg'], $hdrCfg),
            $hdrCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
}
$GLOBALS['user']['enabled_high'] = 'true';
$cr3HdOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/raw_cr3.cr3'], $hdrCfg),
    $hdrCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/raw_cr3.cr3', $cr3HdOk->serveRelPath);
$GLOBALS['user']['enabled_high'] = 'false';

// SEC-006: Exact-stem row blocks -th_\d+ fallback AND non-video files (e.g. .pdf) CANNOT authorize VideoJS companions!
$db->seedImage(250, './upload/2026/11/clip-th_1.tif', level: 0, width: 400, height: 300, representativeExt: 'jpg');
$db->linkImageCategories(250, [10]);
$db->seedImage(251, './upload/2026/11/report.pdf', level: 0, width: 800, height: 600, representativeExt: 'jpg');
$db->linkImageCategories(251, [1]);
$db->seedImage(252, './upload/2026/11/report.mov', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(252, [10]);
$db->seedImage(253, './upload/2026/11/vacation-th_1.mp4', level: 0, width: 1920, height: 1080, representativeExt: 'jpg');
$db->linkImageCategories(253, [1]);

foreach ([
    '/upload/2026/11/pwg_representative/clip-th_1.jpg',
    '/110/upload/2026/11/pwg_representative/clip-th_1.jpg',
] as $scrubberBypassUri) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $scrubberBypassUri], $zipCfg),
            $zipCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
foreach (['report.mp4', 'report.vtt', 'report-th_1.jpg'] as $pdfComp) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/' . $pdfComp], $zipCfg),
            $zipCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
$standaloneTh = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vacation-th_1.jpg'], $zipCfg),
    $zipCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same(253, (int) $standaloneTh->elementInfo['id']);
Assert::same('./upload/2026/11/pwg_representative/vacation-th_1.jpg', $standaloneTh->serveRelPath);

// SEC-010: Null forbidden_categories, string 'true' need_update, IN '0' allowlist, and $principal vs global $user split-brain all fail closed!
foreach ([
    ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => null],
    ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'need_update' => 'true'],
    ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '', 'need_update' => null],
] as $badCacheUser) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg),
            $cfg,
            $badCacheUser,
            $tmpRoot
        ),
        HttpException::class,
        '%a?%cache%a?%',
        403
    );
}

$zeroAllowPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', '0', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $zeroAllowPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitDenyImgPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'NOT IN', '107', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitDenyImgPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitInMissPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', '999', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitInMissPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitCatPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '1', 'NOT IN', '', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitCatPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitInHitPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '10', 'IN', '107', true);
$inHitRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitInHitPrincipal, $tmpRoot);
Assert::same(107, (int) $inHitRes->elementInfo['id']);

// SEC-019: assertActionDownloadResolutionPermitted enforces part=e against resolveLargestEnabledType() + disk-dim fallback + SEC-005!
$savedMap2 = ImageStdParams::$type_map;
ImageStdParams::$type_map = [
    IMG_SQUARE => $savedMap2[IMG_SQUARE],
    IMG_THUMB => $savedMap2[IMG_THUMB],
    IMG_MEDIUM => $savedMap2[IMG_MEDIUM], // 792x594 max enabled!
];
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
        false,
        'e',
        '',
        false,
        ['id' => 300, 'path' => './upload/2026/11/large_e.jpg', 'width' => 1200, 'height' => 900],
        403
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);
$imBigDisk = imagecreatetruecolor(1200, 900);
imagejpeg($imBigDisk, $tmpRoot . '/upload/2026/11/big_null_dims.jpg', 75);
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
        false,
        'e',
        '',
        false,
        ['id' => 301, 'path' => './upload/2026/11/big_null_dims.jpg', 'width' => null, 'height' => null],
        403,
        $tmpRoot . '/'
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
        false,
        'e',
        '',
        false,
        ['id' => 302, 'path' => './upload/2026/11/raw_cr3.cr3', 'width' => 4000, 'height' => 3000],
        403
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);
AccessVerifier::assertActionDownloadResolutionPermitted(
    false,
    'e',
    '',
    false,
    ['id' => 303, 'path' => './upload/2026/11/small_e.jpg', 'width' => 600, 'height' => 400],
    403
);
AccessVerifier::assertActionDownloadResolutionPermitted(
    false,
    'e',
    '',
    false,
    ['id' => 304, 'path' => './upload/2026/11/vid.mp4', 'width' => 3840, 'height' => 2160],
    403
);
ImageStdParams::$type_map = $savedMap2;

// SEC-003: buildActionStrippedDerivative helper
$nonHdPrincipal = new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'NOT IN', '', true);
$hdPrincipal = new AuthenticatedPrincipal(1, true, false, true, 8, true, '', 'NOT IN', '', true);
$stripCfg = Config::fromPiwigoConf(['piwigo_privacy_strip_metadata' => true]);
$actDerivE = AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'e', '11', ['id' => 107, 'path' => './upload/2026/11/small_ok.jpg', 'width' => 800, 'height' => 600],
    './upload/2026/11/small_ok.jpg', $tmpRoot . '/', $stripCfg
);
Assert::notNull($actDerivE);
Assert::same('./_data/i/upload/2026/11/small_ok-stripped.jpg', $actDerivE->derivativeRelPath);
Assert::false($actDerivE->isRepresentativeSource);

$actDerivR = AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'r', 'pwg_representative', ['id' => 126, 'path' => './upload/2026/11/small_scan.tif', 'width' => 400, 'height' => 300],
    './upload/2026/11/pwg_representative/small_scan.png', $tmpRoot . '/', $stripCfg
);
Assert::notNull($actDerivR);
Assert::true($actDerivR->isRepresentativeSource);

Assert::null(AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'r', 'pwg_representative', ['id' => 103, 'path' => './upload/2026/11/vid.mp4'],
    './upload/2026/11/pwg_representative/vid.jpg', $tmpRoot . '/', $stripCfg
));
Assert::null(AccessVerifier::buildActionStrippedDerivative(
    $hdPrincipal, 'e', '11', ['id' => 107, 'path' => './upload/2026/11/small_ok.jpg'],
    './upload/2026/11/small_ok.jpg', $tmpRoot . '/', $stripCfg
));
Assert::null(AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'f', 'pwg_format', ['id' => 107, 'path' => './upload/2026/11/small_ok.jpg'],
    './upload/2026/11/pwg_format/small_ok.dng', $tmpRoot . '/', $stripCfg
));

// SEC-032: enabledHigh=true + grantedViaPshare=true + unchangedFallback=true MUST STILL enforce IMG_MEDIUM cap!
$hdPshareFallback = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/galleries/priv/secret-me.jpg', $cfg),
    $secretRow,
    enabledHigh: true,
    grantedViaPshare: true
);
$GLOBALS['av_state']['is_guest'] = true;
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted(
        $hdPshareFallback,
        new DerivativeResult('./galleries/priv/secret.jpg', false, unchangedFallback: true),
        403
    ),
    HttpException::class,
    '%a?%fallback denied%a?%',
    403
);

// SEC-033: Unauthenticated guest cannot probe plugins/* derivatives EVEN when guest_access=true; unauthorized status also denied; authenticated user allowed!
$GLOBALS['av_state']['is_guest'] = true;
$GLOBALS['av_state']['guest_access'] = true;
$GLOBALS['av_state']['is_admin'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $cfg),
        $cfg,
        $GLOBALS['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%authentication%a?%',
    401
);
$unauthNonGuest = new AuthenticatedPrincipal(5, false, false, false, 0, false, '', 'NOT IN', '', true);
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $cfg),
        $cfg,
        $unauthNonGuest,
        $tmpRoot
    ),
    HttpException::class,
    '%a?%authentication%a?%',
    403
);
$authPluginPrincipal = new AuthenticatedPrincipal(5, false, false, true, 0, false, '', 'NOT IN', '', true);
$pluginOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $cfg),
    $cfg,
    $authPluginPrincipal,
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE_THEME, $pluginOk->kind);

// SEC-019: part=r disk-dimension fallback when DB dims are null
mkdir($tmpRoot . '/upload/2026/11/pwg_representative', 0755, true);
copy($tmpRoot . '/upload/2026/11/big_null_dims.jpg', $tmpRoot . '/upload/2026/11/pwg_representative/raw_null.jpg');
$savedMap3 = ImageStdParams::$type_map;
ImageStdParams::$type_map = [IMG_MEDIUM => $savedMap3[IMG_MEDIUM]];
Assert::exception(
    static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
        false,
        'r',
        'pwg_representative',
        false,
        ['id' => 305, 'path' => './upload/2026/11/raw_null.tif', 'representative_ext' => 'jpg', 'width' => null, 'height' => null],
        403,
        $tmpRoot . '/'
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);
ImageStdParams::$type_map = $savedMap3;

// SEC-010: Subprocess helper forwarding PCOV env vars
$autoloadReal = realpath(__DIR__ . '/../include/autoload.php');
$runAvSub = static function (string $snippet): string {
    $script = tempnam(sys_get_temp_dir(), 'pwg_av_sub_');
    Assert::type('string', $script);
    file_put_contents($script, "<?php\n" . $snippet);
    try {
        $cmd = [PHP_BINARY];
        $covOut = getenv('PWG_COV_OUT_DIR');
        $covPrepend = getenv('PWG_COV_PREPEND');
        if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
            $cmd[] = '-d';
            $cmd[] = 'pcov.enabled=1';
            $cmd[] = '-d';
            $cmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
            $cmd[] = '-d';
            $cmd[] = 'auto_prepend_file=' . $covPrepend;
        }
        $cmd[] = $script;
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $_ENV);
        Assert::type('resource', $proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::same(0, proc_close($proc), $err);
        return $out;
    } finally {
        @unlink($script);
    }
};

$noFandfSnippet = 'require ' . var_export($autoloadReal, true) . '; '
    . 'require ' . var_export(__DIR__ . '/helpers/SqlitePiwigoDb.php', true) . '; '
    . '$db = new SqlitePiwigoDb(); $db->defineTableConstants(); '
    . '$db->seedImage(1, "./upload/2026/a.jpg", 0); '
    . '$GLOBALS["__sub_db"] = $db; '
    . 'function pwg_query(string $q): PDOStatement { return $GLOBALS["__sub_db"]->query($q); } '
    . 'function pwg_db_fetch_assoc(PDOStatement $r): array|false { return $GLOBALS["__sub_db"]->fetchAssoc($r); } '
    . 'function pwg_db_real_escape_string(string $s): string { return $GLOBALS["__sub_db"]->escapeString($s); } '
    . '$cfg = PiwigoPrivacy\Config::fromPiwigoConf([]); '
    . '$p = new PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, "", "NOT IN", "", true); '
    . 'try { PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/a.jpg"], $cfg), $cfg, $p, "./"); echo "LEAKED"; } '
    . 'catch (PiwigoPrivacy\HttpException $e) { echo $e->statusCode . ":" . $e->getMessage(); }';
Assert::same('403:Access control unavailable', $runAvSub($noFandfSnippet));

// SEC-005: Non-picture_ext high-res originals with NULL representative_ext AND small dims
$GLOBALS['av_state']['is_admin'] = false;
$GLOBALS['av_state']['is_guest'] = false;
$GLOBALS['user'] = [
    'id' => 5,
    'level' => 4,
    'enabled_high' => 'false',
    'forbidden_categories' => '10',
    'image_access_type' => 'NOT IN',
    'image_access_list' => '',
];
foreach (['tif', 'heic', 'dng', 'cr3'] as $idx => $ext) {
    $idNoRep = 320 + $idx;
    $db->seedImage($idNoRep, './upload/2026/11/norep_' . $ext . '.' . $ext, level: 0, width: 100, height: 100, representativeExt: null);
    $db->linkImageCategories($idNoRep, [1]);

    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/norep_' . $ext . '.' . $ext], $hdrCfg),
            $hdrCfg,
            $GLOBALS['user'],
            $tmpRoot
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );

    Assert::exception(
        static fn () => AccessVerifier::assertActionDownloadResolutionPermitted(
            false,
            'e',
            '',
            false,
            ['id' => $idNoRep, 'path' => './upload/2026/11/norep_' . $ext . '.' . $ext, 'level' => 0, 'width' => 100, 'height' => 100, 'representative_ext' => null],
            403
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
}
$GLOBALS['user']['enabled_high'] = 'true';
$hdNoRep = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/norep_cr3.cr3'], $hdrCfg),
    $hdrCfg,
    $GLOBALS['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/norep_cr3.cr3', $hdNoRep->serveRelPath);
AccessVerifier::assertActionDownloadResolutionPermitted(
    true,
    'e',
    '',
    false,
    ['id' => 323, 'path' => './upload/2026/11/norep_cr3.cr3', 'width' => 100, 'height' => 100],
    403
);
$GLOBALS['user']['enabled_high'] = 'false';

// SEC-016 item 3: Custom non-raster extension added to picture_ext must NOT route to ensureStrippedOriginal()
$customNonRasterCfg = Config::fromPiwigoConf([
    'picture_ext' => ['jpg', 'png', 'pdf', 'svg'],
    'piwigo_privacy_strip_metadata' => true,
]);
Assert::null(AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'e', '11', ['id' => 251, 'path' => './upload/2026/11/report.pdf', 'width' => 100, 'height' => 100],
    './upload/2026/11/report.pdf', $tmpRoot . '/', $customNonRasterCfg
));

// SEC-005 defense-in-depth subprocess: Piwigo SrcImage::is_mimetype() === true
$mimeSnippet = 'require ' . var_export($autoloadReal, true) . '; '
    . 'define("IMG_MEDIUM", "medium"); define("IMG_XXLARGE", "xxlarge"); '
    . 'final class SrcImage { public function __construct(public array $i) {} public function is_original(): int { return 0; } public function is_mimetype(): bool { return true; } } '
    . 'final class DerivativeImage { public static function get_one(string $t, SrcImage $s): self { return new self(); } public function same_as_source(): bool { return true; } } '
    . 'final class SizingParams { public function __construct(public array $ideal_size) {} public static function classic(int $w, int $h): self { return new self([$w, $h]); } } '
    . 'final class DerivativeParams { public function __construct(public SizingParams $sizing) {} } '
    . '$r = []; '
    . 'try { PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(false, "r", "pwg_representative", false, ["id" => 1, "path" => "./upload/2026/a.tif", "width" => 128, "height" => 128], 403); $r[] = "LEAK_R"; } catch (PiwigoPrivacy\HttpException $e) { $r[] = "R:" . $e->statusCode; } '
    . '$pd = new PiwigoPrivacy\ParsedDerivative("me", IMG_MEDIUM, new DerivativeParams(SizingParams::classic(792, 594)), "./upload/2026/pwg_representative/a.jpg", "./_data/i/upload/2026/pwg_representative/a-me.jpg", ".jpg", true, false); '
    . '$m = PiwigoPrivacy\ResolvedMedia::forGalleryDerivative($pd, ["id" => 1, "path" => "./upload/2026/a.tif"], false); '
    . 'try { PiwigoPrivacy\AccessVerifier::assertDerivativeFallbackPermitted($m, new PiwigoPrivacy\DerivativeResult("./upload/2026/pwg_representative/a.jpg", false, unchangedFallback: true), 403); $r[] = "LEAK_FB"; } catch (PiwigoPrivacy\HttpException $e) { $r[] = "FB:" . $e->statusCode; } '
    . 'echo implode(",", $r);';
Assert::same('R:403,FB:403', $runAvSub($mimeSnippet));

// Additional defensive AccessVerifier coverage with real SQLite rows:
// null/empty action paths, id<=0 fail-closed, DB paths without './', LIKE-matched subpaths with dotless basename, and ID mismatch filtering
AccessVerifier::assertActionDownloadResolutionPermitted(false, 'e', '', false, null, 403);
AccessVerifier::assertActionDownloadResolutionPermitted(false, 'e', '', false, ['id' => 1, 'path' => ''], 403);

$db->seedImage(0, './upload/2026/11/bad_id.jpg', level: 0, width: 400, height: 300);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/bad_id.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$db->seedImage(331, 'upload/2026/11/nodot_prefix.jpg', level: 0, width: 400, height: 300);
$db->linkImageCategories(331, [1]);
$nodotRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/nodot_prefix.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot);
Assert::same('./upload/2026/11/nodot_prefix.jpg', $nodotRes->parsedDerivative?->srcRelPath);

// Subpath matching LIKE './upload/2026/11/vid.%' whose basename has NO dot (e.g. './upload/2026/11/vid.sub/nodot')
// exercises the `!str_contains(basename($rowPath), '.')` filter in real SQLite for exact rep, scrubber rep, and format lookups!
$db->seedImage(992, './upload/2026/11/vid.sub/nodot', level: 0, representativeExt: 'jpg');
$db->seedImage(993, './upload/2026/11/vid.png', level: 0, representativeExt: null);
$db->seedImage(994, './upload/2026/11/small_ok.sub/nodot', level: 0);
$db->seedFormat(994, 'dng', formatId: 17);

$filteredRepRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot);
Assert::same(103, (int) $filteredRepRes->elementInfo['id']);
$filteredScrubRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid-th_5.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot);
Assert::same(103, (int) $filteredScrubRes->elementInfo['id']);

// Same-stem sibling clip.tif (109) + clip.mp4 (110) with explicit /110/ prefix exercises $rowId !== $expectedId filter in findImagesByRepresentativePath!
$clipWithId = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/110/upload/2026/11/pwg_representative/clip.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot);
Assert::same(110, (int) $clipWithId->elementInfo['id']);

Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/999/upload/2026/11/pwg_representative/vid-th_5.jpg'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$GLOBALS['user']['enabled_high'] = 'true';
$filteredFmtRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/small_ok.dng'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot);
Assert::same(107, (int) $filteredFmtRes->elementInfo['id']);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/999/upload/2026/11/pwg_format/small_ok.dng'], $cfg), $cfg, $GLOBALS['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);
$GLOBALS['user']['enabled_high'] = 'false';

// Minimal-environment subprocess without Piwigo functions_picture / DerivativeParams / PSHARE_KEYS_TABLE
// Exercises pure-PHP fallbacks AND AccessVerifier L1142 (`!defined('PSHARE_KEYS_TABLE')` returning false)!
$minimalEnvSnippet = 'require ' . var_export($autoloadReal, true) . '; '
    . 'require ' . var_export(__DIR__ . '/helpers/SqlitePiwigoDb.php', true) . '; '
    . 'define("IMAGES_TABLE", "piwigo_images"); define("CATEGORIES_TABLE", "piwigo_categories"); define("IMAGE_CATEGORY_TABLE", "piwigo_image_category"); define("IMAGE_FORMAT_TABLE", "piwigo_image_format"); define("ACCESS_GUEST", 1); '
    . 'define("IMG_SQUARE", "square"); define("IMG_THUMB", "thumb"); define("IMG_XXSMALL", "2small"); define("IMG_XSMALL", "xsmall"); define("IMG_SMALL", "small"); define("IMG_MEDIUM", "medium"); '
    . '$db = new SqlitePiwigoDb(); '
    . '$db->seedImage(10, "./upload/2026/a.jpg", 0); $db->linkImageCategories(10, [1]); '
    . '$db->seedFormat(10, "dng"); '
    . '$db->seedImage(11, "./upload/2026/v.mp4", 0, 1920, 1080, "jpg"); $db->linkImageCategories(11, [1]); '
    . '$db->seedImage(12, "./upload/2026/priv.jpg", 0, 1920, 1080); $db->linkImageCategories(12, [10]); '
    . '$GLOBALS["user"] = ["id" => 5, "level" => 4, "enabled_high" => "true", "forbidden_categories" => "10"]; '
    . '$GLOBALS["__sub_min_db"] = $db; '
    . 'function pwg_query(string $q): PDOStatement { return $GLOBALS["__sub_min_db"]->query($q); } '
    . 'function pwg_db_fetch_assoc(PDOStatement $r): array|false { return $GLOBALS["__sub_min_db"]->fetchAssoc($r); } '
    . 'function pwg_db_real_escape_string(string $s): string { return $GLOBALS["__sub_min_db"]->escapeString($s); } '
    . 'function get_sql_condition_FandF(array $f, ?string $p = null, bool $o = false): string { return $GLOBALS["__sub_min_db"]->buildSqlConditionFandF($f, $p, $o); } '
    . 'function is_admin(): bool { return false; } function is_a_guest(): bool { return false; } function is_autorize_status(int $l): bool { return true; } '
    . '$out = []; '
    . 'try { PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(false, "e", "", false, ["id" => 1, "path" => "./upload/2026/a.tif"], 403); } catch (PiwigoPrivacy\HttpException $e) { $out[] = "TIF:" . $e->statusCode; } '
    . 'PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(false, "e", "", false, ["id" => 2, "path" => "./upload/2026/a.jpg"], 403); $out[] = "JPG:OK"; '
    . '$pNonHd = new PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, "10", "NOT IN", "", true); '
    . '$cfg = PiwigoPrivacy\Config::fromPiwigoConf(["enable_formats" => true, "file_ext" => ["jpg", "mp4", "dng"], "format_ext" => ["dng"]]); '
    . '$out[] = PiwigoPrivacy\AccessVerifier::buildActionStrippedDerivative($pNonHd, "e", "2026", ["id" => 2, "path" => "./upload/2026/a.jpg"], "./upload/2026/a.jpg", "./", $cfg) === null ? "STRIP:NULL" : "STRIP:SET"; '
    . '$fmt = PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/pwg_format/a.dng"], $cfg), $cfg, $GLOBALS["user"], "./"); '
    . '$out[] = "FMT:" . $fmt->serveRelPath; '
    . '$rep = PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/pwg_representative/v.jpg"], $cfg), $cfg, ["id" => 5, "level" => 4, "enabled_high" => "false", "forbidden_categories" => "10"], "./"); '
    . '$out[] = "REP:" . $rep->serveRelPath; '
    . 'try { PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/priv.jpg?pshare=" . str_repeat("A", 30)], $cfg), $cfg, $pNonHd, "./"); } catch (PiwigoPrivacy\HttpException $e) { $out[] = "PSHARE:" . $e->statusCode; } '
    . 'echo implode(",", $out);';
Assert::same('TIF:403,JPG:OK,STRIP:NULL,FMT:./upload/2026/pwg_format/a.dng,REP:./upload/2026/pwg_representative/v.jpg,PSHARE:403', $runAvSub($minimalEnvSnippet));

// Additional behavioral checks: valid ?auth= flag propagation (L64), empty forbiddenCategories clause (L862),
// unchangedFallback=false early return (L321), and non-high-res part=r permission (L406).
$noForbiddenUser = [
    'id' => 5,
    'level' => 4,
    'enabled_high' => 'false',
    'forbidden_categories' => '',
    'image_access_type' => 'NOT IN',
    'image_access_list' => '',
];
$authKeyRes = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg?auth=' . str_repeat('AuthKey123', 3)], $cfg),
    $cfg,
    $noForbiddenUser,
    $tmpRoot
);
Assert::true($authKeyRes->grantedViaAuthKey);
AccessVerifier::assertDerivativeFallbackPermitted(
    $themeFallbackMedia,
    new DerivativeResult('./themes/default/icon.png', false, unchangedFallback: false)
);
AccessVerifier::assertActionDownloadResolutionPermitted(
    false,
    'r',
    'pwg_representative',
    false,
    ['id' => 103, 'path' => './upload/2026/11/vid.mp4', 'width' => 3840, 'height' => 2160],
    403
);
