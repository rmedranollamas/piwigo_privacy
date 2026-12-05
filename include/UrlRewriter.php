<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Idempotent URL helper used ONLY when standalone PHP delivery mode (or explicit URL rewriting),
 * Piwigo-private_share (?pshare=), or notification (?auth=) token propagation is active.
 */
final class UrlRewriter
{
    public static function modifyUrl(
        string $url,
        mixed $id,
        Config $config,
        string $rootUrl,
        string $absoluteRootUrl = '',
    ): string {
        if (!$config->rewriteUrls || $url === '' || self::isActionEndpointUrl($url)) {
            return $url;
        }

        // Never rewrite theme/plugin static icons or invalid IDs (QA-002, BUG-008).
        $intId = 0;
        if (is_int($id)) {
            $intId = $id;
        } elseif (is_string($id) && preg_match('/^[1-9]\d*$/', $id) === 1) {
            $intId = (int) $id;
        }
        if ($intId <= 0) {
            return $url;
        }

        $rewriteCore = static function (string $coreUrl) use ($intId, $config, $rootUrl, $absoluteRootUrl): string {
            if (preg_match('#(?:^|/)plugins/[^/]+/get\.php\?#', $coreUrl) === 1) {
                return $coreUrl;
            }

            [$prefixRoot, $rel] = PathAndUrlPolicy::splitGalleryUrl($coreUrl, $rootUrl, $absoluteRootUrl);
            if ($prefixRoot === null) {
                return $coreUrl;
            }

            if (RequestParser::isLegacyPrefixedPath($rel, $config)) {
                return $coreUrl;
            }

            if (str_starts_with($rel, '../') && $config->uploadDir !== null && str_starts_with($config->uploadDir, '../')) {
                $rel = substr($rel, 3);
            }

            if ($config->mode === Config::MODE_NGINX) {
                return $prefixRoot . $intId . '/' . $rel;
            }

            return $prefixRoot
                . 'plugins/' . rawurlencode($config->pluginDirName) . '/get.php?img_id=' . $intId
                . '&file=' . rawurlencode(self::decodeUrlPathForFileParam($rel));
        };

        if (self::hasUnencodedFilenameHash($url)) {
            $encodedHashUrl = str_replace('#', '%23', $url);
            $rewritten = $rewriteCore($encodedHashUrl);
            return $rewritten === $encodedHashUrl ? $url : $rewritten;
        }

        return PathAndUrlPolicy::withPreservedFragment($url, $rewriteCore);
    }

    public static function isExternalUrl(string $url, string $rootUrl, string $absoluteRootUrl = ''): bool
    {
        if ($url === '') {
            return false;
        }
        return PathAndUrlPolicy::splitGalleryUrl($url, $rootUrl, $absoluteRootUrl)[0] === null;
    }

    /**
     * Appends the Piwigo-private_share UUID token so unauthenticated share recipients can view images.
     */
    public static function appendPshareToken(string $url, string $pshareKey): string
    {
        if ($url === '' || preg_match(RequestParser::PSHARE_KEY_REGEX, $pshareKey) !== 1) {
            return $url;
        }

        return PathAndUrlPolicy::withPreservedFragment(
            $url,
            static function (string $coreUrl) use ($pshareKey): string {
                if (preg_match('/(?:^|[?&])pshare=/', $coreUrl) === 1) {
                    return $coreUrl;
                }
                $separator = str_contains($coreUrl, '?') ? '&' : '?';
                return $coreUrl . $separator . 'pshare=' . $pshareKey;
            }
        );
    }

    /**
     * Appends a stateless Piwigo ?auth= notification token (strictly 30-char alphanumeric; never API keys).
     */
    public static function appendAuthToken(string $url, string $authKey): string
    {
        if ($url === '' || preg_match(RequestParser::AUTH_KEY_REGEX, $authKey) !== 1) {
            return $url;
        }

        return PathAndUrlPolicy::withPreservedFragment(
            $url,
            static function (string $coreUrl) use ($authKey): string {
                if (preg_match('/(?:^|[?&])auth=/', $coreUrl) === 1) {
                    return $coreUrl;
                }
                $separator = str_contains($coreUrl, '?') ? '&' : '?';
                return $coreUrl . $separator . 'auth=' . rawurlencode($authKey);
            }
        );
    }

    /**
     * Unified helper applying URL rewriting (when enabled) plus ?pshare= and ?auth= token propagation.
     */
    public static function transformGalleryUrl(
        string $url,
        mixed $id,
        Config $config,
        string $rootUrl,
        string $absoluteRootUrl = '',
        ?string $pshareKey = null,
        ?string $authKey = null,
    ): string {
        if ($url === '') {
            return $url;
        }

        if ($config->rewriteUrls) {
            $url = self::modifyUrl($url, $id, $config, $rootUrl, $absoluteRootUrl);
        }

        if (self::isActionEndpointUrl($url) || self::isExternalUrl($url, $rootUrl, $absoluteRootUrl)) {
            return $url;
        }

        if ($pshareKey !== null && $pshareKey !== '') {
            $url = self::appendPshareToken($url, $pshareKey);
        }
        if ($authKey !== null && $authKey !== '') {
            $url = self::appendAuthToken($url, $authKey);
        }

        return $url;
    }

    private static function isActionEndpointUrl(string $url): bool
    {
        return preg_match('~(?:^|/)action\.php(?:[?/#]|$)~i', $url) === 1;
    }

    private static function decodeUrlPathForFileParam(string $rel): string
    {
        if (preg_match('#^(i(?:\.php)?\?)(.*)$#s', $rel, $m) === 1) {
            $prefix = $m[1];
            $rest = $m[2];
            $ampPos = strpos($rest, '&');
            if ($ampPos === false) {
                return $prefix . rawurldecode($rest);
            }
            return $prefix . rawurldecode(substr($rest, 0, $ampPos)) . substr($rest, $ampPos);
        }

        $qPos = strpos($rel, '?');
        if ($qPos === false) {
            return rawurldecode($rel);
        }

        return rawurldecode(substr($rel, 0, $qPos)) . substr($rel, $qPos);
    }

    private static function hasUnencodedFilenameHash(string $url): bool
    {
        $hashPos = strpos($url, '#');
        if ($hashPos === false) {
            return false;
        }
        $before = substr($url, 0, $hashPos);
        $after = substr($url, $hashPos + 1);
        if (str_contains($before, '?') || str_contains($after, '/')) {
            return false;
        }
        return PathAndUrlPolicy::stemAndExt($before) === null
            && preg_match('/\.[a-zA-Z0-9]{2,5}$/', $after) === 1;
    }
}
