<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Emits hardened HTTP headers and serves authorized media either via
 * zero-copy Nginx internal redirect (X-Accel-Redirect) or standalone
 * HTTP/1.1-HTTP/3 PHP streaming (RFC 9110 Byte-Ranges, ETag, 304, HEAD).
 */
final class MediaResponder
{
    /** Active content types forced to Content-Disposition: attachment to block script execution. */
    private const ACTIVE_ATTACHMENT_EXTS = [
        'svg', 'svgz', 'html', 'htm', 'xhtml', 'xht', 'shtml', 'xml', 'xsl', 'xslt', 'mathml', 'rdf', 'mht', 'mhtml', 'swf',
    ];

    /** Active content types + PDF receiving a restrictive sandbox CSP. */
    private const SANDBOXED_EXTS = [
        'svg', 'svgz', 'html', 'htm', 'xhtml', 'xht', 'shtml', 'xml', 'xsl', 'xslt', 'mathml', 'rdf', 'mht', 'mhtml', 'swf', 'pdf',
    ];

    /** Active browser-rendered base MIME types forced to attachment + sandbox CSP (SEC-018). */
    private const ACTIVE_ATTACHMENT_MIMES = [
        'text/html',
        'image/svg+xml',
        'application/xhtml+xml',
        'application/xml',
        'text/xml',
        'text/xsl',
        'multipart/related',
        'application/x-shockwave-flash',
        'text/javascript',
        'application/javascript',
        'application/ecmascript',
    ];

    /** @var array<string, string> */
    private const MIME_MAP = [
        // Images (modern 2026 formats included)
        'jpg'    => 'image/jpeg',
        'jpeg'   => 'image/jpeg',
        'jpe'    => 'image/jpeg',
        'png'    => 'image/png',
        'gif'    => 'image/gif',
        'webp'   => 'image/webp',
        'avif'   => 'image/avif',
        'jxl'    => 'image/jxl',
        'heic'   => 'image/heic',
        'heif'   => 'image/heif',
        'svg'    => 'image/svg+xml',
        'svgz'   => 'image/svg+xml',
        'tif'    => 'image/tiff',
        'tiff'   => 'image/tiff',
        'bmp'    => 'image/bmp',
        'ico'    => 'image/x-icon',
        'dng'    => 'image/x-adobe-dng',
        'psd'    => 'image/vnd.adobe.photoshop',
        'eps'    => 'application/postscript',
        'ai'     => 'application/postscript',
        // Video (standards-compliant IANA media types)
        'mp4'    => 'video/mp4',
        'm4v'    => 'video/x-m4v',
        'mov'    => 'video/quicktime',
        'mkv'    => 'video/x-matroska',
        'webm'   => 'video/webm',
        'webmv'  => 'video/webm',
        'ogv'    => 'video/ogg',
        'avi'    => 'video/x-msvideo',
        'wmv'    => 'video/x-ms-wmv',
        'mpg'    => 'video/mpeg',
        'mpeg'   => 'video/mpeg',
        'flv'    => 'video/x-flv',
        '3gp'    => 'video/3gpp',
        'gp3'    => 'video/3gpp',
        'gp4'    => 'video/3gpp',
        // Audio
        'mp3'    => 'audio/mpeg',
        'm4a'    => 'audio/mp4',
        'flac'   => 'audio/flac',
        'wav'    => 'audio/wav',
        'ogg'    => 'audio/ogg',
        'opus'   => 'audio/ogg',
        'aac'    => 'audio/aac',
        // Subtitles, documents & archives
        'vtt'    => 'text/vtt; charset=utf-8',
        'srt'    => 'text/plain; charset=utf-8',
        'pdf'    => 'application/pdf',
        'txt'    => 'text/plain; charset=utf-8',
        'csv'    => 'text/csv; charset=utf-8',
        'xml'    => 'application/xml',
        'xsl'    => 'application/xml',
        'xslt'   => 'application/xml',
        'rdf'    => 'application/rdf+xml',
        'mathml' => 'application/mathml+xml',
        'html'   => 'text/html; charset=utf-8',
        'htm'    => 'text/html; charset=utf-8',
        'shtml'  => 'text/html; charset=utf-8',
        'xhtml'  => 'application/xhtml+xml',
        'xht'    => 'application/xhtml+xml',
        'mht'    => 'multipart/related',
        'mhtml'  => 'multipart/related',
        'swf'    => 'application/x-shockwave-flash',
        'zip'    => 'application/zip',
    ];

    private const HTTP_DATE_FORMATS = [
        'D, d M Y H:i:s \G\M\T', // RFC 9110 IMF-fixdate
        'l, d-M-y H:i:s \G\M\T', // obsolete RFC 850
        'D M j H:i:s Y',         // ANSI C asctime()
        'D M  j H:i:s Y',        // ANSI C single-digit padded day
    ];

    /** @var callable(int): void */
    private $statusEmitter;
    /** @var callable(string): void */
    private $headerEmitter;
    /** @var callable(string): void */
    private $bodyEmitter;

    /**
     * @param callable(int): void|null $statusEmitter
     * @param callable(string): void|null $headerEmitter
     * @param callable(string): void|null $bodyEmitter
     */
    public function __construct(
        ?callable $statusEmitter = null,
        ?callable $headerEmitter = null,
        ?callable $bodyEmitter = null,
    ) {
        $this->statusEmitter = $statusEmitter ?? static function (int $code): void {
            http_response_code($code);
        };
        $this->headerEmitter = $headerEmitter ?? static function (string $header): void {
            header($header);
        };
        $this->bodyEmitter = $bodyEmitter ?? static function (string $chunk): void {
            echo $chunk;
        };
    }

    /**
     * Serves an authorized local file via X-Accel-Redirect (Nginx mode) or streaming PHP.
     *
     * @param array<mixed> $server
     * @param string[]|null $allowedExtensions Override allowed extension list (e.g. format_ext for KIND_FORMAT)
     * @throws HttpException
     */
    public function serveFile(
        string $relPath,
        string $rootPath,
        Config $config,
        array $server,
        bool $cacheBuster = false,
        ?array $allowedExtensions = null,
        ?string $downloadFilename = null,
        bool $forceAttachment = false,
        ?string $methodOverride = null,
    ): void {
        self::drainOutputBuffers();

        $ext = PathAndUrlPolicy::extension($relPath);
        $allowedExts = $allowedExtensions ?? $config->fileExt;
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            throw new HttpException(403, 'File extension is not allowed');
        }

        $candidateFullPath = PathAndUrlPolicy::joinRoot($rootPath, $relPath);
        $allowedRoots = $config->getAllowedRealBaseDirs(
            $rootPath,
            includeDerivativeDir: true,
            includeThemesAndPlugins: false
        );
        $realFullPath = PathAndUrlPolicy::assertRealFileContained($candidateFullPath, $allowedRoots);
        $mime = self::guessMimeType($ext, $config);

        $isOutOfRootUpload = str_starts_with($relPath, '../');
        $useNginxAccel = ($config->mode === Config::MODE_NGINX)
            && $config->redirectHeader !== null
            && (!$isOutOfRootUpload || $config->externalUploadPrefix !== null);

        if ($useNginxAccel) {
            $redirectPrefix = ($isOutOfRootUpload && $config->externalUploadPrefix !== null)
                ? $config->externalUploadPrefix
                : $config->internalPrefix;
            $redirectRel = $isOutOfRootUpload
                ? PathAndUrlPolicy::stripRelativePrefixes($relPath, true)
                : $relPath;
            $internalUri = self::buildInternalRedirectPath($redirectRel, $redirectPrefix);

            $this->clearSessionCacheArtifacts();
            $this->emitSecurityAndCacheHeaders($config, $ext, $mime, $cacheBuster);
            ($this->headerEmitter)('Content-Type: ' . $mime);
            if ($ext === 'svgz') {
                ($this->headerEmitter)('Content-Encoding: gzip');
            }
            $disposition = self::buildContentDisposition(
                $downloadFilename ?? self::utf8Basename($relPath),
                $ext,
                $mime,
                $forceAttachment
            );
            if ($disposition !== null) {
                ($this->headerEmitter)('Content-Disposition: ' . $disposition);
            }
            ($this->headerEmitter)($config->redirectHeader . ': ' . $internalUri);
            return;
        }

        if (PHP_SAPI !== 'cli') {
            @ini_set('zlib.output_compression', '0');
        }

        $fp = @fopen($realFullPath, 'rb');
        if ($fp === false) {
            throw new HttpException(404, 'Media file not found');
        }

        try {
            $fstat = @fstat($fp);
            if ($fstat === false) {
                throw new HttpException(500, 'Could not stat media file');
            }

            $size = (int) $fstat['size'];
            $mtime = (int) $fstat['mtime'];
            $lastModified = self::formatHttpDate($mtime);
            $etag = sprintf('"%x-%x"', $mtime, $size);

            $method = strtoupper($methodOverride ?? (
                isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD'])
                    ? $server['REQUEST_METHOD']
                    : 'GET'
            ));
            $isHead = ($method === 'HEAD');

            $this->clearSessionCacheArtifacts();
            $this->emitSecurityAndCacheHeaders($config, $ext, $mime, $cacheBuster);
            ($this->headerEmitter)('Last-Modified: ' . $lastModified);
            ($this->headerEmitter)('ETag: ' . $etag);

            if ($this->isNotModified($server, $etag, $mtime)) {
                ($this->statusEmitter)(304);
                return;
            }

            ($this->headerEmitter)('Content-Type: ' . $mime);
            if ($ext === 'svgz') {
                ($this->headerEmitter)('Content-Encoding: gzip');
            }
            $disposition = self::buildContentDisposition(
                $downloadFilename ?? self::utf8Basename($relPath),
                $ext,
                $mime,
                $forceAttachment
            );
            if ($disposition !== null) {
                ($this->headerEmitter)('Content-Disposition: ' . $disposition);
            }
            ($this->headerEmitter)('X-Accel-Buffering: no');

            $baseMime = self::normalizeBaseMime($mime);
            $rangeSupported = ($ext !== 'svgz') && (
                str_starts_with($baseMime, 'video/')
                || str_starts_with($baseMime, 'audio/')
                || $baseMime === 'application/pdf'
                || $baseMime === 'text/vtt'
            );

            if ($rangeSupported) {
                ($this->headerEmitter)('Accept-Ranges: bytes');
            }

            $rangeHeader = isset($server['HTTP_RANGE']) && is_string($server['HTTP_RANGE'])
                ? trim($server['HTTP_RANGE'])
                : '';

            if ($rangeSupported
                && $method === 'GET'
                && $rangeHeader !== ''
                && $this->ifRangeMatches($server, $etag, $mtime, $lastModified)
            ) {
                $parsedRange = self::parseRangeHeader($rangeHeader, $size);
                if ($parsedRange['status'] === 416) {
                    ($this->headerEmitter)('Cache-Control: private, no-store, no-cache, must-revalidate');
                    ($this->statusEmitter)(416);
                    ($this->headerEmitter)('Content-Range: bytes */' . $size);
                    ($this->headerEmitter)('Content-Length: 0');
                    return;
                }

                if ($parsedRange['status'] === 206) {
                    $start = $parsedRange['start'];
                    $end = $parsedRange['end'];
                    $length = $end - $start + 1;

                    if ($start > 0 && @fseek($fp, $start) !== 0) {
                        throw new HttpException(500, 'Could not seek media file');
                    }

                    ($this->statusEmitter)(206);
                    ($this->headerEmitter)("Content-Range: bytes {$start}-{$end}/{$size}");
                    ($this->headerEmitter)("Content-Length: {$length}");

                    $this->streamHandle($fp, $length);
                    return;
                }
            }

            ($this->statusEmitter)(200);
            ($this->headerEmitter)("Content-Length: {$size}");

            if ($isHead || $size === 0) {
                return;
            }

            $this->streamHandle($fp, $size);
        } finally {
            @fclose($fp);
        }
    }

    /**
     * Responds to thumbnails.loader.js (?ajaxload=true) JSON requests.
     */
    public function sendAjaxDerivativeJson(string $derivativeUrl, string $method = 'GET'): void
    {
        self::drainOutputBuffers();
        $this->clearSessionCacheArtifacts();

        ($this->statusEmitter)(200);
        ($this->headerEmitter)('Cache-Control: private, no-store, no-cache, must-revalidate');
        ($this->headerEmitter)('Vary: Cookie, X-PIWIGO-API');
        ($this->headerEmitter)('X-Content-Type-Options: nosniff');
        ($this->headerEmitter)('Content-Type: application/json; charset=utf-8');
        $payload = json_encode(['url' => $derivativeUrl], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        ($this->headerEmitter)('Content-Length: ' . strlen($payload));
        if (strtoupper($method) !== 'HEAD') {
            ($this->bodyEmitter)($payload);
        }
    }

    /**
     * Handles unauthorized or malformed access consistently without caching or redirect loops.
     *
     * @param array<mixed>|null $server
     */
    public function sendError(
        HttpException $e,
        Config $config,
        string $absoluteRootUrl,
        string $method = 'GET',
        ?string $currentUriPath = null,
        bool $isAjaxLoad = false,
        ?array $server = null,
    ): void {
        self::drainOutputBuffers();
        $this->clearSessionCacheArtifacts();

        ($this->headerEmitter)('Cache-Control: private, no-store, no-cache, must-revalidate');
        ($this->headerEmitter)('Vary: Cookie, X-PIWIGO-API');
        ($this->headerEmitter)('X-Content-Type-Options: nosniff');

        $isHead = (strtoupper($method) === 'HEAD');
        $code = $e->statusCode;
        $effectiveServer = $server ?? $_SERVER;

        if ($config->defaultRedirect
            && !$isAjaxLoad
            && !self::isApiOrXhrRequest($effectiveServer)
            && in_array($code, [401, 403], true)
        ) {
            $target = $this->resolveSafeRedirectTarget($config, $absoluteRootUrl, $currentUriPath);
            if ($target !== null) {
                // Use 302 (never permanent 301) so logging in immediately restores real media.
                ($this->statusEmitter)(302);
                ($this->headerEmitter)('Location: ' . $target);
                ($this->headerEmitter)('Content-Length: 0');
                return;
            }
        }

        ($this->statusEmitter)($code);
        if ($code === 405) {
            ($this->headerEmitter)('Allow: GET, HEAD');
        }
        ($this->headerEmitter)('Content-Type: text/plain; charset=utf-8');

        if ($code === 401) {
            ($this->headerEmitter)('WWW-Authenticate: Piwigo realm="Piwigo"');
            $body = 'Access Denied';
        } else {
            $messages = [
                400 => 'Bad Request',
                403 => 'Forbidden',
                404 => 'Not Found',
                405 => 'Method Not Allowed',
                422 => 'Unprocessable Content',
                500 => 'Internal Server Error',
                503 => 'Service Unavailable',
            ];
            $body = $messages[$code] ?? 'Error';
        }

        ($this->headerEmitter)('Content-Length: ' . strlen($body));
        if (!$isHead) {
            ($this->bodyEmitter)($body);
        }
    }

    /**
     * Builds a sanitized, segment-encoded internal URI with guaranteed single leading slash.
     *
     * @throws HttpException
     */
    public static function buildInternalRedirectPath(string $relPath, string $internalPrefix): string
    {
        $encodedPath = PathAndUrlPolicy::encodePathSegments($relPath);
        $prefixTrimmed = trim($internalPrefix, '/');
        if ($prefixTrimmed === '') {
            return '/' . $encodedPath;
        }
        return '/' . $prefixTrimmed . '/' . $encodedPath;
    }

    public static function guessMimeType(string $ext, Config $config): string
    {
        $ext = strtolower($ext);
        if (isset($config->mimeTypesByExt[$ext])) {
            $custom = $config->mimeTypesByExt[$ext];
            if ($custom !== '' && preg_match('/[\x00-\x1F\x7F]/', $custom) !== 1) {
                return $custom;
            }
        }
        if (isset(self::MIME_MAP[$ext])) {
            return self::MIME_MAP[$ext];
        }
        return 'application/octet-stream';
    }

    /**
     * Parses a single RFC 9110 §14.1.2 byte-range spec against $size.
     * Unknown range units, multi-range sets, or malformed syntax return 'ignore' (serve 200 OK);
     * valid syntactically well-formed out-of-bounds byte ranges return status 416.
     *
     * @return array{status: 206, start: int, end: int}|array{status: 416}|array{status: 'ignore'}
     */
    public static function parseRangeHeader(string $rangeHeader, int $size): array
    {
        $trimmed = trim($rangeHeader);
        if ($trimmed === '' || str_contains($trimmed, ',')) {
            return ['status' => 'ignore'];
        }

        if (preg_match('/^bytes=(\d*)-(\d*)$/i', $trimmed, $matches) !== 1) {
            return ['status' => 'ignore'];
        }

        $startStr = $matches[1];
        $endStr = $matches[2];
        if ($startStr === '' && $endStr === '') {
            return ['status' => 'ignore'];
        }

        if ($startStr === '') {
            // Suffix byte-range: bytes=-N
            if (strlen($endStr) > 18) {
                return ['status' => 'ignore'];
            }
            $suffix = (int) $endStr;
            if ($suffix === 0 || $size <= 0) {
                return ['status' => 416];
            }
            return [
                'status' => 206,
                'start' => max(0, $size - $suffix),
                'end' => $size - 1,
            ];
        }

        if ($endStr !== '' && strlen($startStr) <= 18 && strlen($endStr) <= 18) {
            $startVal = (int) $startStr;
            $endVal = (int) $endStr;
            if ($startVal > $endVal) {
                return ['status' => 'ignore'];
            }
        }

        if (strlen($startStr) > 18) {
            return ['status' => 416];
        }
        $start = (int) $startStr;
        if ($size <= 0 || $start >= $size) {
            return ['status' => 416];
        }

        if ($endStr === '') {
            // Open-ended byte-range: bytes=M-
            return [
                'status' => 206,
                'start' => $start,
                'end' => $size - 1,
            ];
        }

        if (strlen($endStr) > 18) {
            return [
                'status' => 206,
                'start' => $start,
                'end' => $size - 1,
            ];
        }

        $end = (int) $endStr;
        if ($start > $end) {
            return ['status' => 'ignore'];
        }

        return [
            'status' => 206,
            'start' => $start,
            'end' => min($end, $size - 1),
        ];
    }

    public static function parseHttpDate(string $value): ?int
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        foreach (self::HTTP_DATE_FORMATS as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $trimmed, $utc);
            $errors = \DateTimeImmutable::getLastErrors();
            $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            if ($dt instanceof \DateTimeImmutable && !$hasErrors) {
                return $dt->getTimestamp();
            }
        }

        return null;
    }

    private static function formatHttpDate(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('D, d M Y H:i:s') . ' GMT';
    }

    private static function buildContentDisposition(
        string $filename,
        string $ext,
        string $mime,
        bool $forceAttachment,
    ): ?string {
        if (!$forceAttachment && !self::isActiveAttachmentType($ext, $mime)) {
            return null;
        }

        $base = self::utf8Basename($filename);
        if (mb_check_encoding($base, 'UTF-8')) {
            $base = (string) (preg_replace('/[\x{0080}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $base) ?? $base);
        } else {
            $base = (string) (preg_replace('/[^\x20-\x7E]/', '_', $base) ?? $base);
        }

        $clean = (string) (preg_replace('/[\x00-\x1F\x7F"\\\\\/]/', '_', $base) ?? $base);
        if ($clean === '' || $clean === '.' || $clean === '..') {
            $clean = 'download' . ($ext !== '' ? '.' . $ext : '');
        }
        $ascii = (string) (preg_replace('/[^\x20-\x7E]/', '_', $clean) ?? $clean);

        return 'attachment; filename="' . $ascii . "\"; filename*=UTF-8''" . rawurlencode($clean);
    }

    private function emitSecurityAndCacheHeaders(Config $config, string $ext, string $mime, bool $cacheBuster): void
    {
        $cacheControl = $cacheBuster ? 'private, no-store, max-age=0' : $config->cacheControl;
        ($this->headerEmitter)('Cache-Control: ' . $cacheControl);
        ($this->headerEmitter)('Vary: Cookie, X-PIWIGO-API');
        ($this->headerEmitter)('X-Content-Type-Options: nosniff');
        ($this->headerEmitter)('Cross-Origin-Resource-Policy: ' . $config->corp);
        ($this->headerEmitter)('Referrer-Policy: same-origin');

        if (self::isSandboxedType($ext, $mime)) {
            ($this->headerEmitter)("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
    }

    private static function normalizeBaseMime(string $mime): string
    {
        $semiPos = strpos($mime, ';');
        $base = $semiPos !== false ? substr($mime, 0, $semiPos) : $mime;
        return strtolower(trim($base));
    }

    private static function isActiveAttachmentType(string $ext, string $mime): bool
    {
        if (in_array($ext, self::ACTIVE_ATTACHMENT_EXTS, true)) {
            return true;
        }
        $baseMime = self::normalizeBaseMime($mime);
        return in_array($baseMime, self::ACTIVE_ATTACHMENT_MIMES, true)
            || str_ends_with($baseMime, '+xml');
    }

    private static function isSandboxedType(string $ext, string $mime): bool
    {
        if (in_array($ext, self::SANDBOXED_EXTS, true) || self::isActiveAttachmentType($ext, $mime)) {
            return true;
        }
        return self::normalizeBaseMime($mime) === 'application/pdf';
    }

    private static function utf8Basename(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $trimmed = rtrim($normalized, '/');
        if ($trimmed === '') {
            return '';
        }
        $slashPos = strrpos($trimmed, '/');
        return $slashPos !== false ? substr($trimmed, $slashPos + 1) : $trimmed;
    }

    /**
     * @param array<mixed> $server
     */
    private static function isApiOrXhrRequest(array $server): bool
    {
        if (isset($server['HTTP_X_PIWIGO_API'])
            && is_string($server['HTTP_X_PIWIGO_API'])
            && trim($server['HTTP_X_PIWIGO_API']) !== ''
        ) {
            return true;
        }
        if (isset($server['HTTP_X_REQUESTED_WITH'])
            && is_string($server['HTTP_X_REQUESTED_WITH'])
            && strcasecmp(trim($server['HTTP_X_REQUESTED_WITH']), 'xmlhttprequest') === 0
        ) {
            return true;
        }
        if (isset($server['HTTP_SEC_FETCH_MODE'])
            && is_string($server['HTTP_SEC_FETCH_MODE'])
            && strcasecmp(trim($server['HTTP_SEC_FETCH_MODE']), 'cors') === 0
        ) {
            return true;
        }
        return false;
    }

    private function clearSessionCacheArtifacts(): void
    {
        if (!headers_sent()) {
            @header_remove('Expires');
            @header_remove('Pragma');
        }
    }

    private static function drainOutputBuffers(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        while (($lvl = ob_get_level()) > 0) {
            if (!@ob_end_clean() || ob_get_level() >= $lvl) {
                break;
            }
        }
    }

    /**
     * @param array<mixed> $server
     */
    private function isNotModified(array $server, string $etag, int $mtime): bool
    {
        if (array_key_exists('HTTP_IF_NONE_MATCH', $server)) {
            $ifNoneMatch = is_string($server['HTTP_IF_NONE_MATCH']) ? trim($server['HTTP_IF_NONE_MATCH']) : '';
            if ($ifNoneMatch === '') {
                return false;
            }
            if ($ifNoneMatch === '*') {
                return true;
            }
            $tags = array_map('trim', explode(',', $ifNoneMatch));
            foreach ($tags as $tag) {
                $normalizedTag = str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag;
                if ($normalizedTag === $etag) {
                    return true;
                }
            }
            return false;
        }

        $ifModifiedSince = isset($server['HTTP_IF_MODIFIED_SINCE']) && is_string($server['HTTP_IF_MODIFIED_SINCE'])
            ? trim($server['HTTP_IF_MODIFIED_SINCE'])
            : '';
        if ($ifModifiedSince !== '') {
            $sinceTs = self::parseHttpDate($ifModifiedSince);
            if ($sinceTs !== null && $sinceTs <= time() && $sinceTs >= $mtime) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $server
     */
    private function ifRangeMatches(array $server, string $etag, int $mtime, string $lastModified): bool
    {
        $ifRange = isset($server['HTTP_IF_RANGE']) && is_string($server['HTTP_IF_RANGE'])
            ? trim($server['HTTP_IF_RANGE'])
            : '';
        if ($ifRange === '') {
            return true;
        }

        if (str_starts_with($ifRange, '"')) {
            return $ifRange === $etag;
        }
        if (str_starts_with($ifRange, 'W/')) {
            // Weak ETags MUST NOT match in If-Range per RFC 9110 §13.1.5.
            return false;
        }

        // RFC 9110 §13.1.5 strong date comparison requires exact match and mtime strictly older than current second.
        if ($mtime >= time()) {
            return false;
        }
        $sinceTs = self::parseHttpDate($ifRange);
        return $sinceTs !== null && $ifRange === $lastModified && $sinceTs === $mtime;
    }

    private function resolveSafeRedirectTarget(
        Config $config,
        string $absoluteRootUrl,
        ?string $currentUriPath,
    ): ?string {
        $target = $config->defaultImage;
        if ($target === null) {
            $target = rtrim($absoluteRootUrl, '/') . '/plugins/' . rawurlencode($config->pluginDirName) . '/default.png';
        } else {
            if (str_contains($target, '\\')
                || str_starts_with($target, '//')
                || preg_match('/[\x00-\x1F\x7F]/', $target) === 1
                || $target !== trim($target, " \t\n\r\0\x0B")
            ) {
                return null;
            }
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $target) === 1) {
                if (preg_match('#^https?://#i', $target) !== 1) {
                    return null;
                }
            } elseif (!str_starts_with($target, '/')) {
                $target = rtrim($absoluteRootUrl, '/') . '/' . ltrim($target, '/');
            }
        }

        $targetPath = parse_url($target, PHP_URL_PATH);
        if (!is_string($targetPath) || $targetPath === '') {
            return $target;
        }

        $normalizedTargetPath = self::normalizeRedirectPath($targetPath);
        if ($currentUriPath !== null && $currentUriPath !== '') {
            $normalizedCurrentPath = self::normalizeRedirectPath($currentUriPath);
            if (strcasecmp($normalizedTargetPath, $normalizedCurrentPath) === 0) {
                return null;
            }
        }

        // Never redirect into a protected direct-media path, i.php, action.php, or get.php (ISM-015, SEC-034).
        $relFromBase = $normalizedTargetPath;
        $rawBasePath = $config->basePath;
        if ($rawBasePath === null && $absoluteRootUrl !== '') {
            $absPath = parse_url($absoluteRootUrl, PHP_URL_PATH);
            if (is_string($absPath) && $absPath !== '.' && $absPath !== './') {
                $rawBasePath = self::normalizeRedirectPath($absPath);
            }
        }
        $baseTrimmed = trim($rawBasePath ?? '', '/');
        if ($baseTrimmed !== '') {
            $basePrefix = '/' . $baseTrimmed . '/';
            if (strncasecmp($relFromBase, $basePrefix, strlen($basePrefix)) === 0) {
                $relFromBase = substr($relFromBase, strlen('/' . $baseTrimmed));
            }
        }
        $relCheck = ltrim($relFromBase, '/');
        if (preg_match('#^[1-9]\d*/(.+)$#', $relCheck, $legacyMatch) === 1) {
            $relCheck = $legacyMatch[1];
        }
        $relCheckLower = strtolower($relCheck);

        foreach ($config->getDirectMediaPrefixes() as $prefix) {
            if (str_starts_with($relCheckLower, strtolower($prefix))) {
                return null;
            }
        }
        if (str_starts_with($relCheckLower, strtolower($config->derivativeDir))
            || preg_match('#^i(?:\.php)?(?:/|$)#', $relCheckLower) === 1
            || preg_match('#^action\.php(?:/|$)#', $relCheckLower) === 1
            || preg_match('#^plugins/[^/]+/get\.php(?:/|$)#', $relCheckLower) === 1
        ) {
            return null;
        }

        return $target;
    }

    private static function normalizeRedirectPath(string $path): string
    {
        $decoded = rawurldecode($path);
        $collapsed = (string) (preg_replace('#/+#', '/', $decoded) ?? $decoded);
        $segments = [];
        foreach (explode('/', ltrim($collapsed, '/')) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $seg;
        }
        return '/' . implode('/', $segments);
    }

    /**
     * @param resource $fp
     */
    private function streamHandle($fp, int $length): void
    {
        if (PHP_SAPI !== 'cli') {
            self::drainOutputBuffers();
            @set_time_limit(0);
        }

        $remaining = $length;
        $chunkSize = 65536;

        while ($remaining > 0 && !feof($fp)) {
            if (PHP_SAPI !== 'cli' && connection_aborted() !== 0) {
                break;
            }
            $toRead = min($chunkSize, $remaining);
            $data = fread($fp, max(1, $toRead));
            if ($data === false || $data === '') {
                break;
            }
            ($this->bodyEmitter)($data);
            $remaining -= strlen($data);
            if (PHP_SAPI !== 'cli') {
                @flush();
            }
        }
    }
}
