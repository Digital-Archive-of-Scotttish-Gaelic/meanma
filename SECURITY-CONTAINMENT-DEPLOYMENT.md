# Security containment deployment checklist

This checklist applies to the Phase 2 authentication and authorization containment release. It does not migrate legacy password hashes or change account, role, group, permission, or corpus data.

## Required configuration

- Set `MEANMA_APP_ORIGIN` to the application's canonical HTTPS origin, including any deployment subpath and excluding a trailing slash. Password-recovery links are derived only from this value. Recovery requests fail closed when it is absent or invalid.
- Set `MEANMA_RATE_LIMIT_DIR` to an absolute, private, writable directory outside the document root. The web-server user must be able to create and lock files there. For a multi-host deployment, replace or share this file-backed state so every host enforces the same limits.
- Keep secure cookies enabled in production. `MEANMA_COOKIE_SECURE=0` is only for isolated HTTP development and tests.
- Configure database, eXist, and SMTP credentials through the deployment secret mechanism. Do not put new credentials in tracked files.

## Web-server restrictions

The supplied `.htaccess` denies direct web access to internal source, test, documentation, dependency, utility, and data paths and disables directory indexes. On Apache, enable `mod_rewrite` and permit these rules with the appropriate `AllowOverride` setting.

If production does not use Apache or does not honor `.htaccess`, translate the restrictions into the active web-server configuration before deployment. Verify that only the authenticated application entry points and explicitly required login/recovery assets are reachable. In particular, deny direct access to `controllers`, `models`, `views`, `includes`, `tests`, `docs`, `vendor`, `TCPDF`, `xsl`, `utilities`, the corpus command-line tools, `frequencies.xml`, Composer metadata, and repository metadata.

## Recovery and email acceptance test

Before enabling recovery in production:

1. Use an isolated active test account and the production-equivalent SMTP configuration.
2. Confirm the request response is identical for existing and nonexistent email addresses.
3. Confirm the email link uses the configured HTTPS `MEANMA_APP_ORIGIN` rather than the request `Host` header.
4. Confirm the token expires, can be used only once, and cannot reset a different account.
5. Confirm logs, error pages, analytics, and support tooling do not record recovery URLs or tokens.
6. Remove the isolated test account and any test messages according to the site's normal data-handling process.

## Credential remediation prerequisite

The repository history and legacy configuration have contained exposed service credentials. Before production deployment, inventory and rotate the affected database, eXist, and SMTP credentials; revoke the old values; place replacements in the approved secret store; and verify the application with the replacements. Coordinate any later repository-history cleanup separately. Do not rewrite history as part of this containment release.

## Release verification

Run from the repository root against isolated test data:

```sh
php tests/security/run.php
zsh tests/security/http.sh
git diff --check
```

Also run PHP syntax checks over the changed PHP files, confirm no test database remains, and exercise authenticated corpus search, frequency, lexical, editing, and administrative workflows with representative existing roles and groups. Do not use or modify production accounts for acceptance testing.

Deployment remains blocked until the canonical origin, private rate-limit directory, active web-server restrictions, SMTP recovery test, and credential rotations above are complete.

## HTTPS session correction (approved for release; deployment remains manual)

### Root cause and tracked startup

The old entry points loaded the Git-ignored `includes/include.php` before tracked authentication bootstrap code. Session startup and error settings therefore depended on the deployment-specific file. The reported EC2 file starts a default `PHPSESSID` session before security settings are applied; the local ignored file already had different hardening settings. Git deployment alone could not make those installations consistent.

`includes/applicationBootstrap.php` is now the authoritative application startup path. It loads `models/sessionsecurity.php`, configures errors and session settings, starts the session, then loads Composer and the existing ignored configuration. Existing authentication gates still run afterward. All direct application entry points and the existing CLI/model configuration callers use this tracked path; login, logout, CSRF, session regeneration and revocation code are unchanged.

The session policy is strict mode enabled, HttpOnly enabled, SameSite=Lax, and Secure enabled by default. Direct Apache HTTPS (`HTTPS` or server port 443) always requires Secure, including when an HTTP-development override is set. Client-supplied `X-Forwarded-Proto` is not trusted. Only local HTTP development should use `MEANMA_COOKIE_SECURE=0`; it cannot disable Secure on an actual HTTPS request. No proxy-trust or authentication policy is added.

The PHP-configured session name, cookie path, domain and lifetime are retained; EC2 can keep `PHPSESSID`. Existing valid sessions keep their IDs/data and receive renewed cookie attributes. Unknown client-supplied IDs are rejected by strict mode. Repeated tracked initialization does not start or regenerate a second session. If an insecure session was already started outside this path, bootstrap rejects it rather than silently claiming it was hardened.

Errors are logged, not displayed. Startup output from legacy configuration is suppressed; a bootstrap exception produces a generic HTTP 500 without returning exception messages, credentials or internal paths. The tracked policy is reapplied after the ignored file, so its old display-error directives cannot remain effective for the request. Server-level error configuration is still necessary for PHP startup/parse failures that happen before application code can execute.

### Required ignored EC2 configuration edit

No EC2 file or credential has been changed by this source correction. During an owner-controlled maintenance window, back up the target's actual ignored file privately:

```sh
APP='/approved/absolute/path/to/meanma'
BACKUP='/approved/private/path/to/a/new/session-security-backup'
umask 077
mkdir -p "$BACKUP"
cp -p "$APP/includes/include.php" "$BACKUP/include.before.php"
git -C "$APP" rev-parse HEAD > "$BACKUP/php.before.commit"
```

Update the clean EC2 checkout to the release commit reported with `security: centralise secure session bootstrap`. Do not assume an earlier chronology commit includes this correction. Substitute the actual release hash for `RELEASE` below and stop if the checkout has tracked modifications or the fast-forward fails; do not reset or overwrite server-side work:

```sh
cd "$APP"
test "$(git branch --show-current)" = main
test -z "$(git status --porcelain --untracked-files=no)"
RELEASE='OWNER_APPROVED_SESSION_SECURITY_COMMIT_HASH'
git fetch origin main
git merge --ff-only "$RELEASE"
test "$(git rev-parse HEAD)" = "$(git rev-parse "$RELEASE")"
composer install --no-dev --prefer-dist --optimize-autoloader
```

Run these as individually checked steps, stopping on any failure. Before installing dependencies, verify that CLI PHP also satisfies the existing application's PHP 8.3 requirements. No database migration, Elemental module update, corpus change or index rebuild is required.

Edit only the session/error-control statements in the existing `includes/include.php`:

1. Remove the unconditional `session_start()` and any old guarded session initialization block (`session_set_cookie_params`, `session_name`, or session-related `ini_set` calls). Session initialization belongs only to the tracked bootstrap.
2. Remove `ini_set('display_errors', 1)`, `ini_set('display_startup_errors', 1)`, and the old error-reporting override. Do not re-enable display errors later in this file.
3. Preserve all credentials, secret-loading statements, environment-specific database/eXist/SMTP configuration, autoload configuration and other application initialization. Do not replace this ignored file with the local developer's file or a generic sample.
4. Do not add a second session initializer to this file or to `securityBootstrap.php`. Existing session-data initialization (for example `printSlips`) may remain after tracked startup.

The tracked bootstrap runs first even if the old EC2 `session_start()` is temporarily still present, but that obsolete call will generate an already-active-session notice in the private log. Remove it as part of deployment so the final installation has no duplicate startup attempt.

Check syntax without printing secrets:

```sh
php -l "$APP/includes/include.php"
php -l "$APP/includes/applicationBootstrap.php"
php -l "$APP/models/sessionsecurity.php"
```

If a development installation previously selected `MEANMASESSID` inside the ignored session block, preserve that custom name through its PHP `session.name` configuration before bootstrap. The tracked code does not rename sessions; it deliberately no longer lets ignored code pick a different name after startup.

### Apache PHP 8.3 settings

EC2 uses mod_php, not PHP-FPM. Verify the configuration loaded by Apache, not just `php --ini` for the CLI. On a standard Debian/Ubuntu installation this is `/etc/php/8.3/apache2/php.ini` and its `conf.d` files; confirm the actual location before editing. Back up the existing file and retain unrelated settings.

Recommended application-server defaults, matching the tracked policy:

```ini
session.auto_start = 0
session.use_strict_mode = 1
session.cookie_httponly = 1
session.cookie_samesite = Lax
session.cookie_secure = 1
display_errors = Off
display_startup_errors = Off
log_errors = On
error_reporting = E_ALL
```

Use the existing private Apache/PHP error log; do not create a log in the web root, a public `phpinfo()` file, or a public diagnostic/session endpoint. Keep the current session name, path, domain and lifetime. Any Apache reload required after an INI edit is an owner-controlled deployment action: first run the site's configuration check (normally `sudo apache2ctl configtest`), then request/obtain approval before the site's normal graceful reload (normally `sudo systemctl reload apache2`). No restart, reload or server edit is performed automatically by this change.

### Verification

Changed-file manifest for this correction:

- New startup files: `includes/applicationBootstrap.php`, `models/sessionsecurity.php`.
- Application callers: `index.php`, `ajax.php`, `printSlip.php`, `populateDates.php`, `populateTextDB.php`, `populateWordforms.php`, `includes/htmlHeader.php`, `models/slipprint.php`, `migrations/20261022_phase5_user_management.php`. The header also protects direct `xqueryTest.php`, `lemmaEdit.php`, and `_insertCitations.php` requests without changing those files.
- Regression infrastructure: `composer.json`, `tests/Unit/ApplicationBootstrapTest.php`, `tests/Unit/SessionSecurityTest.php`, `tests/security/run.php`, `tests/security/csrf_http.sh`, `tests/security/session_router.php`, `tests/security/session_http.php`.
- Deployment documentation: this file and `FREQUENCY-EXPORT-DEPLOYMENT.md`.

Local validation passed on PHP 8.5.12: 101 unit tests (432 assertions), 12 integration tests (95 assertions), and 335 security/HTTP checks, including 168 new session checks. Changed PHP files passed syntax checks and `git diff --check` passed. Existing PHP 8.5 deprecation and redundant `use models` lint warnings are unrelated to this correction. A PHP 8.3/mod_php acceptance check remains required on EC2 after approved deployment.

Locally, run `composer test`. The security suite includes `tests/security/session_http.php`, which uses generated test databases, private temporary session storage and owned loopback PHP servers. It checks initially insecure defaults, idempotent initialization, configured cookie names, strict-mode fixation rejection, existing-session persistence/attribute refresh, headers on direct entry points, login/logout, ID regeneration, CSRF, and private error logging. HTTPS policy is tested by setting trusted Apache HTTPS variables in an isolated fixture over HTTP transport; this is not a claim that EC2/mod_php has been tested remotely. Existing authorization/revocation suites continue to run unchanged.

After the owner deploys, request a fresh HTTPS login page on EC2. Use normal certificate verification; if the test server uses an owner-approved test CA, supply `--cacert` for that CA rather than disabling verification:

```sh
umask 077
curl --fail --silent --show-error \
  --dump-header "$BACKUP/https.headers" --output /dev/null \
  'https://13.53.220.150/index.php?loginAction=loginPage'
grep -i '^Set-Cookie:' "$BACKUP/https.headers" \
  | sed -E 's/(Set-Cookie: [^=]+=)[^;]*/\1[redacted]/I'
```

Expect the configured session cookie (currently `PHPSESSID`) with `path=/`, `Secure`, `HttpOnly`, and `SameSite=Lax`. Also verify an existing session receives the attributes, login changes its session ID, logout expires the cookie with the same attributes, and CSRF-protected actions and revocation still work. Check the private error log for duplicate-start notices or errors. Do not publish session IDs, cookie jars or diagnostic headers. Local HTTP development should retain HttpOnly/SameSite and work only with the explicit development Secure opt-out.

Reference: PHP requires cookie parameters to be configured before starting each request's session; see the [session cookie parameter manual](https://www.php.net/manual/en/function.session-set-cookie-params.php). Startup/error-policy limitations are documented in the [PHP error configuration manual](https://www.php.net/manual/en/errorfunc.configuration.php).

### Rollback

Keep the tracked source and ignored-file edits paired. Restore the privately saved ignored file and the previous PHP revision only through the owner's normal clean-checkout rollback procedure; never overwrite unrelated local changes or credentials. Retain the server-level secure cookie/error INI defaults during rollback wherever possible: restoring the original insecure `session_start()` plus insecure Apache defaults would recreate the vulnerability. Keep testing closed until cookie attributes and authentication are verified again. No database migration or credential replacement is required by this correction.
