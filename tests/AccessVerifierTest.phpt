<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
init_piwigo_derivative_models();

use PiwigoPrivacy\AccessVerifier;
use PiwigoPrivacy\Config;
use PiwigoPrivacy\DerivativeGenerator;
use PiwigoPrivacy\DerivativeResult;
use PiwigoPrivacy\HttpException;
use PiwigoPrivacy\RequestParser;
use PiwigoPrivacy\ResolvedMedia;
use Tester\Assert;

define('IMAGES_TABLE', 'piwigo_images');
define('CATEGORIES_TABLE', 'piwigo_categories');
define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
define('IMAGE_FORMAT_TABLE', 'piwigo_image_format');
define('PSHARE_KEYS_TABLE', 'piwigo_pshare_keys');
define('ACCESS_GUEST', 1);

$conf = [
    'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    'file_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'tif', 'pdf', 'svg'],
    'enable_formats' => true,
    'upload_dir' => '../upload',
];

class MockDbResult
{
    private int $idx = 0;
    public function __construct(public array $rows) {}
    public function next(): array|false { return $this->rows[$this->idx++] ?? false; }
}

$GLOBALS['mock_state'] = [
    'is_admin' => false,
    'is_guest' => true,
    'guest_access' => true,
    'user' => ['id' => 2, 'level' => 0, 'enabled_high' => 'false', 'forbidden_categories' => '10', 'image_access_list' => ''],
    'images' => [
        101 => ['id' => 101, 'path' => './galleries/pub/README', 'level' => 0, 'width' => 100, 'height' => 100, 'representative_ext' => 'txt'],
        102 => ['id' => 102, 'path' => './galleries/priv/secret.jpg', 'level' => 0, 'width' => 4000, 'height' => 3000, 'representative_ext' => null],
        103 => ['id' => 103, 'path' => './upload/2026/11/vid.mp4', 'level' => 0, 'width' => 3840, 'height' => 2160, 'representative_ext' => 'jpg'],
        104 => ['id' => 104, 'path' => './upload/2026/11/vid.other.mp4', 'level' => 0, 'width' => 3840, 'height' => 2160, 'representative_ext' => 'jpg'],
        105 => ['id' => 105, 'path' => './upload/2026/11/scan.tif', 'level' => 0, 'width' => 5000, 'height' => 4000, 'representative_ext' => 'png'],
        106 => ['id' => 106, 'path' => './upload/2026/11/lounge_orphan.jpg', 'level' => 0, 'width' => 4000, 'height' => 3000, 'representative_ext' => null],
        107 => ['id' => 107, 'path' => './upload/2026/11/small_ok.jpg', 'level' => 0, 'width' => 800, 'height' => 600, 'representative_ext' => null],
        108 => ['id' => 108, 'path' => './upload/2026/11/photo_lvl4.jpg', 'level' => 4, 'width' => 1200, 'height' => 800, 'representative_ext' => null],
        109 => ['id' => 109, 'path' => './upload/2026/11/clip.tif', 'level' => 0, 'width' => 5000, 'height' => 4000, 'representative_ext' => 'jpg'],
        110 => ['id' => 110, 'path' => './upload/2026/11/clip.mp4', 'level' => 0, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'],
        111 => ['id' => 111, 'path' => '../upload/2026/11/parent_photo.jpg', 'level' => 0, 'width' => 800, 'height' => 600, 'representative_ext' => null],
    ],
    'image_cats' => [
        101 => [1],
        102 => [10], // forbidden category 10
        103 => [1],
        104 => [10], // forbidden category 10
        105 => [1],
        // 106 intentionally has ZERO rows (lounge / orphan!)
        107 => [1],
        108 => [1],
        109 => [10], // forbidden category 10 (precedes 110 in DB)
        110 => [1],
        111 => [1],
    ],
    'formats' => [
        107 => [['format_id' => 9, 'image_id' => 107, 'ext' => 'dng']],
        111 => [['format_id' => 10, 'image_id' => 111, 'ext' => 'dng']],
    ],
    'pshares' => [
        str_repeat('ShareKey12', 3) => ['image_id' => 102, 'expired' => false],
        str_repeat('OldKey1234', 3) => ['image_id' => 102, 'expired' => true],
        str_repeat('TiffShare1', 3) => ['image_id' => 105, 'expired' => false],
    ],
];

function check_status(int $level): void { throw new RuntimeException('check_status must not be called in AccessVerifier!'); }
function is_autorize_status(int $accessType): bool
{
    if ($accessType >= ACCESS_GUEST && $GLOBALS['mock_state']['is_guest']) {
        return (bool) $GLOBALS['mock_state']['guest_access'];
    }
    return true;
}
function is_admin(): bool { return (bool) $GLOBALS['mock_state']['is_admin']; }
function is_a_guest(): bool { return (bool) $GLOBALS['mock_state']['is_guest']; }
function pwg_db_real_escape_string(string $s): string { return addslashes($s); }
function get_sql_condition_FandF(array $fields, ?string $prefix = null): string
{
    $user = $GLOBALS['mock_state']['user'];
    $parts = [];
    if (!empty($user['forbidden_categories']) && isset($fields['forbidden_categories'])) {
        $parts[] = $fields['forbidden_categories'] . ' NOT IN (' . $user['forbidden_categories'] . ')';
    }
    if (isset($fields['forbidden_images']) && $fields['forbidden_images'] === 'ic.image_id' && !empty($user['image_access_list'])) {
        $parts[] = 'ic.image_id NOT IN (' . $user['image_access_list'] . ')';
    }
    return $parts === [] ? '' : ($prefix ?? '') . ' (' . implode(' AND ', $parts) . ')';
}
function pwg_query(string $sql): MockDbResult
{
    $st = $GLOBALS['mock_state'];
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`') && str_contains($sql, 'INNER JOIN `' . IMAGE_FORMAT_TABLE . '`')) {
        preg_match("/LOWER\(f\.ext\) = '([^']+)'/", $sql, $extM);
        $targetExt = $extM[1] ?? '';
        $rows = [];
        foreach ($st['formats'] as $imgId => $fmtList) {
            $imgRow = $st['images'][$imgId] ?? null;
            if ($imgRow === null) {
                continue;
            }
            foreach ($fmtList as $fmt) {
                if (strtolower($fmt['ext']) === $targetExt) {
                    $row = $imgRow;
                    $row['matched_format_ext'] = $fmt['ext'];
                    $rows[] = $row;
                }
            }
        }
        return new MockDbResult($rows);
    }
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`') && str_contains($sql, 'WHERE path IN (')) {
        preg_match('/WHERE path IN \(([^)]+)\)/', $sql, $m);
        preg_match_all("/'((?:\\\\'|[^'])*)'/", $m[1], $vals);
        $targets = array_map('stripslashes', $vals[1]);
        $matched = [];
        foreach ($st['images'] as $row) {
            if (in_array($row['path'], $targets, true)) {
                $matched[] = $row;
            }
        }
        return new MockDbResult($matched);
    }
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`') && str_contains($sql, 'path LIKE')) {
        preg_match_all("/path LIKE '((?:\\\\'|[^'])*)%'/", $sql, $vals);
        $prefixes = array_map(static fn (string $p): string => str_replace(['\\%', '\\_'], ['%', '_'], stripslashes($p)), $vals[1]);
        $matched = [];
        foreach ($st['images'] as $row) {
            foreach ($prefixes as $pref) {
                if (str_starts_with($row['path'], $pref)) {
                    $matched[] = $row;
                    break;
                }
            }
        }
        return new MockDbResult($matched);
    }
    if (str_contains($sql, 'FROM `' . IMAGE_FORMAT_TABLE . '`')) {
        preg_match('/image_id = (\d+)/', $sql, $idM);
        preg_match("/LOWER\(ext\) = '([^']+)'/", $sql, $extM);
        $rows = [];
        foreach (($st['formats'][(int) $idM[1]] ?? []) as $fmt) {
            if (strtolower($fmt['ext']) === $extM[1]) {
                $rows[] = $fmt;
            }
        }
        return new MockDbResult($rows);
    }
    if (str_contains($sql, 'FROM `' . PSHARE_KEYS_TABLE . '`')) {
        preg_match('/image_id = (\d+)/', $sql, $m);
        $imgId = (int) ($m[1] ?? 0);
        $rows = [];
        foreach ($st['pshares'] as $uuid => $share) {
            if ((int) $share['image_id'] === $imgId && !$share['expired']) {
                $rows[] = ['uuid' => $uuid];
            }
        }
        return new MockDbResult($rows);
    }
    if (str_contains($sql, 'FROM `' . IMAGE_CATEGORY_TABLE . '` AS ic')) {
        preg_match('/ic\.image_id = (\d+)/', $sql, $m);
        $imgId = (int) $m[1];
        $row = $st['images'][$imgId] ?? null;
        if ($row === null) {
            return new MockDbResult([]);
        }
        $forbidden = array_filter(array_map('trim', explode(',', (string) $st['user']['forbidden_categories'])), static fn ($v) => $v !== '');
        $forbiddenInts = array_map('intval', $forbidden);
        $forbiddenImages = $st['user']['image_access_list'] !== ''
            ? array_map('intval', explode(',', (string) $st['user']['image_access_list']))
            : [];
        if (($st['user']['image_access_type'] ?? 'NOT IN') === 'IN') {
            if (!in_array($imgId, $forbiddenImages, true)) {
                return new MockDbResult([]);
            }
        } elseif (in_array($imgId, $forbiddenImages, true)) {
            return new MockDbResult([]);
        }
        $cats = $st['image_cats'][$imgId] ?? [];
        if ($row['level'] > $st['user']['level']) {
            return new MockDbResult([]);
        }
        foreach ($cats as $cid) {
            if (!in_array($cid, $forbiddenInts, true)) {
                return new MockDbResult([['1' => 1]]);
            }
        }
        return new MockDbResult([]);
    }
    return new MockDbResult([]);
}
function pwg_db_fetch_assoc(MockDbResult $res): array|false { return $res->next(); }

$tmpRoot = sys_get_temp_dir() . '/pwg_priv_av_' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/themes/modus', 0755, true);
mkdir($tmpRoot . '/plugins/piwigo_privacy', 0755, true);
file_put_contents($tmpRoot . '/themes/modus/icon.png', 'pngdata');
file_put_contents($tmpRoot . '/plugins/piwigo_privacy/default.png', 'pngdata');

register_shutdown_function(static function () use ($tmpRoot): void {
    @unlink($tmpRoot . '/themes/modus/icon.png');
    @rmdir($tmpRoot . '/themes/modus');
    @rmdir($tmpRoot . '/themes');
    @unlink($tmpRoot . '/plugins/piwigo_privacy/default.png');
    @rmdir($tmpRoot . '/plugins/piwigo_privacy');
    @rmdir($tmpRoot . '/plugins');
    @rmdir($tmpRoot);
});

$cfg = Config::fromPiwigoConf($conf);

// SEC-03 #1: Dotless README in public gallery cannot grant access to private image or sibling files.
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/secret.jpg'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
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
        $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_REPRESENTATIVE, $repVid->kind);
Assert::same('./upload/2026/11/pwg_representative/vid.jpg', $repVid->serveRelPath);

// Section 5.1: Public 4K MP4 video playback IS allowed for non-HD users (enabled_high = false)!
$origVid = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/vid.mp4'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $origVid->kind);

// SEC-03 #3: Full-resolution 5000x4000 TIFF representative PNG blocked for enabled_high = false!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/scan.png'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// High-res original blocked for guest -> 401; for logged-in non-HD user -> 403!
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['user']['id'] = 5;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/scan.png'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/small_ok.jpg', $smallOrig->serveRelPath);

// Explicit image privacy level 4 blocked for level-0 user -> 403.
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/photo_lvl4.jpg'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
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
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['mock_state']['user']['enabled_high'] = 'true';
$fmtRes = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/small_ok.dng'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_FORMAT, $fmtRes->kind);
Assert::same('./upload/2026/11/pwg_format/small_ok.dng', $fmtRes->serveRelPath);

// ARCH-05: Lounge / Orphan (106) fails for non-admin, SUCCEEDS for Admin!
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/lounge_orphan.jpg'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['mock_state']['is_admin'] = true;
$adminLounge = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/lounge_orphan.jpg'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/lounge_orphan.jpg', $adminLounge->serveRelPath);

// Private Share: guest can view IMG_MEDIUM of forbidden image 102 with valid key, NOT IMG_XXLARGE and NOT expired key!
$GLOBALS['mock_state']['is_admin'] = false;
$GLOBALS['mock_state']['is_guest'] = true;
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';

$pshareMed = AccessVerifier::verify(
    RequestParser::parse([
        'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('ShareKey12', 3),
    ], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::true($pshareMed->grantedViaPshare);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse([
            'REQUEST_URI' => '/i.php?/galleries/priv/secret-xx.jpg&pshare=' . str_repeat('ShareKey12', 3),
        ], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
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
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

// Derivative fallback protection: non-HD user cannot bypass HD limit via unchangedFallback to large source.
$mediaFallback = new ResolvedMedia(
    kind: ResolvedMedia::KIND_DERIVATIVE,
    serveRelPath: './_data/i/galleries/priv/secret-me.jpg',
    elementInfo: $GLOBALS['mock_state']['images'][102], // 4000x3000 > XXLARGE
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

// Theme derivative succeeds without DB row, while piwigo_privacy plugin internal image derivative is blocked (403).
$themeMedia = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/icon-sq.png'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE_THEME, $themeMedia->kind);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/piwigo_privacy/default-sq.png'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);

// ISM-1.2: guest_access=false blocks regular level=0 guest access with 401 (no check_status exit!),
// while STILL allowing login-page theme derivatives AND valid ?pshare= links!
$GLOBALS['mock_state']['guest_access'] = false;
$GLOBALS['mock_state']['is_guest'] = true;
$GLOBALS['mock_state']['is_admin'] = false;
$privCfg = Config::fromPiwigoConf(array_merge($conf, ['guest_access' => false]));

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $privCfg),
        $privCfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    401
);

$themeOnPriv = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/modus/icon-sq.png'], $privCfg),
    $privCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE_THEME, $themeOnPriv->kind);

$pshareOnPriv = AccessVerifier::verify(
    RequestParser::parse([
        'REQUEST_URI' => '/i.php?/galleries/priv/secret-me.jpg&pshare=' . str_repeat('ShareKey12', 3),
    ], $privCfg),
    $privCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::true($pshareOnPriv->grantedViaPshare);

$GLOBALS['mock_state']['guest_access'] = true;

// ISM-4.3: Representative fallback protection blocks unchangedFallback on 5000x4000 TIFF representative!
$repParsed = DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/pwg_representative/scan-me.png', $cfg);
$repFallbackMedia = new ResolvedMedia(
    kind: ResolvedMedia::KIND_DERIVATIVE,
    serveRelPath: './_data/i/upload/2026/11/pwg_representative/scan-me.png',
    elementInfo: $GLOBALS['mock_state']['images'][105], // scan.tif 5000x4000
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
        $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(110, (int) $clipRes->elementInfo['id']);

// ISM-5.4: Per-image image_access_list ACLs enforced via ic.image_id.
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['user']['id'] = 5;
$GLOBALS['mock_state']['user']['image_access_list'] = '107';
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);
$GLOBALS['mock_state']['user']['image_access_list'] = '';

// ISM-5.3: Parent ../upload/2026/11/pwg_format/parent_photo.dng resolves and preserves '../' prefix!
$GLOBALS['mock_state']['user']['enabled_high'] = 'true';
$parentFmt = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/parent_photo.dng'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('../upload/2026/11/pwg_format/parent_photo.dng', $parentFmt->serveRelPath);

// SEC-013: gallery_locked blocks non-admin with 503 and permits admin
$lockedCfg = Config::fromPiwigoConf(['gallery_locked' => true]);
$GLOBALS['mock_state']['is_admin'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $lockedCfg),
        $lockedCfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%locked%a?%',
    503
);
$GLOBALS['mock_state']['is_admin'] = true;
$adminLockedOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $lockedCfg),
    $lockedCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $adminLockedOk->kind);
$GLOBALS['mock_state']['is_admin'] = false;

// SEC-003: Empty IN allowlist fails closed immediately without querying SQL
$emptyInPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(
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
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Formats disabled',
    403
);
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/parent_photo.dng'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%High resolution%a?%',
    403
);

// DEP-007, SEC-017, BUG-017: pshare permits streamable .mp4 & <= IMG_MEDIUM custom derivative, blocks .zip & large original!
$GLOBALS['mock_state']['images'][120] = ['id' => 120, 'path' => './upload/2026/11/archive.zip', 'level' => 8, 'width' => null, 'height' => null, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['images'][122] = ['id' => 122, 'path' => './upload/2026/11/priv_vid.mp4', 'level' => 8, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['images'][123] = ['id' => 123, 'path' => './upload/2026/11/priv_small.jpg', 'level' => 8, 'width' => 400, 'height' => 300, 'representative_ext' => null];
$GLOBALS['mock_state']['pshares'][str_repeat('ZipShare12', 3)] = ['image_id' => 120, 'expired' => false];
$GLOBALS['mock_state']['pshares'][str_repeat('VidShare12', 3)] = ['image_id' => 122, 'expired' => false];
$GLOBALS['mock_state']['pshares'][str_repeat('SmlShare12', 3)] = ['image_id' => 123, 'expired' => false];

$zipCfg = Config::fromPiwigoConf([
    'picture_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    'file_ext' => ['jpg', 'png', 'mp4', 'zip', 'webm', 'vtt'],
    'piwigo_privacy_strip_metadata' => true,
]);
$GLOBALS['mock_state']['is_guest'] = true;
$GLOBALS['mock_state']['user']['id'] = 2;

$pshareVid = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/priv_vid.mp4?pshare=' . str_repeat('VidShare12', 3)], $zipCfg),
    $zipCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_ORIGINAL, $pshareVid->kind);
Assert::true($pshareVid->grantedViaPshare);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/archive.zip?pshare=' . str_repeat('ZipShare12', 3)], $zipCfg),
        $zipCfg,
        $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_STRIPPED_ORIGINAL, $pshareSmall->kind);

// Large original via pshare -> 401
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/galleries/priv/secret.jpg?pshare=' . str_repeat('ShareKey12', 3)], $zipCfg),
        $zipCfg,
        $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::true($pshareCustomOk->grantedViaPshare);

// DEP-006: piwigo-videojs companion .webm, .vtt, and -th_5.jpg scrubber thumbnail inside pwg_representative/
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['user']['id'] = 5;
foreach (['vid.webm', 'vid.vtt', 'vid-th_5.jpg'] as $vjsCompanion) {
    $vjsRes = AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/' . $vjsCompanion], $zipCfg),
        $zipCfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    );
    Assert::same(103, (int) $vjsRes->elementInfo['id']);
}

// SEC-008: plugins/* derivative requires authentication when guestAccess=false; missing theme file returns uniform 403 to guest
mkdir($tmpRoot . '/plugins/other_plugin', 0755, true);
file_put_contents($tmpRoot . '/plugins/other_plugin/logo.png', 'LOGO');
$noGuestCfg = Config::fromPiwigoConf(['guest_access' => false]);
$GLOBALS['mock_state']['is_guest'] = true;
$GLOBALS['mock_state']['guest_access'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $noGuestCfg),
        $noGuestCfg,
        $GLOBALS['mock_state']['user'],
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
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Access Denied',
    403
);
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['guest_access'] = true;

// PWG-007: Null DB width/height resolved from disk via @getimagesize()
mkdir($tmpRoot . '/upload/2026/11', 0755, true);
$imSmallDisk = imagecreatetruecolor(200, 150);
imagejpeg($imSmallDisk, $tmpRoot . '/upload/2026/11/null_dims.jpg', 80);
$GLOBALS['mock_state']['images'][121] = ['id' => 121, 'path' => './upload/2026/11/null_dims.jpg', 'level' => 0, 'width' => null, 'height' => null, 'representative_ext' => null];
$GLOBALS['mock_state']['image_cats'][121] = [1];
$nullDimsMedia = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/null_dims.jpg'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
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
$unauthStatusPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(
    userId: 2, isAdmin: false, isGuest: true, statusAuthorized: false, level: 0,
    enabledHigh: false, forbiddenCategories: '', imageAccessType: 'NOT IN', imageAccessList: '', permissionCacheVerified: true
);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $unauthStatusPrincipal, $tmpRoot),
    HttpException::class,
    null,
    401
);

$unverifiedCachePrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(
    userId: 5, isAdmin: false, isGuest: false, statusAuthorized: true, level: 4,
    enabledHigh: false, forbiddenCategories: '', imageAccessType: 'NOT IN', imageAccessList: '', permissionCacheVerified: false
);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $unverifiedCachePrincipal, $tmpRoot),
    HttpException::class,
    null,
    403
);

foreach ([
    '/upload/2026/11/does_not_exist.jpg',
    '/upload/2026/11/pwg_representative/does_not_exist.jpg',
    '/upload/2026/11/pwg_format/does_not_exist.dng',
    '/upload/2026/11/pwg_representative/scan.png', // High-res TIFF rep denied to non-HD user
    '/upload/2026/11/photo_lvl4.jpg',              // Wait: let's test 4000x3000 photo for non-HD
] as $deniedUri) {
    if ($deniedUri === '/upload/2026/11/photo_lvl4.jpg') {
        $GLOBALS['mock_state']['images'][108]['width'] = 4000;
        $GLOBALS['mock_state']['images'][108]['height'] = 3000;
        $GLOBALS['mock_state']['user']['level'] = 4;
    }
    Assert::exception(
        static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => $deniedUri], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot),
        HttpException::class,
        null,
        403
    );
}

// assertDerivativeFallbackPermitted: theme blocked (403), enabledHigh allowed, video poster allowed
$themeMedia = ResolvedMedia::forThemeDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/themes/default/icon-sq.png', $cfg)
);
Assert::exception(
    static fn () => AccessVerifier::assertDerivativeFallbackPermitted($themeMedia, new DerivativeResult('./themes/default/icon.png', false, unchangedFallback: true)),
    HttpException::class,
    null,
    403
);
$hdMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/scan-me.jpg', $cfg),
    $GLOBALS['mock_state']['images'][102],
    enabledHigh: true
);
AccessVerifier::assertDerivativeFallbackPermitted($hdMedia, new DerivativeResult('./galleries/priv/secret.jpg', false, unchangedFallback: true));

$vidRepMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/upload/2026/11/pwg_representative/vid-me.jpg', $cfg),
    $GLOBALS['mock_state']['images'][103],
    enabledHigh: false
);
AccessVerifier::assertDerivativeFallbackPermitted($vidRepMedia, new DerivativeResult('./upload/2026/11/pwg_representative/vid.jpg', false, unchangedFallback: true));

// BUG-018: Unicode NFD in request matches NFC in DB via Normalizer
if (class_exists(\Normalizer::class)) {
    $utfCfg = Config::fromPiwigoConf(['piwigo_privacy_allow_special_chars' => true]);
    $GLOBALS['mock_state']['images'][125] = ['id' => 125, 'path' => "./upload/2026/11/caf\u{00E9}.jpg", 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => null];
    $GLOBALS['mock_state']['image_cats'][125] = [1];
    $nfdUri = '/upload/2026/11/' . rawurlencode("cafe\u{0301}.jpg");
    $nfcResolved = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => $nfdUri], $utfCfg), $utfCfg, $GLOBALS['mock_state']['user'], $tmpRoot);
    Assert::same(125, (int) $nfcResolved->elementInfo['id']);
}

// Representative derivative (ok + missing), pshare fallback check, and symlinked self-plugin block (SEC-008)
$repDerivOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/11/pwg_representative/vid-sq.jpg'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same(ResolvedMedia::KIND_DERIVATIVE, $repDerivOk->kind);

Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/11/pwg_representative/missing_rep-sq.jpg'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    'Access Denied',
    403
);

$pshareFallbackMedia = ResolvedMedia::forGalleryDerivative(
    DerivativeGenerator::parseRequestPath('./_data/i/galleries/priv/secret-me.jpg', $cfg),
    $GLOBALS['mock_state']['images'][102],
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

// Symlink inside plugins/other_alias pointing to piwigo_privacy's own directory MUST be blocked by realpath self-check (SEC-008)!
@symlink(realpath(__DIR__ . '/..'), $tmpRoot . '/plugins/aliased_self');
if (is_link($tmpRoot . '/plugins/aliased_self')) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/aliased_self/default-sq.png'], $cfg),
            $cfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}

// Small TIFF representative (400x300) accessed with strip_metadata=true -> KIND_STRIPPED_ORIGINAL
$GLOBALS['mock_state']['images'][126] = ['id' => 126, 'path' => './upload/2026/11/small_scan.tif', 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => 'png'];
$GLOBALS['mock_state']['image_cats'][126] = [1];
$smallTiffRep = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/small_scan.png'], $zipCfg),
    $zipCfg,
    $GLOBALS['mock_state']['user'],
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
$pngThemeDeriv = new \PiwigoPrivacy\ParsedDerivative(
    postfix: 'sq',
    type: IMG_SQUARE,
    params: ImageStdParams::get_by_type(IMG_SQUARE),
    srcRelPath: './themes/default/icon.png',
    derivativeRelPath: './_data/i/themes/default/icon-sq.png',
    ext: '.png',
    isRepresentativeSource: false,
    isThemeOrPluginSource: true,
);
// Verified via parseRequestPath with full cfg, then verified against narrowPicCfg using AccessVerifier:
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/default/icon-sq.png'], $narrowPicCfg),
        $narrowPicCfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    null,
    403
);





