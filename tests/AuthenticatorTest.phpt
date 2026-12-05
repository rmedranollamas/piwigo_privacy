<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use PiwigoPrivacy\AuthenticatedPrincipal;
use PiwigoPrivacy\Authenticator;
use PiwigoPrivacy\HttpException;
use Tester\Assert;

define('ACCESS_GUEST', 1);

$GLOBALS['auth_mock'] = [
    'is_admin' => false,
    'is_guest' => true,
    'status_ok' => true,
    'build_calls' => [],
    'notify_calls' => [],
    'valid_keys' => [
        'pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567' => 1,
        'notifkey1234567890abcdef123456' => 7,
    ],
];

function is_admin(): bool { return (bool) $GLOBALS['auth_mock']['is_admin']; }
function is_a_guest(): bool { return (bool) $GLOBALS['auth_mock']['is_guest']; }
function is_autorize_status(int $lvl): bool { return (bool) $GLOBALS['auth_mock']['status_ok']; }
function pwg_db_real_escape_string(string $s): string { return addslashes($s); }
function trigger_notify(string $e, mixed ...$args): void { $GLOBALS['auth_mock']['notify_calls'][] = $e; }
function auth_key_login(string $key, bool $byHeader = false): bool
{
    if ($key === 'zero_uid_key:secret_value_1234') {
        $GLOBALS['user'] = [];
        return true;
    }
    $uid = $GLOBALS['auth_mock']['valid_keys'][$key] ?? null;
    if ($uid === null) {
        return false;
    }
    $GLOBALS['user'] = ['id' => $uid];
    $GLOBALS['auth_mock']['is_admin'] = ($uid === 1);
    $GLOBALS['auth_mock']['is_guest'] = false;
    return true;
}
function build_user(int $uid, bool $useCache = true): array
{
    $GLOBALS['auth_mock']['build_calls'][] = [$uid, $useCache];
    if ($uid === 1) {
        return [
            'id' => 1,
            'level' => 8,
            'enabled_high' => 'true',
            'forbidden_categories' => '',
            'image_access_type' => 'NOT IN',
            'image_access_list' => '',
        ];
    }
    return [
        'id' => $uid,
        'level' => 4,
        'enabled_high' => 'false',
        'forbidden_categories' => '10,11',
        'image_access_type' => 'IN',
        'image_access_list' => '42,43',
    ];
}

// 1. scrubBootstrapSuperglobals clears $_GET/$_POST/$_REQUEST completely, strips non-string/lang cookies, and extracts ?auth= (SEC-011)
$get = ['act' => 'logout', 'auth' => 'notifkey1234567890abcdef123456', 'method' => 'pwg.test', 'ato_x' => '1', 'file' => 'a.jpg', 'filter' => ['nested']];
$post = ['method' => 'pwg.post', 'extra' => 'body'];
$req = ['act' => 'logout', 'auth' => 'x', 'method' => 'y', 'ato_z' => '2', 'mobile' => '1'];
$cookie = ['pwg_id' => 'sess123'];
$server = ['REDIRECT_URL' => '/evil', 'REDIRECT_SCRIPT_NAME' => '/evil.php', 'REQUEST_URI' => '/upload/a.jpg'];

$boot = Authenticator::scrubBootstrapSuperglobals($get, $post, $req, $cookie, $server);
Assert::same('notifkey1234567890abcdef123456', $boot['statelessAuthKey']);
Assert::false($boot['hadSessionCookie']);
Assert::same([], $get);
Assert::same([], $post);
Assert::same([], $req);
Assert::same([], $cookie);
Assert::false(isset($server['REDIRECT_URL'], $server['REDIRECT_SCRIPT_NAME']));
Assert::true(defined('PWG_API_KEY_REQUEST') && PWG_API_KEY_REQUEST === true);

// SEC-011: Non-stateless scrub clears query/body superglobals and strips non-string & lang cookies while keeping valid pwg_id
$get2 = ['filter' => ['a'], 'mobile' => '1'];
$post2 = ['foo' => 'bar'];
$req2 = ['filter' => ['a']];
$cookie2 = [
    'pwg_id' => 'sess456',
    'pwg_remember' => ['array_dos_attempt'],
    'lang' => 'fr_FR',
    'LANG' => 'de_DE',
    0 => 'int_key',
    'custom_ok' => 'val',
];
$server2 = ['REQUEST_URI' => '/upload/a.jpg'];
$boot2 = Authenticator::scrubBootstrapSuperglobals($get2, $post2, $req2, $cookie2, $server2);
Assert::null($boot2['statelessAuthKey']);
Assert::true($boot2['hadSessionCookie']);
Assert::same([], $get2);
Assert::same([], $post2);
Assert::same([], $req2);
Assert::same(['pwg_id' => 'sess456', 'custom_ok' => 'val'], $cookie2);

// 2. prepareSessionHeaders sets empty cache limiter cleanly before session starts
Authenticator::prepareSessionHeaders();
Assert::same('', session_cache_limiter());

// 3. Early user_init authentication & principal construction (also when already early-authenticated)
$GLOBALS['user'] = [];
$GLOBALS['auth_mock']['notify_calls'] = [];
Authenticator::handleEarlyUserInit(
    ['HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567']
);
$userRef = $GLOBALS['user'];
$principal = Authenticator::authenticate(
    ['HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567'],
    $userRef
);
Assert::type(AuthenticatedPrincipal::class, $principal);
Assert::same(1, $principal->userId);
Assert::true($principal->isAdmin);
Assert::true($principal->enabledHigh);
Assert::same([], $GLOBALS['auth_mock']['notify_calls']); // Early user_init avoided duplicate user_init notify

// Early auth exception captured during user_init is rethrown during authenticate()
Authenticator::handleEarlyUserInit(['HTTP_X_PIWIGO_API' => 'pkid-bad:secret']);
$userRefErr = [];
Assert::exception(
    static fn () => Authenticator::authenticate(['HTTP_X_PIWIGO_API' => 'pkid-bad:secret'], $userRefErr),
    HttpException::class,
    'Invalid api_key',
    401
);

// Non-early stateless auth via ?auth= notification key fires trigger_notify('user_init')
$GLOBALS['user'] = [];
$GLOBALS['auth_mock']['notify_calls'] = [];
$userRefNotif = [];
$notifPrincipal = Authenticator::authenticate([], $userRefNotif, 'notifkey1234567890abcdef123456', false);
Assert::same(7, $notifPrincipal->userId);
Assert::same('10,11', $notifPrincipal->forbiddenCategories);
Assert::same(['user_init'], $GLOBALS['auth_mock']['notify_calls']);

// SEC-012: Piwigo 16 pkid-*:<secret> API key MUST be rejected when passed in ?auth= query param (header only!)
$apiInQueryRef = [];
Assert::exception(
    static fn () => Authenticator::authenticate(
        [],
        $apiInQueryRef,
        'pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567',
        false
    ),
    HttpException::class,
    'Invalid auth_key',
    401
);

// Invalid ?auth= key formats (wrong length / punctuation) reject with 401
foreach (['bad!key', str_repeat('a', 29), str_repeat('a', 31), 'notifkey1234567890_bcdef-23456'] as $badAuth) {
    $badAuthRef = [];
    Assert::exception(
        static fn () => Authenticator::authenticate([], $badAuthRef, $badAuth, false),
        HttpException::class,
        'Invalid auth_key',
        401
    );
}

// 4. SEC-001 / SEC-010 guard: user_use_cache=false, null forbidden_categories, and string need_update='true' rebuild cache
Assert::false(Authenticator::isPermissionCacheValid([]));
Assert::false(Authenticator::isPermissionCacheValid(['forbidden_categories' => null]));
Assert::false(Authenticator::isPermissionCacheValid(['forbidden_categories' => 123]));
Assert::false(Authenticator::isPermissionCacheValid(['forbidden_categories' => '', 'need_update' => 'true']));
Assert::false(Authenticator::isPermissionCacheValid(['forbidden_categories' => '', 'need_update' => true]));
Assert::false(Authenticator::isPermissionCacheValid(['forbidden_categories' => '', 'need_update' => null]));
Assert::true(Authenticator::isPermissionCacheValid(['forbidden_categories' => '', 'need_update' => 'false']));
Assert::true(Authenticator::isPermissionCacheValid(['forbidden_categories' => '10', 'need_update' => false]));
Assert::true(Authenticator::isPermissionCacheValid(['forbidden_categories' => '10']));

$GLOBALS['auth_mock']['build_calls'] = [];
$GLOBALS['auth_mock']['is_admin'] = false;
$GLOBALS['auth_mock']['is_guest'] = false;
$GLOBALS['page'] = ['user_use_cache' => false];
$GLOBALS['user'] = ['id' => 7, 'level' => 4, 'forbidden_categories' => ''];
$sessRef = $GLOBALS['user'];
$sessPrincipal = Authenticator::authenticate([], $sessRef, null, true);
Assert::same([[7, true]], $GLOBALS['auth_mock']['build_calls']);
Assert::same('10,11', $sessPrincipal->forbiddenCategories);
Assert::same('42,43', $sessPrincipal->imageAccessList);
Assert::true($sessPrincipal->permissionCacheVerified);
Assert::true($GLOBALS['page']['user_use_cache']);

// SEC-010: NULL forbidden_categories and string 'true' need_update both trigger rebuild (including on stateless requests!)
$GLOBALS['auth_mock']['build_calls'] = [];
$GLOBALS['page'] = ['user_use_cache' => true];
$GLOBALS['user'] = ['id' => 7, 'level' => 4, 'forbidden_categories' => null, 'need_update' => null];
$nullRef = $GLOBALS['user'];
$nullPrincipal = Authenticator::authenticate([], $nullRef, null, true);
Assert::same([[7, true]], $GLOBALS['auth_mock']['build_calls']);
Assert::true($nullPrincipal->permissionCacheVerified);

$GLOBALS['auth_mock']['build_calls'] = [];
$GLOBALS['user'] = ['id' => 7, 'level' => 4, 'forbidden_categories' => '', 'need_update' => 'true'];
$staleRef = $GLOBALS['user'];
$stalePrincipal = Authenticator::authenticate([], $staleRef, null, true);
Assert::same([[7, true]], $GLOBALS['auth_mock']['build_calls']);
Assert::true($stalePrincipal->permissionCacheVerified);

// SEC-010: Stateless request where user_use_cache=false also triggers rebuild
$GLOBALS['auth_mock']['build_calls'] = [];
$GLOBALS['page'] = ['user_use_cache' => false];
$GLOBALS['user'] = [];
$statelessRebuildRef = [];
$statelessRebuildPrincipal = Authenticator::authenticate([], $statelessRebuildRef, 'notifkey1234567890abcdef123456', false);
Assert::true($statelessRebuildPrincipal->permissionCacheVerified);
Assert::true($GLOBALS['page']['user_use_cache']);
Assert::same(2, count($GLOBALS['auth_mock']['build_calls'])); // 1 from login + 1 from user_use_cache=false check

// SEC-010: AuthenticatedPrincipal::hasEmptyAllowlist treats '', '0', and lists without positive IDs as empty
foreach (['', '   ', '0', '0, 0', '-5, abc, 0'] as $emptyCsv) {
    $p = new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', $emptyCsv, true);
    Assert::true($p->hasEmptyAllowlist(), 'Expected empty allowlist for: ' . $emptyCsv);
}
Assert::false((new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'IN', '0, 42', true))->hasEmptyAllowlist());
Assert::false((new AuthenticatedPrincipal(5, false, false, true, 4, false, '', 'NOT IN', '0', true))->hasEmptyAllowlist());
Assert::same([42, 7], AuthenticatedPrincipal::parsePositiveIntList('0, 42, -1, 7, 42, foo'));

// 5. Session lock release destroys cookieless session and cleans empty session file
ini_set('session.save_path', sys_get_temp_dir());
@session_start();
$sid = session_id();
Assert::same(PHP_SESSION_ACTIVE, session_status());
Authenticator::releaseSessionLock(true, false);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());
if ($sid !== '') {
    Assert::false(is_file(sys_get_temp_dir() . '/sess_' . $sid));
}

// 6. Backwards-compatible wrapper authenticateAndReleaseLock()
$GLOBALS['page'] = ['user_use_cache' => true];
$GLOBALS['user'] = ['id' => 7, 'level' => 4, 'forbidden_categories' => '10', 'image_access_type' => 'IN', 'image_access_list' => ''];
$compatRef = $GLOBALS['user'];
Authenticator::authenticateAndReleaseLock([], $compatRef);
Assert::same('10', $compatRef['forbidden_categories']);

// 7. SEC-011: releaseSessionLock uses session_abort() on cookied requests so session mutations are NOT persisted!
@session_start();
$persistSid = session_id();
$_SESSION['clean_key'] = 'original_value';
session_write_close();

session_id($persistSid);
@session_start();
$_SESSION['tampered_filter'] = 'injected';
Authenticator::releaseSessionLock(false, true);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

session_id($persistSid);
@session_start();
Assert::same('original_value', $_SESSION['clean_key'] ?? null);
Assert::false(isset($_SESSION['tampered_filter']));
@session_destroy();

// Remaining releaseSessionLock branches: stateless+cookie and stateful cookieless
@session_start();
Authenticator::releaseSessionLock(true, true);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

@session_start();
Authenticator::releaseSessionLock(false, false);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

// Valid format key rejected by auth_key_login -> 401
$unknownKeyRef = [];
Assert::exception(
    static fn () => Authenticator::authenticate(['HTTP_X_PIWIGO_API' => 'unknown_key:unknown_secret_value'], $unknownKeyRef),
    HttpException::class,
    'Invalid api_key',
    401
);

// auth_key_login returning true without populating positive user['id'] fails closed with 401
$GLOBALS['user'] = [];
$zeroUidRef = [];
Assert::exception(
    static fn () => Authenticator::authenticate(['HTTP_X_PIWIGO_API' => 'zero_uid_key:secret_value_1234'], $zeroUidRef),
    HttpException::class,
    'Invalid api_key',
    401
);

// Non-array global $user is initialized cleanly in handleEarlyUserInit()
$GLOBALS['user'] = null;
Authenticator::handleEarlyUserInit([]);
Assert::same([], $GLOBALS['user']);

// Stateless scrub sets $bootStateless=true so authenticate() with $hadSessionCookie=null destroys orphan session even if session_name cookie exists
$sGet = [];
$sPost = [];
$sReq = [];
$sessName = session_name();
$sCookie = $sessName !== false ? [$sessName => 'spoof_sid'] : [];
$sServer = ['HTTP_X_PIWIGO_API' => 'pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567'];
Authenticator::scrubBootstrapSuperglobals($sGet, $sPost, $sReq, $sCookie, $sServer);
@session_start();
$statelessNullCookieRef = [];
$statelessP = Authenticator::authenticate($sServer, $statelessNullCookieRef, null, null);
Assert::same(1, $statelessP->userId);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

// Subprocess verifying fail-closed 401 when auth_key_login/build_user are unavailable, and addslashes fallback when pwg_db_real_escape_string is absent
$autoloadAuth = var_export(realpath(__DIR__ . '/../include/autoload.php'), true);
$runAuthSub = static function (string $code): string {
    $script = tempnam(sys_get_temp_dir(), 'pwg_auth_sub_');
    Assert::type('string', $script);
    file_put_contents($script, "<?php\n" . $code);
    try {
        $cmd = [PHP_BINARY];
        $covOut = getenv('PWG_COV_OUT_DIR');
        $covPrepend = getenv('PWG_COV_PREPEND');
        if (is_string($covOut) && $covOut !== '' && is_string($covPrepend) && is_file($covPrepend)) {
            $cmd[] = '-d';
            $cmd[] = 'pcov.enabled=1';
            $cmd[] = '-d';
            $cmd[] = 'pcov.directory=' . realpath(__DIR__ . '/..');
            $cmd[] = '-d';
            $cmd[] = 'auto_prepend_file=' . $covPrepend;
        }
        $cmd[] = $script;
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $_ENV);
        Assert::type('resource', $proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::same(0, proc_close($proc), $err);
        return $out;
    } finally {
        @unlink($script);
    }
};

$noAuthFnOut = $runAuthSub(
    'require ' . $autoloadAuth . '; '
    . '$u = []; '
    . 'try { PiwigoPrivacy\Authenticator::authenticate(["HTTP_X_PIWIGO_API" => "pkid-20261116-abcdef12345678901234:0123456789abcdef0123456789abcdef01234567"], $u); } '
    . 'catch (PiwigoPrivacy\HttpException $e) { echo $e->statusCode . ":" . $e->getMessage(); }'
);
Assert::same('401:API key authentication unavailable', $noAuthFnOut);

$addslashesOut = $runAuthSub(
    'require ' . $autoloadAuth . '; '
    . 'function auth_key_login(string $k, bool $b = false): bool { $GLOBALS["user"] = ["id" => 9]; return true; } '
    . 'function build_user(int $id, bool $c = true): array { return ["id" => $id, "level" => 1, "forbidden_categories" => "", "enabled_high" => "false"]; } '
    . '$u = []; '
    . '$p = PiwigoPrivacy\Authenticator::authenticate(["HTTP_X_PIWIGO_API" => "test_key:test_secret_1234"], $u); '
    . 'echo $p->userId;'
);
Assert::same('9', $addslashesOut);
