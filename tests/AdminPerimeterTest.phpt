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

$template = new Template();
$_SERVER['SCRIPT_NAME'] = '/piwigo/admin.php';
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/piwigo/';
require $pluginRoot . '/admin.php';
Assert::same('/piwigo/', $template->vars['PWG_PRIVACY_ROOT_URL']);
Assert::false($template->vars['PWG_PRIVACY_DEFAULT_REDIRECT']);

$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com/apps/piwigo';
require $pluginRoot . '/admin.php';
Assert::same('/apps/piwigo/', $template->vars['PWG_PRIVACY_ROOT_URL']);

$template = new Template();
$_SERVER['SCRIPT_NAME'] = '/admin.php';
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

$template = new Template();
$GLOBALS['test_abs_root_url'] = 'https://gallery.example.com/plugins/piwigo_privacy/';
require $pluginRoot . '/admin.php';
Assert::same('/', $template->vars['PWG_PRIVACY_ROOT_URL']);

$template = new Template();
$GLOBALS['test_abs_root_url'] = '//gallery.example.com/ignored/';
$GLOBALS['conf']['piwigo_privacy_base_path'] = '/custom-sub/';
$GLOBALS['conf']['piwigo_privacy_default_redirect'] = true;
require $pluginRoot . '/admin.php';
Assert::same('/custom-sub/', $template->vars['PWG_PRIVACY_ROOT_URL']);
Assert::true($template->vars['PWG_PRIVACY_DEFAULT_REDIRECT']);

unset($GLOBALS['conf']['piwigo_privacy_base_path'], $GLOBALS['conf']['piwigo_privacy_default_redirect'], $_SERVER['SCRIPT_NAME']);

// -----------------------------------------------------------------------------
// 2. SEC-007 & SEC-021: Semantic rendering & behavioral JS probe verification for admin.tpl
// -----------------------------------------------------------------------------

$adminTpl = file_get_contents($pluginRoot . '/admin.tpl');
Assert::type('string', $adminTpl);

/**
 * Renders admin.tpl Smarty conditionals and escaped variables from admin.php $template->vars.
 *
 * @param array<string, mixed> $vars
 */
$renderAdminTpl = static function (string $tpl, array $vars): string {
    $rendered = preg_replace_callback(
        '/\{if \$PWG_PRIVACY_IS_PHP_MODE\}(.*?)\{\/if\}/s',
        static fn (array $m): string => !empty($vars['PWG_PRIVACY_IS_PHP_MODE']) ? $m[1] : '',
        $tpl
    ) ?? $tpl;
    $rendered = preg_replace_callback(
        '/\{if \$PWG_PRIVACY_DEFAULT_REDIRECT\}1\{else\}0\{\/if\}/',
        static fn (): string => !empty($vars['PWG_PRIVACY_DEFAULT_REDIRECT']) ? '1' : '0',
        $rendered
    ) ?? $rendered;
    $rendered = preg_replace_callback(
        '/\{\$([A-Z0-9_]+)(\|escape:\'html\')?\}/',
        static function (array $m) use ($vars): string {
            $val = (string) ($vars[$m[1]] ?? '');
            return isset($m[2]) && $m[2] !== '' ? htmlspecialchars($val, ENT_QUOTES, 'UTF-8') : $val;
        },
        $rendered
    ) ?? $rendered;
    return $rendered;
};

// 2a. MODE_PHP renders warning banner covering all protected media & derivative endpoints; MODE_NGINX hides it
$savedMode = $GLOBALS['conf']['piwigo_privacy_mode'];
$savedHeader = $GLOBALS['conf']['piwigo_privacy_redirect_header'];
$GLOBALS['conf']['piwigo_privacy_mode'] = 'php';
unset($GLOBALS['conf']['piwigo_privacy_redirect_header']);
$tplPhp = new Template();
require $pluginRoot . '/admin.php';
$renderedPhpHtml = $renderAdminTpl($adminTpl, $tplPhp->vars);
foreach (['/upload/', '/galleries/', '/_data/i/', '/i.php', '/i', 'X-Accel-Redirect'] as $protectedEndpoint) {
    Assert::contains($protectedEndpoint, $renderedPhpHtml);
}

$GLOBALS['conf']['piwigo_privacy_mode'] = 'nginx';
$GLOBALS['conf']['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';
$tplNginx = new Template();
require $pluginRoot . '/admin.php';
$renderedNginxHtml = $renderAdminTpl($adminTpl, $tplNginx->vars);
Assert::notContains('Standalone PHP Streaming Mode Active', $renderedNginxHtml);
$GLOBALS['conf']['piwigo_privacy_mode'] = $savedMode;
$GLOBALS['conf']['piwigo_privacy_redirect_header'] = $savedHeader;

// Verify button attributes HTML-escape special chars safely
$escapedHtml = $renderAdminTpl($adminTpl, array_merge($tplNginx->vars, [
    'PWG_PRIVACY_ROOT_URL' => '/sub"/',
    'PWG_PRIVACY_PLUGIN_DIR' => 'piwigo<script>',
    'PWG_PRIVACY_INTERNAL_PREFIX' => '/_pwg"priv/',
    'PWG_PRIVACY_DEFAULT_REDIRECT' => true,
]));
Assert::contains('data-root="/sub&quot;/"', $escapedHtml);
Assert::contains('data-plugin-dir="piwigo&lt;script&gt;"', $escapedHtml);
Assert::contains('data-internal-prefix="/_pwg&quot;priv/"', $escapedHtml);
Assert::contains('data-default-redirect="1"', $escapedHtml);

// 2b. Execute the embedded <script> in Node.js (when available) against a simulated DOM & fetch() to verify actual probe behavior,
//     with a PHP semantic fallback for minimal PHP-only CI runners without Node.
Assert::same(1, preg_match('/<script>(.*?)<\/script>/s', $adminTpl, $jsMatch));
$probeScript = $jsMatch[1];

$nodeCheckProc = @proc_open(['node', '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $nodeCheckPipes);
$hasNode = false;
if (is_resource($nodeCheckProc)) {
    stream_get_contents($nodeCheckPipes[1]);
    stream_get_contents($nodeCheckPipes[2]);
    fclose($nodeCheckPipes[1]);
    fclose($nodeCheckPipes[2]);
    $hasNode = (proc_close($nodeCheckProc) === 0);
}

if ($hasNode) {
    $runProbeJs = static function (array $btnAttrs, array $scenario) use ($probeScript, $root): array {
        $scriptBody = $probeScript;
        $harness = <<<'JS'
const btnAttrs = __BTN_ATTRS__;
const scenario = __SCENARIO__;
const resultsEl = { _children: [], textContent: '', innerHTML: '', appendChild(el) { this._children.push(el); } };
let clickHandler = null;
const btnEl = {
  getAttribute(name) { return Object.prototype.hasOwnProperty.call(btnAttrs, name) ? btnAttrs[name] : null; },
  addEventListener(ev, fn) { if (ev === 'click') clickHandler = fn; },
};
globalThis.document = {
  getElementById(id) {
    if (id === 'pwg-privacy-run-probes') return btnEl;
    if (id === 'pwg-privacy-probe-results') return resultsEl;
    return null;
  },
  createElement(tag) {
    return { tag, style: {}, children: [], textContent: '', appendChild(c) { this.children.push(c); } };
  },
};
const fetchCalls = [];
globalThis.fetch = async function (url, opts) {
  fetchCalls.push({ url, opts });
  const key = (opts && opts.credentials ? opts.credentials : '') + ' ' + url;
  const resp = scenario[key] || scenario[url] || { status: 403, type: 'basic', headers: {} };
  const hdrMap = {};
  for (const [k, v] of Object.entries(resp.headers || {})) {
    hdrMap[k.toLowerCase()] = String(v);
  }
  return {
    status: resp.status ?? 0,
    type: resp.type ?? 'basic',
    headers: { get(n) { return Object.prototype.hasOwnProperty.call(hdrMap, n.toLowerCase()) ? hdrMap[n.toLowerCase()] : null; } },
  };
};
__PROBE_SCRIPT__
(async () => {
  if (!clickHandler) throw new Error('click handler not registered');
  await clickHandler();
  const list = resultsEl._children[0];
  const items = list ? list.children.map((li) => li.textContent) : [];
  process.stdout.write(JSON.stringify({ fetchCalls, items }));
})();
JS;
        $code = str_replace(
            ['__BTN_ATTRS__', '__SCENARIO__', '__PROBE_SCRIPT__'],
            [json_encode($btnAttrs, JSON_THROW_ON_ERROR), json_encode($scenario, JSON_THROW_ON_ERROR), $scriptBody],
            $harness
        );
        $tmpJs = $root . '/pwg_probe_' . bin2hex(random_bytes(4)) . '.js';
        file_put_contents($tmpJs, $code);
        try {
            $proc = proc_open(['node', $tmpJs], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            Assert::type('resource', $proc);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            Assert::same(0, proc_close($proc), $err);
            $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
            Assert::type('array', $decoded);
            return $decoded;
        } finally {
            @unlink($tmpJs);
        }
    };

    $secHeaders = [
        'Cache-Control' => 'private, no-store',
        'Vary' => 'Cookie, X-PIWIGO-API',
        'X-Content-Type-Options' => 'nosniff',
    ];
    $goodScenario = [
        'omit /piwigo/local/config/database.inc.php' => ['status' => 403],
        'omit /piwigo/_data/logs/' => ['status' => 403],
        'omit /piwigo/admin/include/functions.php/info' => ['status' => 403],
        'omit /piwigo/plugins/piwigo_privacy/piwigo-nginx-site' => ['status' => 403],
        'omit /piwigo/plugins/piwigo_privacy/include/Config.php' => ['status' => 403],
        'omit /piwigo/plugins/piwigo_privacy/get.php' => ['status' => 400, 'headers' => $secHeaders],
        'omit /_pwg_priv/upload/probe.jpg' => ['status' => 404],
        'omit /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403],
        'omit /piwigo/galleries/nonexistent-probe.jpg' => ['status' => 403],
        'omit /piwigo/_data/i/upload/nonexistent-probe-th.jpg' => ['status' => 403],
        'omit /piwigo/i.php?/upload/nonexistent-probe-th.jpg' => ['status' => 403],
        'same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => $secHeaders],
    ];
    $goodOut = $runProbeJs([
        'data-root' => '/piwigo/',
        'data-plugin-dir' => 'piwigo_privacy',
        'data-internal-prefix' => '/_pwg_priv/',
        'data-default-redirect' => '0',
    ], $goodScenario);

    Assert::count(12, $goodOut['items']);
    foreach ($goodOut['items'] as $line) {
        Assert::true(str_starts_with($line, '[PASS] '), "Expected PASS, got: {$line}");
    }
    foreach ($goodOut['fetchCalls'] as $call) {
        Assert::same('manual', $call['opts']['redirect'] ?? null);
        Assert::same('GET', $call['opts']['method'] ?? null);
    }

    $dupNosniffScenario = array_merge($goodScenario, [
        'omit /piwigo/plugins/piwigo_privacy/get.php' => ['status' => 400, 'headers' => ['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, X-PIWIGO-API', 'X-Content-Type-Options' => 'nosniff, nosniff']],
        'same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => ['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, X-PIWIGO-API', 'X-Content-Type-Options' => 'nosniff, nosniff']],
    ]);
    $dupNosniffOut = $runProbeJs([
        'data-root' => '/piwigo/',
        'data-plugin-dir' => 'piwigo_privacy',
        'data-internal-prefix' => '/_pwg_priv/',
        'data-default-redirect' => '0',
    ], $dupNosniffScenario);
    Assert::true(str_starts_with($dupNosniffOut['items'][5], '[PASS] '), 'Expected duplicate nosniff to PASS on get.php, got: ' . $dupNosniffOut['items'][5]);
    Assert::true(str_starts_with($dupNosniffOut['items'][11], '[PASS] '), 'Expected duplicate nosniff to PASS on auth /upload/, got: ' . $dupNosniffOut['items'][11]);

    $badScenarios = [
        'auth_404' => ['same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 404, 'headers' => $secHeaders]],
        'auth_missing_vary' => ['same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => ['Cache-Control' => 'private', 'Vary' => 'Cookie', 'X-Content-Type-Options' => 'nosniff']]],
        'auth_public_cc' => ['same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => ['Cache-Control' => 'public', 'Vary' => 'X-PIWIGO-API', 'X-Content-Type-Options' => 'nosniff']]],
        'auth_missing_nosniff' => ['same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => ['Cache-Control' => 'private', 'Vary' => 'X-PIWIGO-API']]],
        'auth_invalid_nosniff' => ['same-origin /piwigo/upload/nonexistent-probe.jpg' => ['status' => 403, 'headers' => ['Cache-Control' => 'private', 'Vary' => 'X-PIWIGO-API', 'X-Content-Type-Options' => 'nosniff, invalid']]],
    ];
    foreach ($badScenarios as $label => $override) {
        $res = $runProbeJs([
            'data-root' => '/piwigo/',
            'data-plugin-dir' => 'piwigo_privacy',
            'data-internal-prefix' => '//evil.com/leak/',
            'data-default-redirect' => '0',
        ], array_merge($goodScenario, $override));
        $authItem = $res['items'][count($res['items']) - 1];
        Assert::true(str_starts_with($authItem, '[WARN] '), "Expected WARN for {$label}, got: {$authItem}");
        if ($label === 'auth_invalid_nosniff') {
            Assert::contains('X-Content-Type-Options: nosniff', $authItem);
        }
        $urls = array_column($res['fetchCalls'], 'url');
        Assert::contains('/_pwg_priv/upload/probe.jpg', $urls);
        Assert::notContains('//evil.com/leak/upload/probe.jpg', $urls);
    }

    $redirectScenario = array_merge($goodScenario, [
        'omit /piwigo/upload/nonexistent-probe.jpg' => ['status' => 0, 'type' => 'opaqueredirect'],
    ]);
    $redirOff = $runProbeJs([
        'data-root' => '/piwigo/',
        'data-plugin-dir' => 'piwigo_privacy',
        'data-internal-prefix' => '/_pwg_priv/',
        'data-default-redirect' => '0',
    ], $redirectScenario);
    Assert::true(str_starts_with($redirOff['items'][7], '[WARN] '));

    $redirOn = $runProbeJs([
        'data-root' => '/piwigo/',
        'data-plugin-dir' => 'piwigo_privacy',
        'data-internal-prefix' => '/_pwg_priv/',
        'data-default-redirect' => '1',
    ], $redirectScenario);
    Assert::true(str_starts_with($redirOn['items'][7], '[PASS] '));
} else {
    // Minimal PHP-only CI fallback: validate structural probe invariants without Node.js
    Assert::same(1, preg_match('/const\s+probes\s*=\s*\[(.*?)\];/s', $probeScript, $probesMatch));
    Assert::same(0, preg_match('/allowRedirect\s*:\s*true\b/', $probesMatch[1]));
    foreach (['upload/nonexistent-probe.jpg', 'galleries/nonexistent-probe.jpg', '_data/i/upload/nonexistent-probe-th.jpg', 'include/Config.php'] as $expectedProbePath) {
        Assert::contains($expectedProbePath, $probesMatch[1]);
    }
    Assert::same(1, preg_match('/upload\/nonexistent-probe\.jpg[^\n]*same-origin/', $probesMatch[1]));
    Assert::same(0, preg_match('/upload\/nonexistent-probe\.jpg[^\n]*same-origin[^\n]*404/', $probesMatch[1]));
}

// -----------------------------------------------------------------------------
// 3. SEC-008, SEC-009, SEC-022..SEC-025, SEC-037: Semantic Nginx server{} & location{} verification
// -----------------------------------------------------------------------------

$nginxConf = file_get_contents($pluginRoot . '/piwigo-nginx-site');
Assert::type('string', $nginxConf);

/**
 * Strips Nginx comments outside quoted strings and tokenizes directives & nested blocks.
 *
 * @return array{serverDirectives: list<string>, locations: list<array{modifier: string, pattern: string, directives: list<string>, nested: list<array{modifier: string, pattern: string, directives: list<string>}>}>}
 */
$parseNginxServer = static function (string $conf): array {
    // Strip comments outside single/double quotes (regex tokenizer avoids PHP 8.2 JIT 1235 loop OSR bug)
    $stripped = (string) preg_replace_callback(
        '/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|#[^\n]*/s',
        static fn (array $m): string => $m[0][0] === '#' ? '' : $m[0],
        $conf
    );

    // Tokenize into quoted strings, structural punctuation ({, }, ;), and non-delimiter spans
    preg_match_all('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|[{};]|[^"\'{};]+/s', $stripped, $tokMatches);
    /** @var list<string> $tokens */
    $tokens = $tokMatches[0];
    $tokCount = count($tokens);

    $parseBlock = static function (int $startIdx, bool $expectClose) use ($tokens, $tokCount, &$parseBlock): array {
        $directives = [];
        $locations = [];
        $buf = '';
        $idx = $startIdx;

        while ($idx < $tokCount) {
            $tok = $tokens[$idx];
            $idx++;

            if ($tok === '}') {
                if ($expectClose) {
                    return ['directives' => $directives, 'locations' => $locations, 'nextIdx' => $idx];
                }
                continue;
            }

            if ($tok === ';') {
                $norm = trim((string) preg_replace('/\s+/', ' ', $buf));
                if ($norm !== '') {
                    $directives[] = $norm;
                }
                $buf = '';
                continue;
            }

            if ($tok === '{') {
                $header = trim((string) preg_replace('/\s+/', ' ', $buf));
                $buf = '';
                $inner = $parseBlock($idx, true);
                $idx = $inner['nextIdx'];
                if (preg_match('/^location\s+(?:(=|\^~|~\*|~)\s+)?(.+)$/', $header, $lm) === 1) {
                    $locations[] = [
                        'modifier' => $lm[1] !== '' ? $lm[1] : '',
                        'pattern' => $lm[2],
                        'directives' => $inner['directives'],
                        'nested' => $inner['locations'],
                    ];
                } elseif ($header === 'server') {
                    return ['directives' => $inner['directives'], 'locations' => $inner['locations'], 'nextIdx' => $idx];
                } else {
                    // e.g. limit_except GET HEAD { deny all; }
                    $innerNorm = trim(implode('; ', $inner['directives']) . ($inner['directives'] !== [] ? ';' : ''));
                    $directives[] = $header . ' { ' . $innerNorm . ' }';
                }
                continue;
            }

            $buf .= $tok;
        }

        if ($expectClose) {
            throw new \RuntimeException('Unclosed Nginx block');
        }

        return ['directives' => $directives, 'locations' => $locations, 'nextIdx' => $idx];
    };

    $parsed = $parseBlock(0, false);
    return ['serverDirectives' => $parsed['directives'], 'locations' => $parsed['locations']];
};

$parsedNginx = $parseNginxServer($nginxConf);
$srvDirs = $parsedNginx['serverDirectives'];
$locations = $parsedNginx['locations'];

// http{}-only directives MUST NEVER appear active in server{}
foreach ($srvDirs as $d) {
    Assert::same(0, preg_match('/^(?:log_format|limit_req_zone|map)\b/', $d), "Invalid server directive: {$d}");
}

// Server-level listeners, PHP-FPM socket, security & proxy hardening
Assert::true((bool) array_filter($srvDirs, static fn (string $d): bool => preg_match('/^listen\s+80\b/', $d) === 1));
Assert::true((bool) array_filter($srvDirs, static fn (string $d): bool => preg_match('/^listen\s+\[::\]:80\b/', $d) === 1));
Assert::true((bool) array_filter($srvDirs, static fn (string $d): bool => str_starts_with($d, 'set $php_fpm_upstream ')));
Assert::contains('merge_slashes on', $srvDirs);
Assert::contains('server_tokens off', $srvDirs);
Assert::contains('fastcgi_hide_header X-Powered-By', $srvDirs);
Assert::contains('fastcgi_hide_header X-Content-Type-Options', $srvDirs);
Assert::contains('fastcgi_hide_header Referrer-Policy', $srvDirs);
Assert::contains('add_header X-Content-Type-Options "nosniff" always', $srvDirs);
Assert::contains('add_header X-Frame-Options "SAMEORIGIN" always', $srvDirs);
Assert::contains('add_header Referrer-Policy "same-origin" always', $srvDirs);
Assert::contains('disable_symlinks on from=$document_root', $srvDirs);

// Commented production hardening templates exist in piwigo-nginx-site
Assert::contains('log_format piwigo_redacted', $nginxConf);
Assert::contains('limit_req_zone $binary_remote_addr zone=pwg_media', $nginxConf);
Assert::contains('TLSv1.2 TLSv1.3', $nginxConf);
Assert::contains('return 301 https://$host$request_uri;', $nginxConf);
Assert::contains('return 444;', $nginxConf);
Assert::contains('location ^~ /_pwg_priv_ext/upload/', $nginxConf);

// Simulate Nginx location resolution (exact `=` -> longest `^~` or prefix -> first `~`/`~*` regex in order)
$matchNginxLocation = static function (string $uriPath, array $locList): ?array {
    $exact = null;
    $bestPrefix = null;
    $bestPrefixLen = -1;
    $regexes = [];

    foreach ($locList as $loc) {
        $mod = $loc['modifier'];
        $pat = $loc['pattern'];
        if ($mod === '=' && $uriPath === $pat) {
            $exact = $loc;
            break;
        }
        if ($mod === '' || $mod === '^~') {
            if (str_starts_with($uriPath, $pat) && strlen($pat) > $bestPrefixLen) {
                $bestPrefix = $loc;
                $bestPrefixLen = strlen($pat);
            }
        } elseif ($mod === '~' || $mod === '~*') {
            $regexes[] = $loc;
        }
    }

    if ($exact !== null) {
        return $exact;
    }
    if ($bestPrefix !== null && $bestPrefix['modifier'] === '^~') {
        return $bestPrefix;
    }
    foreach ($regexes as $rl) {
        $flags = $rl['modifier'] === '~*' ? 'i' : '';
        if (preg_match('#' . str_replace('#', '\\#', $rl['pattern']) . '#' . $flags, $uriPath) === 1) {
            return $rl;
        }
    }
    return $bestPrefix;
};

$isDeniedLocation = static fn (array $loc): bool => in_array('deny all', $loc['directives'], true) || in_array('return 403', $loc['directives'], true);
$isGatekeeperLocation = static fn (array $loc): bool => in_array('fastcgi_param SCRIPT_FILENAME $document_root$pwg_get', $loc['directives'], true);

// Denied paths (case-sensitive & case-insensitive mounts, dotfiles, internal PHP, artifacts, plugin internals)
foreach ([
    '/.htaccess',
    '/.git/config',
    '/.env',
    '/local/config/database.inc.php',
    '/Local/config/database.inc.php',
    '/install/db.php',
    '/Install/db.php',
    '/include/Config.php',
    '/tools/create_listing_file.php',
    '/doc/README',
    '/template-extension/foo.tpl',
    '/_data/logs/log_today.txt',
    '/_Data/logs/test.txt',
    '/_Data/templates_c/evil.php',
    '/backup.sql',
    '/notes.log',
    '/config.bak',
    '/script.sh',
    '/dump.tgz',
    '/dump.bz2',
    '/dump.zst',
    '/dump.gz',
    '/app.ini',
    '/test.phpt',
    '/view.tpl',
    '/phpstan.neon',
    '/phpstan.neon.dist',
    '/composer.lock',
    '/file~',
    '/install.php',
    '/upgrade.php',
    '/upgrade_feed.php',
    '/INSTALL.PHP/extra',
    '/include/common.inc.php',
    '/include/common.inc.php/pathinfo',
    '/plugins/other/evil.php',
    '/themes/modus/evil.php',
    '/language/en/evil.php',
    '/admin/configuration.php',
    '/_data/evil.php',
    '/plugins/piwigo_privacy/admin.php',
    '/plugins/piwigo_privacy/piwigo-nginx-site',
    '/plugins/piwigo_privacy/GET.PHP',
] as $deniedUri) {
    $matched = $matchNginxLocation($deniedUri, $locations);
    Assert::notSame(null, $matched, "No Nginx location matched {$deniedUri}");
    Assert::true($isDeniedLocation($matched), "Expected Nginx to deny {$deniedUri}, matched {$matched['modifier']} {$matched['pattern']}");
}

// ACME HTTP-01 challenge stays reachable despite dotfile rule; /admin.php & /ws.php route to standard PHP
$acmeLoc = $matchNginxLocation('/.well-known/acme-challenge/tok123', $locations);
Assert::notSame(null, $acmeLoc);
Assert::false($isDeniedLocation($acmeLoc));

$combinedLoc = $matchNginxLocation('/_data/combined/', $locations);
Assert::notSame(null, $combinedLoc);
Assert::true(in_array('return 403', $combinedLoc['directives'], true));
$combinedCssLoc = $matchNginxLocation('/_data/combined/app.css', $combinedLoc['nested']);
Assert::notSame(null, $combinedCssLoc);
Assert::false($isDeniedLocation($combinedCssLoc));
$combinedEvilLoc = $matchNginxLocation('/_data/combined/evil.php', $combinedLoc['nested']);
Assert::same(null, $combinedEvilLoc); // Falls through to parent `return 403`!

$localCssLoc = $matchNginxLocation('/local/css/', $locations);
Assert::notSame(null, $localCssLoc);
Assert::true(in_array('return 403', $localCssLoc['directives'], true));
$localCssRulesLoc = $matchNginxLocation('/local/css/rules.css', $localCssLoc['nested']);
Assert::notSame(null, $localCssRulesLoc);
Assert::false($isDeniedLocation($localCssRulesLoc));
Assert::same(null, $matchNginxLocation('/local/css/rules.css.bak', $localCssLoc['nested'])); // Falls through to parent `return 403`!
Assert::same(null, $matchNginxLocation('/local/css/evil.php', $localCssLoc['nested'])); // Falls through to parent `return 403`!

// Media & derivative routes (including .css/.log/.php inside /upload/, legacy /<id>/..., and uppercase mounts) MUST route to $pwg_get gatekeeper!
foreach ([
    '/upload/2026/photo.jpg',
    '/upload/2026/trick.css',
    '/upload/2026/trick.php',
    '/upload/2026/notes.log',
    '/galleries/album/pic.png',
    '/_data/i/upload/2026/photo-me.jpg',
    '/i.php',
    '/i.php/upload/2026/photo-me.jpg',
    '/i',
    '/i/upload/2026/photo-me.jpg',
    '/Upload/2026/photo.jpg',
    '/Galleries/album/pic.png',
    '/_Data/i/upload/2026/photo-me.jpg',
    '/I.PHP/upload/2026/photo-me.jpg',
    '/42/upload/2026/photo.jpg',
    '/42/_data/i/upload/2026/photo-me.jpg',
] as $mediaUri) {
    $matched = $matchNginxLocation($mediaUri, $locations);
    Assert::notSame(null, $matched, "No Nginx location matched media route {$mediaUri}");
    Assert::true($isGatekeeperLocation($matched), "Expected {$mediaUri} to route to get.php, got {$matched['modifier']} {$matched['pattern']}");
    Assert::contains('limit_except GET HEAD { deny all; }', $matched['directives']);
    Assert::contains('client_max_body_size 1k', $matched['directives']);
    Assert::contains('fastcgi_param HTTP_PROXY ""', $matched['directives']);
}

// Direct /plugins/piwigo_privacy/get.php and default.png semantic invariants
$getPhpLoc = $matchNginxLocation('/plugins/piwigo_privacy/get.php', $locations);
Assert::notSame(null, $getPhpLoc);
Assert::same('=', $getPhpLoc['modifier']);
Assert::contains('limit_except GET HEAD { deny all; }', $getPhpLoc['directives']);
Assert::contains('client_max_body_size 1k', $getPhpLoc['directives']);
Assert::contains('fastcgi_param HTTP_PROXY ""', $getPhpLoc['directives']);

$defaultPngLoc = $matchNginxLocation('/plugins/piwigo_privacy/default.png', $locations);
Assert::notSame(null, $defaultPngLoc);
Assert::same('=', $defaultPngLoc['modifier']);
Assert::contains('add_header Cache-Control "private, no-store" always', $defaultPngLoc['directives']);
Assert::contains('add_header X-Content-Type-Options "nosniff" always', $defaultPngLoc['directives']);
Assert::contains('add_header X-Frame-Options "SAMEORIGIN" always', $defaultPngLoc['directives']);
Assert::contains('add_header Referrer-Policy "same-origin" always', $defaultPngLoc['directives']);

// Internal X-Accel-Redirect aliases (/_pwg_priv/upload/, /_pwg_priv/galleries/, /_pwg_priv/_data/i/)
foreach (['/_pwg_priv/upload/a.jpg', '/_pwg_priv/galleries/a.jpg', '/_pwg_priv/_data/i/a-me.jpg'] as $internalUri) {
    $intLoc = $matchNginxLocation($internalUri, $locations);
    Assert::notSame(null, $intLoc);
    Assert::contains('internal', $intLoc['directives']);
    Assert::contains('open_file_cache off', $intLoc['directives']);
    Assert::contains('gzip off', $intLoc['directives']);
    Assert::contains('add_header X-Frame-Options "SAMEORIGIN" always', $intLoc['directives']);
    foreach ([
        '$upstream_http_vary',
        '$upstream_http_x_content_type_options',
        '$upstream_http_cross_origin_resource_policy',
        '$upstream_http_referrer_policy',
        '$upstream_http_content_security_policy',
        '$upstream_http_content_encoding',
    ] as $fwdVar) {
        Assert::true(
            (bool) array_filter($intLoc['directives'], static fn (string $d): bool => str_contains($d, $fwdVar)),
            "Missing {$fwdVar} forwarding in {$intLoc['pattern']}"
        );
    }
}

// Standard PHP execution block (/admin.php, /ws.php) preserves POST and captures $fastcgi_path_info before try_files (Trac #321)
$phpLoc = $matchNginxLocation('/admin.php', $locations);
Assert::notSame(null, $phpLoc);
Assert::false($isGatekeeperLocation($phpLoc));
Assert::false($isDeniedLocation($phpLoc));
Assert::false((bool) array_filter($phpLoc['directives'], static fn (string $d): bool => str_starts_with($d, 'limit_except')));
Assert::notContains('client_max_body_size 1k', $phpLoc['directives']);
Assert::contains('fastcgi_param HTTP_PROXY ""', $phpLoc['directives']);
Assert::contains('fastcgi_param PATH_INFO $path_info', $phpLoc['directives']);
$setPathInfoIdx = array_search('set $path_info $fastcgi_path_info', $phpLoc['directives'], true);
$tryFilesIdx = null;
foreach ($phpLoc['directives'] as $idx => $d) {
    if (str_starts_with($d, 'try_files ')) {
        $tryFilesIdx = $idx;
        break;
    }
}
Assert::type('int', $setPathInfoIdx);
Assert::type('int', $tryFilesIdx);
Assert::true($setPathInfoIdx < $tryFilesIdx, 'set $path_info $fastcgi_path_info must precede try_files (Nginx Trac #321)');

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

Assert::same(0, preg_match($denyRegex, 'get.php'));
Assert::same(0, preg_match($denyRegex, 'default.png'));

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
// 5. SEC-007, SEC-024, SEC-025 & Apache Perimeter Parity in README.md
// -----------------------------------------------------------------------------

$readme = file_get_contents($pluginRoot . '/README.md');
Assert::type('string', $readme);

// Verify all internal Markdown #anchor links in README.md resolve to actual headings (GitHub slugification)
preg_match_all('/^#{1,6}\s+(.+)$/m', $readme, $headingMatches);
$headingSlugs = [];
foreach ($headingMatches[1] as $rawHeading) {
    $slug = strtolower(trim($rawHeading));
    $slug = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $slug);
    $slug = str_replace(' ', '-', $slug);
    $headingSlugs[] = $slug;
}
preg_match_all('/\]\(#([a-z0-9_-]+)\)/', $readme, $anchorMatches);
Assert::true(count($anchorMatches[1]) > 0, 'Expected internal section anchors in README.md');
foreach (array_unique($anchorMatches[1]) as $anchor) {
    Assert::contains($anchor, $headingSlugs, "Broken README.md anchor #{$anchor}");
}

// Semantic documentation invariants (without brittle exact heading/version strings)
Assert::contains('AllowOverride', $readme);
Assert::contains('piwigo_redacted', $readme);
Assert::contains('piwigo_privacy_debug', $readme);
Assert::contains('/_pwg_priv_ext/upload/', $readme);
Assert::contains('enabled_high', $readme);
Assert::contains('mount --bind', $readme);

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
