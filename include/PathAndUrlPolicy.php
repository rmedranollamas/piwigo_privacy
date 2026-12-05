<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Single source of truth for path normalization, realpath() symlink containment,
 * UTF-8-safe extension extraction, segment percent-encoding, and strict gallery URL boundary checks.
 */
final class PathAndUrlPolicy
{
    /**
     * Strips any combination of leading '/', './', and (when $stripParent is true) '../'
     * in one unified loop so '/././upload/a.jpg' always yields 'upload/a.jpg'.
     */
    public static function stripRelativePrefixes(string $path, bool $stripParent = false): string
    {
        while ($path !== '') {
            if ($path[0] === '/') {
                $path = ltrim($path, '/');
                continue;
            }
            if (str_starts_with($path, './')) {
                $path = substr($path, 2);
                continue;
            }
            if ($stripParent && str_starts_with($path, '../')) {
                $path = substr($path, 3);
                continue;
            }
            break;
        }

        return $path;
    }

    /**
     * Joins a Piwigo gallery root path with a normalized relative path.
     * Preserves intentional '../' prefixes for out-of-root upload_dir deployments.
     */
    public static function joinRoot(string $rootPath, string $relPath): string
    {
        $cleanRel = str_starts_with($relPath, '../')
            ? $relPath
            : self::stripRelativePrefixes($relPath, false);
        $trimmedRoot = rtrim($rootPath, '/');

        return ($trimmedRoot === '' ? '' : $trimmedRoot) . '/' . $cleanRel;
    }

    /**
     * Verifies via OS realpath() that $candidateFullPath is a readable regular file
     * strictly contained inside at least one allowed canonical directory (blocking symlink escapes).
     *
     * @param string[] $allowedBaseDirs
     * @throws HttpException
     */
    public static function assertRealFileContained(string $candidateFullPath, array $allowedBaseDirs): string
    {
        $realTarget = @realpath($candidateFullPath);
        if ($realTarget === false || !is_file($realTarget) || !is_readable($realTarget)) {
            throw new HttpException(404, 'Media file not found');
        }

        foreach ($allowedBaseDirs as $baseDir) {
            $realBase = @realpath($baseDir);
            if ($realBase === false) {
                continue;
            }
            $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (str_starts_with($realTarget, $prefix)) {
                return $realTarget;
            }
        }

        throw new HttpException(403, 'Media path escapes allowed root');
    }

    /**
     * UTF-8 byte-exact stem and lowercased extension extractor (immune to LC_CTYPE=C pathinfo bugs).
     * Rejects empty stems (leading dot dotfiles like '.jpg') and empty extensions ('file.').
     *
     * @return array{stem: string, ext: string}|null
     */
    public static function stemAndExt(string $path): ?array
    {
        $slashPos = strrpos($path, '/');
        $base = $slashPos !== false ? substr($path, $slashPos + 1) : $path;
        $dotPos = strrpos($base, '.');
        if ($dotPos === false || $dotPos === 0 || $dotPos === strlen($base) - 1) {
            return null;
        }

        return [
            'stem' => substr($base, 0, $dotPos),
            'ext' => strtolower(substr($base, $dotPos + 1)),
        ];
    }

    public static function extension(string $path): string
    {
        $parts = self::stemAndExt($path);
        return $parts !== null ? $parts['ext'] : '';
    }

    /**
     * Percent-encodes each path segment cleanly while rejecting empty, '.', and '..' segments.
     *
     * @throws HttpException
     */
    public static function encodePathSegments(string $relPath): string
    {
        $clean = trim(self::stripRelativePrefixes($relPath, false), '/');
        if ($clean === '') {
            throw new HttpException(400, 'Empty relative path');
        }

        $encoded = [];
        foreach (explode('/', $clean) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new HttpException(400, 'Forbidden path segment');
            }
            $encoded[] = rawurlencode($seg);
        }

        return implode('/', $encoded);
    }

    /**
     * Preserves any URI #fragment across URL rewriting or query token appending.
     *
     * @param callable(string): string $mutator
     */
    public static function withPreservedFragment(string $url, callable $mutator): string
    {
        $hashPos = strpos($url, '#');
        if ($hashPos === false) {
            return $mutator($url);
        }

        return $mutator(substr($url, 0, $hashPos)) . substr($url, $hashPos);
    }

    /**
     * Classifies whether $url belongs to the local gallery or an external host/scheme.
     * Rejects protocol-relative '//...' and prefix-colliding domains ('gallery.tld.evil.tld').
     *
     * @return array{0: ?string, 1: string} [$rootPrefixOrNullIfExternal, $galleryRelativePath]
     */
    public static function splitGalleryUrl(string $url, string $rootUrl, string $absoluteRootUrl = ''): array
    {
        if ($url === '') {
            return [null, $url];
        }

        if (str_contains($url, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $url) === 1
            || $url !== trim($url, " \t\n\r\0\x0B")
        ) {
            return [null, $url];
        }

        if (str_starts_with($url, '//') || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $url) === 1) {
            if (preg_match('#^(?:https?:)?//([^/?\#]*)#i', $url, $authMatch) !== 1) {
                return [null, $url];
            }
            if (str_contains($authMatch[1], '@')) {
                return [null, $url];
            }

            $parsedUrl = parse_url($url);
            if (!is_array($parsedUrl)
                || array_key_exists('user', $parsedUrl)
                || array_key_exists('pass', $parsedUrl)
            ) {
                return [null, $url];
            }

            $refRoot = $absoluteRootUrl !== '' ? $absoluteRootUrl : $rootUrl;
            $parsedRef = parse_url($refRoot);
            if (!is_array($parsedRef)) {
                return [null, $url];
            }

            $refHost = $parsedRef['host'] ?? null;
            $urlHost = $parsedUrl['host'] ?? null;
            if (!is_string($refHost) || $refHost === '' || !is_string($urlHost) || strcasecmp($refHost, $urlHost) !== 0) {
                return [null, $url];
            }

            $refScheme = isset($parsedRef['scheme']) ? strtolower($parsedRef['scheme']) : null;
            $urlScheme = isset($parsedUrl['scheme']) ? strtolower($parsedUrl['scheme']) : null;
            $refDefaultPort = self::defaultPortForScheme($refScheme ?? $urlScheme);
            $urlDefaultPort = self::defaultPortForScheme($urlScheme ?? $refScheme);
            $refPort = $parsedRef['port'] ?? null;
            $urlPort = $parsedUrl['port'] ?? null;
            $refEffPort = $refPort ?? $refDefaultPort;
            $urlEffPort = $urlPort ?? $urlDefaultPort;

            $sameScheme = ($refScheme === null || $urlScheme === null || $refScheme === $urlScheme);
            if ($sameScheme) {
                if ($refEffPort !== $urlEffPort) {
                    return [null, $url];
                }
            } elseif ($refEffPort !== $refDefaultPort || $urlEffPort !== $urlDefaultPort) {
                return [null, $url];
            }

            $refRawPath = $parsedRef['path'] ?? null;
            $refTrimmed = is_string($refRawPath) ? trim($refRawPath, '/') : '';
            $refPathWithSlash = $refTrimmed === '' ? '/' : '/' . $refTrimmed . '/';

            $rawUrlPath = $parsedUrl['path'] ?? null;
            $urlPath = is_string($rawUrlPath) && $rawUrlPath !== '' ? $rawUrlPath : '/';
            if (!str_starts_with($urlPath, $refPathWithSlash)) {
                return [null, $url];
            }

            $rel = self::stripRelativePrefixes(substr($urlPath, strlen($refPathWithSlash)), false);
            $query = $parsedUrl['query'] ?? null;
            if (is_string($query) && $query !== '') {
                $rel .= '?' . $query;
            }

            $scheme = $parsedUrl['scheme'] ?? null;
            $origin = (is_string($scheme) && $scheme !== '' ? $scheme . '://' : '//')
                . $urlHost
                . ($urlPort !== null ? ':' . $urlPort : '')
                . $refPathWithSlash;

            return [$origin, $rel];
        }

        $normRoot = ($rootUrl === '' || $rootUrl === './') ? $rootUrl : rtrim($rootUrl, '/') . '/';
        if ($normRoot !== '' && $normRoot !== './' && str_starts_with($url, $normRoot)) {
            return [$normRoot, self::stripRelativePrefixes(substr($url, strlen($normRoot)), false)];
        }

        if (str_starts_with($url, '/')) {
            $refForPath = $absoluteRootUrl !== '' ? $absoluteRootUrl : $rootUrl;
            $refRawPath = parse_url($refForPath, PHP_URL_PATH);
            $refTrimmed = is_string($refRawPath) && $refRawPath !== '.' && $refRawPath !== './'
                ? trim($refRawPath, '/')
                : '';
            if ($refTrimmed !== '') {
                $subPrefix = '/' . $refTrimmed . '/';
                if (!str_starts_with($url, $subPrefix)) {
                    return [null, $url];
                }
                $rel = self::stripRelativePrefixes(substr($url, strlen($subPrefix)), false);
                $prepend = ($normRoot !== '' && $normRoot !== './') ? $normRoot : $subPrefix;
                return [$prepend, $rel];
            }

            $rel = self::stripRelativePrefixes($url, false);
            $prepend = ($normRoot !== '' && $normRoot !== './') ? $normRoot : '/';
            return [$prepend, $rel];
        }

        $rel = self::stripRelativePrefixes($url, false);
        if ($rootUrl === './') {
            return ['./', $rel];
        }
        if ($rootUrl === '' || $rootUrl === '/') {
            return [$rootUrl === '/' ? '/' : '', $rel];
        }

        return [$normRoot, $rel];
    }

    public static function isExternalOrSchemeUrl(string $url): bool
    {
        return str_starts_with($url, '//')
            || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $url) === 1;
    }

    private static function defaultPortForScheme(?string $scheme): ?int
    {
        return match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }
}
