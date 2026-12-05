<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Handles session cache-limiter neutralization, bootstrap superglobal scrubbing,
 * stateless Piwigo 16 X-PIWIGO-API and ?auth= authentication, user_cache verification,
 * and immediate session lock release before heavy media processing.
 */
final class Authenticator
{
    private const API_KEY_PATTERN = '/^pkid-\d{8}-[a-zA-Z0-9]{20}:[a-zA-Z0-9]{40}$/';
    public const AUTH_PARAM_PATTERN = '/^[a-zA-Z0-9]{30}$/';

    private static bool $earlyApiAuthenticated = false;
    private static ?HttpException $earlyAuthException = null;
    private static bool $bootStateless = false;
    /** @var string[] */
    private static array $bootCookieNames = [];

    /**
     * Verifies that a Piwigo $user array contains a populated, non-stale user_cache snapshot (SEC-001, SEC-010).
     * Rejects missing/null/non-string forbidden_categories and null or truthy need_update values (including 'true').
     *
     * @param array<mixed> $user
     */
    public static function isPermissionCacheValid(array $user): bool
    {
        if (!isset($user['forbidden_categories']) || !is_string($user['forbidden_categories'])) {
            return false;
        }

        if (array_key_exists('need_update', $user) && Config::toBool($user['need_update'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Must be invoked before including Piwigo's include/common.inc.php so PHP's
     * session module never emits "Cache-Control: public, max-age=10800".
     */
    public static function prepareSessionHeaders(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_cache_limiter('');
        }
    }

    /**
     * Neutralizes stateful/cache-bypassing query/body/cookie/server variables before common.inc.php runs (SEC-011).
     *
     * @param array<string|int, mixed> $get
     * @param array<string|int, mixed> $post
     * @param array<string|int, mixed> $request
     * @param array<string|int, mixed> $cookie
     * @param array<mixed> $server
     * @return array{statelessAuthKey: ?string, hadSessionCookie: bool}
     */
    public static function scrubBootstrapSuperglobals(
        array &$get,
        array &$post,
        array &$request,
        array &$cookie,
        array &$server,
    ): array {
        self::$earlyApiAuthenticated = false;
        self::$earlyAuthException = null;

        $statelessAuthKey = null;
        if (isset($get['auth']) && is_string($get['auth'])) {
            $trimmedAuth = trim($get['auth']);
            if ($trimmedAuth !== '') {
                $statelessAuthKey = $trimmedAuth;
            }
        }

        // RequestParser reads exclusively from $_SERVER['REQUEST_URI'], so clear all query/body
        // superglobals before common.inc.php executes (blocking filter=, mobile=, act=, method=,
        // ato_*, and PHP 8 array-parameter TypeErrors during Piwigo bootstrap).
        $get = [];
        $post = [];
        $request = [];
        unset($server['REDIRECT_URL'], $server['REDIRECT_SCRIPT_NAME']);

        $hasApiHeader = isset($server['HTTP_X_PIWIGO_API'])
            && is_string($server['HTTP_X_PIWIGO_API'])
            && trim($server['HTTP_X_PIWIGO_API']) !== '';

        self::$bootStateless = ($hasApiHeader || $statelessAuthKey !== null);
        if (self::$bootStateless) {
            defined('PWG_API_KEY_REQUEST') or define('PWG_API_KEY_REQUEST', true);
            $cookie = [];
            self::$bootCookieNames = [];
            $hadSessionCookie = false;
        } else {
            // Strip non-string cookie entries (preventing TypeError on e.g. pwg_remember[])
            // and the 'lang' cookie which is unused for read-only media serving.
            $cleanCookie = [];
            foreach ($cookie as $k => $v) {
                if (!is_string($k) || !is_string($v)) {
                    continue;
                }
                if (strtolower($k) === 'lang') {
                    continue;
                }
                $cleanCookie[$k] = $v;
            }
            $cookie = $cleanCookie;

            self::$bootCookieNames = array_keys($cookie);
            $sessName = session_name();
            $hadSessionCookie = ($sessName !== false && isset($cookie[$sessName])) || isset($cookie['pwg_id']);
        }

        return [
            'statelessAuthKey' => $statelessAuthKey,
            'hadSessionCookie' => $hadSessionCookie,
        ];
    }

    /**
     * Invoked at priority 1 during Piwigo's user_init inside common.inc.php so X-PIWIGO-API
     * and ?auth= authenticate before gallery_locked (common.inc.php:316) and init (376).
     *
     * @param array<mixed> $server
     */
    public static function handleEarlyUserInit(array $server, ?string $statelessAuthKey = null): void
    {
        global $user;
        if (!is_array($user)) {
            $user = [];
        }

        try {
            $didAuth = self::performStatelessAuth($server, $user, $statelessAuthKey, notifyUserInit: false);
            if ($didAuth) {
                self::$earlyApiAuthenticated = true;
            }
        } catch (HttpException $e) {
            self::$earlyAuthException = $e;
        }
    }

    /**
     * Completes authentication, verifies user permission cache integrity (SEC-001, SEC-010),
     * releases session locks immediately, and returns an immutable AuthenticatedPrincipal.
     *
     * @param array<mixed> $server
     * @param array<mixed> $userRef
     * @throws HttpException
     */
    public static function authenticate(
        array $server,
        array &$userRef,
        ?string $statelessAuthKey = null,
        ?bool $hadSessionCookie = null,
    ): AuthenticatedPrincipal {
        global $user, $page;

        if (!is_array($user)) {
            $user = $userRef;
        }

        if (self::$earlyAuthException !== null) {
            $err = self::$earlyAuthException;
            self::$earlyAuthException = null;
            self::$earlyApiAuthenticated = false;
            self::releaseSessionLock(true, $hadSessionCookie ?? false);
            throw $err;
        }

        $apiHeader = self::extractApiHeader($server);
        $isStateless = ($apiHeader !== '' || ($statelessAuthKey !== null && $statelessAuthKey !== ''));

        if ($isStateless && !self::$earlyApiAuthenticated) {
            try {
                self::performStatelessAuth($server, $user, $statelessAuthKey, notifyUserInit: true);
            } catch (HttpException $e) {
                self::releaseSessionLock(true, $hadSessionCookie ?? false);
                throw $e;
            }
        }

        // Reset flag for subsequent in-process calls (e.g. unit tests).
        self::$earlyApiAuthenticated = false;

        // SEC-001 / SEC-010: Ensure user_cache permissions were actually loaded (for both session and stateless requests).
        $cacheBypassed = is_array($page) && (($page['user_use_cache'] ?? true) === false);
        $cacheValid = self::isPermissionCacheValid($user);
        if (($cacheBypassed || !$cacheValid) && \function_exists('build_user')) {
            $uid = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : 0;
            if ($uid > 0) {
                $rebuilt = \build_user($uid, true);
                if ($rebuilt !== []) {
                    $user = $rebuilt;
                    $cacheValid = self::isPermissionCacheValid($user);
                    if ($cacheValid && $cacheBypassed) {
                        $page['user_use_cache'] = true;
                        $cacheBypassed = false;
                    }
                }
            }
        }

        $userRef = $user;

        $isAdmin = \function_exists('is_admin') ? (bool) \is_admin() : false;
        $isGuest = \function_exists('is_a_guest') ? (bool) \is_a_guest() : true;
        $requiredGuest = defined('ACCESS_GUEST') ? (int) constant('ACCESS_GUEST') : 1;
        $statusAuthorized = \function_exists('is_autorize_status')
            ? (bool) \is_autorize_status($requiredGuest)
            : true;

        $enabledHighRaw = $user['enabled_high'] ?? false;
        $enabledHigh = $isAdmin || Config::toBool($enabledHighRaw);

        $cacheVerified = !$cacheBypassed && $cacheValid;

        $principal = new AuthenticatedPrincipal(
            userId: isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : 0,
            isAdmin: $isAdmin,
            isGuest: $isGuest,
            statusAuthorized: $statusAuthorized,
            level: isset($user['level']) && is_numeric($user['level']) ? (int) $user['level'] : 0,
            enabledHigh: $enabledHigh,
            forbiddenCategories: isset($user['forbidden_categories']) && is_scalar($user['forbidden_categories'])
                ? (string) $user['forbidden_categories']
                : '',
            imageAccessType: isset($user['image_access_type']) && is_string($user['image_access_type'])
                ? $user['image_access_type']
                : 'NOT IN',
            imageAccessList: isset($user['image_access_list']) && is_scalar($user['image_access_list'])
                ? (string) $user['image_access_list']
                : '',
            permissionCacheVerified: $cacheVerified,
        );

        self::releaseSessionLock($isStateless, $hadSessionCookie ?? self::hasSessionCookie());

        return $principal;
    }

    /**
     * Backwards-compatible wrapper retained for callers/tests.
     *
     * @param array<mixed> $server
     * @param array<mixed> $userRef
     * @throws HttpException
     */
    public static function authenticateAndReleaseLock(array $server, array &$userRef = []): void
    {
        self::authenticate($server, $userRef);
    }

    public static function releaseSessionLock(bool $stateless = false, ?bool $hadSessionCookie = null): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $hasCookie = $hadSessionCookie ?? self::hasSessionCookie();

            if (!$hasCookie) {
                // Cookieless read-only guest/API/pshare hits must not mint orphan sessions or Set-Cookie headers.
                @session_destroy();
            } else {
                // SEC-011: Release lock without persisting accidental session mutations on read-only media requests.
                @session_abort();
            }
        }

        if (!headers_sent() && function_exists('header_remove')) {
            @header_remove('Set-Cookie');
        }
    }

    /**
     * @param array<mixed> $server
     * @param array<mixed> $user
     * @throws HttpException
     */
    private static function performStatelessAuth(
        array $server,
        array &$user,
        ?string $statelessAuthKey,
        bool $notifyUserInit,
    ): bool {
        $apiHeader = self::extractApiHeader($server);
        if ($apiHeader !== '') {
            if (strlen($apiHeader) > 256 || !self::isValidApiHeaderFormat($apiHeader)) {
                throw new HttpException(401, 'Invalid api_key');
            }
            self::loginWithKeyAndBuildUser($apiHeader, $user, $notifyUserInit);
            return true;
        }

        if ($statelessAuthKey !== null && $statelessAuthKey !== '') {
            if (preg_match(self::AUTH_PARAM_PATTERN, $statelessAuthKey) !== 1) {
                throw new HttpException(401, 'Invalid auth_key');
            }
            self::loginWithKeyAndBuildUser($statelessAuthKey, $user, $notifyUserInit);
            return true;
        }

        return false;
    }

    /**
     * @param array<mixed> $user
     * @throws HttpException
     */
    private static function loginWithKeyAndBuildUser(string $rawKey, array &$user, bool $notifyUserInit): void
    {
        if (!\function_exists('auth_key_login') || !\function_exists('build_user')) {
            throw new HttpException(401, 'API key authentication unavailable');
        }

        $escaped = \function_exists('pwg_db_real_escape_string')
            ? (string) \pwg_db_real_escape_string($rawKey)
            : addslashes($rawKey);

        $authenticated = (bool) \auth_key_login($escaped, true);
        if (!$authenticated) {
            throw new HttpException(401, 'Invalid api_key');
        }

        $userId = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : 0;
        if ($userId <= 0) {
            throw new HttpException(401, 'Invalid api_key');
        }

        $built = \build_user($userId, true);
        $user = $built !== [] ? $built : ['id' => $userId];
        if ($notifyUserInit && \function_exists('trigger_notify')) {
            \trigger_notify('user_init', $user);
        }
    }

    /**
     * @param array<mixed> $server
     */
    private static function extractApiHeader(array $server): string
    {
        if (!isset($server['HTTP_X_PIWIGO_API']) || !is_string($server['HTTP_X_PIWIGO_API'])) {
            return '';
        }
        return trim($server['HTTP_X_PIWIGO_API']);
    }

    private static function isValidApiHeaderFormat(string $header): bool
    {
        if (preg_match(self::API_KEY_PATTERN, $header) === 1) {
            return true;
        }
        // Allow printable ASCII key:secret pairs for test/custom providers while blocking control/SQL meta chars.
        return preg_match('/^[a-zA-Z0-9_-]{4,64}:[a-zA-Z0-9_-]{4,128}$/', $header) === 1;
    }

    private static function hasSessionCookie(): bool
    {
        if (self::$bootStateless) {
            return false;
        }
        $sessName = session_name();
        if ($sessName === false) {
            return false;
        }
        return in_array($sessName, self::$bootCookieNames, true) || isset($_COOKIE[$sessName]);
    }
}
