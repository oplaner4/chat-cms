# Chat CMS Plan 5: Operations and Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The template becomes deployable and operable on FTP-only PHP hosting: first setup from a browser, automatic clean-up, health checks (`site_health`, `cms check`), backups (`export_site`, `cms backup`/`restore`), hardened `.htaccess` and headers verified under mod_php and PHP-FPM, canonical-host enforcement on every dynamic route, the sign-in and media hand-offs from Plans 3–4, a release bundle, a complete README, and an end-to-end run through the real OAuth flow.

**Architecture:** A new `ChatCms\Ops\` namespace holds the operational services — `Cleanup` (hourly, at the end of a normal request), `Setup` (gated first run), `Health\*` (local checks and HTTP self-probes behind one `HealthCheck`), `Export\*` (zip backup, one-time download, restore). The front controller gains three cross-cutting steps: canonical-host check for every dynamic route, "not installed" handling, and the post-response clean-up. `.htaccess` files and generated per-release headers are verified by an HTTP test suite that runs against two Docker hosts (Apache + mod_php, Apache + PHP-FPM). The CLI (`app/bin/cms`) gets one command per operation, all thin wrappers over the same services.

**Tech Stack:** PHP 8.3, existing services from Plans 1–4, `ext-zip` (optional), `ext-curl` (self-probes), Docker Compose (two web services), PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` — §15 (operations), §5 (layout), §12 (live-site headers), §14 (security), §16 (testing), §3 (FTP-only, optional extensions); **§18 wins** where it differs. Roadmap with the hand-offs from Plans 3 and 4: `docs/superpowers/plans/2026-12-03-chat-cms-roadmap.md`.

## Global Constraints

- Plans 1–4 Global Constraints still apply (PHP 8.3, `declare(strict_types=1)`, namespace `ChatCms\`, no DB, Composer never on the host, snake_case for agent-facing names, no filesystem paths, secrets or stack traces in responses).
- **Do not open, copy or imitate `~/Documents/chat-cms-prototype`.**
- **Every operation works with FTP access plus the chat only** (spec §3, §15). The CLI is a convenience; each CLI command calls the same service a tool or request uses. No cron is assumed.
- **Clean-up** runs at most once per hour, at the end of a normal request, after the response is sent where `fastcgi_finish_request` exists; never more than one run at a time (non-blocking `flock` on `data/locks/cleanup.lock`); a failure in one step is logged to `data/logs/cleanup.log` and never reaches a response.
- **Setup** runs only when `config.php` has `'allow_setup' => true` **and** `data/` has no `installed` marker and no release. Otherwise it never seeds. With `allow_setup` false and no install, every dynamic route answers **503** "not installed" (generic text). Setup shows only "Installed" or a generic failure to the visitor; details go to `data/setup.log`.
- **Canonical host:** every dynamic route (`/mcp`, `/oauth/*`, `/.well-known/*`, `/signin`, `/signout`, `/_preview/*`, `/upload`, `/setup`, `/export`, `/_health/*`) answers **421** when the request's `Host` (host and port) differs from `base_url`'s. One helper decides; `McpEndpoint`'s own check delegates to it.
- **Live-site headers** (spec §12, §14) on every static response: `Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'` plus origins from `config.php` `csp_origins` (list of `https://host` strings, appended to `default-src`, `img-src`, `style-src`), `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: DENY`; `Strict-Transport-Security: max-age=31536000` on HTTPS responses only. Every `.htaccess` line must be valid under mod_php, PHP-FPM and LiteSpeed (no `php_flag`/`php_value` outside `<IfModule mod_php.c>`).
  _Note (2026-12-05): the live CSP also has `script-src 'self'` since the islands feature._
- **Backups** (`export_site`): a zip of `data/` **without** `auth/`, `locks/`, `preview/`, `cache/`, `logs/`, `exports/`; plus `public_html/media/` (without `.staging/`) only while it is under `export_max_media_bytes` (default 200 000 000); stored in `data/exports/`; one-time download link valid 15 min that also requires the requesting user's browser session; exports older than 24 h are deleted by clean-up. Without `ext-zip` the tool is disabled and says that `data/` and `public_html/media/` can be copied by FTP.
- **Restore** never overwrites an installed site without an explicit flag; zip entries are validated (no absolute paths, no `..`, no symlinks, only `data/…` and `media/…` prefixes) before anything is written.
- **Health check results** are a list of `{id, status: ok|warn|fail, message}`; `site_health` is publisher-only; messages never contain filesystem paths or secrets.
- Config additions (all optional, validated in `Config::fromFile` like the rest): `csp_origins` (list of `https://host`, default `[]`), `trusted_proxies` (list of IPs or CIDRs, default `[]`), `export_max_media_bytes` (positive int, default 200 000 000).
- New reserved slugs: `setup`, `export`, `_health` (added to `Ids::RESERVED`).

## Review Focus

1. **A fresh host where the forker uploaded the code but forgot `allow_setup`, or a restore that left `data/` empty** → every dynamic URL answers 503 "not installed", the static root does not 500, and nothing is ever seeded over existing data; with `allow_setup` on, exactly one setup runs even if two browsers hit it at once. → Task 2 (`setup_gates`, `setup_runs_once_under_concurrency`, `not_installed_is_503`).
2. **A request with a forged `Host` header** to any dynamic route (OAuth issuer, upload, export, setup) → 421, never a response built from the forged host. → Task 3 (`foreign_host_is_421_on_every_dynamic_route`).
3. **The `.htaccess` set behaves differently under PHP-FPM than under mod_php** (500s, PHP executing in `media/`, missing headers, `app/`/`data/` readable when placed under the web root) → the same HTTP assertions pass on both Docker hosts. → Task 4 (`HtaccessTest` run against both).
4. **A backup zip that contains auth secrets, or a crafted zip given to restore** (`../`, absolute paths, symlinks) → no `auth/` in exports; restore refuses before writing anything. → Task 7 (`export_excludes_secrets`, `restore_rejects_crafted_zip`).
5. **Clean-up deleting something it must keep** (a release folder within retention, the live release, media referenced by any version, a session or token still valid, a fresh upload) or blocking the request that triggered it → only expired/abandoned items go, and the response is unaffected even when a step throws. → Task 1 (`cleanup_keeps_what_is_live`, `cleanup_failure_never_reaches_response`).

---

## File Structure

```
app/src/Ops/
  Cleanup.php                hourly gate + steps (auth records, sessions, clients, uploads, stale releases, retention, exports, staging, tmp files)
  CanonicalHost.php          Host header vs base_url (host + port)
  Setup.php                  gated first run around Installer (lock, marker, setup.log)
  SetupController.php        GET/POST /setup
  Health/CheckResult.php     value object {id, status, message}
  Health/HealthCheck.php     runs LocalChecks + HttpProbes, ordered result list
  Health/LocalChecks.php     PHP/extensions/limits/dirs/flock/symlink/keys/config/code hash/content/templates
  Health/HttpProbes.php      self-requests to base_url (403s, headers, media, Authorization, HTTPS, base_url)
  Health/ProbeController.php GET /_health/auth (reports whether an Authorization header reached PHP)
  Export/SiteExporter.php    builds the zip, issues the one-time download
  Export/ExportController.php GET /export?t=
  Export/SiteRestorer.php    validates and extracts a backup zip
app/src/Mcp/Tools/OpsTools.php   site_health, export_site
app/.htaccess                     Require all denied (shipped)
public_html/.htaccess             hardened (headers, HSTS, not-installed route, dotfiles)
compose.yaml, Dockerfile.fpm, docker/fpm-httpd.conf   second web host: Apache + PHP-FPM
tests/Http/HtaccessTest.php       runs against CHATCMS_HTTP_BASE (both hosts via ./t-http)
tests/Http/EndToEndTest.php       full OAuth + MCP flow against CHATCMS_HTTP_BASE
t-http                            brings both hosts up, runs tests/Http against each, tears down
release                           builds dist/chat-cms-<version>.zip (no dev deps, no config, no data)
```
Modified: `public_html/index.php`, `app/src/App.php`, `app/src/Config.php`, `app/config.example.php`, `app/src/Ids.php`, `app/src/Paths.php`, `app/src/Mcp/McpEndpoint.php`, `app/src/Mcp/Tools/SiteTools.php`, `app/src/Mcp/Instructions.php`, `app/src/Render/FixedRoutes.php`, `app/src/Release/LiveSwitch.php`, `app/src/Install/Installer.php`, `app/src/Auth/{AuthStore,RateLimiter,TokenFamilies,AuthApp}.php`, `app/src/Auth/Http/{Requests,Router}.php`, `app/src/Auth/Clients/ClientRegistry.php`, `app/src/Auth/Upstream/OidcProvider.php`, `app/src/Auth/Sessions/BrowserSessions.php`, `app/src/Media/{MediaProcessor,UploadController}.php`, `app/src/Mcp/Tools/MediaTools.php`, `app/src/Mcp/ToolRunner.php`, `app/bin/cms`, `README.md`.

**Rulings taken in this plan (deviations from the spec text or open choices):**
- **Not-installed detection for static URLs:** `LiveSwitch` keeps a marker file `public_html/releases/.live` (written whenever a release goes live); the root `.htaccess` routes everything to `index.php` while that file is missing, so a fresh upload shows 503 / the setup link instead of an Apache 404 or 500.
- **App/data under the web root:** `index.php` and `app/bin/cms` look for `app/` next to `public_html/` first, then inside it; `app/.htaccess` (shipped) and `data/.htaccess` (written by setup) deny all; the health check verifies both answer 403/404.
- **Setup is a button, not a side effect:** `GET /setup` shows an "Install" button and `POST /setup` installs, so link previewers and prefetchers cannot trigger it.
- **LiteSpeed** is covered by the rule that every directive is valid there (no bare `php_flag`); Docker verifies mod_php and PHP-FPM (spec §16 names those two).
- **Static files are served for any `Host`** (they are public); 421 applies to dynamic routes only.
- **OIDC identity tied to the issuer:** one provider per site, so the OIDC provider refuses ID tokens and userinfo from an issuer other than the discovery document's, and the allow-list keeps `id` = `sub`.
- **DNS timeout (`RES_OPTIONS`) health check from the Plan 3 hand-off is dropped:** PHP cannot observe it reliably; `SafeFetcher` already has its own timeouts.
- **The real-client end-to-end run** (Claude Code against the dev host) is the last step and needs the user's browser; everything else is automated (Task 10's `EndToEndTest` drives the same OAuth flow with the dev provider).

---

### Task 1: Clean-up runner

**Files:**
- Create: `app/src/Ops/Cleanup.php`
- Modify: `app/src/Auth/AuthStore.php` (purgeExpired takes kind locks, removes stray `*.tmp.*`), `app/src/Auth/Clients/ClientRegistry.php` (negative CIMD cache), `app/src/App.php`, `public_html/index.php`, `app/bin/cms` (`gc`)
- Test: `tests/Integration/Ops/CleanupTest.php`, `tests/Integration/Auth/AuthStoreTest.php`, `tests/Integration/Auth/ClientRegistryTest.php`

**Interfaces — Consumes:** `AuthStore::purgeExpired()`, `MediaLibrary::sweepAbandoned()`, `ReleaseService::sweepStale()`, `Retention::prune(int)`, `LiveSwitch`, `Config::$retention`. **Produces:**
```php
final class Cleanup {
    public const INTERVAL = 3600;
    public function __construct(App $app, Clock $clock) {}
    /** Runs when the last run (data/cleanup-last, a unix time) is ≥ INTERVAL ago and the cleanup lock is free. @return ?array<string,int> step => count, null when skipped */
    public function maybeRun(): ?array;
    /** Every step; a step that throws is logged and counted as -1, the rest still run. @return array<string,int> */
    public function run(): array;   // steps: auth_records, stale_releases, retention, abandoned_media, exports (data/exports/* older than 86400 s), staging (media/.staging older than 1 h, via sweepAbandoned)
}
// ClientRegistry: a CIMD document that failed to load or validate is remembered for 300 s (kind 'cimd_failed'); find() returns null without fetching during that time.
```
`index.php`: after `SapiEmitter::emit`, call `fastcgi_finish_request()` when it exists, then `$app->cleanup()->maybeRun()` inside its own try/catch (log, never rethrow). `cms gc` calls `run()` and prints the counts.

- [ ] **Step 1: Write the failing tests**
```php
public function test_runs_at_most_hourly(): void { /* maybeRun() → array; again → null; clock +3601 s → array */ }
public function test_cleanup_keeps_what_is_live(): void {   // Review Focus 5
    /* publish 22 releases with retention 20 → only folders beyond 20 removed, live folder kept; an unexpired session and an unexpired refresh token kept, expired ones gone; media used by an old page version kept; a 2-day-old unused upload kept; a 'rendering' release older than 10 min → failed */ }
public function test_removes_old_exports_and_tmp_files(): void { /* data/exports/x.zip mtime 25 h ago → gone, 1 h ago → kept; data/auth/sessions/abc.json.tmp.123 → gone */ }
public function test_cleanup_failure_never_reaches_response(): void {   // Review Focus 5
    /* a step that throws (e.g. make data/exports a file) → run() returns -1 for that step, others counted; data/logs/cleanup.log has the class name, not a path */ }
public function test_second_runner_skips_while_locked(): void { /* hold data/locks/cleanup.lock in a child process (proc_open + flock) → maybeRun() returns null immediately */ }
// ClientRegistryTest
public function test_failed_cimd_is_not_refetched_for_five_minutes(): void { /* fetch closure counts calls: 404 → find() null twice with one fetch; +301 s → fetch again */ }
// AuthStoreTest
public function test_purge_takes_kind_locks_and_removes_tmp_files(): void { /* stray *.tmp.* removed; purge while another process holds the kind lock waits (child process) */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Ops/CleanupTest.php` → FAIL. **Step 3: Implement** (`App::cleanup(): Cleanup`). **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(ops): add the hourly clean-up`

---

### Task 2: Gated first setup and "not installed"

**Files:**
- Create: `app/src/Ops/{Setup,SetupController}.php`, `app/templates-system/{setup,setup-done,not-installed}.html.twig`, `app/.htaccess`
- Modify: `app/src/Install/Installer.php` (writes `data/.htaccess`), `app/src/Release/LiveSwitch.php` (`public_html/releases/.live` marker), `app/src/Ids.php` (reserved slugs), `app/src/Paths.php` (`fromPublic(string $publicDir)` finds `app/` next to or inside it), `public_html/index.php`, `public_html/.htaccess`, `app/bin/cms`
- Test: `tests/Integration/Ops/SetupTest.php`, `tests/Unit/PathsTest.php`, `tests/Http/SmokeTest.php`

**Interfaces — Produces:**
```php
final class Setup {
    public function __construct(App $app, Clock $clock) {}
    public function allowed(): bool;     // config allow_setup && !installed && no release
    public function installed(): bool;   // Installer::isInstalled()
    /** Under data/locks/setup.lock (blocking). Re-checks allowed() inside the lock. Writes data/setup.log on failure. @throws AlreadyInstalled|\RuntimeException */
    public function run(): Manifest;
}
final class SetupController { public function __construct(Setup $s, Html $html) {}
    public function show(ServerRequestInterface $r): ResponseInterface;     // allowed → page with POST button; installed → 404; not allowed → 404
    public function install(ServerRequestInterface $r): ResponseInterface;  // POST: "Installed" (200) or generic failure (500, incident id); not allowed → 404
}
// Paths::fromPublic(string $publicDir): self — app/ = dirname($publicDir)/app if it exists, else $publicDir/app; data/ next to that app/; CHATCMS_DATA / CHATCMS_PUBLIC still override.
```
Front controller order (Task 3 later inserts the canonical-host check first): if not installed and path is not `/setup`: 503 `not-installed` page (`Retry-After: 3600`, text says "This site is not installed yet." and, only when `allow_setup` is on, links `/setup`) → router. `public_html/.htaccess`: `RewriteCond %{DOCUMENT_ROOT}/releases/.live !-f` + `RewriteRule ^ index.php [L]` before the release catch-all; `RewriteRule ^setup$ index.php [L]`. `cms init` uses `Setup::run()` with the same gate except `allow_setup` (CLI users have shell access): it refuses only when installed.

- [ ] **Step 1: Write the failing tests**
```php
public function test_setup_gates(): void {   // Review Focus 1
    /* allow_setup false → show/install 404; true + fresh data → show 200 with a form, POST → "Installed", data/installed, data/.htaccess "Require all denied", public_html/releases/.live; POST again → 404; allow_setup true but data has releases and no marker → 404 and nothing seeded */ }
public function test_setup_runs_once_under_concurrency(): void { /* two child processes call Setup::run() → exactly one release r_0001, one AlreadyInstalled */ }
public function test_failure_is_generic_and_logged(): void { /* make templates invalid → 500 page without details; data/setup.log has the message */ }
// SmokeTest (php -S, real index.php)
public function test_not_installed_is_503(): void { /* empty data, allow_setup false → /mcp, /oauth/authorize, /upload → 503 with Retry-After; body has no /setup link */ }
// PathsTest
public function test_from_public_finds_app_next_to_or_inside(): void { /* both layouts; env overrides win */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(ops): add the gated first setup`

---

### Task 3: Canonical host, HEAD, CORS and live-site headers

**Files:**
- Create: `app/src/Ops/CanonicalHost.php`
- Modify: `public_html/index.php`, `app/src/Mcp/McpEndpoint.php`, `app/src/Auth/Http/Router.php`, `app/src/Render/FixedRoutes.php`, `app/src/Config.php`, `app/config.example.php`, `public_html/.htaccess`
- Test: `tests/Unit/Ops/CanonicalHostTest.php`, `tests/Unit/Auth/RouterTest.php`, `tests/Integration/Render/FixedRoutesTest.php` (or the existing renderer test that covers `.htaccess`), `tests/Http/SmokeTest.php`, `tests/Unit/ConfigTest.php`

**Interfaces — Produces:**
```php
final class CanonicalHost { public static function matches(Config $c, string $hostHeader): bool; }   // case-insensitive host, explicit default port allowed (example.com:443 for https), IPv6 literal in brackets
// Router: HEAD falls back to the GET handler of the same path with the body removed (Content-Length kept).
// Config gains: public array $cspOrigins; public array $trustedProxies; public int $exportMaxMediaBytes.
```
- `index.php` rejects with 421 (plain text "Misdirected request") before routing when `CanonicalHost::matches` is false; `McpEndpoint::hostMatches` delegates to it.
- `/mcp` and the two protected-resource metadata paths answer CORS for browser MCP clients: `Access-Control-Allow-Origin: *`, `Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version`, `Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id`, preflight `OPTIONS` → 204 (no cookies are ever accepted there, so `*` is safe). Check what `McpEndpoint` already sends before adding.
- The release `.htaccess` (`FixedRoutes`) gains the live-site header block from Global Constraints inside `<IfModule mod_headers.c>`, with `csp_origins` appended; the root `.htaccess` gains HSTS (`Header always set Strict-Transport-Security "max-age=31536000" "expr=%{HTTPS} == 'on'"`), `X-Content-Type-Options` for everything, and denies dotfiles except `.well-known`.

- [ ] **Step 1: Write the failing tests**
```php
public function test_canonical_host(): void { /* base https://example.com: example.com ok, EXAMPLE.com ok, example.com:443 ok, example.com:8443 no, evil.com no, '' no; base http://localhost:8080: localhost:8080 ok, localhost no */ }
public function test_foreign_host_is_421_on_every_dynamic_route(): void {   // Review Focus 2 — SmokeTest
    /* Host: evil.example on /mcp, /.well-known/oauth-authorization-server, /oauth/authorize, /signin, /_preview/, /upload?t=x, /setup, /export?t=x, /_health/auth → 421 each */ }
public function test_head_uses_get_handler_without_body(): void { /* Router: HEAD /x with GET handler → 200, empty body, same headers */ }
public function test_release_htaccess_has_live_headers(): void { /* rendered .htaccess contains the CSP with a configured https://cdn.example in default-src/img-src/style-src, nosniff, Referrer-Policy, X-Frame-Options; still has ErrorDocument and redirects */ }
public function test_csp_origins_validation(): void { /* 'http://x' → SchemaError; 'https://x/path' → SchemaError; 'https://cdn.example' ok */ }
public function test_mcp_cors_preflight(): void { /* SmokeTest: OPTIONS /mcp with Origin → 204 + the allow headers; POST without token → 401 with Access-Control-Expose-Headers containing WWW-Authenticate */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(ops): enforce the canonical host and send the live-site headers`

---

### Task 4: Two Docker hosts and the `.htaccess` verification suite

**Files:**
- Create: `Dockerfile.fpm`, `docker/fpm-httpd.conf`, `tests/Http/HtaccessTest.php`, `t-http`
- Modify: `compose.yaml` (service `web-fpm` on port 8081: `httpd` + `php:8.3-fpm` in one image or two services sharing the volume — implementer's choice, same UID handling as `web`), `public_html/.htaccess`, `public_html/media/.htaccess`, `app/.htaccess` only if a test proves a directive broken
- Test: `tests/Http/HtaccessTest.php` (skipped unless `CHATCMS_HTTP_BASE` is set)

**Interfaces — Produces:** `./t-http` — builds and starts `web` (mod_php, :8080) and `web-fpm` (PHP-FPM via `proxy_fcgi`, :8081) on a disposable copy of the site (seeded with `cms init` into a temp data dir mounted for both), runs `phpunit tests/Http/HtaccessTest.php` once per host with `CHATCMS_HTTP_BASE=http://localhost:<port>`, then tears both down; exit code non-zero if either run fails. It must not touch the developer's own `data/`.

`HtaccessTest` assertions (each against the host under test):
```php
public function test_live_pages_and_headers(): void { /* GET / → 200 html, CSP/nosniff/Referrer-Policy/X-Frame-Options present; GET /missing → 404 with the rendered 404 page; a redirect from the manifest → 301 */ }
public function test_dynamic_routes_reach_php(): void { /* /mcp POST without token → 401 + WWW-Authenticate; /.well-known/oauth-protected-resource → 200 JSON */ }
public function test_authorization_header_reaches_php(): void { /* GET /_health/auth with Authorization: Bearer x → {"authorization_seen":true} (Task 6 adds the route; until then this test is marked incomplete) */ }
public function test_media_never_executes(): void {   // Review Focus 3
    /* write public_html/media/m_000000000000/x.php ('<?php echo "RAN";') via the shared volume → 403, body never RAN; x.php.jpg → served as image/jpeg or 403, never RAN; /media/ → 403/404; /media/.staging/ → 404; a PDF → Content-Disposition attachment; nosniff on media */ }
public function test_private_dirs_denied(): void { /* /data/, /app/config.php, /releases/../app — every one 403 or 404, never 200 or 500 */ }
public function test_no_500_anywhere(): void { /* every URL above: status < 500 */ }
```
- [ ] **Step 1: Build the FPM host** and confirm `curl -sI http://localhost:8081/` answers.
- [ ] **Step 2: Write `HtaccessTest`** and run `./t-http` → record which assertions fail on which host.
- [ ] **Step 3: Fix the `.htaccess` files** until both hosts pass; every change keeps the LiteSpeed rule (no bare `php_flag`).
- [ ] **Step 4: Run** `./t-http` → both PASS; `./t` green (HtaccessTest skipped there).
- [ ] **Step 5: Commit** — `test(ops): verify the htaccess set under mod_php and php-fpm`

---

### Task 5: Local health checks and `cms check`

**Files:**
- Create: `app/src/Ops/Health/{CheckResult,HealthCheck,LocalChecks}.php`
- Modify: `app/src/App.php`, `app/bin/cms` (`check`, exit 1 when any `fail`)
- Test: `tests/Integration/Ops/LocalChecksTest.php`

**Interfaces — Produces:**
```php
final readonly class CheckResult { public function __construct(public string $id, public string $status /* ok|warn|fail */, public string $message) {} }
final class LocalChecks {
    /** @param ?\Closure(string $name): bool $extLoaded @param ?\Closure(string $ini): string $ini @param ?\Closure(string $name): string|false $env  seams for tests */
    public function __construct(App $app, ?\Closure $extLoaded = null, ?\Closure $ini = null, ?\Closure $env = null) {}
    /** @return list<CheckResult> */ public function run(): array;
}
final class HealthCheck { public function __construct(LocalChecks $local, ?HttpProbes $http = null) {}
    /** @return list<CheckResult> local first, then HTTP (Task 6) */ public function run(): array; }
```
Checks and their ids (status in brackets when not ok):
- `php_version` [fail < 8.3]; `ext_required` (json, fileinfo, gd, mbstring, openssl, curl) [fail, names missing]; `ext_zip` [warn: export disabled]; `ext_exif` [warn: orientation not applied]; `gd_webp` [warn: variants in original format].
- `memory_limit` [warn below 256M, message gives the resulting max megapixels from `MediaLimits`]; `upload_limits` [ok, reports effective `max_bytes`].
- `writable` (data/, data/auth/, public_html/media/, public_html/releases/) [fail]; `flock` (try a non-blocking lock twice from two handles) [fail]; `pointer` (LiveSwitch mode; symlink matches `current.json`, else repaired and reported) [warn on repair, fail when no live release].
- `keys` (data/auth/keys exists → files mode 0600, dir 0700) [fail when wider]; `allow_setup` [warn while true after install].
- `signin` [warn when not configured: "only dev tokens can sign in"]; `dev_auth` [**fail** when `CHATCMS_DEV_AUTH=1`, `dev_tokens` non-empty or `signin.provider` = `dev` while `base_url` is not `http://localhost…`].
- `code_changed` [warn with the rerender hint]; `content_valid` (draft and live entries against the current schema) [fail, lists `type/id` with the first error each].
- `templates_raw` (`|raw` in `app/templates/**` on anything other than `|markdown|raw`) [warn, lists template names].

- [ ] **Step 1: Write the failing tests**
```php
public function test_healthy_site_is_all_ok_or_expected_warnings(): void { /* shipped site, installed: no fail; ids present in the documented order */ }
public function test_missing_extension_and_memory(): void { /* extLoaded closure without zip/exif → warn ext_zip, ext_exif; memory 128M → warn memory_limit message contains '7' (megapixels) */ }
public function test_dev_auth_on_public_base_url_fails(): void { /* base https://example.com + env CHATCMS_DEV_AUTH=1 → fail dev_auth; same with dev_tokens; localhost → ok */ }
public function test_keys_permissions(): void { /* chmod 0644 on the private key → fail keys */ }
public function test_invalid_content_and_raw_templates(): void { /* entry violating a schema change → fail content_valid naming it; template with {{ x|raw }} → warn templates_raw naming the file; {{ x|markdown|raw }} → ok */ }
public function test_pointer_repair_is_reported(): void { /* point symlink at an older release → warn pointer and symlink fixed */ }
public function test_messages_have_no_paths(): void { /* no message contains the temp root path */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(ops): add the local health checks and cms check`

---

### Task 6: HTTP self-probes and the `site_health` tool

**Files:**
- Create: `app/src/Ops/Health/{HttpProbes,ProbeController}.php`, `app/src/Mcp/Tools/OpsTools.php` (with `site_health`; Task 7 adds `export_site`)
- Modify: `public_html/index.php`, `public_html/.htaccess` (`^_health/auth$`), `app/src/Mcp/McpEndpoint.php`, `app/src/Mcp/Instructions.php` (none needed unless the tool list text changes), `tests/Support/McpHarness.php`
- Test: `tests/Integration/Ops/HttpProbesTest.php`, `tests/Integration/Mcp/OpsToolsTest.php`, `tests/Http/HtaccessTest.php` (un-skip the Authorization probe)

**Interfaces — Produces:**
```php
final class HttpProbes {
    /** @param ?\Closure(string $method, string $url, array $headers): array{status:int, headers:array<string,string>, body:string} $http default curl, 5 s timeout, no redirects, TLS verified
     *  @param ?string $probeBase default Config::$baseUrl; env CHATCMS_PROBE_BASE overrides (Docker: the container reaches itself on http://localhost) */
    public function __construct(Config $c, ?\Closure $http = null, ?string $probeBase = null) {}
    /** @return list<CheckResult> */ public function run(): array;
}
final class ProbeController { public function auth(ServerRequestInterface $r): ResponseInterface; }   // JSON {"authorization_seen": bool}, Cache-Control no-store
```
Probes (ids): `reachable` (GET `/.well-known/oauth-protected-resource` → 200 and its `resource` = `{base_url}/mcp`) [fail: "the site does not answer at base_url"; when unreachable every other probe is reported `warn` "skipped"]; `https` [warn when base_url is http and not localhost]; `private_dirs` (`/app/config.php`, `/data/installed`, `/data/audit-<year>.log` → 403/404) [fail when 200]; `media_folder` (`/media/m_000000000000/probe.txt` → 403/404, not 500) [fail on 5xx]; `live_headers` (GET `/` has CSP, nosniff, X-Frame-Options; HSTS when https) [warn listing missing]; `authorization_header` (GET `/_health/auth` with `Authorization: Bearer probe` → seen) [fail: "the host strips the Authorization header; see README"]; `upstream` (signin configured: GET the OIDC discovery URL or `https://github.com/login/oauth/authorize` → < 500) [warn].
`site_health` (publisher, read_only): `{status: worst of all, checks: [{id, status, message}], checked_at}`.

- [ ] **Step 1: Write the failing tests**
```php
public function test_probe_results(): void { /* fake http closure: all good → all ok; /app/config.php 200 → fail private_dirs; /media probe 500 → fail media_folder; missing CSP → warn live_headers listing it; /_health/auth seen false → fail authorization_header */ }
public function test_unreachable_site_skips_the_rest(): void { /* closure throws → reachable fail, others warn 'skipped' */ }
public function test_probe_controller(): void { /* with and without Authorization */ }
public function test_site_health_tool(): void { /* publisher → status + checks; editor → Forbidden; no paths in output */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green; `./t-http` green (Authorization probe passes on both hosts).
- [ ] **Step 5: Commit** — `feat(ops): add HTTP self-probes and the site_health tool`

---

### Task 7: Backup and restore

**Files:**
- Create: `app/src/Ops/Export/{SiteExporter,ExportController,SiteRestorer}.php`
- Modify: `app/src/Mcp/Tools/OpsTools.php` (`export_site`), `app/src/Mcp/Tools/SiteTools.php` (`disabled_features`), `public_html/index.php`, `public_html/.htaccess` (`^export$`), `app/bin/cms` (`backup`, `restore <zip> [--replace]`), `app/src/App.php`
- Test: `tests/Integration/Ops/SiteExporterTest.php`, `tests/Integration/Ops/SiteRestorerTest.php`, `tests/Integration/Ops/ExportControllerTest.php`, `tests/Integration/Mcp/OpsToolsTest.php`

**Interfaces — Produces:**
```php
final class SiteExporter {
    public function __construct(App $app, AuthStore $store, Clock $clock, ?\Closure $zipAvailable = null) {}
    public function available(): bool;                                  // ext-zip loaded
    /** @return array{file:string /* name only */, bytes:int, media_included:bool, media_bytes:int} */
    public function build(): array;                                     // under the write lock (consistent snapshot)
    /** @return array{download_id:string, url_token:string, expires_at:string} */
    public function issueDownload(Actor $a, string $file): array;       // AuthStore kind 'export_links', 900 s, bound to actor id
    /** Single use. Null when missing/expired/wrong user. @return ?string absolute zip path */
    public function claimDownload(string $token, string $actorId): ?string;
}
final class ExportController { public function __construct(SiteExporter $e, BrowserSessions $s, Config $c) {}
    public function download(ServerRequestInterface $r): ResponseInterface; }   // GET /export?t=: no session → 302 /signin?return=…; wrong user/expired/used → 410; else streams the zip (Content-Disposition attachment, no-store)
final class SiteRestorer {
    public function __construct(Paths $p) {}
    /** Validates every entry first; refuses when data/installed exists unless $replace. Extracts data/… into data/ and media/… into public_html/media/. @throws \RuntimeException with a person-readable reason */
    public function restore(string $zipPath, bool $replace = false): void;
}
```
Zip layout: `data/…` and `media/…`, plus `manifest.json` `{created_at, release, media_included}`. `export_site` (publisher): when `available()` is false → `{available: false, message: "The zip extension is not installed; copy data/ and public_html/media/ by FTP instead."}`; else `{url: "{base_url}/export?t=…", expires_at, bytes, media_included, message}` (message says media was left out above the limit and must be copied by FTP). Without a `signin` section there is no browser session, so `export_site` builds the zip but answers that the download needs browser sign-in and points to `cms backup` or FTP. `describe_site` gains `disabled_features: list<{feature, reason}>` (`export_site` without zip; `photo_orientation` without exif). After `cms restore`, the CLI runs `rerender` and prints the live release; the README describes the FTP restore (upload `data/` and `media/`, then call `rerender`).

- [ ] **Step 1: Write the failing tests**
```php
public function test_export_excludes_secrets(): void {   // Review Focus 4
    /* data/auth/keys, data/auth/sessions, data/locks, data/preview, data/cache, data/logs, data/exports exist → none in the zip; entries, releases manifests, audit, installed present; media included under the limit; above it (limit 1 byte) → media_included false, no media/ entries */ }
public function test_download_is_single_use_and_bound(): void { /* claim with another actor → null; with the right one → path; again → null; +901 s → null */ }
public function test_controller_requires_session(): void { /* no session → 302 to /signin; session of the issuer → 200 application/zip attachment; other user → 410 */ }
public function test_restore_rejects_crafted_zip(): void {   // Review Focus 4
    /* entries '../x', '/etc/x', 'data/../../x', 'other/x', a symlink entry (external attributes) → RuntimeException and nothing written */ }
public function test_restore_round_trip(): void { /* export, wipe data and media, restore → same draft revision and entries; rerender works; restore over installed without replace → refused */ }
public function test_export_tool_without_zip(): void { /* zipAvailable false → available false + message; describe_site disabled_features lists export_site */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(ops): add export_site, cms backup and cms restore`

---

### Task 8: Sign-in hand-offs from Plan 3

**Files:**
- Modify: `app/src/Auth/RateLimiter.php`, `app/src/Auth/Http/Requests.php`, `app/src/Auth/TokenFamilies.php`, `app/src/Auth/Sessions/BrowserSessions.php`, `app/src/Auth/Upstream/OidcProvider.php`, `app/src/Auth/Controllers/{AuthorizeController,TokenController}.php` (audit events), `app/src/Auth/AuthApp.php`, `app/bin/cms` (`revoke-user <provider:id>`), `README.md` (known limitation: one sign-in flow per browser at a time)
- Test: `tests/Unit/Auth/RequestsTest.php`, `tests/Integration/Auth/{RateLimiterTest,TokenFamiliesTest,BrowserSessionsTest,OidcProviderTest}.php`, `tests/Integration/Auth/AuditEventsTest.php`

**Interfaces — Produces:**
```php
// Requests::ip(ServerRequestInterface $r, array $trustedProxies = []): string — REMOTE_ADDR, unless it is in $trustedProxies (IP or CIDR), then the right-most X-Forwarded-For address that is not itself trusted.
// RateLimiter buckets IPv6 addresses by their /64 prefix.
// BrowserSessions::endAllFor(string $userId): int — scans kind 'sessions'.
// App/CLI: cms revoke-user github:1234 → TokenFamilies::revokeByUser + BrowserSessions::endAllFor; prints counts; audit 'user.revoked' (actor null, details {user, families, sessions}).
// Audit events added: 'consent.given' {client_id, client_name}, 'token.revoked' {client_id}, 'auth_code.reused' {client_id}, 'refresh.reuse_detected' {family} (if not already logged).
// OidcProvider: refuses (UpstreamFailed) an ID token / userinfo whose 'iss' differs from the discovery issuer; Identity stays ('oidc', sub, …).
```
- [ ] **Step 1: Write the failing tests**
```php
public function test_ip_with_trusted_proxies(): void { /* no trust → REMOTE_ADDR even with XFF; trusted 10.0.0.0/8, REMOTE 10.1.1.1, XFF "1.2.3.4, 10.2.2.2" → 1.2.3.4; untrusted REMOTE → REMOTE */ }
public function test_ipv6_shares_a_64_bucket(): void { /* 2001:db8:1:2::1 and 2001:db8:1:2::ffff share the limit; 2001:db8:1:3::1 does not */ }
public function test_revoke_user_ends_tokens_and_sessions(): void { /* two families + two sessions for bob, one for alice → bob's gone, alice's kept */ }
public function test_audit_events(): void { /* consent approve → consent.given; /oauth/revoke → token.revoked; code used twice → auth_code.reused */ }
public function test_oidc_issuer_mismatch_refused(): void { /* FakeUpstream userinfo/ID token with another iss → UpstreamFailed, signin.denied audited */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (`trusted_proxies` from Config, Task 3). **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add revoke-user, proxy-aware limits and more audit events`

---

### Task 9: Media hand-offs from Plan 4

**Files:**
- Modify: `app/src/Media/MediaProcessor.php`, `app/src/Media/UploadController.php`, `app/src/Media/UploadTickets.php`, `app/src/Mcp/ToolArgs.php` or `app/src/Mcp/ToolRunner.php` (expose the raw claims to handlers), `app/src/Mcp/Tools/MediaTools.php`
- Test: `tests/Integration/Media/{MediaProcessorTest,UploadControllerTest}.php`, `tests/Integration/Mcp/MediaToolsTest.php`

**Interfaces — Produces:**
- Images whose variant (or original, for WebP output) would exceed 16 383 px in either dimension: variants fall back to the original format (JPEG for JPEG/WebP input with no alpha, PNG otherwise); a WebP original above 16 383 px is rejected with `MediaRejected('too_many_pixels', …)` asking for a smaller image. Never an internal error.
- Tool handlers receive the caller's claims (`provider`, `uid`, `client`) next to the `Actor` (e.g. `ToolArgs::claims(): array`) — `request_upload` uses them instead of splitting `Actor::$id`.
- A removed user posting to an upload link: the status becomes `rejected` with reason `not_allowed` and `attempts_left: 0`; `check_upload` explains it.

- [ ] **Step 1: Write the failing tests**
```php
public function test_tall_image_gets_a_safe_variant(): void { /* PNG 1000×25000 (header-only fixture is not enough — use a real narrow image, e.g. 10×17000, with variant width forced to 8 via config) → variants written in PNG, no exception */ }
public function test_tall_webp_original_is_rejected(): void { /* if GD cannot encode the fixture at all, assert MediaRejected too_many_pixels */ }
public function test_request_upload_uses_claims(): void { /* provider name 'my:idp' in claims → ticket claims exact */ }
public function test_removed_user_status_is_not_allowed(): void { /* status rejected, reason not_allowed, attempts_left 0; check_upload can_retry false */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `fix(media): close the media hand-off items`

---

### Task 10: Release bundle, README and the end-to-end run

**Files:**
- Create: `release`, `tests/Http/EndToEndTest.php`, `LICENSE` (MIT, if absent)
- Modify: `README.md` (rewrite), `t-http` (also runs `EndToEndTest` per host), `app/config.example.php` (every key documented), `.gitignore` (`/dist/`)
- Test: `tests/Http/EndToEndTest.php` (skipped unless `CHATCMS_HTTP_BASE`), `tests/Unit/ReleaseScriptTest.php` (optional: checks the zip listing)

**Interfaces — Produces:**
- `./release [version]` → `dist/chat-cms-<version>.zip` built in Docker from a clean export of `HEAD` (`git archive`): `composer install --no-dev --optimize-autoloader --classmap-authoritative` into `app/vendor`; contains `app/` (no `config.php`), `public_html/` (`index.php`, `.htaccess`, `media/.htaccess`), `README.md`, `LICENSE`; never `data/`, `tests/`, `docs/`, dotfiles other than `.htaccess`, dev packages.
- `EndToEndTest` (dev provider, `CHATCMS_DEV_AUTH=1`, against a seeded disposable site): DCR → `/oauth/authorize` (PKCE S256, `resource`) → consent approve → dev sign-in → `/oauth/continue` → code → `/oauth/token` → MCP `initialize` + `tools/list` with the token → `describe_site` → `request_upload` + POST a PNG to the link → `check_upload` done → `save_entry` hero with the image → `preview` → publish (`draft_revision`) → `GET /` shows the image URL → refresh-token rotation → `/oauth/revoke` → next MCP call 401.
- README sections, in order: what it is; requirements (PHP 8.3 + extensions, Apache/LiteSpeed with `.htaccess`, optional curl/zip/exif, recommended `memory_limit` 256M); **deploy on FTP-only hosting** (download the release zip or run `./release`; upload `app/` and `public_html/` contents; where `data/` goes; layout when everything must sit under the web root; set `allow_setup` → open `/setup` → Install → set it back); config reference (every key); sign-in (existing section); connecting claude.ai / Claude Desktop / Claude Code; content model and customising `schema.php` and templates (`rerender` after uploads); images and files (existing section); operations table (setup, `site_health`, `rerender`, `export_site`, restore by FTP and `cms restore`, clean-up, remove a user); security notes (public-before-publish media, dev auth never on public hosts, `Authorization` header and `CGIPassAuth`); known limitations (one sign-in flow per browser at a time, scale of a few hundred pages, rendering in one request); development (`./t`, `./t-http`, Docker).

- [ ] **Step 1: Write `EndToEndTest`** and run it via `./t-http` → it fails only where something is really missing; fix forward in the owning code with a test.
- [ ] **Step 2: Write `release`**; run it; list the zip (`unzip -l`) and check the rules above; unpack it into a scratch folder and run `php -l` on `public_html/index.php` with the bundled vendor.
- [ ] **Step 3: Rewrite README** per the outline; every command in it was run once during this task (record outputs in the report).
- [ ] **Step 4: Run** `./t` and `./t-http` → green.
- [ ] **Step 5: Commit** — `docs(readme): document deployment and operations` and `build(release): add the release bundle script` (two commits).
- [ ] **Step 6: Real client check (needs the user):** with the dev host up (`docker compose up -d web`, dev provider), the user runs `claude mcp add --transport http website http://localhost:8080/mcp`, completes the browser sign-in, and asks Claude to describe the site, add an image to a page and publish. The controller stops here, asks the user to do it, and records the outcome in the roadmap.

---

## Self-review notes

- **Spec coverage:** §15 operations table — first setup (gate, marker, 503, setup.log, generic page: Task 2), health check (every item in §15's list: Tasks 5–6), re-render (exists; CLI parity), backup (Task 7 incl. media limit, zip-less fallback, session-bound one-time link), restore (Task 7 + README), clean-up (Task 1, incl. exports and retention; audit log is already yearly per file), remove a user (Task 8 `revoke-user`); §5 `.htaccess` for app/data under the web root (Task 2) and verified (Tasks 4, 6); §12 live-site headers with configured origins (Task 3); §14 host forgery 421 (Task 3), HSTS (Task 3), backup leaking credentials (Task 7); §16 two PHP modes (Task 4), end-to-end with a real client (Task 10 step 6); §3 optional extensions reported (Tasks 5, 7 `disabled_features`). Roadmap hand-offs from Plan 3 (purge with locks and tmp files: Task 1; revoke-user: Task 8; health items: Tasks 5–6; HSTS and static headers: Task 3; backups exclude auth: Task 7; proxy IP and /64: Task 8; audit events: Task 8; CIMD negative cache: Task 1; OIDC issuer: Task 8; CORS and HEAD: Task 3; one-flow limitation documented: Tasks 8, 10) and Plan 4 (sweep scheduling and staging: Task 1; media `.htaccess` under FPM: Task 4; media probe and exif/memory warnings: Tasks 5–6; tall images, raw claims, upload not_allowed: Task 9).
- **Dropped with a ruling:** the `RES_OPTIONS` DNS-timeout check (see rulings).
