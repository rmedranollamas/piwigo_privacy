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

