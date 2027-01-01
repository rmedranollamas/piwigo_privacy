<div class="titrePage">
  <h2>Piwigo Privacy &mdash; v2.0.0 Security &amp; Delivery Status</h2>
</div>

<div class="piwigo-privacy-admin" style="text-align:left; max-width:960px; margin:16px auto;">
  {if $PWG_PRIVACY_IS_PHP_MODE}
  <div class="warnings" style="background:#fff4e5; border-left:4px solid #d97706; padding:12px 16px; margin-bottom:16px;">
    <strong>Standalone PHP Streaming Mode Active:</strong> <code>$conf['piwigo_privacy_redirect_header']</code> is not set to <code>'X-Accel-Redirect'</code>.
    All access controls and private cache headers remain enforced by PHP, but video/image streaming uses PHP-FPM workers and direct web-server perimeter protection must still block unauthenticated requests to <code>/upload/</code>, <code>/galleries/</code>, <code>/_data/i/</code>, <code>/i.php</code>, and <code>/i</code>.
    For zero-copy Nginx delivery, configure <code>$conf['piwigo_privacy_redirect_header'] = 'X-Accel-Redirect';</code> alongside the hardened rules in <code>piwigo-nginx-site</code>.
  </div>
  {/if}

  <fieldset>
    <legend>Active Configuration &amp; Compatibility</legend>
    <table class="table2" style="width:100%;">
      <tbody>
        <tr>
          <td style="width:35%;"><strong>Delivery Mode</strong></td>
          <td><code>{$PWG_PRIVACY_MODE|escape:'html'}</code></td>
        </tr>
        <tr>
          <td><strong>Plugin Directory</strong></td>
          <td><code>{$PWG_PRIVACY_PLUGIN_DIR|escape:'html'}</code></td>
        </tr>
        <tr>
          <td><strong>Redirect Header / Prefix</strong></td>
          <td><code>{$PWG_PRIVACY_REDIRECT_HEADER|escape:'html'}</code> &rarr; <code>{$PWG_PRIVACY_INTERNAL_PREFIX|escape:'html'}</code></td>
        </tr>
        <tr>
          <td><strong>URL Rewriting</strong></td>
          <td>{$PWG_PRIVACY_REWRITE_URLS|escape:'html'}</td>
        </tr>
        <tr>
          <td><strong>Derivative URL Style (<code>$conf['derivative_url_style']</code>)</strong></td>
          <td>{$PWG_PRIVACY_DERIV_STYLE|escape:'html'} (0, 1, and 2 all supported)</td>
        </tr>
        <tr>
          <td><strong>Cache-Control Header</strong></td>
          <td><code>{$PWG_PRIVACY_CACHE_CONTROL|escape:'html'}</code></td>
        </tr>
        <tr>
          <td><strong>Metadata Stripping</strong></td>
          <td>{$PWG_PRIVACY_STRIP_META|escape:'html'}</td>
        </tr>
        <tr>
          <td><strong>Runtime Environment</strong></td>
          <td>PHP <code>{$PWG_PRIVACY_PHP_VERSION|escape:'html'}</code> | Piwigo <code>{$PWG_PRIVACY_PIWIGO_VERSION|escape:'html'}</code> | Graphics: <code>{$PWG_PRIVACY_GFX_LIB|escape:'html'}</code></td>
        </tr>
        <tr>
          <td><strong>Ecosystem Integrations</strong></td>
          <td>
            API Keys: {$PWG_PRIVACY_API_KEY_SUPPORT|escape:'html'}<br>
            Private Share: {$PWG_PRIVACY_PSHARE_SUPPORT|escape:'html'}<br>
            Multiple Formats: {$PWG_PRIVACY_FORMATS_SUPPORT|escape:'html'}
          </td>
        </tr>
      </tbody>
    </table>
  </fieldset>

  <fieldset style="margin-top:20px;">
    <legend>Web Server Perimeter &amp; Delivery Self-Check</legend>
    <p>Runs anonymous <code>fetch()</code> probes (<code>credentials: 'omit'</code>) to verify leaks are blocked and an authenticated probe (<code>credentials: 'same-origin'</code>) to verify <code>get.php</code> is active with private security headers.</p>
    <p>
      <button type="button" id="pwg-privacy-run-probes" class="buttonLike"
        data-root="{$PWG_PRIVACY_ROOT_URL|escape:'html'}"
        data-plugin-dir="{$PWG_PRIVACY_PLUGIN_DIR|escape:'html'}"
        data-internal-prefix="{$PWG_PRIVACY_INTERNAL_PREFIX|escape:'html'}"
        data-default-redirect="{if $PWG_PRIVACY_DEFAULT_REDIRECT}1{else}0{/if}">Run Perimeter Check</button>
    </p>
    <div id="pwg-privacy-probe-results"></div>
  </fieldset>
</div>

<script>
(function () {
  const btn = document.getElementById('pwg-privacy-run-probes');
  const out = document.getElementById('pwg-privacy-probe-results');
  if (!btn || !out) return;
  const root = btn.getAttribute('data-root') || '/';
  const pluginDir = encodeURIComponent(btn.getAttribute('data-plugin-dir') || 'piwigo_privacy');
  const rawInternalPrefix = btn.getAttribute('data-internal-prefix') || '/_pwg_priv/';
  const internalPrefix = (rawInternalPrefix.startsWith('/') && !rawInternalPrefix.startsWith('//')
    ? rawInternalPrefix
    : '/_pwg_priv/').replace(/\/+$/, '') + '/';
  const defaultRedirect = btn.getAttribute('data-default-redirect') === '1';

  const probes = [
    { label: 'Database config blocked (/local/config/database.inc.php)', path: 'local/config/database.inc.php', allowedStatuses: [403], credentials: 'omit' },
    { label: 'Private logs directory blocked (/_data/logs/)', path: '_data/logs/', allowedStatuses: [403], credentials: 'omit' },
    { label: 'PATH_INFO PHP execution blocked (/admin/include/functions.php/info)', path: 'admin/include/functions.php/info', allowedStatuses: [403, 404], credentials: 'omit' },
    { label: 'Plugin Nginx sample blocked (/plugins/' + pluginDir + '/piwigo-nginx-site)', path: 'plugins/' + pluginDir + '/piwigo-nginx-site', allowedStatuses: [403], credentials: 'omit' },
    { label: 'Plugin include directory blocked (/plugins/' + pluginDir + '/include/Config.php)', path: 'plugins/' + pluginDir + '/include/Config.php', allowedStatuses: [403], credentials: 'omit' },
    { label: 'Raw get.php rejects missing parameters (/plugins/' + pluginDir + '/get.php)', path: 'plugins/' + pluginDir + '/get.php', allowedStatuses: [400], credentials: 'omit', requirePrivateHeaders: true },
    { label: 'Internal X-Accel-Redirect prefix unreachable (' + internalPrefix + 'upload/probe.jpg)', url: internalPrefix + 'upload/probe.jpg', allowedStatuses: [404], credentials: 'omit' },
    { label: 'Direct /upload/ intercepted by get.php for guests', path: 'upload/nonexistent-probe.jpg', allowedStatuses: [401, 403], allowRedirect: defaultRedirect, credentials: 'omit' },
    { label: 'Direct /galleries/ intercepted by get.php for guests', path: 'galleries/nonexistent-probe.jpg', allowedStatuses: [401, 403], allowRedirect: defaultRedirect, credentials: 'omit' },
    { label: 'Cached derivatives /_data/i/ intercepted by get.php for guests', path: '_data/i/upload/nonexistent-probe-th.jpg', allowedStatuses: [401, 403], allowRedirect: defaultRedirect, credentials: 'omit' },
    { label: 'Unauthenticated /i.php intercepted by get.php for guests', path: 'i.php?/upload/nonexistent-probe-th.jpg', allowedStatuses: [401, 403], allowRedirect: defaultRedirect, credentials: 'omit' },
    { label: 'Authenticated /upload/ routed through active get.php (403 denial, private + Vary headers)', path: 'upload/nonexistent-probe.jpg', allowedStatuses: [403], allowRedirect: defaultRedirect, credentials: 'same-origin', requirePrivateHeaders: true }
  ];

  btn.addEventListener('click', async function () {
    out.textContent = 'Running probes...';
    const ul = document.createElement('ul');
    ul.style.listStyle = 'none';
    ul.style.paddingLeft = '0';

    for (const p of probes) {
      const li = document.createElement('li');
      li.style.padding = '4px 0';
      try {
        const targetUrl = p.url ? p.url : (root + p.path);
        const res = await fetch(targetUrl, { method: 'GET', credentials: p.credentials, redirect: 'manual' });
        const isOpaqueRedirect = res.type === 'opaqueredirect';
        let passed = (p.allowRedirect && isOpaqueRedirect) || p.allowedStatuses.includes(res.status);
        let statusDesc = isOpaqueRedirect ? 'HTTP 302 redirect' : ('HTTP ' + res.status);
        if (passed && p.requirePrivateHeaders && !isOpaqueRedirect) {
          const cc = (res.headers.get('Cache-Control') || '').toLowerCase();
          const vary = (res.headers.get('Vary') || '').toLowerCase();
          const nosniff = (res.headers.get('X-Content-Type-Options') || '').toLowerCase().trim();
          const nosniffTokens = nosniff.split(',').map((v) => v.trim()).filter(Boolean);
          const headerIssues = [];
          if (!cc.includes('private')) {
            headerIssues.push('Cache-Control: private');
          }
          if (!vary.includes('x-piwigo-api')) {
            headerIssues.push('Vary: X-PIWIGO-API');
          }
          if (nosniffTokens.length === 0 || !nosniffTokens.every((v) => v === 'nosniff')) {
            headerIssues.push('X-Content-Type-Options: nosniff');
          }
          if (headerIssues.length > 0) {
            passed = false;
            statusDesc += ' — missing/invalid headers: ' + headerIssues.join(', ');
          }
        }
        li.textContent = (passed ? '[PASS] ' : '[WARN] ') + p.label + ' (' + statusDesc + ')';
        li.style.color = passed ? '#1b7f3b' : '#b42318';
      } catch (err) {
        li.textContent = '[ERR] ' + p.label + ' (' + err.message + ')';
      }
      ul.appendChild(li);
    }
    out.innerHTML = '';
    out.appendChild(ul);
  });
})();
</script>
