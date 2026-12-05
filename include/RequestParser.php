<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Parses and canonicalizes incoming HTTP requests (canonical Nginx paths,
 * i.php / clean /i derivative URLs, subdirectory mounts, legacy /<id>/... URLs,
 * and standalone PHP ?img_id=...&file=... query mode).
 */
final class RequestParser
{
    public const PSHARE_KEY_REGEX = '/^[a-zA-Z0-9]{30}$/';
    public const AUTH_KEY_REGEX = '/^[a-zA-Z0-9]{30}$/';

    /**
     * @param array<mixed> $server
     * @throws HttpException on unsupported methods, invalid syntax, non-numeric IDs, or traversal
     */
    public static function parse(array $server, Config $config): ParsedRequest
    {
        $method = strtoupper(isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD']) && $server['REQUEST_METHOD'] !== ''
            ? trim($server['REQUEST_METHOD'])
            : 'GET');
        if ($method !== 'GET' && $method !== 'HEAD') {
            throw new HttpException(405, 'Method Not Allowed');
        }

        $rawUri = isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI'])
            ? $server['REQUEST_URI']
            : '';

        if ($rawUri === '') {
            throw new HttpException(400, 'Empty request URI');
        }

        // Handle HTTP/1.1 absolute-form request targets without relying on FILTER_SANITIZE_URL.
        if (preg_match('#^https?://[^/?\#]+(.*)$#i', $rawUri, $absMatch) === 1) {
            $rawUri = $absMatch[1] === '' ? '/' : $absMatch[1];
        }

        $hashPos = strpos($rawUri, '#');
        if ($hashPos !== false) {
            $rawUri = substr($rawUri, 0, $hashPos);
        }

        $qPos = strpos($rawUri, '?');
        if ($qPos !== false) {
            $rawUriPath = substr($rawUri, 0, $qPos);
            $rawQuery = substr($rawUri, $qPos + 1);
        } else {
            $rawUriPath = $rawUri;
            $rawQuery = '';
        }

        $basePath = self::resolveBasePath($server, $config);
        $relUriPath = self::stripBasePathPrefix($rawUriPath, $basePath);

        $queryParams = self::parseRawQuery($rawQuery);
        $ajaxload = false;
        $cacheBusterValue = null;
        $pshareKey = null;
        $authKey = self::extractTopLevelAuthKey($rawQuery);
        self::extractQueryFlags($queryParams, $ajaxload, $cacheBusterValue, $pshareKey);

        $imgId = null;
        $derivDirClean = trim($config->derivativeDir, '/') . '/';
        $getEntryRel = 'plugins/' . $config->pluginDirName . '/get.php';

        if ($relUriPath === $getEntryRel) {
            // Standalone PHP query mode: get.php?img_id=42&file=...
            if (!isset($queryParams['file']) || $queryParams['file'] === '') {
                throw new HttpException(400, 'Missing file parameter');
            }

            if (!isset($queryParams['img_id'])) {
                throw new HttpException(400, 'Missing image id');
            }
            $imgId = self::parsePositiveIntId($queryParams['img_id'], 'Image id must be a positive integer');

            $fileParam = PathAndUrlPolicy::stripRelativePrefixes($queryParams['file'], false);

            if (preg_match('#^(i(?:\.php)?)(\?|/)(.*)$#s', $fileParam, $iMatch) === 1) {
                $delim = $iMatch[2];
                $inner = $iMatch[3];
                if ($delim === '?') {
                    $offset = 0;
                    while (($ampPos = strpos($inner, '&', $offset)) !== false) {
                        $tail = substr($inner, $ampPos + 1);
                        if ($tail !== '') {
                            $tailParams = self::parseRawQuery($tail);
                            if (self::isRecognizedInnerQuery($tailParams)) {
                                $inner = substr($inner, 0, $ampPos);
                                self::extractQueryFlags($tailParams, $ajaxload, $cacheBusterValue, $pshareKey);
                                break;
                            }
                        }
                        $offset = $ampPos + 1;
                    }
                }
                $qInnerPos = strrpos($inner, '?');
                if ($qInnerPos !== false) {
                    $tail = substr($inner, $qInnerPos + 1);
                    if ($tail !== '') {
                        $tailParams = self::parseRawQuery($tail);
                        if (self::isRecognizedInnerQuery($tailParams)) {
                            $inner = substr($inner, 0, $qInnerPos);
                            self::extractQueryFlags($tailParams, $ajaxload, $cacheBusterValue, $pshareKey);
                        }
                    }
                }
                $decodedInner = PathAndUrlPolicy::stripRelativePrefixes($inner, false);
                $candidatePath = $derivDirClean . $decodedInner;
                $isDerivative = true;
            } else {
                $filePathPart = $fileParam;
                $qInnerPos = strrpos($fileParam, '?');
                if ($qInnerPos !== false) {
                    $innerQuery = substr($fileParam, $qInnerPos + 1);
                    if ($innerQuery !== '') {
                        $innerParams = self::parseRawQuery($innerQuery);
                        if (self::isRecognizedInnerQuery($innerParams)) {
                            $filePathPart = substr($fileParam, 0, $qInnerPos);
                            self::extractQueryFlags($innerParams, $ajaxload, $cacheBusterValue, $pshareKey);
                        }
                    }
                }
                $candidatePath = $filePathPart;
                $collapsed = self::collapseSlashes(PathAndUrlPolicy::stripRelativePrefixes($candidatePath, false));
                $isDerivative = str_starts_with($collapsed, $derivDirClean);
            }
        } else {
            // Collapse multiple slashes in URI path before route matching (BUG-014).
            $collapsedUri = self::collapseSlashes(ltrim($relUriPath, '/'));

            // Legacy v1.x prefix URLs: /<img_id>/<rest>
            if (preg_match('#^([1-9]\d*)/(.+)$#s', $collapsedUri, $prefixMatch) === 1) {
                $rest = $prefixMatch[2];
                if (self::looksLikeMediaRoute($rest, $config)) {
                    $imgId = self::parsePositiveIntId($prefixMatch[1], 'Image id must be a positive integer');
                    $collapsedUri = $rest;
                }
            }

            if ($collapsedUri === 'i.php' || $collapsedUri === 'i') {
                // Derivative query style: /i.php?/upload/...-me.jpg&ajaxload=true&b=123
                $normalizedQuery = str_replace('&amp;', '&', $rawQuery);
                if ($normalizedQuery === '') {
                    throw new HttpException(400, 'Missing derivative path in i.php query');
                }
                $ampPos = strpos($normalizedQuery, '&');
                $firstToken = $ampPos !== false ? substr($normalizedQuery, 0, $ampPos) : $normalizedQuery;
                $decodedToken = rawurldecode($firstToken);
                if ($firstToken === '' || !str_contains($decodedToken, '/')) {
                    throw new HttpException(400, 'Invalid derivative query format');
                }
                $eqPos = strpos($firstToken, '=');
                $slashPos = strpos($decodedToken, '/');
                if ($eqPos !== false && ($slashPos === false || $eqPos < $slashPos)) {
                    throw new HttpException(400, 'Invalid derivative query format');
                }
                $strippedToken = self::collapseSlashes(PathAndUrlPolicy::stripRelativePrefixes($decodedToken, false));
                $candidatePath = $derivDirClean . $strippedToken;
                $isDerivative = true;
            } elseif (preg_match('#^i(?:\.php)?/(.+)$#s', $collapsedUri, $pathInfoMatch) === 1) {
                // Clean PATH_INFO derivative style: /i.php/upload/...-me.jpg or /i/upload/...-me.jpg
                $decodedSub = rawurldecode($pathInfoMatch[1]);
                $strippedSub = self::collapseSlashes(PathAndUrlPolicy::stripRelativePrefixes($decodedSub, false));
                $candidatePath = $derivDirClean . $strippedSub;
                $isDerivative = true;
            } else {
                $candidatePath = rawurldecode($collapsedUri);
                $normalizedCandidate = self::collapseSlashes(PathAndUrlPolicy::stripRelativePrefixes($candidatePath, false));
                $isDerivative = str_starts_with($normalizedCandidate, $derivDirClean);
            }
        }

        if (!$isDerivative) {
            // Non-derivative requests must never enter ajaxload JSON mode (ISM-011).
            $ajaxload = false;
        }

        $normalizedPath = self::sanitizeRelativePath($candidatePath, $config, $isDerivative);

        return new ParsedRequest(
            normalizedPath: $normalizedPath,
            imgId: $imgId,
            isDerivativeRequest: $isDerivative,
            ajaxload: $ajaxload,
            cacheBuster: $cacheBusterValue,
            pshareKey: $pshareKey,
            method: $method,
            cacheBusterValue: $cacheBusterValue,
            authKey: $authKey,
        );
    }

    /**
     * Validates and normalizes a repository-relative path without relying on disk symlinks.
     *
     * @throws HttpException
     */
    public static function sanitizeRelativePath(string $path, Config $config, bool $isDerivative): string
    {
        if ($path === '' || !mb_check_encoding($path, 'UTF-8')) {
            throw new HttpException(400, 'Invalid or non-UTF-8 path');
        }

        if (preg_match('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $path) === 1
            || str_contains($path, '\\')
        ) {
            throw new HttpException(400, 'Path contains forbidden control characters or backslashes');
        }

        $working = PathAndUrlPolicy::stripRelativePrefixes($path, false);

        if ($working === '' || str_ends_with($working, '/')) {
            throw new HttpException(400, 'Empty or directory-only path');
        }

        $rawSegments = explode('/', $working);
        $cleanSegments = [];

        foreach ($rawSegments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if (preg_match('/^\.{2,}$/', $segment) === 1) {
                throw new HttpException(400, 'Path traversal segment rejected');
            }

            self::assertValidSegmentChars($segment, $config);
            $cleanSegments[] = $segment;
        }

        if (count($cleanSegments) < 2) {
            throw new HttpException(400, 'Path must reside within an allowed media directory');
        }

        $lastSegment = $cleanSegments[count($cleanSegments) - 1];
        if (str_starts_with($lastSegment, '.') || !str_contains($lastSegment, '.') || str_ends_with($lastSegment, '.')) {
            throw new HttpException(400, 'Missing or empty file extension');
        }

        $joined = implode('/', $cleanSegments);
        if (strlen($joined) > 255) {
            throw new HttpException(400, 'Path exceeds maximum supported length');
        }

        if ($isDerivative) {
            $derivPrefix = $config->derivativeDir;
            if (!str_starts_with($joined, $derivPrefix)) {
                throw new HttpException(400, 'Invalid derivative directory');
            }
            $insideDeriv = substr($joined, strlen($derivPrefix));
            if ($insideDeriv === '' || !str_contains($insideDeriv, '/')) {
                throw new HttpException(400, 'Invalid derivative target');
            }
            $innerRoot = explode('/', $insideDeriv)[0];
            if (!in_array($innerRoot, $config->getAllowedMediaRoots(true), true)) {
                throw new HttpException(400, 'Derivative source root is not allowed');
            }
            $innerMatchedPrefix = self::matchLongestPrefix($insideDeriv, $config->getDirectMediaPrefixes());
            $innerTail = $innerMatchedPrefix !== null
                ? substr($insideDeriv, strlen($innerMatchedPrefix))
                : $insideDeriv;
            self::assertNoHiddenSegments($innerTail);
        } else {
            $matchedPrefix = self::matchLongestPrefix($joined, $config->getDirectMediaPrefixes());
            if ($matchedPrefix === null) {
                throw new HttpException(400, 'Media root is not allowed');
            }
            if (str_starts_with($joined . '/', $config->dataLocation) && !self::isUploadInsideDataLocation($config)) {
                throw new HttpException(400, 'Media root is not allowed');
            }
            self::assertNoHiddenSegments(substr($joined, strlen($matchedPrefix)));
        }

        return './' . $joined;
    }

    /**
     * @param array<mixed> $server
     */
    public static function resolveBasePath(array $server, Config $config): string
    {
        if ($config->basePath !== null) {
            return $config->basePath;
        }

        $scriptName = isset($server['SCRIPT_NAME']) && is_string($server['SCRIPT_NAME'])
            ? self::collapseSlashes($server['SCRIPT_NAME'])
            : '';

        if ($scriptName !== ''
            && (preg_match('#^(.*?)/plugins/[^/]+/get\.php$#i', $scriptName, $m) === 1
                || preg_match('#^(.*?)/(?:admin|action|index|picture|i|ws)\.php$#i', $scriptName, $m) === 1)
        ) {
            $trimmed = trim($m[1], '/');
            return $trimmed === '' ? '/' : '/' . $trimmed . '/';
        }

        return '/';
    }

    public static function isLegacyPrefixedPath(string $relPath, Config $config): bool
    {
        if (preg_match('#^[1-9]\d*/(.+)$#s', $relPath, $m) !== 1) {
            return false;
        }
        return self::looksLikeMediaRoute($m[1], $config);
    }

    private static function stripBasePathPrefix(string $rawUriPath, string $basePath): string
    {
        $collapsed = self::collapseSlashes($rawUriPath);
        if ($basePath === '/') {
            return ltrim($collapsed, '/');
        }

        if (str_starts_with($collapsed, $basePath)) {
            return substr($collapsed, strlen($basePath));
        }

        // Handle percent-encoded base paths (e.g. '/%7Ealice/piwigo/' vs '/~alice/piwigo/' — BUG-011).
        $baseSegments = array_values(array_filter(explode('/', trim($basePath, '/')), static fn (string $s): bool => $s !== ''));
        $uriSegments = explode('/', ltrim($collapsed, '/'));
        if (count($uriSegments) < count($baseSegments)) {
            throw new HttpException(400, 'Request URI outside configured base path');
        }

        foreach ($baseSegments as $idx => $expectedSeg) {
            if (rawurldecode($uriSegments[$idx]) !== $expectedSeg) {
                throw new HttpException(400, 'Request URI outside configured base path');
            }
        }

        return implode('/', array_slice($uriSegments, count($baseSegments)));
    }

    /**
     * Parses query string into key => rawurldecode(value) without mutating '+' into spaces
     * and without double-decoding.
     *
     * @return array<string, string>
     */
    private static function parseRawQuery(string $rawQuery): array
    {
        $normalized = str_replace('&amp;', '&', $rawQuery);
        if ($normalized === '') {
            return [];
        }

        $out = [];
        foreach (explode('&', $normalized) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $key = rawurldecode($pair);
                $out[$key] = '';
                continue;
            }
            $key = rawurldecode(substr($pair, 0, $eqPos));
            if ($key !== '') {
                $out[$key] = rawurldecode(substr($pair, $eqPos + 1));
            }
        }

        return $out;
    }

    /**
     * Extracts ?auth= strictly from raw top-level query pairs (never &amp;auth= or inner file=),
     * matching Authenticator's $_GET['auth'] visibility and strict 30-char notification-key format.
     */
    private static function extractTopLevelAuthKey(string $rawQuery): ?string
    {
        if ($rawQuery === '') {
            return null;
        }

        $found = null;
        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                continue;
            }
            if (rawurldecode(substr($pair, 0, $eqPos)) === 'auth') {
                $val = rawurldecode(substr($pair, $eqPos + 1));
                $found = preg_match(self::AUTH_KEY_REGEX, $val) === 1 ? $val : null;
            }
        }

        return $found;
    }

    /**
     * @param array<string, string> $params
     */
    private static function isRecognizedInnerQuery(array $params): bool
    {
        if ($params === []) {
            return false;
        }
        foreach (array_keys($params) as $key) {
            if (!in_array($key, ['b', 'ajaxload', 'pshare', 'auth'], true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, string> $params
     */
    private static function extractQueryFlags(
        array $params,
        bool &$ajaxload,
        ?string &$cacheBusterValue,
        ?string &$pshareKey,
    ): void {
        if (isset($params['ajaxload']) && $params['ajaxload'] === 'true') {
            $ajaxload = true;
        }
        if (array_key_exists('b', $params)) {
            $rawB = $params['b'];
            $cacheBusterValue = preg_match('/^[a-zA-Z0-9._-]{1,32}$/', $rawB) === 1 ? $rawB : '1';
        }
        if ($pshareKey === null
            && isset($params['pshare'])
            && preg_match(self::PSHARE_KEY_REGEX, $params['pshare']) === 1
        ) {
            $pshareKey = $params['pshare'];
        }
    }

    /**
     * @param string[] $prefixes
     */
    private static function matchLongestPrefix(string $path, array $prefixes): ?string
    {
        $matched = null;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)
                && ($matched === null || strlen($prefix) > strlen($matched))
            ) {
                $matched = $prefix;
            }
        }
        return $matched;
    }

    /**
     * @throws HttpException
     */
    private static function assertNoHiddenSegments(string $relSubpath): void
    {
        foreach (explode('/', $relSubpath) as $seg) {
            if ($seg !== '' && str_starts_with($seg, '.')) {
                throw new HttpException(400, 'Hidden dot-segment rejected');
            }
        }
    }

    /**
     * @throws HttpException
     */
    private static function parsePositiveIntId(string $raw, string $errorMessage): int
    {
        if (preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            throw new HttpException(400, $errorMessage);
        }
        $validated = filter_var($raw, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => 4294967295,
            ],
        ]);
        if ($validated === false) {
            throw new HttpException(400, $errorMessage);
        }
        return (int) $validated;
    }

    private static function collapseSlashes(string $path): string
    {
        return (string) (preg_replace('#/+#', '/', $path) ?? $path);
    }

    private static function looksLikeMediaRoute(string $rest, Config $config): bool
    {
        if ($rest === 'i'
            || $rest === 'i.php'
            || str_starts_with($rest, 'i.php/')
            || str_starts_with($rest, 'i/')
            || str_starts_with($rest, $config->derivativeDir)
            || str_starts_with($rest, $config->dataLocation)
        ) {
            return true;
        }

        foreach ($config->getAllowedMediaRoots(true) as $root) {
            if (str_starts_with($rest, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function isUploadInsideDataLocation(Config $config): bool
    {
        if ($config->uploadDir === null) {
            return false;
        }
        $normUpload = trim(PathAndUrlPolicy::stripRelativePrefixes($config->uploadDir, true), '/') . '/';
        return str_starts_with($normUpload, $config->dataLocation);
    }

    /**
     * @throws HttpException
     */
    private static function assertValidSegmentChars(string $segment, Config $config): void
    {
        if ($config->allowSpecialChars) {
            return;
        }

        $testSegment = $config->allowWhitespaces
            ? str_replace(' ', '_', $segment)
            : $segment;

        if (@preg_match($config->syncCharsRegex, $testSegment) !== 1) {
            throw new HttpException(400, 'Path segment contains disallowed characters');
        }
    }
}
