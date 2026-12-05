<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Orchestrates request parsing, authentication, access checks, derivative generation,
 * transparent EXIF stripping, and HTTP response emission for get.php.
 */
final class FrontController
{
    /**
     * @param array<mixed> $server
     * @param array<mixed> $user
     * @param callable(string): (\pwg_image|GdImageAdapter)|null $imageFactory
     */
    public static function handle(
        array $server,
        Config $config,
        array &$user,
        string $rootPath,
        MediaResponder $responder,
        string $absoluteRootUrl,
        ?callable $imageFactory = null,
        ?string $statelessAuthKey = null,
        ?bool $hadSessionCookie = null,
    ): void {
        $method = isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD'])
            ? strtoupper($server['REQUEST_METHOD'])
            : 'GET';
        $rawUri = isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI']) ? $server['REQUEST_URI'] : '';
        $parsedUriPath = parse_url($rawUri, PHP_URL_PATH);
        $currentUriPath = is_string($parsedUriPath) && $parsedUriPath !== '' ? $parsedUriPath : null;

        $shutdownState = new class (str_contains($rawUri, 'ajaxload=')) {
            public bool $completed = false;

            public function __construct(public bool $isAjaxLoad)
            {
            }
        };

        register_shutdown_function(static function () use (
            $shutdownState,
            $responder,
            $config,
            $absoluteRootUrl,
            $method,
            $currentUriPath,
        ): void {
            if ($shutdownState->completed || headers_sent()) {
                return;
            }
            while (($lvl = ob_get_level()) > 0) {
                if (!@ob_end_clean() || ob_get_level() >= $lvl) {
                    break;
                }
            }
            $responder->sendError(
                new HttpException(500, 'Internal Server Error'),
                $config,
                $absoluteRootUrl,
                $method,
                $currentUriPath,
                $shutdownState->isAjaxLoad
            );
        });

        try {
            try {
                $principal = Authenticator::authenticate($server, $user, $statelessAuthKey, $hadSessionCookie);
            } catch (HttpException $e) {
                // SEC-033: Emit uniform 503 during maintenance lockout so callers cannot probe key validity.
                if ($config->galleryLocked) {
                    throw new HttpException(503, 'Gallery is locked for maintenance');
                }
                throw $e;
            }

            Authenticator::releaseSessionLock(
                $statelessAuthKey !== null || (isset($server['HTTP_X_PIWIGO_API']) && is_string($server['HTTP_X_PIWIGO_API']) && trim($server['HTTP_X_PIWIGO_API']) !== ''),
                $hadSessionCookie
            );

            if ($config->galleryLocked && !$principal->isAdmin) {
                throw new HttpException(503, 'Gallery is locked for maintenance');
            }

            $parsedRequest = RequestParser::parse($server, $config);
            $shutdownState->isAjaxLoad = $parsedRequest->ajaxload;
            $method = $parsedRequest->method;

            $media = AccessVerifier::verify($parsedRequest, $config, $principal, $rootPath);

            if ($media->kind === ResolvedMedia::KIND_DERIVATIVE
                || $media->kind === ResolvedMedia::KIND_DERIVATIVE_THEME
            ) {
                if ($media->parsedDerivative === null) {
                    throw new HttpException(500, 'Missing parsed derivative metadata');
                }
                DerivativeGenerator::ensureImageLibraryLoaded($rootPath);

                $result = DerivativeGenerator::ensureGenerated(
                    $media->parsedDerivative,
                    $media->elementInfo,
                    $rootPath,
                    $config,
                    $imageFactory
                );

                AccessVerifier::assertDerivativeFallbackPermitted($media, $result, $principal->denyStatusCode());

                if ($parsedRequest->ajaxload) {
                    $ajaxUrl = self::buildAjaxDerivativeUrl(
                        $result->relPath,
                        $media,
                        $parsedRequest,
                        $config,
                        $absoluteRootUrl,
                        $statelessAuthKey
                    );
                    $responder->sendAjaxDerivativeJson($ajaxUrl, $method);
                    $shutdownState->completed = true;
                    return;
                }

                $responder->serveFile(
                    $result->relPath,
                    $rootPath,
                    $config,
                    $server,
                    $parsedRequest->cacheBuster,
                    null,
                    null,
                    false,
                    $method
                );
                $shutdownState->completed = true;
                return;
            }

            if ($media->kind === ResolvedMedia::KIND_STRIPPED_ORIGINAL) {
                if ($media->parsedDerivative === null || $media->elementInfo === null) {
                    throw new HttpException(500, 'Missing stripped original metadata');
                }
                DerivativeGenerator::ensureImageLibraryLoaded($rootPath);

                $result = DerivativeGenerator::ensureStrippedOriginal(
                    $media->parsedDerivative,
                    $media->elementInfo,
                    $rootPath,
                    $config,
                    $imageFactory
                );

                $responder->serveFile(
                    $result->relPath,
                    $rootPath,
                    $config,
                    $server,
                    $parsedRequest->cacheBuster,
                    null,
                    basename($media->parsedDerivative->srcRelPath),
                    false,
                    $method
                );
                $shutdownState->completed = true;
                return;
            }

            $allowedExts = $media->kind === ResolvedMedia::KIND_FORMAT
                ? array_values(array_unique(array_merge($config->formatExt, $config->fileExt)))
                : null;

            $responder->serveFile(
                $media->serveRelPath,
                $rootPath,
                $config,
                $server,
                $parsedRequest->cacheBuster,
                $allowedExts,
                null,
                false,
                $method
            );
            $shutdownState->completed = true;
        } catch (HttpException $e) {
            Authenticator::releaseSessionLock(false, $hadSessionCookie);
            self::logDenial($e, $server, $config);
            $responder->sendError($e, $config, $absoluteRootUrl, $method, $currentUriPath, $shutdownState->isAjaxLoad);
            $shutdownState->completed = true;
        } catch (\Throwable $e) {
            Authenticator::releaseSessionLock(false, $hadSessionCookie);
            $internal = new HttpException(500, 'Internal error: ' . $e->getMessage());
            self::logDenial($internal, $server, $config);
            $responder->sendError(
                new HttpException(500, 'Internal Server Error'),
                $config,
                $absoluteRootUrl,
                $method,
                $currentUriPath,
                $shutdownState->isAjaxLoad
            );
            $shutdownState->completed = true;
        }
    }

    private static function buildAjaxDerivativeUrl(
        string $relPath,
        ResolvedMedia $media,
        ParsedRequest $parsedRequest,
        Config $config,
        string $absoluteRootUrl,
        ?string $statelessAuthKey,
    ): string {
        $relNoDot = PathAndUrlPolicy::stripRelativePrefixes($relPath, false);
        $prefix = $absoluteRootUrl === './' ? './' : rtrim($absoluteRootUrl, '/') . '/';
        $elementId = ($media->elementInfo !== null && isset($media->elementInfo['id']) && is_numeric($media->elementInfo['id']))
            ? (int) $media->elementInfo['id']
            : 0;

        if ($config->rewriteUrls && $config->mode === Config::MODE_PHP && $elementId > 0) {
            // SEC-036: Build get.php?img_id=...&file=... directly so filenames containing '#' or '?'
            // are encoded cleanly once without fragment-splitting or double percent-encoding.
            $ajaxUrl = $prefix
                . 'plugins/' . rawurlencode($config->pluginDirName)
                . '/get.php?img_id=' . $elementId
                . '&file=' . rawurlencode($relNoDot);
        } else {
            $ajaxUrl = $prefix . PathAndUrlPolicy::encodePathSegments($relNoDot);
            if ($config->rewriteUrls && $elementId > 0) {
                $ajaxUrl = UrlRewriter::modifyUrl($ajaxUrl, $elementId, $config, $absoluteRootUrl);
            }
        }

        if ($parsedRequest->cacheBusterValue !== null && $parsedRequest->cacheBusterValue !== '') {
            $bVal = rawurlencode($parsedRequest->cacheBusterValue);
            $ajaxUrl = PathAndUrlPolicy::withPreservedFragment(
                $ajaxUrl,
                static fn (string $coreUrl): string => $coreUrl . (str_contains($coreUrl, '?') ? '&' : '?') . 'b=' . $bVal
            );
        }
        if ($media->grantedViaPshare && $parsedRequest->pshareKey !== null) {
            $ajaxUrl = UrlRewriter::appendPshareToken($ajaxUrl, $parsedRequest->pshareKey);
        }
        // SEC-012: Never reflect API keys; allow only strict 30-char alphanumeric notification ?auth= tokens.
        $authToken = $statelessAuthKey ?? $parsedRequest->authKey;
        if ($media->grantedViaAuthKey
            && $authToken !== null
            && preg_match(Authenticator::AUTH_PARAM_PATTERN, $authToken) === 1
        ) {
            $ajaxUrl = UrlRewriter::appendAuthToken($ajaxUrl, $authToken);
        }

        return $ajaxUrl;
    }

    /**
     * @param array<mixed> $server
     */
    private static function logDenial(HttpException $e, array $server, Config $config): void
    {
        if (!$config->debug && !$config->logDenials) {
            return;
        }

        global $logger;
        $safeMsg = str_replace(["\r", "\n"], ' ', $e->getMessage());
        $remote = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : '-';

        $payload = $e->statusCode . ' ' . $safeMsg;
        if ($config->debug) {
            $uri = isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI'])
                ? self::redactSensitiveQueryTokens(str_replace(["\r", "\n"], ' ', $server['REQUEST_URI']))
                : '-';
            $payload .= ' uri=' . $uri;
        }

        if (is_object($logger) && method_exists($logger, 'debug')) {
            $logger->debug($payload, 'piwigo_privacy', ['ip' => $remote]);
        } else {
            error_log('piwigo_privacy ' . $payload . ' ip=' . $remote);
        }
    }

    /**
     * Redacts ?auth= and ?pshare= bearer tokens (both raw and percent-encoded inner query forms) before logging (SEC-024).
     */
    private static function redactSensitiveQueryTokens(string $uri): string
    {
        $redacted = (string) preg_replace(
            '/([?&]|&amp;)(auth|pshare)=[^&#\s]*/i',
            '$1$2=[REDACTED]',
            $uri
        );

        return (string) preg_replace(
            '/(%(?:3f|26))(auth|pshare)%3d[^&#%\s]*(?:%(?!26|23)[0-9a-f]{2}[^&#%\s]*)*/i',
            '$1$2%3D[REDACTED]',
            $redacted
        );
    }
}
