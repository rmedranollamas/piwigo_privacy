<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Tester\Assert;

define('PWG_PRIVACY_TESTING', true);
define('ACCESS_ADMINISTRATOR', 3);
define('ACCESS_GUEST', 1);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
define('PHPWG_VERSION', '16.5.0');

$root = create_test_temp_dir('pwg_priv_perim_');
mkdir($root . '/upload', 0755, true);
define('PHPWG_ROOT_PATH', $root . '/');

$GLOBALS['pwg_event_handlers'] = [];
$GLOBALS['conf'] = [
    'piwigo_privacy_mode' => 'nginx',
    'piwigo_privacy_redirect_header' => 'X-Accel-Redirect',
    'derivative_url_style' => 0,
    'data_location' => '_data/',
];
$GLOBALS['page'] = ['section' => 'categories'];
$GLOBALS['user'] = ['id' => 1, 'level' => 8, 'enabled_high' => 'true'];
$GLOBALS['pwg_loaded_plugins'] = ['piwigo_privacy' => ['id' => 'piwigo_privacy', 'version' => '2.0.0']];
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/piwigo/';

class Template
{
    /** @var array<string, mixed> */
    public array $vars = [];
    /** @var array<string, string> */
    public array $files = [];

    /**
     * @param string|array<string, mixed> $tpl_var
     */
    public function assign($tpl_var, mixed $value = null): void
    {
        if (is_array($tpl_var)) {
            $this->vars = array_merge($this->vars, $tpl_var);
        } else {
            $this->vars[(string) $tpl_var] = $value;
        }
    }

    public function set_filename(string $handle, string $filename): bool
    {
        $this->files[$handle] = $filename;
        return true;
    }

    public function assign_var_from_handle(string $varname, string $handle): void
    {
        $this->vars[$varname] = $this->files[$handle] ?? '';
    }
}

class pwg_image
{
    public static function get_library(?string $library = null, ?string $ext = null): string|false
    {
        return 'gd';
    }
}

function check_status(int $lvl): void {}
function add_event_handler(string $event, callable|string $func, int $priority = 50): bool
{
    $GLOBALS['pwg_event_handlers'][$event][$priority][] = $func;
    return true;
}
function get_absolute_root_url(bool $with_scheme = true): string
{
    return (string) $GLOBALS['test_abs_root_url'];
}

require_once __DIR__ . '/../main.inc.php';

$pluginRoot = __DIR__ . '/..';

// -----------------------------------------------------------------------------
// 1. SEC-009 & SEC-021: admin.php subfolder PWG_PRIVACY_ROOT_URL & PWG_PRIVACY_DEFAULT_REDIRECT
// -----------------------------------------------------------------------------

// Subfolder install without piwigo_privacy_base_path resolves from get_absolute_root_url(false)
$template = new Template();
$_SERVER['SCRIPT_NAME'] = '/piwigo/admin.php';
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/piwigo/';
require $pluginRoot . '/admin.php';
Assert::same('/piwigo/', $template->vars['PWG_PRIVACY_ROOT_URL']);
Assert::false($template->vars['PWG_PRIVACY_DEFAULT_REDIRECT']);

// Deep subfolder without trailing slash normalizes cleanly
$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com/apps/piwigo';
require $pluginRoot . '/admin.php';
Assert::same('/apps/piwigo/', $template->vars['PWG_PRIVACY_ROOT_URL']);

// Root install with trailing slash resolves to '/'
$template = new Template();
$_SERVER['SCRIPT_NAME'] = '/admin.php';
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

// Root install with no path component in get_absolute_root_url(false) resolves to '/'
$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

// Plugin-directory URL from get_absolute_root_url(false) is ignored so root does not become /plugins/.../
$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com/plugins/piwigo_privacy/';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

// Explicit piwigo_privacy_base_path overrides get_absolute_root_url(false), and default_redirect=true propagates
$template = new Template();
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/ignored/';
$GLOBALS['conf']['piwigo_privacy_base_path'] = '/custom-sub/';
$GLOBALS['conf']['piwigo_privacy_default_redirect'] = true;
require $pluginRoot . '/admin.php';
Assert::same('/custom-sub/', $template->vars['PWG_PRIVACY_ROOT_URL']);
Assert::true($template->vars['PWG_PRIVACY_DEFAULT_REDIRECT']);

unset($GLOBALS['conf']['piwigo_privacy_base_path'], $GLOBALS['conf']['piwigo_privacy_default_redirect'], $_SERVER['SCRIPT_NAME']);

// -----------------------------------------------------------------------------
// 2. SEC-007 & SEC-021: admin.tpl warning banner and hardened perimeter probes
// -----------------------------------------------------------------------------

$adminTpl = file_get_contents($pluginRoot . '/admin.tpl');
Assert::type('string', $adminTpl);

// SEC-007: MODE_PHP banner warns operators to block /i.php and /i in addition to media dirs
Assert::contains('<code>/upload/</code>', $adminTpl);
Assert::contains('<code>/galleries/</code>', $adminTpl);
Assert::contains('<code>/_data/i/</code>', $adminTpl);
Assert::contains('<code>/i.php</code>', $adminTpl);
Assert::contains('<code>/i</code>', $adminTpl);

// SEC-021: Button passes default_redirect and internal_prefix cleanly
Assert::contains('data-default-redirect="{if $PWG_PRIVACY_DEFAULT_REDIRECT}1{else}0{/if}"', $adminTpl);
Assert::contains('data-internal-prefix="{$PWG_PRIVACY_INTERNAL_PREFIX|escape:\'html\'}"', $adminTpl);

// SEC-021: Authenticated probe expects [403] (never [404]), honors defaultRedirect, checks Vary + private + nosniff
Assert::notContains("path: 'upload/nonexistent-probe.jpg', allowedStatuses: [404]", $adminTpl);
Assert::contains("path: 'upload/nonexistent-probe.jpg', allowedStatuses: [403], allowRedirect: defaultRedirect, credentials: 'same-origin', requirePrivateHeaders: true", $adminTpl);
Assert::contains("res.headers.get('Vary')", $adminTpl);
Assert::contains("!vary.includes('x-piwigo-api')", $adminTpl);
Assert::contains("!cc.includes('private')", $adminTpl);
Assert::contains("nosniff !== 'nosniff'", $adminTpl);

// SEC-021: Expanded probes cover /galleries/, /_data/i/, internal prefix (404), and include/Config.php (403)
Assert::contains("path: 'galleries/nonexistent-probe.jpg'", $adminTpl);
Assert::contains("path: '_data/i/upload/nonexistent-probe-th.jpg'", $adminTpl);
Assert::contains("url: internalPrefix + 'upload/probe.jpg', allowedStatuses: [404]", $adminTpl);
Assert::contains("'/include/Config.php', allowedStatuses: [403]", $adminTpl);
Assert::notContains('allowRedirect: true', $adminTpl);

// -----------------------------------------------------------------------------
// 3. SEC-008, SEC-009, SEC-022..SEC-025, SEC-037: piwigo-nginx-site hardening & CI E2E anchors
// -----------------------------------------------------------------------------

$nginxConf = file_get_contents($pluginRoot . '/piwigo-nginx-site');
Assert::type('string', $nginxConf);

$activeLines = array_values(array_filter(
    preg_split('/\R/', $nginxConf) ?: [],
    static fn (string $line): bool => !preg_match('/^\s*(?:#|$)/', $line)
));
$activeConf = implode("\n", $activeLines);

// CI E2E sed anchors MUST remain intact and `# Standard Piwigo PHP execution` must appear exactly once
Assert::contains("\tlisten 80;", $activeConf);
Assert::contains("\tlisten [::]:80;", $activeConf);
Assert::contains('unix:/run/php-fpm/www.sock', $activeConf);
Assert::same(1, substr_count($nginxConf, '# Standard Piwigo PHP execution'));

// http{}-only directives MUST NEVER appear uncommented inside server{}
Assert::same(0, preg_match('/^\s*(?:log_format|limit_req_zone|map)\b/m', $activeConf));

// Commented production templates exist: redacted log_format (SEC-024), limit_req_zone (SEC-037),
// TLS 1.2/1.3 + HTTP->HTTPS redirect + default_server 444 (SEC-023), external upload alias (SEC-025)
Assert::contains('log_format piwigo_redacted', $nginxConf);
Assert::contains('limit_req_zone $binary_remote_addr zone=pwg_media', $nginxConf);
Assert::contains('ssl_protocols       TLSv1.2 TLSv1.3;', $nginxConf);
Assert::contains('return 301 https://$host$request_uri;', $nginxConf);
Assert::contains('return 444;', $nginxConf);
Assert::contains('location ^~ /_pwg_priv_ext/upload/', $nginxConf);

// SEC-022: merge_slashes on; and dedicated = / ^~ locations for /i.php and /i
Assert::contains('merge_slashes on;', $activeConf);
Assert::contains('location = /i.php {', $activeConf);
Assert::contains('location ^~ /i.php/ {', $activeConf);
Assert::contains('location = /i {', $activeConf);
Assert::contains('location ^~ /i/ {', $activeConf);

// SEC-023: server_tokens off, fastcgi_hide_header, HTTP_PROXY scrubbing, baseline headers + default.png
Assert::contains('server_tokens off;', $activeConf);
Assert::contains('fastcgi_hide_header X-Powered-By;', $activeConf);
Assert::contains('fastcgi_param HTTP_PROXY      "";', $activeConf);
Assert::contains('add_header X-Content-Type-Options "nosniff" always;', $activeConf);
Assert::contains('add_header X-Frame-Options "SAMEORIGIN" always;', $activeConf);
Assert::contains('add_header Referrer-Policy "same-origin" always;', $activeConf);

// SEC-008: Case-insensitive directory fallback lockdown, plugin lockdown (~*), and PHP handler (~*)
Assert::contains('location ~* ^/(?:(?:local|install|include|tools|doc|template-extension)(?:/|$)|_data(?:/(?!combined/|i/)|$)) {', $activeConf);
Assert::contains('location ~* ^/plugins/piwigo_privacy/(?!get\.php$|default\.png$) {', $activeConf);
Assert::contains('location ~* [^/]\.php(?:/|$) {', $activeConf);

// Validate SEC-008 case-insensitive directory lockdown regex behavior directly
$ciDirPattern = '#^/(?:(?:local|install|include|tools|doc|template-extension)(?:/|$)|_data(?:/(?!combined/|i/)|$))#i';
Assert::same(1, preg_match($ciDirPattern, '/Local/config/database.inc.php'));
Assert::same(1, preg_match($ciDirPattern, '/_Data/logs/test.txt'));
Assert::same(1, preg_match($ciDirPattern, '/_Data/templates_c/evil.php'));
Assert::same(1, preg_match($ciDirPattern, '/Install/db.php'));
Assert::same(0, preg_match($ciDirPattern, '/_Data/i/upload/2026/a-me.jpg'));
Assert::same(0, preg_match($ciDirPattern, '/_Data/combined/app.css'));

// SEC-037: open_file_cache off, gzip off + Content-Encoding in /_pwg_priv/*, tightened dotfiles,
// install/upgrade deny, broadened /admin/*.php deny, archive/log/script artifact extensions,
// limit_except GET HEAD + 1k body limit on media routes (NOT on standard PHP block), Trac #321 $path_info
Assert::same(3, substr_count($activeConf, 'open_file_cache off;'));
Assert::same(3, substr_count($activeConf, 'gzip off;'));
Assert::same(3, substr_count($activeConf, 'add_header Content-Encoding $upstream_http_content_encoding always;'));
Assert::contains('location ~ /\. {', $activeConf);
Assert::notContains('well-known/)', $activeConf);
Assert::contains('location ~* ^/(?:install|upgrade|upgrade_feed)\.php(?:/|$) {', $activeConf);
Assert::contains('location ~* ^/(?:plugins|themes|language|admin|_data)/.*\.php(?:/|$) {', $activeConf);
Assert::same(0, preg_match('#^/(?:plugins|themes|language|admin|_data)/.*\.php(?:/|$)#i', '/admin.php'));
Assert::same(1, preg_match('#^/(?:plugins|themes|language|admin|_data)/.*\.php(?:/|$)#i', '/admin/configuration.php'));
Assert::contains('|log|ini|sh|gz|bz2|zst|tgz)', $activeConf);
Assert::contains('limit_except GET HEAD { deny all; }', $activeConf);
Assert::contains('client_max_body_size 1k;', $activeConf);
Assert::contains('set $path_info $fastcgi_path_info;', $activeConf);
Assert::contains('fastcgi_param PATH_INFO       $path_info;', $activeConf);

// Ensure standard PHP execution block does NOT restrict POST (ws.php requires POST)
$phpBlockPos = strpos($activeConf, 'location ~* [^/]\.php(?:/|$) {');
Assert::true($phpBlockPos !== false);
$phpBlock = substr($activeConf, (int) $phpBlockPos);
Assert::notContains('limit_except', $phpBlock);
Assert::notContains('client_max_body_size 1k', $phpBlock);

// SEC-025: All 4 hardcoded /plugins/piwigo_privacy/ references explicitly annotated
Assert::contains('PLUGIN-DIR [1/4]', $nginxConf);
Assert::contains('PLUGIN-DIR [2/4]', $nginxConf);
Assert::contains('PLUGIN-DIR [3/4]', $nginxConf);
Assert::contains('PLUGIN-DIR [4/4]', $nginxConf);

// -----------------------------------------------------------------------------
// 4. SEC-026: Plugin-root .htaccess permits ONLY get.php and default.png (Apache 2.2 + 2.4)
// -----------------------------------------------------------------------------

$rootHtaccess = file_get_contents($pluginRoot . '/.htaccess');
Assert::type('string', $rootHtaccess);
Assert::contains('<IfModule mod_authz_core.c>', $rootHtaccess);
Assert::contains('Require all denied', $rootHtaccess);
Assert::contains('<IfModule !mod_authz_core.c>', $rootHtaccess);
Assert::contains('Order deny,allow', $rootHtaccess);
Assert::contains('Deny from all', $rootHtaccess);

Assert::same(1, preg_match('/<FilesMatch\s+"([^"]+)">/', $rootHtaccess, $htMatch));
$denyRegex = '#' . $htMatch[1] . '#';

// Allowed plugin-root files
Assert::same(0, preg_match($denyRegex, 'get.php'));
Assert::same(0, preg_match($denyRegex, 'default.png'));

// Denied plugin-root files (negative security regressions)
foreach ([
    '',
    'piwigo-nginx-site',
    'admin.tpl',
    'admin.php',
    'main.inc.php',
    'maintain.class.php',
    'README.md',
    'CHANGELOG.md',
    'composer.json',
    'phpstan.neon.dist',
    '.htaccess',
    'GET.PHP',
    'get.php.bak',
    'default.png.jpg',
    'myget.php',
] as $deniedFile) {
    Assert::same(1, preg_match($denyRegex, $deniedFile), "Expected .htaccess to deny {$deniedFile}");
}

// -----------------------------------------------------------------------------
// 5. SEC-007, SEC-024, SEC-025, INFO-001, INFO-002 & Runtime Baseline in README.md
// -----------------------------------------------------------------------------

$readme = file_get_contents($pluginRoot . '/README.md');
Assert::type('string', $readme);
Assert::contains('Piwigo >= 16.5.0', $readme);
Assert::contains('2026-12-31', $readme);
Assert::contains('<LocationMatch', $readme);
Assert::contains('AllowOverride', $readme);
Assert::contains('piwigo_redacted', $readme);
Assert::contains('piwigo_privacy_debug', $readme);
Assert::contains('/_pwg_priv_ext/upload/', $readme);
Assert::contains('PLUGIN-DIR [1/4]', $readme);
Assert::contains('enabled_high', $readme);
Assert::contains('mount --bind', $readme);
Assert::contains('#custom-paths-subfolders-symlinks--log-redaction', $readme);
Assert::contains('## Custom Paths, Subfolders, Symlinks & Log Redaction', $readme);

// Validate SEC-007 Apache <LocationMatch> directory/media regex extracted directly from README.md
Assert::same(1, preg_match('/<LocationMatch "(\(\?i\)\^\/[^"]*upload[^"]*)">/', $readme, $lmDirMatch));
$apacheDirRegex = '#' . $lmDirMatch[1] . '#';
foreach ([
    '/_data/i/upload/2026/a-me.jpg',
    '/_data/logs/test.txt',
    '/_data/templates_c/a.php',
    '/_data/cache/entry',
    '/_data/combined/evil.php',
    '/_data/combined/',
    '/_data',
    '/_data/',
    '/_Data/LOGS/test.txt',
    '/upload/2026/a.jpg',
    '/Upload/2026/a.jpg',
    '/galleries/a.jpg',
    '/local/config/database.inc.php',
] as $blockedPath) {
    Assert::same(1, preg_match($apacheDirRegex, $blockedPath), "Apache LocationMatch must deny {$blockedPath}");
}
foreach ([
    '/_data/combined/app.css',
    '/_data/combined/app.js',
    '/plugins/piwigo_privacy/get.php',
    '/index.php',
] as $allowedPath) {
    Assert::same(0, preg_match($apacheDirRegex, $allowedPath), "Apache LocationMatch must allow {$allowedPath}");
}

// Validate SEC-007 Apache <LocationMatch> i.php / /i / install / upgrade regex
Assert::same(1, preg_match('/<LocationMatch "(\(\?i\)\^\/[^"]*install\\\.php[^"]*)">/', $readme, $lmScriptMatch));
$apacheScriptRegex = '#' . $lmScriptMatch[1] . '#';
foreach (['/i.php', '/i.php/upload/a.jpg', '/I.PHP', '/i', '/i/upload/a.jpg', '/install.php', '/upgrade.php', '/upgrade_feed.php'] as $blockedScript) {
    Assert::same(1, preg_match($apacheScriptRegex, $blockedScript), "Apache script LocationMatch must deny {$blockedScript}");
}
foreach (['/index.php', '/identification.php', '/plugins/piwigo_privacy/get.php'] as $allowedScript) {
    Assert::same(0, preg_match($apacheScriptRegex, $allowedScript), "Apache script LocationMatch must allow {$allowedScript}");
}

// Validate SEC-007 Apache webroot .htaccess RewriteRule parity extracted directly from README.md
Assert::same(1, preg_match('/RewriteRule\s+(\^[^\s]*upload[^\s]*)\s+-\s+\[F,L,NC\]/', $readme, $rwDirMatch));
$rewriteDirRegex = '#' . $rwDirMatch[1] . '#i';
foreach ([
    '_data/i/upload/2026/a-me.jpg',
    '_data/logs/test.txt',
    '_data/templates_c/a.php',
    '_data/cache/entry',
    '_data/combined/evil.php',
    '_data',
    '_data/',
    'upload/2026/a.jpg',
    'galleries/a.jpg',
    'local/config/database.inc.php',
] as $blockedRel) {
    Assert::same(1, preg_match($rewriteDirRegex, $blockedRel), "Apache RewriteRule must deny {$blockedRel}");
}
foreach (['_data/combined/app.css', '_data/combined/app.js', 'plugins/piwigo_privacy/get.php', 'index.php'] as $allowedRel) {
    Assert::same(0, preg_match($rewriteDirRegex, $allowedRel), "Apache RewriteRule must allow {$allowedRel}");
}
