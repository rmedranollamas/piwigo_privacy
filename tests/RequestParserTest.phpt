<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\Config;
use PiwigoPrivacy\HttpException;
use PiwigoPrivacy\RequestParser;
use Tester\Assert;

$nginxCfg = Config::fromPiwigoConf(['piwigo_privacy_mode' => 'nginx']);
$phpCfg = Config::fromPiwigoConf([]);

// 1. Canonical Nginx routes (originals, derivatives, all i.php forms).
$r1 = RequestParser::parse(['REQUEST_URI' => '/upload/2026/11/16/20261116-abcd1234.jpg'], $nginxCfg);
Assert::same('./upload/2026/11/16/20261116-abcd1234.jpg', $r1->normalizedPath);
Assert::null($r1->imgId);
Assert::false($r1->isDerivativeRequest);

// i.php?/upload/...&ajaxload=true&b=1700000000&pshare=<key>
$pshareKey = str_repeat('AbCdE12345', 3);
$r2 = RequestParser::parse([
    'REQUEST_URI' => '/i.php?/upload/2026/11/16/20261116-abcd1234-me.jpg&ajaxload=true&b=1700000000&pshare=' . $pshareKey,
], $nginxCfg);
Assert::same('./_data/i/upload/2026/11/16/20261116-abcd1234-me.jpg', $r2->normalizedPath);
Assert::true($r2->isDerivativeRequest);
Assert::true($r2->ajaxload);
Assert::true($r2->cacheBuster);
Assert::same($pshareKey, $r2->pshareKey);

// i.php/..., i?/..., i/...
$r3 = RequestParser::parse(['REQUEST_URI' => '/i.php/galleries/album/photo-sq.webp'], $nginxCfg);
Assert::same('./_data/i/galleries/album/photo-sq.webp', $r3->normalizedPath);
Assert::true($r3->isDerivativeRequest);

$r4 = RequestParser::parse(['REQUEST_URI' => '/i?/upload/2026/a+b/file%2B1-th.jpg'], Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_allow_special_chars' => true,
]));
// + stays +, %2B decodes to + (never corrupted into space).
Assert::same('./_data/i/upload/2026/a+b/file+1-th.jpg', $r4->normalizedPath);

$r5 = RequestParser::parse(['REQUEST_URI' => '/i/upload/2026/11/16/img-cu_s200x200.jpg'], $nginxCfg);
Assert::same('./_data/i/upload/2026/11/16/img-cu_s200x200.jpg', $r5->normalizedPath);
Assert::true($r5->isDerivativeRequest);

// 2. Subfolder deployment via SCRIPT_NAME stripping.
$rSub = RequestParser::parse([
    'SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php',
    'REQUEST_URI' => '/piwigo/upload/2026/11/16/img.jpg?b=123',
], $nginxCfg);
Assert::same('./upload/2026/11/16/img.jpg', $rSub->normalizedPath);
Assert::true($rSub->cacheBuster);

// HTTP/1.1 absolute-form request target.
$rAbs = RequestParser::parse([
    'REQUEST_URI' => 'https://gallery.example.com/upload/2026/11/16/img.jpg',
], $nginxCfg);
Assert::same('./upload/2026/11/16/img.jpg', $rAbs->normalizedPath);

// 3. Legacy /<id>/... prefix compatibility.
$rLegacy = RequestParser::parse(['REQUEST_URI' => '/42/_data/i/upload/2026/11/16/img-me.jpg'], $nginxCfg);
Assert::same(42, $rLegacy->imgId);
Assert::same('./_data/i/upload/2026/11/16/img-me.jpg', $rLegacy->normalizedPath);
Assert::true($rLegacy->isDerivativeRequest);

// 4. Standalone PHP query mode.
$rPhp = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=77&file=i.php%3F%2Fupload%2F2026%2Fimg-sm.jpg&ajaxload=true',
], $phpCfg);
Assert::same(77, $rPhp->imgId);
Assert::same('./_data/i/upload/2026/img-sm.jpg', $rPhp->normalizedPath);
Assert::true($rPhp->isDerivativeRequest);
Assert::true($rPhp->ajaxload);

// 5. SEC-01 regressions: direct get.php hits & non-numeric / SQLi img_id MUST reject 400.
foreach ([
    '/plugins/piwigo_privacy/get.php',
    '/plugins/piwigo_privacy/get.php?img_id=abc&file=upload/a.jpg',
    '/plugins/piwigo_privacy/get.php?img_id=(0)OR(1=1)&file=upload/a.jpg',
    '/plugins/piwigo_privacy/get.php?img_id=0&file=upload/a.jpg',
    '/plugins/piwigo_privacy/get.php?img_id=1e2&file=upload/a.jpg',
    '/plugins/piwigo_privacy/get.php?file=upload/a.jpg',
] as $badUri) {
    Assert::exception(
        static fn () => RequestParser::parse(['REQUEST_URI' => $badUri], $phpCfg),
        HttpException::class,
        null,
        400
    );
}

// 6. Traversal and forbidden directory rejections vs legitimate double-dot filenames.
$rDoubleDotFile = RequestParser::parse(['REQUEST_URI' => '/upload/2026/photo..1.jpg'], $nginxCfg);
Assert::same('./upload/2026/photo..1.jpg', $rDoubleDotFile->normalizedPath);

foreach ([
    '/upload/../local/config/database.inc.php',
    '/upload/%2e%2e/local/config/database.inc.php',
    '/upload/.../secret.jpg',
    '/upload/a%00.jpg',
    '/upload/sub\\evil.jpg',
    '/local/config/database.inc.php',
    '/_data/logs/log_today.txt',
    '/_data/templates_c/foo.php',
] as $traversalUri) {
    Assert::exception(
        static fn () => RequestParser::parse(['REQUEST_URI' => $traversalUri], $nginxCfg),
        HttpException::class,
        null,
        400
    );
}

// 7. Whitespace & special chars configuration.
Assert::exception(
    static fn () => RequestParser::parse(['REQUEST_URI' => '/upload/2026/my%20photo.jpg'], $nginxCfg),
    HttpException::class,
    null,
    400
);

$wsCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_allow_whitespaces' => true,
]);
$rWs = RequestParser::parse(['REQUEST_URI' => '/upload/2026/my%20photo.jpg'], $wsCfg);
Assert::same('./upload/2026/my photo.jpg', $rWs->normalizedPath);

$utf8Cfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_allow_special_chars' => true,
]);
$rUtf8 = RequestParser::parse(['REQUEST_URI' => '/galleries/vacances/caf%C3%A9%20(1).jpg'], $utf8Cfg);
Assert::same('./galleries/vacances/café (1).jpg', $rUtf8->normalizedPath);
// Even with allow_special_chars=true, traversal & control chars stay blocked!
Assert::exception(
    static fn () => RequestParser::parse(['REQUEST_URI' => '/galleries/%2e%2e/local/secret.php'], $utf8Cfg),
    HttpException::class,
    null,
    400
);

// ISM-3.3: Legacy /<id>/i?... route works cleanly after query split.
$rLegacyIQuery = RequestParser::parse(['REQUEST_URI' => '/42/i?/upload/2026/img-me.jpg&b=99'], $nginxCfg);
Assert::same(42, $rLegacyIQuery->imgId);
Assert::same('./_data/i/upload/2026/img-me.jpg', $rLegacyIQuery->normalizedPath);
Assert::true($rLegacyIQuery->isDerivativeRequest);
Assert::true($rLegacyIQuery->cacheBuster);

// ISM-3.2: Standalone PHP file= round-trip with ./_data/i, %20 whitespaces, inner ?b=, and i.php?%20.
$rPhpDotDeriv = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=.%2F_data%2Fi%2Fupload%2F2026%2Fimg-me.jpg',
], $phpCfg);
Assert::same('./_data/i/upload/2026/img-me.jpg', $rPhpDotDeriv->normalizedPath);
Assert::true($rPhpDotDeriv->isDerivativeRequest);

$rPhpBusterDeriv = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=_data%2Fi%2Fupload%2F2026%2Fimg-me.jpg%3Fb%3D123',
], $phpCfg);
Assert::same('./_data/i/upload/2026/img-me.jpg', $rPhpBusterDeriv->normalizedPath);
Assert::true($rPhpBusterDeriv->isDerivativeRequest);
Assert::true($rPhpBusterDeriv->cacheBuster);

$wsPhpCfg = Config::fromPiwigoConf(['piwigo_privacy_allow_whitespaces' => true]);
$rPhpWs = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=galleries%2Fvacances%2Fmy%20photo.jpg',
], $wsPhpCfg);
Assert::same('./galleries/vacances/my photo.jpg', $rPhpWs->normalizedPath);

$rPhpIWs = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=i.php%3F%2Fupload%2F2026%2Fmy%20photo-sm.jpg&ajaxload=true',
], $wsPhpCfg);
Assert::same('./_data/i/upload/2026/my photo-sm.jpg', $rPhpIWs->normalizedPath);
Assert::true($rPhpIWs->isDerivativeRequest);
Assert::true($rPhpIWs->ajaxload);

// Double-encoded traversal in file= MUST still be rejected with 400!
Assert::exception(
    static fn () => RequestParser::parse([
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=..%252F..%252Flocal%252Fsecret.php',
    ], $phpCfg),
    HttpException::class,
    null,
    400
);

// HTTP/1.1 absolute-form target + #fragment + &amp; query separator + Base64 filename in /i.php?... (BUG-013)
$rAbs = RequestParser::parse([
    'REQUEST_URI' => 'https://gallery.example.com/i.php?/upload/2026/dGVzdA==-me.jpg&amp;b=77#view',
], $utf8Cfg);
Assert::true($rAbs->isDerivativeRequest);
Assert::same('./_data/i/upload/2026/dGVzdA==-me.jpg', $rAbs->normalizedPath);
Assert::same('77', $rAbs->cacheBusterValue);

// BUG-011: Percent-encoded base path (/%7Ealice/piwigo/...) matches /~alice/piwigo/
$tildeCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_base_path' => '/~alice/piwigo/',
]);
$rTilde = RequestParser::parse(['REQUEST_URI' => '/%7Ealice/piwigo/upload/2026/photo.jpg'], $tildeCfg);
Assert::same('./upload/2026/photo.jpg', $rTilde->normalizedPath);

foreach ([
    ['REQUEST_URI' => ''],                                                   // Empty URI
    ['REQUEST_URI' => '/other/upload/2026/photo.jpg'],                       // Outside basePath
    ['REQUEST_URI' => '/~alice/piwigo/upload/2026/.hidden.jpg'],             // SEC-021: hidden dotfile
    ['REQUEST_URI' => "/~alice/piwigo/upload/2026/bad\u{202E}name.jpg"],     // SEC-021: Bidi override
    ['REQUEST_URI' => '/~alice/piwigo/plugins/piwigo_privacy/get.php?img_id=999999999999&file=upload/a.jpg'], // BUG-015: overflow
    ['REQUEST_URI' => '/~alice/piwigo/_data/logs/debug.log'],                // ISM-013: direct _data blocked
    ['REQUEST_URI' => '/~alice/piwigo/_data/i/secret/photo-me.jpg'],         // Disallowed derivative inner root
    ['REQUEST_URI' => '/~alice/piwigo/_data/i/onlyfile.jpg'],                // Invalid derivative target (no slash)
    ['REQUEST_URI' => '/~alice/piwigo/i.php?'],                              // Empty derivative query
    ['REQUEST_URI' => '/~alice/piwigo/i.php?foo=bar'],                       // '=' before '/' in derivative token
] as $badServer) {
    Assert::exception(
        static fn () => RequestParser::parse($badServer, $tildeCfg),
        HttpException::class,
        null,
        400
    );
}

// Legacy /<id>/upload/... and /<id>/_data/i/... routes + clean /i?/upload/... URL
$rLegOrig = RequestParser::parse(['REQUEST_URI' => '/~alice/piwigo/42/upload/2026/photo.jpg'], $tildeCfg);
Assert::same(42, $rLegOrig->imgId);
Assert::same('./upload/2026/photo.jpg', $rLegOrig->normalizedPath);

$rLegDeriv = RequestParser::parse(['REQUEST_URI' => '/~alice/piwigo/42/_data/i/upload/2026/photo-me.jpg'], $tildeCfg);
Assert::same(42, $rLegDeriv->imgId);
Assert::true($rLegDeriv->isDerivativeRequest);

$rCleanI = RequestParser::parse(['REQUEST_URI' => '/~alice/piwigo/i?/upload/2026/photo-me.jpg&&b=invalid!val'], $tildeCfg);
Assert::true($rCleanI->isDerivativeRequest);
Assert::same('1', $rCleanI->cacheBusterValue);

// Inner query inside file=i.php?... + upload_dir inside _data/ + remaining sanitizeRelativePath rejections
$rInnerI = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=i.php%3F%2Fupload%2F2026%2Fphoto-me.jpg%26b%3D55',
], $phpCfg);
Assert::same('55', $rInnerI->cacheBusterValue);

$dataUploadCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'upload_dir' => './_data/custom_upload',
]);
$rDataUp = RequestParser::parse(['REQUEST_URI' => '/_data/custom_upload/2026/photo.jpg'], $dataUploadCfg);
Assert::same('./_data/custom_upload/2026/photo.jpg', $rDataUp->normalizedPath);

$rDotSeg = RequestParser::parse(['REQUEST_URI' => '/~alice/piwigo/upload/./2026/./photo.jpg'], $tildeCfg);
Assert::same('./upload/2026/photo.jpg', $rDotSeg->normalizedPath);

$nullUploadCfg = Config::fromPiwigoConf(['piwigo_privacy_mode' => 'nginx', 'upload_dir' => '']);

foreach ([
    [],                                                                       // Missing REQUEST_URI key
    ['REQUEST_URI' => '/~alice'],                                             // Shorter than basePath segments
    ['REQUEST_URI' => '/~alice/piwigo/i.php?foo=bar/baz.jpg'],               // '=' before '/'
    ['REQUEST_URI' => "/~alice/piwigo/upload/2026/\xFF\xFE.jpg"],            // Invalid UTF-8
    ['REQUEST_URI' => '/~alice/piwigo/upload/2026/'],                        // Directory-only
    ['REQUEST_URI' => '/~alice/piwigo/single.jpg'],                          // < 2 segments
    ['REQUEST_URI' => '/~alice/piwigo/99/not_a_media_root/photo.jpg'],       // looksLikeMediaRoute false -> rejected root
    ['REQUEST_URI' => '/~alice/piwigo/upload/' . str_repeat('a', 255) . '.jpg'], // > 255 chars
] as $moreBad) {
    Assert::exception(
        static fn () => RequestParser::parse($moreBad, $tildeCfg),
        HttpException::class,
        null,
        400
    );
}
Assert::exception(
    static fn () => RequestParser::parse(['REQUEST_URI' => '/_data/logs/a.txt'], $nullUploadCfg),
    HttpException::class,
    null,
    400
);

// 8. SEC-009: resolveBasePath() detects subfolder installs from admin.php, action.php, index.php, picture.php, i.php, ws.php
Assert::same('/piwigo/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/piwigo/admin.php'], $nginxCfg));
Assert::same('/piwigo/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/piwigo/action.php'], $nginxCfg));
Assert::same('/piwigo/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/piwigo/ACTION.PHP'], $nginxCfg));
Assert::same('/a/b/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/a/b/index.php'], $nginxCfg));
Assert::same('/sub/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/sub/picture.php'], $nginxCfg));
Assert::same('/sub/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/sub/i.php'], $nginxCfg));
Assert::same('/sub/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/sub/ws.php'], $nginxCfg));
Assert::same('/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/admin.php'], $nginxCfg));
Assert::same('/piwigo/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/piwigo/plugins/piwigo_privacy/get.php'], $nginxCfg));
Assert::same('/~alice/piwigo/', RequestParser::resolveBasePath(['SCRIPT_NAME' => '/other/admin.php'], $tildeCfg));

// 9. SEC-012 & INFO-002: Strict 30-char top-level ?auth= only (rejects API keys, &amp;auth=, and inner file= auth=)
$validAuth30 = str_repeat('AuthKey123', 3);
$apiKey = 'pkid-20261116-abcdef12345678901234:secretsecretsecretsecretsecretsecret1234';

Assert::same(
    $validAuth30,
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/a.jpg?auth=' . $validAuth30], $nginxCfg)->authKey
);
Assert::null(
    RequestParser::parse(['REQUEST_URI' => '/upload/2026/a.jpg?auth=' . $apiKey], $nginxCfg)->authKey
);
Assert::null(
    RequestParser::parse(['REQUEST_URI' => '/i.php?/upload/2026/a-me.jpg&amp;auth=' . $validAuth30], $nginxCfg)->authKey
);
$rInnerAuth = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2Fa.jpg%3Fauth%3D' . $validAuth30,
], $phpCfg);
Assert::same('./upload/2026/a.jpg', $rInnerAuth->normalizedPath);
Assert::null($rInnerAuth->authKey);

$rInnerIAuth = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=i.php%3F%2Fupload%2F2026%2Fa-me.jpg%26auth%3D' . $validAuth30,
], $phpCfg);
Assert::same('./_data/i/upload/2026/a-me.jpg', $rInnerIAuth->normalizedPath);
Assert::null($rInnerIAuth->authKey);

// 10. SEC-014: Reject hidden intermediate dot-directories while preserving dot-prefixed configured data/upload prefixes
foreach ([
    '/i.php?/themes/default/.drafts/secret-me.png',
    '/_data/i/themes/default/.hidden/secret-me.png',
    '/_data/i/plugins/other/.git/icon-me.png',
    '/upload/2026/.hidden/photo.jpg',
    '/galleries/.private/photo.jpg',
] as $hiddenDirUri) {
    Assert::exception(
        static fn () => RequestParser::parse(['REQUEST_URI' => $hiddenDirUri], $nginxCfg),
        HttpException::class,
        null,
        400
    );
}

$dotDataAndUploadCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'data_location' => './.pwg_data/',
    'upload_dir' => './.my_uploads',
]);
Assert::same(
    './.pwg_data/i/upload/2026/photo-me.jpg',
    RequestParser::parse(['REQUEST_URI' => '/i.php?/upload/2026/photo-me.jpg'], $dotDataAndUploadCfg)->normalizedPath
);
Assert::same(
    './.pwg_data/i/upload/2026/photo-me.jpg',
    RequestParser::parse(['REQUEST_URI' => '/.pwg_data/i/upload/2026/photo-me.jpg'], $dotDataAndUploadCfg)->normalizedPath
);
Assert::same(
    './.my_uploads/2026/photo.jpg',
    RequestParser::parse(['REQUEST_URI' => '/.my_uploads/2026/photo.jpg'], $dotDataAndUploadCfg)->normalizedPath
);
Assert::exception(
    static fn () => RequestParser::parse(['REQUEST_URI' => '/.my_uploads/.secret/photo.jpg'], $dotDataAndUploadCfg),
    HttpException::class,
    null,
    400
);

// 11. SEC-036: Single-decoded file= preserves literal %20 and literal ? filenames while still parsing recognized inner flags
$specialPhpCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_allow_special_chars' => true,
]);
Assert::same(
    './upload/2026/100%20real.jpg',
    RequestParser::parse([
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2F100%2520real.jpg',
    ], $specialPhpCfg)->normalizedPath
);
Assert::same(
    './upload/2026/what?now.jpg',
    RequestParser::parse([
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2Fwhat%3Fnow.jpg',
    ], $specialPhpCfg)->normalizedPath
);
$rLiteralQWithB = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2Fwhat%3Fnow.jpg%3Fb%3D123',
], $specialPhpCfg);
Assert::same('./upload/2026/what?now.jpg', $rLiteralQWithB->normalizedPath);
Assert::same('123', $rLiteralQWithB->cacheBusterValue);

$rISlashWithB = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=i.php%2Fupload%2F2026%2Fphoto-me.jpg%3Fb%3D88',
], $specialPhpCfg);
Assert::same('./_data/i/upload/2026/photo-me.jpg', $rISlashWithB->normalizedPath);
Assert::same('88', $rISlashWithB->cacheBusterValue);

// Literal '&' inside i.php? filename before recognized '&b=55' and empty inner query params after '?'
$rAmpInName = RequestParser::parse([
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=i.php%3F%2Fupload%2F2026%2Fa%26b-me.jpg%26b%3D55',
], $specialPhpCfg);
Assert::same('./_data/i/upload/2026/a&b-me.jpg', $rAmpInName->normalizedPath);
Assert::same('55', $rAmpInName->cacheBusterValue);

Assert::same(
    './upload/2026/photo?&.jpg',
    RequestParser::parse([
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2Fphoto%3F%26.jpg',
    ], $specialPhpCfg)->normalizedPath
);
Assert::same(
    './upload/2026/photo.jpg?&',
    RequestParser::parse([
        'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=42&file=upload%2F2026%2Fphoto.jpg%3F%26',
    ], $specialPhpCfg)->normalizedPath
);

// Direct sanitizeRelativePath() checks for invalid derivative dir and data_location collision
Assert::exception(
    static fn () => RequestParser::sanitizeRelativePath('upload/2026/a.jpg', $nginxCfg, true),
    HttpException::class,
    '%a?%Invalid derivative directory%a?%',
    400
);
$overlapDataCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'data_location' => 'upload/',
    'upload_dir' => './galleries',
]);
Assert::exception(
    static fn () => RequestParser::sanitizeRelativePath('upload/2026/a.jpg', $overlapDataCfg, false),
    HttpException::class,
    '%a?%Media root is not allowed%a?%',
    400
);

// 12. Cover RequestParser.php L520 (isUploadInsideDataLocation when uploadDir === null) + subtle edge cases
$nullUploadOverlapCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'data_location' => 'upload/',
    'upload_dir' => '',
]);
Assert::null($nullUploadOverlapCfg->uploadDir);
Assert::exception(
    static fn () => RequestParser::parse(['REQUEST_URI' => '/upload/2026/a.jpg'], $nullUploadOverlapCfg),
    HttpException::class,
    '%a?%Media root is not allowed%a?%',
    400
);

// Theme & plugin derivatives via /_data/i/ and /i.php? are allowed, while direct /themes/ or /plugins/ are rejected
$rThemeDeriv = RequestParser::parse(['REQUEST_URI' => '/_data/i/themes/default/icon-me.png'], $nginxCfg);
Assert::true($rThemeDeriv->isDerivativeRequest);
Assert::same('./_data/i/themes/default/icon-me.png', $rThemeDeriv->normalizedPath);

$rPluginDeriv = RequestParser::parse(['REQUEST_URI' => '/i.php?/plugins/piwigo_privacy/default-th.png'], $nginxCfg);
Assert::true($rPluginDeriv->isDerivativeRequest);
Assert::same('./_data/i/plugins/piwigo_privacy/default-th.png', $rPluginDeriv->normalizedPath);

Assert::same(
    './upload/2026/photo.jpg',
    RequestParser::parse(['REQUEST_URI' => '/upload/./2026/%2e/photo.jpg'], $phpCfg)->normalizedPath
);

foreach ([
    '/themes/default/icon.png',
    '/plugins/other/secret.jpg',
    '/upload/2026/%2e%2e%2e/photo.jpg',
    '/upload/2026/a%7f.jpg',
    '/upload/2026/a%01.jpg',
    '/plugins/piwigo_privacy/get.php?img_id=42&file=',
    '/plugins/piwigo_privacy/get.php?img_id=4294967296&file=upload/a.jpg',
] as $edgeBadUri) {
    Assert::exception(
        static fn () => RequestParser::parse(['REQUEST_URI' => $edgeBadUri], $phpCfg),
        HttpException::class,
        null,
        400
    );
}

// Max uint32 img_id=4294967295 is accepted; inner & and top-level &amp; propagate ajaxload & pshare; method normalized
$rMaxId = RequestParser::parse([
    'REQUEST_METHOD' => 'head',
    'REQUEST_URI' => '/plugins/piwigo_privacy/get.php?img_id=4294967295&file=i.php%3F%2Fupload%2F2026%2Fa-me.jpg%26ajaxload%3Dtrue%26pshare%3D' . $pshareKey,
], $phpCfg);
Assert::same(4294967295, $rMaxId->imgId);
Assert::same('HEAD', $rMaxId->method);
Assert::true($rMaxId->isDerivativeRequest);
Assert::true($rMaxId->ajaxload);
Assert::same($pshareKey, $rMaxId->pshareKey);

$rTopAmp = RequestParser::parse([
    'REQUEST_URI' => '/i.php?/upload/2026/a-me.jpg&amp;ajaxload=true&amp;pshare=' . $pshareKey,
], $nginxCfg);
Assert::true($rTopAmp->ajaxload);
Assert::same($pshareKey, $rTopAmp->pshareKey);

Assert::exception(
    static fn () => RequestParser::parse([
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/upload/2026/a.jpg',
    ], $nginxCfg),
    HttpException::class,
    '%a?%Method Not Allowed%a?%',
    405
);
