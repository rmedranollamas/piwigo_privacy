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
$GLOBALS['mock_state']['last_pshare_sql'] = '';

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
        foreach (($st['extra_format_rows'] ?? []) as $extraFmt) {
            $rows[] = $extraFmt;
        }
        return new MockDbResult($rows);
    }
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`') && str_contains($sql, 'WHERE path IN (')) {
        preg_match('/WHERE path IN \(([^)]+)\)/', $sql, $m);
        preg_match_all("/'((?:\\\\'|[^'])*)'/", $m[1], $vals);
        $targets = array_map('stripslashes', $vals[1]);
        $targetsLower = array_map('strtolower', $targets);
        $matched = [];
        foreach ($st['images'] as $row) {
            if (in_array(strtolower($row['path']), $targetsLower, true)) {
                $matched[] = $row;
            }
        }
        foreach (($st['extra_path_rows'] ?? []) as $extraPathRow) {
            $matched[] = $extraPathRow;
        }
        return new MockDbResult($matched);
    }
    if (str_contains($sql, 'FROM `' . IMAGES_TABLE . '`') && str_contains($sql, 'path LIKE')) {
        preg_match_all("/path LIKE '((?:\\\\'|[^'])*)%'/", $sql, $vals);
        $prefixes = array_map(static fn (string $p): string => str_replace(['\\%', '\\_'], ['%', '_'], stripslashes($p)), $vals[1]);
        $matched = [];
        foreach ($st['images'] as $row) {
            foreach ($prefixes as $pref) {
                // Emulate MySQL utf8mb4_unicode_ci case-insensitive LIKE collation to catch SEC-004 regressions!
                if (stripos($row['path'], $pref) === 0) {
                    $matched[] = $row;
                    break;
                }
            }
        }
        foreach (($st['extra_like_rows'] ?? []) as $extraLikeRow) {
            $matched[] = $extraLikeRow;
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
        $GLOBALS['mock_state']['last_pshare_sql'] = $sql;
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
        // Also apply explicit SQL ic.category_id NOT IN (...) clauses generated from $principal (SEC-010)!
        if (preg_match_all('/ic\.category_id NOT IN \(([^)]+)\)/', $sql, $sqlCatMatches) > 0) {
            foreach ($sqlCatMatches[1] as $csv) {
                foreach (explode(',', $csv) as $cidStr) {
                    $cidVal = (int) trim($cidStr);
                    if ($cidVal > 0 && !in_array($cidVal, $forbiddenInts, true)) {
                        $forbiddenInts[] = $cidVal;
                    }
                }
            }
        }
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

// =========================================================================
// PR 1 Security Regression & Legitimate-Use Tests
// =========================================================================

// INFO-001: Verify pshare query uses strict expire_on > NOW() (never >= NOW())
Assert::contains('expire_on > NOW()', $GLOBALS['mock_state']['last_pshare_sql']);
Assert::notContains('expire_on >= NOW()', $GLOBALS['mock_state']['last_pshare_sql']);

// SEC-004: Case-sensitive pwg_representative matching (filename, parent dir, scrubber, format) & canonical ParsedDerivative
$GLOBALS['mock_state']['is_admin'] = false;
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['user'] = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '10', 'image_access_list' => ''];
$GLOBALS['mock_state']['images'][201] = ['id' => 201, 'path' => './upload/2026/pubdir/caseitem.mp4', 'level' => 0, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][201] = [1];
$GLOBALS['mock_state']['images'][202] = ['id' => 202, 'path' => './upload/2026/pubdir/CaseItem.mp4', 'level' => 0, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][202] = [10]; // forbidden!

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
            $GLOBALS['mock_state']['user'],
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
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/pubdir/pwg_representative/caseitem.jpg', $exactRepOk->serveRelPath);

$companionDeriv = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/_data/i/upload/2026/pubdir/pwg_representative/caseitem-th_2-sq.jpg'], $cfg),
    $cfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/pubdir/pwg_representative/caseitem-th_2.jpg', $companionDeriv->parsedDerivative?->srcRelPath);

// SEC-004: NFC/NFD gallery derivative canonicalization + exact-match priority over colliding NFC sibling
if (class_exists(\Normalizer::class)) {
    $utfCfg = Config::fromPiwigoConf(['piwigo_privacy_allow_special_chars' => true]);
    // Single NFC DB row (id 125 = ./upload/2026/11/café.jpg): NFD derivative request canonicalizes srcRelPath & derivativeRelPath to NFC!
    $nfdDerivUri = '/_data/i/upload/2026/11/' . rawurlencode("cafe\u{0301}-me.jpg");
    $nfcDeriv = AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => $nfdDerivUri], $utfCfg),
        $utfCfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    );
    Assert::same("./upload/2026/11/caf\u{00E9}.jpg", $nfcDeriv->parsedDerivative?->srcRelPath);
    Assert::same("./_data/i/upload/2026/11/caf\u{00E9}-me.jpg", $nfcDeriv->parsedDerivative?->derivativeRelPath);

    // Colliding private NFD DB row + public NFC DB row: requesting NFD MUST fail closed (403), NEVER fall back to public NFC!
    $GLOBALS['mock_state']['images'][203] = ['id' => 203, 'path' => "./upload/2026/11/cafe\u{0301}.jpg", 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => null];
    $GLOBALS['mock_state']['image_cats'][203] = [10]; // forbidden!
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $nfdDerivUri], $utfCfg),
            $utfCfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
    unset($GLOBALS['mock_state']['images'][203], $GLOBALS['mock_state']['image_cats'][203]);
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
    $GLOBALS['mock_state']['images'][$rowId] = [
        'id' => $rowId,
        'path' => './upload/2026/11/raw_' . $ext . '.' . $ext,
        'level' => 0,
        'width' => 5000,
        'height' => 4000,
        'representative_ext' => 'jpg',
    ];
    $GLOBALS['mock_state']['image_cats'][$rowId] = [1];
}
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';
foreach (['tif', 'heic', 'dng', 'cr3', 'avif', 'jxl', 'raf'] as $ext) {
    // Direct original blocked for non-HD
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/raw_' . $ext . '.' . $ext], $hdrCfg),
            $hdrCfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
    // High-res representative blocked for non-HD
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/raw_' . $ext . '.jpg'], $hdrCfg),
            $hdrCfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
}
// Positive SEC-005: HD user CAN download .cr3/.tif originals & representatives; non-HD user CAN stream .mp4/.pdf
$GLOBALS['mock_state']['user']['enabled_high'] = 'true';
$cr3HdOk = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/raw_cr3.cr3'], $hdrCfg),
    $hdrCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/raw_cr3.cr3', $cr3HdOk->serveRelPath);
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';

// SEC-006: Exact-stem row blocks -th_\d+ fallback AND non-video files (e.g. .pdf) CANNOT authorize VideoJS companions!
$GLOBALS['mock_state']['images'][250] = ['id' => 250, 'path' => './upload/2026/11/clip-th_1.tif', 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][250] = [10]; // forbidden! (co-located with public clip.mp4 id=110)
$GLOBALS['mock_state']['images'][251] = ['id' => 251, 'path' => './upload/2026/11/report.pdf', 'level' => 0, 'width' => 800, 'height' => 600, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][251] = [1]; // public PDF
$GLOBALS['mock_state']['images'][252] = ['id' => 252, 'path' => './upload/2026/11/report.mov', 'level' => 0, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][252] = [10]; // private MOV
$GLOBALS['mock_state']['images'][253] = ['id' => 253, 'path' => './upload/2026/11/vacation-th_1.mp4', 'level' => 0, 'width' => 1920, 'height' => 1080, 'representative_ext' => 'jpg'];
$GLOBALS['mock_state']['image_cats'][253] = [1]; // standalone public video whose stem ends in -th_1

// Private clip-th_1.tif representative MUST NOT fall back to public clip.mp4 (even if attacker supplies clip.mp4's img_id=110!)
foreach ([
    '/upload/2026/11/pwg_representative/clip-th_1.jpg',
    '/110/upload/2026/11/pwg_representative/clip-th_1.jpg',
] as $scrubberBypassUri) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => $scrubberBypassUri], $zipCfg),
            $zipCfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
// Public report.pdf MUST NOT authorize private report.mov companions (.mp4, .vtt, -th_1.jpg)
foreach (['report.mp4', 'report.vtt', 'report-th_1.jpg'] as $pdfComp) {
    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/' . $pdfComp], $zipCfg),
            $zipCfg,
            $GLOBALS['mock_state']['user'],
            $tmpRoot
        ),
        HttpException::class,
        null,
        403
    );
}
// Positive SEC-006: Standalone vacation-th_1.mp4 representative succeeds directly!
$standaloneTh = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vacation-th_1.jpg'], $zipCfg),
    $zipCfg,
    $GLOBALS['mock_state']['user'],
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

$zeroAllowPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', '0', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $zeroAllowPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

// Split-brain: global mock_state user allows cat 1 & image 107, but $principal denies image 107 or cat 1!
$splitDenyImgPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'NOT IN', '107', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitDenyImgPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitInMissPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', '999', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitInMissPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitCatPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '1', 'NOT IN', '', true);
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $splitCatPrincipal, $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$splitInHitPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '10', 'IN', '107', true);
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
// Disk-dimension fallback on part=e when width/height are null in DB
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
// Non-picture_ext high-res (.cr3) denied on part=e when !enabledHigh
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
// Positive SEC-019: 600x400 <= IMG_MEDIUM (792x594) and .mp4 allowed on part=e!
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
$nonHdPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'NOT IN', '', true);
$hdPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(1, true, false, true, 8, true, '', 'NOT IN', '', true);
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
    $GLOBALS['mock_state']['images'][102], // 4000x3000 > IMG_MEDIUM
    enabledHigh: true,
    grantedViaPshare: true
);
$GLOBALS['mock_state']['is_guest'] = true; // verify explicit denyCode=403 overrides global is_a_guest()!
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
$GLOBALS['mock_state']['is_guest'] = true;
$GLOBALS['mock_state']['guest_access'] = true;
$GLOBALS['mock_state']['is_admin'] = false;
Assert::exception(
    static fn () => AccessVerifier::verify(
        RequestParser::parse(['REQUEST_URI' => '/_data/i/plugins/other_plugin/logo-sq.png'], $cfg),
        $cfg,
        $GLOBALS['mock_state']['user'],
        $tmpRoot
    ),
    HttpException::class,
    '%a?%authentication%a?%',
    401
);
$unauthNonGuest = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, false, 0, false, '', 'NOT IN', '', true);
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
$authPluginPrincipal = new \PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 0, false, '', 'NOT IN', '', true);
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
@unlink($tmpRoot . '/upload/2026/11/pwg_representative/raw_null.jpg');
@rmdir($tmpRoot . '/upload/2026/11/pwg_representative');
@unlink($tmpRoot . '/upload/2026/11/big_null_dims.jpg');
@unlink($tmpRoot . '/upload/2026/11/null_dims.jpg');
@rmdir($tmpRoot . '/upload/2026/11');
@rmdir($tmpRoot . '/upload/2026');
@rmdir($tmpRoot . '/upload');
@unlink($tmpRoot . '/plugins/other_plugin/logo.png');
@rmdir($tmpRoot . '/plugins/other_plugin');
@unlink($tmpRoot . '/plugins/aliased_self');

// SEC-010: Subprocess verifying authorizeImageAccess fails closed (403) when get_sql_condition_FandF is unavailable!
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
    . 'define("IMAGES_TABLE", "piwigo_images"); define("IMAGE_CATEGORY_TABLE", "piwigo_image_category"); '
    . 'function pwg_query(string $q): array { return [["id" => 1, "path" => "./upload/2026/a.jpg", "level" => 0]]; } '
    . 'function pwg_db_fetch_assoc(array &$r): array|false { return array_shift($r) ?? false; } '
    . '$cfg = PiwigoPrivacy\Config::fromPiwigoConf([]); '
    . '$p = new PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, "", "NOT IN", "", true); '
    . 'try { PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/a.jpg"], $cfg), $cfg, $p, "./"); echo "LEAKED"; } '
    . 'catch (PiwigoPrivacy\HttpException $e) { echo $e->statusCode . ":" . $e->getMessage(); }';
Assert::same('403:Access control unavailable', $runAvSub($noFandfSnippet));

// SEC-005: Non-picture_ext high-res originals with NULL representative_ext AND small dims (Piwigo SrcImage::is_mimetype() 128x128 icon bypass!)
// MUST be unconditionally denied for non-HD users on BOTH verify() and assertActionDownloadResolutionPermitted(part: 'e'), while HD users succeed!
$GLOBALS['mock_state']['is_admin'] = false;
$GLOBALS['mock_state']['is_guest'] = false;
$GLOBALS['mock_state']['user'] = ['id' => 5, 'level' => 4, 'enabled_high' => 'false', 'forbidden_categories' => '10', 'image_access_list' => ''];
foreach (['tif', 'heic', 'dng', 'cr3'] as $idx => $ext) {
    $idNoRep = 320 + $idx;
    $GLOBALS['mock_state']['images'][$idNoRep] = [
        'id' => $idNoRep,
        'path' => './upload/2026/11/norep_' . $ext . '.' . $ext,
        'level' => 0,
        'width' => 100,
        'height' => 100,
        'representative_ext' => null,
    ];
    $GLOBALS['mock_state']['image_cats'][$idNoRep] = [1];

    Assert::exception(
        static fn () => AccessVerifier::verify(
            RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/norep_' . $ext . '.' . $ext], $hdrCfg),
            $hdrCfg,
            $GLOBALS['mock_state']['user'],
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
            $GLOBALS['mock_state']['images'][$idNoRep],
            403
        ),
        HttpException::class,
        '%a?%High resolution%a?%',
        403
    );
}
// Positive SEC-005: HD user still downloads null-rep .cr3/.tif originals on both verify() and action.php part=e
$GLOBALS['mock_state']['user']['enabled_high'] = 'true';
$hdNoRep = AccessVerifier::verify(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/norep_cr3.cr3'], $hdrCfg),
    $hdrCfg,
    $GLOBALS['mock_state']['user'],
    $tmpRoot
);
Assert::same('./upload/2026/11/norep_cr3.cr3', $hdNoRep->serveRelPath);
AccessVerifier::assertActionDownloadResolutionPermitted(true, 'e', '', false, $GLOBALS['mock_state']['images'][323], 403);
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';

// SEC-016 item 3: Custom non-raster extension added to picture_ext must NOT route to ensureStrippedOriginal()
$customNonRasterCfg = Config::fromPiwigoConf([
    'picture_ext' => ['jpg', 'png', 'pdf', 'svg'],
    'piwigo_privacy_strip_metadata' => true,
]);
Assert::null(AccessVerifier::buildActionStrippedDerivative(
    $nonHdPrincipal, 'e', '11', ['id' => 251, 'path' => './upload/2026/11/report.pdf', 'width' => 100, 'height' => 100],
    './upload/2026/11/report.pdf', $tmpRoot . '/', $customNonRasterCfg
));

// SEC-005 defense-in-depth subprocess: Piwigo SrcImage::is_mimetype() === true (returning same_as_source() === true on 128x128 icon)
// fails closed on part=r and assertDerivativeFallbackPermitted!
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

// Additional defensive AccessVerifier coverage: null/empty action paths, id<=0 fail-closed, DB paths without './', and malformed/mismatched-ID DB rows
AccessVerifier::assertActionDownloadResolutionPermitted(false, 'e', '', false, null, 403);
AccessVerifier::assertActionDownloadResolutionPermitted(false, 'e', '', false, ['id' => 1, 'path' => ''], 403);

$GLOBALS['mock_state']['images'][330] = ['id' => 0, 'path' => './upload/2026/11/bad_id.jpg', 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => null];
Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/bad_id.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$GLOBALS['mock_state']['images'][331] = ['id' => 331, 'path' => 'upload/2026/11/nodot_prefix.jpg', 'level' => 0, 'width' => 400, 'height' => 300, 'representative_ext' => null];
$GLOBALS['mock_state']['image_cats'][331] = [1];
$nodotRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/nodot_prefix.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot);
Assert::same('./upload/2026/11/nodot_prefix.jpg', $nodotRes->parsedDerivative?->srcRelPath);

$GLOBALS['mock_state']['extra_path_rows'] = [
    ['id' => 990, 'path' => '', 'level' => 0, 'width' => 400, 'height' => 300],
    ['id' => 991, 'path' => './upload/2026/11/small_ok.jpg', 'level' => 0, 'width' => 400, 'height' => 300],
];
$filteredPathRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/107/upload/2026/11/small_ok.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot);
Assert::same(107, (int) $filteredPathRes->elementInfo['id']);
$GLOBALS['mock_state']['extra_path_rows'] = [];

$GLOBALS['mock_state']['extra_like_rows'] = [
    ['id' => 992, 'path' => './upload/2026/11/vid', 'level' => 0, 'representative_ext' => 'jpg'],
    ['id' => 993, 'path' => './upload/2026/11/vid.png', 'level' => 0, 'representative_ext' => null],
];
$filteredRepRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot);
Assert::same(103, (int) $filteredRepRes->elementInfo['id']);
$GLOBALS['mock_state']['extra_like_rows'] = [
    ['id' => 994, 'path' => './upload/2026/11/vid_nodot', 'level' => 0, 'representative_ext' => 'jpg'],
];
$filteredScrubRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_representative/vid-th_5.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot);
Assert::same(103, (int) $filteredScrubRes->elementInfo['id']);
$GLOBALS['mock_state']['extra_like_rows'] = [];

Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/999/upload/2026/11/pwg_representative/vid-th_5.jpg'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);

$GLOBALS['mock_state']['extra_format_rows'] = [
    ['id' => 995, 'path' => './upload/2026/11/small_ok.jpg', 'level' => 0, 'matched_format_ext' => ''],
];
$GLOBALS['mock_state']['user']['enabled_high'] = 'true';
$filteredFmtRes = AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/pwg_format/small_ok.dng'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot);
Assert::same(107, (int) $filteredFmtRes->elementInfo['id']);
$GLOBALS['mock_state']['extra_format_rows'] = [];

Assert::exception(
    static fn () => AccessVerifier::verify(RequestParser::parse(['REQUEST_URI' => '/999/upload/2026/11/pwg_format/small_ok.dng'], $cfg), $cfg, $GLOBALS['mock_state']['user'], $tmpRoot),
    HttpException::class,
    'Access Denied',
    403
);
$GLOBALS['mock_state']['user']['enabled_high'] = 'false';

// Minimal-environment subprocess without Piwigo functions_picture/DerivativeParams/PSHARE_KEYS_TABLE exercises pure-PHP fallbacks
$minimalEnvSnippet = 'require ' . var_export($autoloadReal, true) . '; '
    . 'define("IMAGES_TABLE", "piwigo_images"); define("IMAGE_CATEGORY_TABLE", "piwigo_image_category"); define("IMAGE_FORMAT_TABLE", "piwigo_image_format"); define("ACCESS_GUEST", 1); '
    . 'define("IMG_SQUARE", "square"); define("IMG_THUMB", "thumb"); define("IMG_XXSMALL", "2small"); define("IMG_XSMALL", "xsmall"); define("IMG_SMALL", "small"); define("IMG_MEDIUM", "medium"); '
    . 'function is_admin(): bool { return false; } function is_a_guest(): bool { return false; } function is_autorize_status(int $l): bool { return true; } '
    . 'function get_sql_condition_FandF(array $f, ?string $p = null): string { return ""; } '
    . 'function pwg_query(string $q): array { '
    . '  if (str_contains($q, "INNER JOIN")) { return [["id" => 10, "path" => "./upload/2026/a.jpg", "level" => 0, "matched_format_ext" => "dng"]]; } '
    . '  if (str_contains($q, "FROM `piwigo_images`")) { return [["id" => 11, "path" => "./upload/2026/v.mp4", "level" => 0, "representative_ext" => "jpg"]]; } '
    . '  return [["1" => 1]]; '
    . '} '
    . 'function pwg_db_fetch_assoc(array &$r): array|false { return array_shift($r) ?? false; } '
    . '$out = []; '
    . 'try { PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(false, "e", "", false, ["id" => 1, "path" => "./upload/2026/a.tif"], 403); } catch (PiwigoPrivacy\HttpException $e) { $out[] = "TIF:" . $e->statusCode; } '
    . 'PiwigoPrivacy\AccessVerifier::assertActionDownloadResolutionPermitted(false, "e", "", false, ["id" => 2, "path" => "./upload/2026/a.jpg"], 403); $out[] = "JPG:OK"; '
    . '$pNonHd = new PiwigoPrivacy\AuthenticatedPrincipal(5, false, false, true, 4, false, "", "NOT IN", "", true); '
    . '$cfg = PiwigoPrivacy\Config::fromPiwigoConf(["enable_formats" => true, "file_ext" => ["jpg", "mp4", "dng"], "format_ext" => ["dng"]]); '
    . '$out[] = PiwigoPrivacy\AccessVerifier::buildActionStrippedDerivative($pNonHd, "e", "2026", ["id" => 2, "path" => "./upload/2026/a.jpg"], "./upload/2026/a.jpg", "./", $cfg) === null ? "STRIP:NULL" : "STRIP:SET"; '
    . '$fmt = PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/pwg_format/a.dng"], $cfg), $cfg, ["id" => 5, "level" => 4, "enabled_high" => "true", "forbidden_categories" => ""], "./"); '
    . '$out[] = "FMT:" . $fmt->serveRelPath; '
    . '$rep = PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/pwg_representative/v.jpg"], $cfg), $cfg, ["id" => 5, "level" => 4, "enabled_high" => "false", "forbidden_categories" => ""], "./"); '
    . '$out[] = "REP:" . $rep->serveRelPath; '
    . 'try { PiwigoPrivacy\AccessVerifier::verify(PiwigoPrivacy\RequestParser::parse(["REQUEST_URI" => "/upload/2026/pwg_representative/missing.jpg?pshare=" . str_repeat("A", 30)], $cfg), $cfg, $pNonHd, "./"); } catch (PiwigoPrivacy\HttpException $e) { $out[] = "PSHARE:" . $e->statusCode; } '
    . 'echo implode(",", $out);';
Assert::same('TIF:403,JPG:OK,STRIP:NULL,FMT:./upload/2026/pwg_format/a.dng,REP:./upload/2026/pwg_representative/v.jpg,PSHARE:403', $runAvSub($minimalEnvSnippet));

