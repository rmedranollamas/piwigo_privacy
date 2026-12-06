<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\HttpException;
use PiwigoPrivacy\PathAndUrlPolicy;
use Tester\Assert;

// 1. stripRelativePrefixes & joinRoot
Assert::same('upload/a.jpg', PathAndUrlPolicy::stripRelativePrefixes('/././upload/a.jpg'));
Assert::same('../upload/a.jpg', PathAndUrlPolicy::stripRelativePrefixes('./../upload/a.jpg', false));
Assert::same('upload/a.jpg', PathAndUrlPolicy::stripRelativePrefixes('../.././upload/a.jpg', true));
Assert::same('/var/www/piwigo/upload/a.jpg', PathAndUrlPolicy::joinRoot('/var/www/piwigo/', './upload/a.jpg'));
Assert::same('/var/www/piwigo/../upload/a.jpg', PathAndUrlPolicy::joinRoot('/var/www/piwigo', '../upload/a.jpg'));

// 2. assertRealFileContained: valid, missing 404, sibling-prefix trap 403, symlink escape 403
$root = create_test_temp_dir('pwg_priv_pol_');
mkdir($root . '/upload/2026', 0755, true);
mkdir($root . '/upload_evil', 0755, true);
mkdir($root . '/outside', 0755, true);
$validFile = $root . '/upload/2026/ok.jpg';
$siblingFile = $root . '/upload_evil/secret.jpg';
$outsideFile = $root . '/outside/secret.jpg';
$escapeLink = $root . '/upload/2026/link.jpg';
file_put_contents($validFile, 'OK');
file_put_contents($siblingFile, 'SIBLING');
file_put_contents($outsideFile, 'OUTSIDE');
@symlink($outsideFile, $escapeLink);

$realValid = PathAndUrlPolicy::assertRealFileContained($validFile, [$root . '/upload']);
Assert::same(realpath($validFile), $realValid);

Assert::exception(
    static fn () => PathAndUrlPolicy::assertRealFileContained($root . '/upload/2026/missing.jpg', [$root . '/upload']),
    HttpException::class,
    '%a?%not found%a?%',
    404
);

Assert::exception(
    static fn () => PathAndUrlPolicy::assertRealFileContained($siblingFile, [$root . '/upload']),
    HttpException::class,
    '%a?%escapes%a?%',
    403
);

if (is_link($escapeLink)) {
    Assert::exception(
        static fn () => PathAndUrlPolicy::assertRealFileContained($escapeLink, [$root . '/upload']),
        HttpException::class,
        '%a?%escapes%a?%',
        403
    );
}

// 3. stemAndExt & extension (UTF-8, dotfiles, edge cases)
Assert::same(['stem' => 'café photo', 'ext' => 'jpg'], PathAndUrlPolicy::stemAndExt('upload/café photo.JPG'));
Assert::null(PathAndUrlPolicy::stemAndExt('upload/.htaccess'));
Assert::null(PathAndUrlPolicy::stemAndExt('upload/file.'));
Assert::null(PathAndUrlPolicy::stemAndExt('upload/noext'));
Assert::same('', PathAndUrlPolicy::extension('.htaccess'));
Assert::same('webp', PathAndUrlPolicy::extension('a/b/clip.WEBP'));

// 4. encodePathSegments & #fragment preservation
Assert::same('upload/a%2Bb/clip%20%231.mp4', PathAndUrlPolicy::encodePathSegments('./upload/a+b/clip #1.mp4'));
Assert::exception(
    static fn () => PathAndUrlPolicy::encodePathSegments('./'),
    HttpException::class,
    '%a?%Empty relative path%a?%',
    400
);
Assert::exception(
    static fn () => PathAndUrlPolicy::encodePathSegments('upload/../secret.jpg'),
    HttpException::class,
    '%a?%Forbidden path segment%a?%',
    400
);

Assert::same(
    'https://gallery.tld/a.jpg?pshare=123#slide-2',
    PathAndUrlPolicy::withPreservedFragment('https://gallery.tld/a.jpg#slide-2', static fn (string $u): string => $u . '?pshare=123')
);
Assert::same(
    'https://gallery.tld/a.jpg?pshare=123',
    PathAndUrlPolicy::withPreservedFragment('https://gallery.tld/a.jpg', static fn (string $u): string => $u . '?pshare=123')
);

// 5. splitGalleryUrl & isExternalOrSchemeUrl
Assert::true(PathAndUrlPolicy::isExternalOrSchemeUrl('//cdn.example/a.jpg'));
Assert::true(PathAndUrlPolicy::isExternalOrSchemeUrl('data:image/png;base64,AAA'));
Assert::false(PathAndUrlPolicy::isExternalOrSchemeUrl('upload/2026/a.jpg'));

Assert::same([null, ''], PathAndUrlPolicy::splitGalleryUrl('', 'https://gallery.tld/'));
Assert::same([null, '//evil.tld/upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('//evil.tld/upload/a.jpg', 'https://gallery.tld/'));
Assert::same([null, 'javascript:alert(1)'], PathAndUrlPolicy::splitGalleryUrl('javascript:alert(1)', 'https://gallery.tld/'));
Assert::same([null, 'https://gallery.tld.evil.tld/upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld.evil.tld/upload/a.jpg', 'https://gallery.tld/'));
Assert::same([null, 'https://gallery.tld:8443/upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld:8443/upload/a.jpg', 'https://gallery.tld:443/'));
Assert::same([null, 'https://gallery.tld/other/upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld/other/upload/a.jpg', 'https://gallery.tld/piwigo/'));

// Reverse-proxy http:// vs https:// on same gallery host
Assert::same(
    ['http://gallery.tld/piwigo/', 'upload/a.jpg?b=1'],
    PathAndUrlPolicy::splitGalleryUrl('http://gallery.tld/piwigo/upload/a.jpg?b=1', './', 'https://gallery.tld/piwigo/')
);

// Root-relative paths with subpath & empty root
Assert::same([null, '/other/upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('/other/upload/a.jpg', './', 'https://gallery.tld/piwigo/'));
Assert::same(['/piwigo/', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('/piwigo/upload/a.jpg', './', 'https://gallery.tld/piwigo/'));
Assert::same(['/', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('/upload/a.jpg', '/'));
Assert::same(['/', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('/upload/a.jpg', './'));
Assert::same(['', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('upload/a.jpg', ''));
Assert::same(['./', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('upload/a.jpg', './'));
Assert::same(['https://gallery.tld/', 'upload/a.jpg'], PathAndUrlPolicy::splitGalleryUrl('upload/a.jpg', 'https://gallery.tld/'));

// 6. SEC-013: Backslash, userinfo, control chars, leading/trailing whitespace, and implicit-vs-explicit port mismatches
foreach ([
    'https://evil.com\\@gallery.tld/upload/a.jpg',
    '//evil.com\\@gallery.tld/upload/a.jpg',
    'https://user:pass@gallery.tld/upload/a.jpg',
    'https://@gallery.tld/upload/a.jpg',
    '//user@gallery.tld/upload/a.jpg',
    '/\\evil.com/upload/a.jpg',
    ' https://gallery.tld/upload/a.jpg',
    'https://gallery.tld/upload/a.jpg ',
    "\thttps://evil.com/upload/a.jpg",
    "upload/a.jpg\r\n",
    ' upload/a.jpg',
    'https://gallery.tld:8443/upload/a.jpg',
    'http://gallery.tld:8080/upload/a.jpg',
    '//gallery.tld:8443/upload/a.jpg',
] as $externalOrUnsafeUrl) {
    Assert::same(
        [null, $externalOrUnsafeUrl],
        PathAndUrlPolicy::splitGalleryUrl($externalOrUnsafeUrl, './', 'https://gallery.tld/')
    );
}
Assert::same(
    [null, 'https://gallery.tld/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld/upload/a.jpg', './', 'https://gallery.tld:8443/')
);
Assert::same(
    [null, '//gallery.tld/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('//gallery.tld/upload/a.jpg', './', 'https://gallery.tld:8443/')
);

// Legitimate default-port equivalence & '@' in path (not authority) remain local
Assert::same(
    ['https://gallery.tld:443/', 'upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld:443/upload/a.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    ['http://gallery.tld:80/', 'upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('http://gallery.tld:80/upload/a.jpg', './', 'http://gallery.tld/')
);
Assert::same(
    ['//gallery.tld/', 'upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('//gallery.tld/upload/a.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    ['https://gallery.tld/', 'upload/user@photo.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld/upload/user@photo.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    [null, 'http://:80/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('http://:80/upload/a.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    [null, 'https://gallery.tld/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld/upload/a.jpg', './', 'http://:80/')
);

// 7. Additional containment, encoding, and URL boundary edge cases
Assert::exception(
    static fn () => PathAndUrlPolicy::assertRealFileContained($root . '/upload/2026', [$root . '/upload']),
    HttpException::class,
    '%a?%not found%a?%',
    404
);
Assert::exception(
    static fn () => PathAndUrlPolicy::assertRealFileContained($validFile, [$root . '/nonexistent_base']),
    HttpException::class,
    '%a?%escapes%a?%',
    403
);
Assert::same(
    $realValid,
    PathAndUrlPolicy::assertRealFileContained($validFile, [$root . '/nonexistent_base', $root . '/upload'])
);
Assert::exception(
    static fn () => PathAndUrlPolicy::encodePathSegments('upload/./a.jpg'),
    HttpException::class,
    '%a?%Forbidden path segment%a?%',
    400
);
Assert::same('upload/a%00b.jpg', PathAndUrlPolicy::encodePathSegments("upload/a\0b.jpg"));
Assert::same(
    'upload/caf%C3%A9/a%3Fb%26c.jpg',
    PathAndUrlPolicy::encodePathSegments('upload/café/a?b&c.jpg')
);
Assert::same(
    'https://gallery.tld/a.jpg?pshare=123#',
    PathAndUrlPolicy::withPreservedFragment('https://gallery.tld/a.jpg#', static fn (string $u): string => $u . '?pshare=123')
);

// Explicit wrong-scheme default ports (:80 on https://, :443 on http://) are external
Assert::same(
    [null, 'https://gallery.tld:80/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('https://gallery.tld:80/upload/a.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    [null, 'http://gallery.tld:443/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('http://gallery.tld:443/upload/a.jpg', './', 'http://gallery.tld/')
);
Assert::same(
    [null, 'ftp://gallery.tld/upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('ftp://gallery.tld/upload/a.jpg', './', 'https://gallery.tld/')
);
Assert::same(
    ['HTTPS://GALLERY.TLD/piwigo/', 'upload/a.jpg'],
    PathAndUrlPolicy::splitGalleryUrl('HTTPS://GALLERY.TLD/piwigo/upload/a.jpg', './', 'https://gallery.tld/piwigo')
);
