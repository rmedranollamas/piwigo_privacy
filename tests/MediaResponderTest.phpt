<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\Config;
use PiwigoPrivacy\HttpException;
use PiwigoPrivacy\MediaResponder;
use Tester\Assert;

$root = create_test_temp_dir('pwg_priv_mr_');
mkdir($root . '/upload/2026/a+b', 0755, true);
$videoPath = $root . '/upload/2026/a+b/clip #1.mp4';
$svgPath = $root . '/upload/2026/vector.svg';
$webpPath = $root . '/upload/2026/photo.webp';
file_put_contents($videoPath, '0123456789ABCDEFGHIJ'); // 20 bytes
file_put_contents($svgPath, '<svg/>');
file_put_contents($webpPath, 'RIFF....WEBP');
touch($videoPath, 1700000100);

// 1. Nginx X-Accel-Redirect: single slash, encoded segments, NO Content-Type override, private headers!
$nginxCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'file_ext' => ['jpg', 'webp', 'mp4', 'svg'],
]);
$rNginx = new FakeResponse();
$rNginx->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $nginxCfg, [], false);

Assert::same('/_pwg_priv/upload/2026/a%2Bb/clip%20%231.mp4', $rNginx->getHeader('X-Accel-Redirect'));
Assert::same('video/mp4', $rNginx->getHeader('Content-Type'));
Assert::same('private, max-age=300, must-revalidate', $rNginx->getHeader('Cache-Control'));
Assert::same('Cookie, X-PIWIGO-API', $rNginx->getHeader('Vary'));
Assert::same('nosniff', $rNginx->getHeader('X-Content-Type-Options'));
Assert::same('same-origin', $rNginx->getHeader('Cross-Origin-Resource-Policy'));

// 2. Cache-buster (&b=) switches Cache-Control to no-store, SVG emits sandbox CSP & attachment disposition!
$rSvg = new FakeResponse();
$rSvg->createResponder()->serveFile('./upload/2026/vector.svg', $root . '/', $nginxCfg, [], true);
Assert::same('private, no-store, max-age=0', $rSvg->getHeader('Cache-Control'));
Assert::contains('sandbox', (string) $rSvg->getHeader('Content-Security-Policy'));
Assert::contains('attachment', (string) $rSvg->getHeader('Content-Disposition'));

// 3. Standalone PHP mode: 2026 MIME table & 200 OK without illegal Content-Range / Connection: close.
$phpCfg = Config::fromPiwigoConf([
    'file_ext' => ['jpg', 'webp', 'mp4', 'mov', 'mkv', 'mp3', 'svg', 'avif'],
]);
Assert::same('image/webp', MediaResponder::guessMimeType('webp', $phpCfg));
Assert::same('image/avif', MediaResponder::guessMimeType('avif', $phpCfg));
Assert::same('video/quicktime', MediaResponder::guessMimeType('mov', $phpCfg));
Assert::same('video/x-matroska', MediaResponder::guessMimeType('mkv', $phpCfg));
Assert::same('audio/mpeg', MediaResponder::guessMimeType('mp3', $phpCfg));
Assert::same('image/svg+xml', MediaResponder::guessMimeType('svg', $phpCfg));

$r200 = new FakeResponse();
$r200->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['REQUEST_METHOD' => 'GET']);
Assert::same(200, $r200->status);
Assert::same('video/mp4', $r200->getHeader('Content-Type'));
Assert::same('bytes', $r200->getHeader('Accept-Ranges'));
Assert::same('20', $r200->getHeader('Content-Length'));
Assert::false($r200->hasHeaderPrefix('Content-Range:'));
Assert::false($r200->hasHeaderPrefix('Connection:'));
Assert::same('0123456789ABCDEFGHIJ', $r200->body);

// 4. HEAD request emits headers only, zero body.
$rHead = new FakeResponse();
$rHead->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['REQUEST_METHOD' => 'HEAD']);
Assert::same(200, $rHead->status);
Assert::same('20', $rHead->getHeader('Content-Length'));
Assert::same('', $rHead->body);

// 5. ETag / If-None-Match 304 Not Modified.
$etag = $r200->getHeader('ETag');
$r304 = new FakeResponse();
$r304->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_IF_NONE_MATCH' => $etag]);
Assert::same(304, $r304->status);
Assert::same('', $r304->body);

// 6. Suffix Range (bytes=-5) -> last 5 bytes ("FGHIJ"), NOT first bytes!
$rSuffix = new FakeResponse();
$rSuffix->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_RANGE' => 'bytes=-5']);
Assert::same(206, $rSuffix->status);
Assert::same('bytes 15-19/20', $rSuffix->getHeader('Content-Range'));
Assert::same('5', $rSuffix->getHeader('Content-Length'));
Assert::same('FGHIJ', $rSuffix->body);

// 7. Standard Range with clamp beyond EOF (bytes=12-999) -> bytes 12-19/20.
$rClamp = new FakeResponse();
$rClamp->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_RANGE' => 'bytes=12-999']);
Assert::same(206, $rClamp->status);
Assert::same('bytes 12-19/20', $rClamp->getHeader('Content-Range'));
Assert::same('CDEFGHIJ', $rClamp->body);

// 8. Unsatisfiable Range (bytes=50-60) & Multi-range -> 416 with bytes */20.
$r416 = new FakeResponse();
$r416->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_RANGE' => 'bytes=50-60']);
Assert::same(416, $r416->status);
Assert::same('bytes */20', $r416->getHeader('Content-Range'));

$rMulti = new FakeResponse();
$rMulti->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_RANGE' => 'bytes=0-1, 4-5']);
Assert::same(200, $rMulti->status);
Assert::same('0123456789ABCDEFGHIJ', $rMulti->body);

// 9. Error semantics: 302 (never 301!) root-anchored redirect; 401 vs 403!
$redirCfg = Config::fromPiwigoConf(['piwigo_privacy_default_redirect' => true]);
$rRedir = new FakeResponse();
$rRedir->createResponder()->sendError(new HttpException(401, 'Denied'), $redirCfg, 'https://example.com/piwigo/');
Assert::same(302, $rRedir->status);
Assert::same('https://example.com/piwigo/plugins/piwigo_privacy/default.png', $rRedir->getHeader('Location'));
Assert::same('private, no-store, no-cache, must-revalidate', $rRedir->getHeader('Cache-Control'));

$r401 = new FakeResponse();
$r401->createResponder()->sendError(new HttpException(401, 'Guest'), $phpCfg, 'https://example.com/');
Assert::same(401, $r401->status);
Assert::true($r401->hasHeaderPrefix('WWW-Authenticate:'));

$r403 = new FakeResponse();
$r403->createResponder()->sendError(new HttpException(403, 'Forbidden'), $phpCfg, 'https://example.com/');
Assert::same(403, $r403->status);
Assert::false($r403->hasHeaderPrefix('WWW-Authenticate:'));

// 10. ISM-2.2: Missing files in both Nginx and PHP modes throw 404 WITHOUT staging max-age=300 or CSP headers.
$rMissingNginx = new FakeResponse();
Assert::exception(
    static fn () => $rMissingNginx->createResponder()->serveFile('./upload/2026/nonexistent.svg', $root . '/', $nginxCfg, [], false),
    HttpException::class,
    null,
    404
);
Assert::same([], $rMissingNginx->headers);

$rMissingPhp = new FakeResponse();
Assert::exception(
    static fn () => $rMissingPhp->createResponder()->serveFile('./upload/2026/nonexistent.svg', $root . '/', $phpCfg, [], false),
    HttpException::class,
    null,
    404
);
Assert::same([], $rMissingPhp->headers);

// 11. ISM-5.1: KIND_FORMAT sidecars (e.g. .dng) succeed when format_ext allowlist is passed.
$fmtDir = $root . '/upload/2026/pwg_format';
mkdir($fmtDir, 0755, true);
$dngPath = $fmtDir . '/raw.dng';
file_put_contents($dngPath, 'RAW_DNG_BYTES');
register_shutdown_function(static function () use ($dngPath, $fmtDir): void {
    @unlink($dngPath);
    @rmdir($fmtDir);
});
$rFmt = new FakeResponse();
$rFmt->createResponder()->serveFile(
    './upload/2026/pwg_format/raw.dng',
    $root . '/',
    $phpCfg,
    ['REQUEST_METHOD' => 'GET'],
    false,
    $phpCfg->formatExt
);
Assert::same(200, $rFmt->status);
Assert::same('RAW_DNG_BYTES', $rFmt->body);

// 12. Disallowed extension throws 403
Assert::exception(
    static fn () => (new FakeResponse())->createResponder()->serveFile('./upload/2026/vector.svg', $root . '/', $phpCfg, [], false, ['jpg']),
    HttpException::class,
    '%a?%not allowed%a?%',
    403
);

// 13. DEP-003: ../upload serves via PHP stream by default in MODE_NGINX, or X-Accel-Redirect when externalUploadPrefix is set
$extUpRoot = create_test_temp_dir('pwg_priv_extup_');
mkdir($extUpRoot . '/piwigo/upload', 0755, true);
mkdir($extUpRoot . '/piwigo/galleries', 0755, true);
mkdir($extUpRoot . '/upload/2026', 0755, true);
file_put_contents($extUpRoot . '/upload/2026/out.webp', 'OUT_WEBP');

$nginxParentDefault = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'upload_dir' => '../upload',
    'file_ext' => ['webp'],
]);
$rOutStream = new FakeResponse();
$rOutStream->createResponder()->serveFile('../upload/2026/out.webp', $extUpRoot . '/piwigo/', $nginxParentDefault, []);
Assert::null($rOutStream->getHeader('X-Accel-Redirect'));
Assert::same('OUT_WEBP', $rOutStream->body);

$nginxParentExt = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'piwigo_privacy_external_upload_prefix' => '/_pwg_ext/',
    'upload_dir' => '../upload',
    'file_ext' => ['webp'],
]);
$rOutAccel = new FakeResponse();
$rOutAccel->createResponder()->serveFile('../upload/2026/out.webp', $extUpRoot . '/piwigo/', $nginxParentExt, []);
Assert::same('/_pwg_ext/upload/2026/out.webp', $rOutAccel->getHeader('X-Accel-Redirect'));

// 14. .svgz Content-Encoding: gzip + UTF-8 Content-Disposition + buildInternalRedirectPath('/') + custom/fallback MIME
$svgzPath = $root . '/upload/2026/icon.svgz';
file_put_contents($svgzPath, gzencode('<svg/>'));
$svgzCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'file_ext' => ['svgz', 'bin'],
    'mime_types_for_ext' => ['svgz' => 'image/svg+xml'],
]);
$rSvgz = new FakeResponse();
$rSvgz->createResponder()->serveFile('./upload/2026/icon.svgz', $root . '/', $svgzCfg, [], false, null, 'icône "1".svgz', true);
Assert::same('gzip', $rSvgz->getHeader('Content-Encoding'));
Assert::contains("filename*=UTF-8''ic%C3%B4ne%20_1_.svgz", (string) $rSvgz->getHeader('Content-Disposition'));
Assert::same('/upload/a.jpg', MediaResponder::buildInternalRedirectPath('./upload/a.jpg', '/'));
Assert::same('application/octet-stream', MediaResponder::guessMimeType('bin', $svgzCfg));

// 15. RFC 9110 parseRangeHeader, If-Modified-Since, and If-Range matrix
Assert::same(['status' => 'ignore'], MediaResponder::parseRangeHeader('items=0-5', 20));
Assert::same(['status' => 'ignore'], MediaResponder::parseRangeHeader('bytes=-', 20));
Assert::same(['status' => 'ignore'], MediaResponder::parseRangeHeader('bytes=15-5', 20));
Assert::same(['status' => 416], MediaResponder::parseRangeHeader('bytes=-0', 20));
Assert::same(['status' => 416], MediaResponder::parseRangeHeader('bytes=9999999999999999999-', 20));
Assert::same(['status' => 206, 'start' => 10, 'end' => 19], MediaResponder::parseRangeHeader('bytes=10-', 20));
Assert::same(['status' => 206, 'start' => 5, 'end' => 19], MediaResponder::parseRangeHeader('bytes=5-9999999999999999999', 20));
Assert::null(MediaResponder::parseHttpDate(''));
Assert::null(MediaResponder::parseHttpDate('not-a-date'));
Assert::notNull(MediaResponder::parseHttpDate('Sunday, 06-Nov-94 08:49:37 GMT'));
Assert::notNull(MediaResponder::parseHttpDate('Sun Nov  6 08:49:37 1994'));

$lastMod = (string) $r200->getHeader('Last-Modified');
$rIms304 = new FakeResponse();
$rIms304->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_IF_MODIFIED_SINCE' => $lastMod]);
Assert::same(304, $rIms304->status);

// If-None-Match takes precedence over If-Modified-Since per RFC 9110 §13.1.2
$rInmMiss = new FakeResponse();
$rInmMiss->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_IF_NONE_MATCH' => '"mismatch"',
    'HTTP_IF_MODIFIED_SINCE' => $lastMod,
]);
Assert::same(200, $rInmMiss->status);

$rInmWildcard = new FakeResponse();
$rInmWildcard->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_IF_NONE_MATCH' => '*']);
Assert::same(304, $rInmWildcard->status);

// If-Range: matching ETag -> 206, weak ETag -> 200, matching HTTP-date -> 206, mismatched HTTP-date -> 200
$rIrOk = new FakeResponse();
$rIrOk->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => (string) $etag,
]);
Assert::same(206, $rIrOk->status);
Assert::same('0123', $rIrOk->body);

$rIrWeak = new FakeResponse();
$rIrWeak->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => 'W/' . $etag,
]);
Assert::same(200, $rIrWeak->status);

$rIrDateOk = new FakeResponse();
$rIrDateOk->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => $lastMod,
]);
Assert::same(206, $rIrDateOk->status);

$rIrDateMiss = new FakeResponse();
$rIrDateMiss->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => 'Sun, 06 Nov 1994 08:49:37 GMT',
]);
Assert::same(200, $rIrDateMiss->status);

// 16. SEC-005 & ISM-015: sendError blocks //evil, javascript:, protected media loops, self-loops, and ajaxload redirects
foreach ([
    '//evil.example.com/trap.png',
    'javascript:alert(1)',
    '/upload/2026/protected.jpg',
    '/i.php?/upload/2026/protected-me.jpg',
    '/plugins/piwigo_privacy/get.php?img_id=1&file=upload/a.jpg',
] as $unsafeTarget) {
    $uCfg = Config::fromPiwigoConf([
        'piwigo_privacy_default_redirect' => true,
        'piwigo_privacy_default_image' => $unsafeTarget,
    ]);
    $rNoRedir = new FakeResponse();
    $rNoRedir->createResponder()->sendError(new HttpException(403, 'Forbidden'), $uCfg, '/');
    Assert::same(403, $rNoRedir->status);
    Assert::null($rNoRedir->getHeader('Location'));
}

$relTargetCfg = Config::fromPiwigoConf([
    'piwigo_privacy_default_redirect' => true,
    'piwigo_privacy_default_image' => 'themes/default/denied.png',
    'piwigo_privacy_base_path' => '/piwigo/',
]);
$rSafeRel = new FakeResponse();
$rSafeRel->createResponder()->sendError(new HttpException(403, 'Forbidden'), $relTargetCfg, '/piwigo/', 'GET', '/piwigo/upload/x.jpg', false);
Assert::same(302, $rSafeRel->status);
Assert::same('/piwigo/themes/default/denied.png', $rSafeRel->getHeader('Location'));

// Self-loop and ajaxload suppress 302 redirect
$rSelfLoop = new FakeResponse();
$rSelfLoop->createResponder()->sendError(new HttpException(403, 'Forbidden'), $relTargetCfg, '/piwigo/', 'GET', '/piwigo/themes/default/denied.png', false);
Assert::same(403, $rSelfLoop->status);

$rAjaxErr = new FakeResponse();
$rAjaxErr->createResponder()->sendError(new HttpException(403, 'Forbidden'), $relTargetCfg, '/piwigo/', 'HEAD', '/piwigo/i.php', true);
Assert::same(403, $rAjaxErr->status);
Assert::same('', $rAjaxErr->body);

// 17. Remaining edge cases: 19-digit suffix range, empty If-None-Match, fresh-second If-Range, dot filename disposition, host-only external redirect
Assert::same(['status' => 'ignore'], MediaResponder::parseRangeHeader('bytes=-12345678901234567890', 20));
$rEmptyInm = new FakeResponse();
$rEmptyInm->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, ['HTTP_IF_NONE_MATCH' => '   '], false, null, '.', true);
Assert::same(200, $rEmptyInm->status);
Assert::contains('download.mp4', (string) $rEmptyInm->getHeader('Content-Disposition'));

$futureMp4 = $root . '/upload/2026/fresh.mp4';
file_put_contents($futureMp4, '0123456789');
touch($futureMp4, time() + 60);
$rFreshIr = new FakeResponse();
$rFreshIr->createResponder()->serveFile('./upload/2026/fresh.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => 'Wed, 21 Oct 2099 07:28:00 GMT',
]);
Assert::same(200, $rFreshIr->status);

$hostOnlyRedirCfg = Config::fromPiwigoConf([
    'piwigo_privacy_default_redirect' => true,
    'piwigo_privacy_default_image' => 'https://cdn.example.com',
]);
$rHostRedir = new FakeResponse();
$rHostRedir->createResponder()->sendError(new HttpException(403, 'Forbidden'), $hostOnlyRedirCfg, '/');
Assert::same(302, $rHostRedir->status);
Assert::same('https://cdn.example.com', $rHostRedir->getHeader('Location'));

// 18. SEC-018: MIME-based active attachment and sandbox CSP enforcement (blocks Stored XSS via mime_types_for_ext)
file_put_contents($root . '/upload/2026/track.gpx', '<gpx/>');
file_put_contents($root . '/upload/2026/page.custom', '<html><script>alert(1)</script></html>');
file_put_contents($root . '/upload/2026/script.mjs', 'alert(1)');
file_put_contents($root . '/upload/2026/doc.custompdf', '%PDF-1.4');

$customMimePhpCfg = Config::fromPiwigoConf([
    'file_ext' => ['gpx', 'custom', 'mjs', 'custompdf', 'jpg'],
    'mime_types_for_ext' => [
        'gpx' => 'application/gpx+xml; charset=utf-8',
        'custom' => 'TEXT/HTML; charset=UTF-8',
        'mjs' => 'application/javascript',
        'custompdf' => 'application/pdf',
    ],
]);
$customMimeNginxCfg = Config::fromPiwigoConf([
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'file_ext' => ['gpx', 'custom', 'mjs', 'custompdf'],
    'mime_types_for_ext' => [
        'gpx' => 'application/gpx+xml',
        'custom' => 'text/html',
        'mjs' => 'text/javascript; charset=utf-8',
        'custompdf' => 'application/pdf',
    ],
]);

foreach (['./upload/2026/track.gpx', './upload/2026/page.custom', './upload/2026/script.mjs'] as $activePath) {
    $rActPhp = new FakeResponse();
    $rActPhp->createResponder()->serveFile($activePath, $root . '/', $customMimePhpCfg, ['REQUEST_METHOD' => 'GET']);
    Assert::contains('attachment;', (string) $rActPhp->getHeader('Content-Disposition'));
    Assert::contains('sandbox', (string) $rActPhp->getHeader('Content-Security-Policy'));

    $rActNgx = new FakeResponse();
    $rActNgx->createResponder()->serveFile($activePath, $root . '/', $customMimeNginxCfg, ['REQUEST_METHOD' => 'GET']);
    Assert::contains('attachment;', (string) $rActNgx->getHeader('Content-Disposition'));
    Assert::contains('sandbox', (string) $rActNgx->getHeader('Content-Security-Policy'));
}

// Custom MIME mapped to application/pdf gets sandbox CSP without forcing attachment
$rCustomPdf = new FakeResponse();
$rCustomPdf->createResponder()->serveFile('./upload/2026/doc.custompdf', $root . '/', $customMimePhpCfg, ['REQUEST_METHOD' => 'GET']);
Assert::null($rCustomPdf->getHeader('Content-Disposition'));
Assert::contains('sandbox', (string) $rCustomPdf->getHeader('Content-Security-Policy'));

// 19. SEC-034: Redirect loop hardening (\, /./, /../, /<id>/, case-insensitive, action.php) + API/XHR/CORS 302 suppression
$bsCfg = Config::fromPiwigoConf(['piwigo_privacy_default_redirect' => true]);
$bsCfg->defaultImage = '/\\evil.com/trap.png';
$rBs = new FakeResponse();
$rBs->createResponder()->sendError(new HttpException(403, 'Forbidden'), $bsCfg, '/');
Assert::same(403, $rBs->status);
Assert::null($rBs->getHeader('Location'));

foreach ([
    '/./upload/2026/protected.jpg',
    '/themes/../upload/2026/protected.jpg',
    '/Upload/2026/protected.jpg',
    '/42/upload/2026/protected.jpg',
    '/42/i.php?/upload/a-me.jpg',
    '/action.php?id=1&part=e',
    '/ACTION.PHP?id=1',
    '/plugins/piwigo_privacy/GET.PHP?img_id=1&file=a.jpg',
    '/_Data/i/upload/a-me.jpg',
] as $loopTarget) {
    $loopCfg = Config::fromPiwigoConf([
        'piwigo_privacy_default_redirect' => true,
        'piwigo_privacy_default_image' => $loopTarget,
    ]);
    $rLoop = new FakeResponse();
    $rLoop->createResponder()->sendError(new HttpException(403, 'Forbidden'), $loopCfg, '/');
    Assert::same(403, $rLoop->status);
    Assert::null($rLoop->getHeader('Location'));
}

// Normalized self-loop (/./ inside currentUriPath) suppresses 302
$rNormSelfLoop = new FakeResponse();
$rNormSelfLoop->createResponder()->sendError(
    new HttpException(403, 'Forbidden'),
    $relTargetCfg,
    '/piwigo/',
    'GET',
    '/piwigo/themes/default/./denied.png',
    false
);
Assert::same(403, $rNormSelfLoop->status);
Assert::null($rNormSelfLoop->getHeader('Location'));

// API/XHR/CORS callers receive 401/403 instead of 302 redirect
foreach ([
    ['HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:secret'],
    ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
    ['HTTP_X_REQUESTED_WITH' => 'xmlhttprequest'],
    ['HTTP_SEC_FETCH_MODE' => 'cors'],
    ['HTTP_SEC_FETCH_MODE' => 'CORS'],
] as $apiServer) {
    $rApiErr = new FakeResponse();
    $rApiErr->createResponder()->sendError(new HttpException(401, 'Denied'), $redirCfg, '/', 'GET', '/upload/a.jpg', false, $apiServer);
    Assert::same(401, $rApiErr->status);
    Assert::null($rApiErr->getHeader('Location'));
}

// Normal non-CORS browser request still redirects
$rNormalFetch = new FakeResponse();
$rNormalFetch->createResponder()->sendError(
    new HttpException(403, 'Denied'),
    $redirCfg,
    '/',
    'GET',
    '/upload/a.jpg',
    false,
    ['HTTP_SEC_FETCH_MODE' => 'no-cors']
);
Assert::same(302, $rNormalFetch->status);

// 20. SEC-038: UTF-8 slash extraction & C1/Bidi override stripping in Content-Disposition
$rBidi = new FakeResponse();
$rBidi->createResponder()->serveFile(
    './upload/2026/vector.svg',
    $root . '/',
    $phpCfg,
    ['REQUEST_METHOD' => 'GET'],
    false,
    null,
    "upload/2026/étoile\u{202E}gpj\u{2066}\u{0085}.svg",
    true
);
$dispBidi = (string) $rBidi->getHeader('Content-Disposition');
Assert::contains("filename*=UTF-8''%C3%A9toilegpj.svg", $dispBidi);
Assert::notContains('%E2%80%AE', $dispBidi); // U+202E stripped
Assert::notContains('%E2%81%A6', $dispBidi); // U+2066 stripped
Assert::notContains('%C2%85', $dispBidi);    // U+0085 stripped

// Invalid non-UTF-8 bytes in download filename are sanitized safely
$rBadUtf8 = new FakeResponse();
$rBadUtf8->createResponder()->serveFile(
    './upload/2026/vector.svg',
    $root . '/',
    $phpCfg,
    ['REQUEST_METHOD' => 'GET'],
    false,
    null,
    "bad\xFF\xFEname.svg",
    true
);
Assert::contains('filename="bad__name.svg"', (string) $rBadUtf8->getHeader('Content-Disposition'));

// 21. SEC-009 + SEC-034: Auto-detected subfolder ($config->basePath === null, $absoluteRootUrl = '/piwigo/' or 'https://gallery.tld/piwigo/')
foreach (['/piwigo/', 'https://gallery.tld/piwigo/'] as $subAbsRoot) {
    foreach ([
        'upload/2026/denied.jpg',
        '/piwigo/upload/2026/denied.jpg',
        '/piwigo/action.php?id=1',
        '/piwigo/i.php?/upload/2026/a-me.jpg',
        '/piwigo/42/Upload/2026/denied.jpg',
        'https://gallery.tld/piwigo/upload/2026/denied.jpg',
    ] as $subLoopTarget) {
        $subAutoCfg = Config::fromPiwigoConf([
            'piwigo_privacy_default_redirect' => true,
            'piwigo_privacy_default_image' => $subLoopTarget,
        ]);
        Assert::null($subAutoCfg->basePath);
        $rSubLoop = new FakeResponse();
        $rSubLoop->createResponder()->sendError(new HttpException(403, 'Forbidden'), $subAutoCfg, $subAbsRoot);
        Assert::same(403, $rSubLoop->status);
        Assert::null($rSubLoop->getHeader('Location'));
    }

    // Valid non-protected target inside subfolder still redirects 302 cleanly
    $subValidCfg = Config::fromPiwigoConf([
        'piwigo_privacy_default_redirect' => true,
        'piwigo_privacy_default_image' => '/piwigo/themes/default/denied.png',
    ]);
    $rSubValid = new FakeResponse();
    $rSubValid->createResponder()->sendError(new HttpException(403, 'Forbidden'), $subValidCfg, $subAbsRoot);
    Assert::same(302, $rSubValid->status);
    Assert::same('/piwigo/themes/default/denied.png', $rSubValid->getHeader('Location'));
}

// Slash-only download filename falls back cleanly to download.<ext>
$rSlashName = new FakeResponse();
$rSlashName->createResponder()->serveFile('./upload/2026/vector.svg', $root . '/', $phpCfg, ['REQUEST_METHOD' => 'GET'], false, null, '/', true);
Assert::contains('download.svg', (string) $rSlashName->getHeader('Content-Disposition'));

// .svgz in PHP streaming mode emits Content-Encoding: gzip and attachment + sandbox CSP
$svgzPhpCfg = Config::fromPiwigoConf(['file_ext' => ['svgz', 'svg', 'jpg']]);
$rSvgzPhp = new FakeResponse();
$rSvgzPhp->createResponder()->serveFile('./upload/2026/icon.svgz', $root . '/', $svgzPhpCfg, ['REQUEST_METHOD' => 'GET']);
Assert::same('gzip', $rSvgzPhp->getHeader('Content-Encoding'));
Assert::contains('attachment;', (string) $rSvgzPhp->getHeader('Content-Disposition'));
Assert::contains('sandbox', (string) $rSvgzPhp->getHeader('Content-Security-Policy'));

// 22. Multi-tag & weak W/ If-None-Match lists, plus future If-Modified-Since (200, not 304)
$rInmWeakSingle = new FakeResponse();
$rInmWeakSingle->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_IF_NONE_MATCH' => 'W/' . $etag,
]);
Assert::same(304, $rInmWeakSingle->status);
Assert::same('', $rInmWeakSingle->body);

$rInmMultiMatch = new FakeResponse();
$rInmMultiMatch->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_IF_NONE_MATCH' => '"other-tag", W/' . $etag . ', "third"',
]);
Assert::same(304, $rInmMultiMatch->status);
Assert::same('', $rInmMultiMatch->body);

$rInmMultiMiss = new FakeResponse();
$rInmMultiMiss->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_IF_NONE_MATCH' => '"other-tag", "third"',
]);
Assert::same(200, $rInmMultiMiss->status);
Assert::same('0123456789ABCDEFGHIJ', $rInmMultiMiss->body);

$rImsFuture = new FakeResponse();
$rImsFuture->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $phpCfg, [
    'HTTP_IF_MODIFIED_SINCE' => 'Wed, 21 Oct 2099 07:28:00 GMT',
]);
Assert::same(200, $rImsFuture->status);
Assert::same('0123456789ABCDEFGHIJ', $rImsFuture->body);

// 23. Same-second mtime >= time() If-Range with matching Last-Modified returns 200 (not 206) per RFC 9110 §13.1.5
$sameSecMp4 = $root . '/upload/2026/samesec.mp4';
file_put_contents($sameSecMp4, '0123456789');
$nowTs = time();
touch($sameSecMp4, $nowTs);
$sameSecLastMod = gmdate('D, d M Y H:i:s', $nowTs) . ' GMT';
$rSameSecIr = new FakeResponse();
$rSameSecIr->createResponder()->serveFile('./upload/2026/samesec.mp4', $root . '/', $phpCfg, [
    'HTTP_RANGE' => 'bytes=0-3',
    'HTTP_IF_RANGE' => $sameSecLastMod,
]);
Assert::same(200, $rSameSecIr->status);
Assert::same('0123456789', $rSameSecIr->body);

// 24. 0-byte file: 200 OK with empty body & Range: bytes=0-0 -> 416 with bytes */0
$emptyMp4 = $root . '/upload/2026/empty.mp4';
file_put_contents($emptyMp4, '');
$rEmpty200 = new FakeResponse();
$rEmpty200->createResponder()->serveFile('./upload/2026/empty.mp4', $root . '/', $phpCfg, ['REQUEST_METHOD' => 'GET']);
Assert::same(200, $rEmpty200->status);
Assert::same('0', $rEmpty200->getHeader('Content-Length'));
Assert::same('', $rEmpty200->body);

$rEmpty416 = new FakeResponse();
$rEmpty416->createResponder()->serveFile('./upload/2026/empty.mp4', $root . '/', $phpCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=0-0',
]);
Assert::same(416, $rEmpty416->status);
Assert::same('bytes */0', $rEmpty416->getHeader('Content-Range'));
Assert::same('0', $rEmpty416->getHeader('Content-Length'));

// 25. Range honored on application/pdf & text/vtt vs ignored on image/jpeg and HEAD
$mediaCfg = Config::fromPiwigoConf([
    'file_ext' => ['jpg', 'mp4', 'pdf', 'vtt', 'html', 'xml', 'swf'],
]);
file_put_contents($root . '/upload/2026/doc.pdf', '%PDF-1.4-TEST-DOCUMENT');
file_put_contents($root . '/upload/2026/subs.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\nHi\n");
file_put_contents($root . '/upload/2026/pic.jpg', 'JPEG_PAYLOAD_BYTES');

$rPdfRange = new FakeResponse();
$rPdfRange->createResponder()->serveFile('./upload/2026/doc.pdf', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=0-7',
]);
Assert::same(206, $rPdfRange->status);
Assert::same('bytes', $rPdfRange->getHeader('Accept-Ranges'));
Assert::same('bytes 0-7/22', $rPdfRange->getHeader('Content-Range'));
Assert::same('%PDF-1.4', $rPdfRange->body);
Assert::null($rPdfRange->getHeader('Content-Disposition'));
Assert::contains('sandbox', (string) $rPdfRange->getHeader('Content-Security-Policy'));

$rVttRange = new FakeResponse();
$rVttRange->createResponder()->serveFile('./upload/2026/subs.vtt', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=0-5',
]);
Assert::same(206, $rVttRange->status);
Assert::same('bytes', $rVttRange->getHeader('Accept-Ranges'));
Assert::same('text/vtt; charset=utf-8', $rVttRange->getHeader('Content-Type'));
Assert::same('WEBVTT', $rVttRange->body);

$rJpgRange = new FakeResponse();
$rJpgRange->createResponder()->serveFile('./upload/2026/pic.jpg', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=0-3',
]);
Assert::same(200, $rJpgRange->status);
Assert::null($rJpgRange->getHeader('Accept-Ranges'));
Assert::null($rJpgRange->getHeader('Content-Range'));
Assert::same('JPEG_PAYLOAD_BYTES', $rJpgRange->body);

$rHeadRange = new FakeResponse();
$rHeadRange->createResponder()->serveFile('./upload/2026/a+b/clip #1.mp4', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'HEAD',
    'HTTP_RANGE' => 'bytes=0-3',
]);
Assert::same(200, $rHeadRange->status);
Assert::same('20', $rHeadRange->getHeader('Content-Length'));
Assert::null($rHeadRange->getHeader('Content-Range'));
Assert::same('', $rHeadRange->body);

// 26. Multi-chunk (>65536 bytes) streamHandle() streaming and cross-chunk Range requests
$bigBytes = '';
for ($i = 0; $i < 10000; $i++) {
    $bigBytes .= sprintf('%015d|', $i); // 16 bytes * 10000 = 160000 bytes
}
$bigPdf = $root . '/upload/2026/big.pdf';
file_put_contents($bigPdf, $bigBytes);

$rBigFull = new FakeResponse();
$rBigFull->createResponder()->serveFile('./upload/2026/big.pdf', $root . '/', $mediaCfg, ['REQUEST_METHOD' => 'GET']);
Assert::same(200, $rBigFull->status);
Assert::same('160000', $rBigFull->getHeader('Content-Length'));
Assert::same($bigBytes, $rBigFull->body);

$rBigCrossChunk = new FakeResponse();
$rBigCrossChunk->createResponder()->serveFile('./upload/2026/big.pdf', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=60000-75000',
]);
Assert::same(206, $rBigCrossChunk->status);
Assert::same('bytes 60000-75000/160000', $rBigCrossChunk->getHeader('Content-Range'));
Assert::same('15001', $rBigCrossChunk->getHeader('Content-Length'));
Assert::same(substr($bigBytes, 60000, 15001), $rBigCrossChunk->body);

$rBigMultiChunkRange = new FakeResponse();
$rBigMultiChunkRange->createResponder()->serveFile('./upload/2026/big.pdf', $root . '/', $mediaCfg, [
    'REQUEST_METHOD' => 'GET',
    'HTTP_RANGE' => 'bytes=70000-159999',
]);
Assert::same(206, $rBigMultiChunkRange->status);
Assert::same('90000', $rBigMultiChunkRange->getHeader('Content-Length'));
Assert::same(substr($bigBytes, 70000, 90000), $rBigMultiChunkRange->body);

// 27. Built-in ACTIVE_ATTACHMENT_EXTS (html, xml, swf) attachment + sandbox CSP; sendAjaxDerivativeJson HEAD;
//     unknown status fallback (415 -> 'Error') in sendError(); ftp:// rejected in defaultImage
file_put_contents($root . '/upload/2026/page.html', '<script>alert(1)</script>');
file_put_contents($root . '/upload/2026/data.xml', '<root/>');
file_put_contents($root . '/upload/2026/movie.swf', 'FWS');
foreach (['./upload/2026/page.html', './upload/2026/data.xml', './upload/2026/movie.swf'] as $builtInActive) {
    $rActBuiltIn = new FakeResponse();
    $rActBuiltIn->createResponder()->serveFile($builtInActive, $root . '/', $mediaCfg, ['REQUEST_METHOD' => 'GET']);
    Assert::same(200, $rActBuiltIn->status);
    Assert::contains('attachment;', (string) $rActBuiltIn->getHeader('Content-Disposition'));
    Assert::contains('sandbox', (string) $rActBuiltIn->getHeader('Content-Security-Policy'));
}

$rAjaxHead = new FakeResponse();
$rAjaxHead->createResponder()->sendAjaxDerivativeJson('/_data/i/upload/2026/pic-me.jpg', 'HEAD');
Assert::same(200, $rAjaxHead->status);
Assert::same('application/json; charset=utf-8', $rAjaxHead->getHeader('Content-Type'));
Assert::true((int) $rAjaxHead->getHeader('Content-Length') > 0);
Assert::same('', $rAjaxHead->body);

$rErr415 = new FakeResponse();
$rErr415->createResponder()->sendError(new HttpException(415, 'Unsupported Media Type'), $mediaCfg, '/');
Assert::same(415, $rErr415->status);
Assert::same('Error', $rErr415->body);

$ftpCfg = Config::fromPiwigoConf([
    'piwigo_privacy_default_redirect' => true,
    'piwigo_privacy_default_image' => 'ftp://cdn.example.com/denied.png',
]);
$rFtp = new FakeResponse();
$rFtp->createResponder()->sendError(new HttpException(403, 'Forbidden'), $ftpCfg, '/');
Assert::same(403, $rFtp->status);
Assert::null($rFtp->getHeader('Location'));

// 28. Unreadable file (chmod 0000) throws 404 cleanly without emitting partial headers
$unreadable = $root . '/upload/2026/unreadable.jpg';
file_put_contents($unreadable, 'SECRET');
chmod($unreadable, 0000);
try {
    $rUnreadable = new FakeResponse();
    Assert::exception(
        static fn () => $rUnreadable->createResponder()->serveFile('./upload/2026/unreadable.jpg', $root . '/', $mediaCfg, ['REQUEST_METHOD' => 'GET']),
        HttpException::class,
        null,
        404
    );
    Assert::same([], $rUnreadable->headers);
} finally {
    @chmod($unreadable, 0644);
}







