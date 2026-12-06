<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\Config;
use PiwigoPrivacy\UrlRewriter;
use Tester\Assert;

$phpCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'upload_dir' => '../pwg-uploads',
], 'piwigo_privacy-master');
$nginxNoRewriteCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
]);

// 1. Early exit when rewriteUrls=false
Assert::same(
    'https://gallery.tld/upload/2026/a.jpg',
    UrlRewriter::modifyUrl('https://gallery.tld/upload/2026/a.jpg', 42, $nginxNoRewriteCfg, 'https://gallery.tld/')
);

// 2. Empty, action.php, invalid/zero/negative/null IDs never rewritten
Assert::same('', UrlRewriter::modifyUrl('', 42, $phpCfg, 'https://gallery.tld/'));
Assert::same('https://gallery.tld/action.php?id=42', UrlRewriter::modifyUrl('https://gallery.tld/action.php?id=42', 42, $phpCfg, 'https://gallery.tld/'));
Assert::same('upload/a.jpg', UrlRewriter::modifyUrl('upload/a.jpg', null, $phpCfg, './'));
Assert::same('upload/a.jpg', UrlRewriter::modifyUrl('upload/a.jpg', 0, $phpCfg, './'));
Assert::same('upload/a.jpg', UrlRewriter::modifyUrl('upload/a.jpg', 'not-int', $phpCfg, './'));
Assert::same('upload/a.jpg', UrlRewriter::modifyUrl('upload/a.jpg', '42abc', $phpCfg, './'));

// 3. Preserves #fragment, handles arbitrary folder get.php? idempotency, handles out-of-root ../pwg-uploads
$rewritten = UrlRewriter::modifyUrl('https://gallery.tld/piwigo/../pwg-uploads/2026/a.jpg#zoom', '42', $phpCfg, 'https://gallery.tld/piwigo/');
Assert::same(
    'https://gallery.tld/piwigo/plugins/piwigo_privacy-master/get.php?img_id=42&file=pwg-uploads%2F2026%2Fa.jpg#zoom',
    $rewritten
);
Assert::same($rewritten, UrlRewriter::modifyUrl($rewritten, 42, $phpCfg, 'https://gallery.tld/piwigo/'));

// Cross-folder idempotency (QA-001): plugins/other_name/get.php? also never double-rewritten
$otherFolderUrl = 'https://gallery.tld/piwigo/plugins/piwigo_privacy_old/get.php?img_id=42&file=upload%2Fa.jpg';
Assert::same($otherFolderUrl, UrlRewriter::modifyUrl($otherFolderUrl, 42, $phpCfg, 'https://gallery.tld/piwigo/'));

// 4. External URL checks
Assert::false(UrlRewriter::isExternalUrl('', 'https://gallery.tld/'));
Assert::true(UrlRewriter::isExternalUrl('//cdn.example.com/a.jpg', 'https://gallery.tld/'));
Assert::true(UrlRewriter::isExternalUrl('https://gallery.tld.evil.tld/upload/a.jpg', 'https://gallery.tld/'));
Assert::false(UrlRewriter::isExternalUrl('https://gallery.tld/upload/a.jpg', 'https://gallery.tld/'));

// 5. appendPshareToken, appendAuthToken, and transformGalleryUrl with #fragment preservation
$pshareKey = str_repeat('AbCdEf1234', 3);
$authKey = str_repeat('ZzYxWv9876', 3);

Assert::same('upload/a.jpg', UrlRewriter::appendPshareToken('upload/a.jpg', 'too-short'));
Assert::same('upload/a.jpg?pshare=' . $pshareKey . '#frag', UrlRewriter::appendPshareToken('upload/a.jpg#frag', $pshareKey));
Assert::same('upload/a.jpg?pshare=' . $pshareKey . '#frag', UrlRewriter::appendPshareToken('upload/a.jpg?pshare=' . $pshareKey . '#frag', $pshareKey));

Assert::same('upload/a.jpg', UrlRewriter::appendAuthToken('upload/a.jpg', 'bad!'));
Assert::same('upload/a.jpg?auth=' . $authKey . '#top', UrlRewriter::appendAuthToken('upload/a.jpg#top', $authKey));
Assert::same('upload/a.jpg?auth=' . $authKey, UrlRewriter::appendAuthToken('upload/a.jpg?auth=' . $authKey, $authKey));

$fullTransformed = UrlRewriter::transformGalleryUrl(
    'https://gallery.tld/piwigo/upload/2026/video.mp4#t=5',
    77,
    $phpCfg,
    'https://gallery.tld/piwigo/',
    'https://gallery.tld/piwigo/',
    $pshareKey,
    $authKey
);
Assert::same(
    'https://gallery.tld/piwigo/plugins/piwigo_privacy-master/get.php?img_id=77&file=upload%2F2026%2Fvideo.mp4&pshare=' . $pshareKey . '&auth=' . $authKey . '#t=5',
    $fullTransformed
);
// External URLs and action.php remain completely untouched by transformGalleryUrl
Assert::same(
    'https://cdn.example/video.mp4',
    UrlRewriter::transformGalleryUrl('https://cdn.example/video.mp4', 77, $phpCfg, 'https://gallery.tld/piwigo/', '', $pshareKey, $authKey)
);
Assert::same(
    'https://gallery.tld/piwigo/action.php?id=77&part=e',
    UrlRewriter::transformGalleryUrl('https://gallery.tld/piwigo/action.php?id=77&part=e', 77, $phpCfg, 'https://gallery.tld/piwigo/', '', $pshareKey, $authKey)
);
Assert::same('', UrlRewriter::transformGalleryUrl('', 77, $phpCfg, '/'));

// 6. SEC-012: API keys (pkid-*:<secret>) and non-30-char tokens MUST NEVER be appended to URLs
$apiKey = 'pkid-20261116-abcdef12345678901234:secretsecretsecretsecretsecretsecret1234';
Assert::same('upload/a.jpg', UrlRewriter::appendAuthToken('upload/a.jpg', $apiKey));
Assert::same('upload/a.jpg', UrlRewriter::appendAuthToken('upload/a.jpg', str_repeat('a', 29)));
Assert::same('upload/a.jpg', UrlRewriter::appendAuthToken('upload/a.jpg', str_repeat('a', 31)));
Assert::same('upload/a.jpg', UrlRewriter::appendAuthToken('upload/a.jpg', 'abcdefghij_1234567890-12345678'));
Assert::same(
    'https://gallery.tld/upload/2026/a.jpg',
    UrlRewriter::transformGalleryUrl('https://gallery.tld/upload/2026/a.jpg', 77, $nginxNoRewriteCfg, 'https://gallery.tld/', 'https://gallery.tld/', null, $apiKey)
);

// 7. SEC-013: Backslash+userinfo, /\, leading whitespace, and alternate ports NEVER receive tokens
foreach ([
    'https://evil.com\\@gallery.tld/upload/a.jpg',
    '/\\evil.com/upload/a.jpg',
    ' https://evil.com/upload/a.jpg',
    'https://gallery.tld:8443/upload/a.jpg',
] as $bypassUrl) {
    Assert::true(UrlRewriter::isExternalUrl($bypassUrl, './', 'https://gallery.tld/'));
    Assert::same(
        $bypassUrl,
        UrlRewriter::transformGalleryUrl($bypassUrl, 77, $nginxNoRewriteCfg, './', 'https://gallery.tld/', $pshareKey, $authKey)
    );
}

// 8. SEC-036: Strict action.php matching (filenames containing 'action.php' ARE rewritten), rawurlencode(pluginDirName), and special chars round-trip
$actionShotRewritten = UrlRewriter::transformGalleryUrl(
    'https://gallery.tld/piwigo/upload/2026/action.php_shot.jpg',
    77,
    $phpCfg,
    'https://gallery.tld/piwigo/',
    'https://gallery.tld/piwigo/',
    $pshareKey,
    $authKey
);
Assert::same(
    'https://gallery.tld/piwigo/plugins/piwigo_privacy-master/get.php?img_id=77&file=upload%2F2026%2Faction.php_shot.jpg&pshare=' . $pshareKey . '&auth=' . $authKey,
    $actionShotRewritten
);
Assert::same(
    'action.php?id=77',
    UrlRewriter::modifyUrl('action.php?id=77', 77, $phpCfg, './')
);
Assert::same(
    'https://gallery.tld/piwigo/ACTION.PHP?id=77',
    UrlRewriter::transformGalleryUrl('https://gallery.tld/piwigo/ACTION.PHP?id=77', 77, $phpCfg, 'https://gallery.tld/piwigo/', '', $pshareKey, $authKey)
);

$spacePluginCfg = Config::fromPiwigoConf(['piwigo_privacy_mode' => 'php'], 'my plugin');
Assert::same(
    './plugins/my%20plugin/get.php?img_id=5&file=upload%2F2026%2Fa.jpg',
    UrlRewriter::modifyUrl('./upload/2026/a.jpg', 5, $spacePluginCfg, './')
);

// Unencoded # in filename, spaces, literal %20, literal ?, and i.php? round-trip cleanly into RequestParser
$specialPhpCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'php',
    'piwigo_privacy_allow_special_chars' => true,
], 'piwigo_privacy-master');

$hashRewritten = UrlRewriter::modifyUrl('/_data/i/upload/2026/a b/small #1-me.jpg', 99, $specialPhpCfg, '/');
Assert::same(
    '/plugins/piwigo_privacy-master/get.php?img_id=99&file=_data%2Fi%2Fupload%2F2026%2Fa%20b%2Fsmall%20%231-me.jpg',
    $hashRewritten
);
Assert::same(
    './_data/i/upload/2026/a b/small #1-me.jpg',
    PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $hashRewritten], $specialPhpCfg)->normalizedPath
);

$pctRewritten = UrlRewriter::modifyUrl('https://gallery.tld/upload/2026/100%2520real.jpg', 10, $specialPhpCfg, 'https://gallery.tld/');
$pctUri = (string) parse_url($pctRewritten, PHP_URL_PATH) . '?' . (string) parse_url($pctRewritten, PHP_URL_QUERY);
Assert::same(
    './upload/2026/100%20real.jpg',
    PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $pctUri], $specialPhpCfg)->normalizedPath
);

$qRewritten = UrlRewriter::modifyUrl('https://gallery.tld/upload/2026/what%3Fnow.jpg?b=42', 11, $specialPhpCfg, 'https://gallery.tld/');
$qUri = (string) parse_url($qRewritten, PHP_URL_PATH) . '?' . (string) parse_url($qRewritten, PHP_URL_QUERY);
$parsedQ = PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $qUri], $specialPhpCfg);
Assert::same('./upload/2026/what?now.jpg', $parsedQ->normalizedPath);
Assert::same('42', $parsedQ->cacheBusterValue);

$iSpaceRewritten = UrlRewriter::modifyUrl('https://gallery.tld/i.php?/upload/2026/my%20photo-sm.jpg&b=77', 12, $specialPhpCfg, 'https://gallery.tld/');
$iSpaceUri = (string) parse_url($iSpaceRewritten, PHP_URL_PATH) . '?' . (string) parse_url($iSpaceRewritten, PHP_URL_QUERY);
$parsedISpace = PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $iSpaceUri], $specialPhpCfg);
Assert::same('./_data/i/upload/2026/my photo-sm.jpg', $parsedISpace->normalizedPath);
Assert::same('77', $parsedISpace->cacheBusterValue);

$iPlainRewritten = UrlRewriter::modifyUrl('https://gallery.tld/i.php?/upload/2026/my%20photo-sm.jpg', 12, $specialPhpCfg, 'https://gallery.tld/');
$iPlainUri = (string) parse_url($iPlainRewritten, PHP_URL_PATH) . '?' . (string) parse_url($iPlainRewritten, PHP_URL_QUERY);
Assert::same(
    './_data/i/upload/2026/my photo-sm.jpg',
    PiwigoPrivacy\RequestParser::parse(['REQUEST_URI' => $iPlainUri], $specialPhpCfg)->normalizedPath
);

// 9. Nginx rewriteUrls=true legacy /<id>/... idempotency, non-media route preservation, and token preservation without rewriting
$nginxRewriteCfg = Config::fromPiwigoConf([
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_rewrite_urls' => true,
    'upload_dir' => '../pwg-uploads',
]);
$nginxLegacy = UrlRewriter::modifyUrl('https://gallery.tld/piwigo/../pwg-uploads/2026/pic.jpg#view', 88, $nginxRewriteCfg, 'https://gallery.tld/piwigo/');
Assert::same('https://gallery.tld/piwigo/88/pwg-uploads/2026/pic.jpg#view', $nginxLegacy);
Assert::same($nginxLegacy, UrlRewriter::modifyUrl($nginxLegacy, 88, $nginxRewriteCfg, 'https://gallery.tld/piwigo/'));

// Theme icons with null/'0' IDs and negative IDs remain untouched by modifyUrl
Assert::same(
    'https://gallery.tld/piwigo/themes/modus/icon.png',
    UrlRewriter::modifyUrl('https://gallery.tld/piwigo/themes/modus/icon.png', null, $phpCfg, 'https://gallery.tld/piwigo/')
);
Assert::same(
    'https://gallery.tld/piwigo/themes/modus/icon.png',
    UrlRewriter::modifyUrl('https://gallery.tld/piwigo/themes/modus/icon.png', '0', $phpCfg, 'https://gallery.tld/piwigo/')
);
Assert::same(
    './upload/2026/a.jpg',
    UrlRewriter::modifyUrl('./upload/2026/a.jpg', -5, $phpCfg, './')
);
Assert::same(
    './upload/2026/a.jpg',
    UrlRewriter::modifyUrl('./upload/2026/a.jpg', '-5', $phpCfg, './')
);

// Nginx mode (rewriteUrls=false) still appends pshare + auth tokens cleanly without rewriting path to get.php
$nginxTokenUrl = UrlRewriter::transformGalleryUrl(
    'https://gallery.tld/piwigo/upload/2026/pic.jpg?b=1#h',
    88,
    $nginxNoRewriteCfg,
    'https://gallery.tld/piwigo/',
    'https://gallery.tld/piwigo/',
    $pshareKey,
    $authKey
);
Assert::same(
    'https://gallery.tld/piwigo/upload/2026/pic.jpg?b=1&pshare=' . $pshareKey . '&auth=' . $authKey . '#h',
    $nginxTokenUrl
);
// Re-applying transformGalleryUrl does not duplicate existing pshare/auth params
Assert::same(
    $nginxTokenUrl,
    UrlRewriter::transformGalleryUrl(
        $nginxTokenUrl,
        88,
        $nginxNoRewriteCfg,
        'https://gallery.tld/piwigo/',
        'https://gallery.tld/piwigo/',
        $pshareKey,
        $authKey
    )
);
