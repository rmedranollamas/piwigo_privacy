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

// 1. scrubBootstrapSuperglobals neutralizes act, auth, method, ato_*, REDIRECT_* and extracts stateless ?auth=
$get = ['act' => 'logout', 'auth' => 'notifkey1234567890abcdef123456', 'method' => 'pwg.test', 'ato_x' => '1', 'file' => 'a.jpg'];
$post = ['method' => 'pwg.post'];
$req = ['act' => 'logout', 'auth' => 'x', 'method' => 'y', 'ato_z' => '2'];
$cookie = ['pwg_id' => 'sess123'];
$server = ['REDIRECT_URL' => '/evil', 'REDIRECT_SCRIPT_NAME' => '/evil.php', 'REQUEST_URI' => '/upload/a.jpg'];

$boot = Authenticator::scrubBootstrapSuperglobals($get, $post, $req, $cookie, $server);
Assert::same('notifkey1234567890abcdef123456', $boot['statelessAuthKey']);
Assert::false($boot['hadSessionCookie']);
Assert::same([], $cookie);
Assert::false(isset($get['act'], $get['auth'], $get['method'], $get['ato_x'], $post['method'], $server['REDIRECT_URL'], $server['REDIRECT_SCRIPT_NAME']));
Assert::true(defined('PWG_API_KEY_REQUEST') && PWG_API_KEY_REQUEST === true);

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

// Invalid ?auth= key format rejects with 401
$badAuthRef = [];
Assert::exception(
    static fn () => Authenticator::authenticate([], $badAuthRef, 'bad!key', false),
    HttpException::class,
    'Invalid auth_key',
    401
);

// 4. SEC-001 guard: session user with page[user_use_cache]=false rebuilds build_user($uid, true)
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

// 7. Session lock release branches: stateless+cookie (session_abort), stateful cookieless (session_destroy), stateful+cookie (session_write_close)
@session_start();
Authenticator::releaseSessionLock(true, true);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

@session_start();
Authenticator::releaseSessionLock(false, false);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

@session_start();
Authenticator::releaseSessionLock(false, true);
Assert::notSame(PHP_SESSION_ACTIVE, session_status());

// Valid format key rejected by auth_key_login -> 401
$unknownKeyRef = [];
Assert::exception(
    static fn () => Authenticator::authenticate(['HTTP_X_PIWIGO_API' => 'unknown_key:unknown_secret_value'], $unknownKeyRef),
    HttpException::class,
    'Invalid api_key',
    401
);

