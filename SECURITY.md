# Security Policy

## Supported Versions

Security fixes are maintained for the current minor release line of `piwigo_privacy`.

| `piwigo_privacy` Version | Supported |
| :--- | :---: |
| `2.0.x` | Yes |
| `< 2.0.0` | No |

### Host Stack Security Baseline

`piwigo_privacy` runs inside a Piwigo host installation and relies on the surrounding web server and PHP runtime for perimeter isolation and transport security:

- **Piwigo:** `>= 16.5.0` is required as the minimum security baseline (earlier `16.0.x`–`16.4.x` releases contain known critical and high-severity core vulnerabilities).
- **PHP:** `2.0.x` currently supports PHP `>= 8.2`, tested in CI against `8.2`, `8.3`, `8.4`, and `8.5`.
  - **PHP 8.2 End-of-Life Notice:** Upstream PHP `8.2` reaches security end-of-life on **`2026-12-31`**. Production deployments should run an actively security-supported PHP branch (`8.3`, `8.4`, `8.5`, or `8.6`) patched to current upstream or vendor security releases. The plugin's minimum PHP requirement is planned to move to `>= 8.3` after PHP 8.2 EOL, and PHP `8.6` will be added to the CI matrix once `shivammathur/setup-php` publishes a tagged release marking `8.6` stable.
- **Web Server & PHP-FPM:** Keep Nginx / Apache and PHP-FPM updated to current security-patched releases, enforce TLS 1.2/1.3, and verify the media perimeter (`/upload/`, `/galleries/`, `/_data/i/`, `/i.php`, `/i`) blocks unauthenticated direct access.

## Reporting a Vulnerability

Please report suspected security vulnerabilities **privately** using GitHub Security Advisories:

- **Preferred channel:** https://github.com/rmedranollamas/piwigo_privacy/security/advisories/new

Please do **not** disclose potential security vulnerabilities in public GitHub issues, pull requests, or discussions before a fix or mitigation is coordinated.

When submitting a report, include as much of the following as possible:

- Affected `piwigo_privacy` version or commit SHA, Piwigo version, PHP version, and web server (Nginx/Apache).
- Active delivery mode (`X-Accel-Redirect` / `MODE_NGINX` vs PHP streaming / `MODE_PHP`) and relevant `local/config/config.inc.php` settings.
- Clear step-by-step reproduction instructions or a minimal proof of concept.
- Assessed security impact (e.g., unauthorized media access, metadata disclosure, path traversal, XSS).

### Response Targets

- **Acknowledgment:** Within 72 hours of receiving a private report.
- **Triage & Remediation:** Critical and high-severity issues are prioritized for immediate patch preparation and coordinated disclosure once a fix is verified.

## Continuous Verification & Dependency Governance

- Development dependencies (`composer.lock`) and GitHub Actions (`uses:` pinned to full 40-character commit SHAs) are monitored via `.github/dependabot.yml` (weekly grouped minor/patch updates, auto-merge disabled) and weekly scheduled CI runs (`composer validate --strict`, `composer audit --locked`, `actionlint`, secret-pattern checks, PHPStan Level 10, Nette Tester, PCOV coverage enforcement, and pinned Piwigo `16.5.0` Nginx E2E tests).
- Components outside Dependabot's scope (`matrix.php` versions, GitHub runner OS image tags, the pinned `Piwigo/Piwigo` E2E commit SHA, and the pinned `actionlint` release archive SHA-256) are reviewed at least quarterly and on every new Piwigo/PHP security release.

## Security Exception & Suppression Policy

Suppressing a static-analysis error (`@phpstan-ignore`), waiving a security check, or deferring remediation of a confirmed security finding requires explicit maintainer approval documented alongside the suppression or in a linked tracking issue containing:

1. **Scope & Rationale:** Exact rule or finding covered and why an immediate fix is not applied.
2. **Compensating Controls:** Concrete mitigation limiting exposure in the interim.
3. **Owner & Expiry Date:** Named maintainer responsible and a mandatory calendar review/expiry date.
