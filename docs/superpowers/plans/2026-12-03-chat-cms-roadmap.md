# Chat-managed website template: implementation roadmap

**Spec:** `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` (approved; §18 holds the amendments from the pre-planning checks and wins where it differs).

The spec covers five subsystems. Each gets its own plan, and each plan ends with working, testable software. Plans are written one at a time, each just before it is executed, so that it can use the real interfaces the previous plan produced.

| # | Plan | Delivers | Depends on | Status |
|---|---|---|---|---|
| 1 | **Content core** | New repository; schema, validation, versioned store, shared draft, patching, Twig rendering, publish / rollback / rerender, preview render, audit log, CLI that installs and renders a demo site | none | done (merged to main) |
| 2 | **MCP server** | `/mcp` endpoint on the Docker test host with all content and release tools, role checks, server instructions, agent-readable errors; authenticated by a test-only token validator | 1 | done (merged to main) |
| 3 | **Sign-in** | OAuth authorization server (CIMD + dynamic registration, consent, PKCE, tokens, refresh, revoke), GitHub and OIDC upstream, allow-list and roles, browser sessions, preview served to signed-in users | 2 | done (merged to main) |
| 4 | **Media** | Upload links, type/size/pixel checks, re-encoding with orientation, variants, import from URL with the SSRF-safe fetcher, media tools, `purge_media` | 2, (3 for sessions) | done (merged to main) |
| 5 | **Operations and hardening** | Gated first setup, `site_health`, `export_site`, automatic clean-up, `.htaccess` files and security headers for mod_php / PHP-FPM, base-URL enforcement, README, end-to-end check with a real MCP client | 1–4 | done (merged to main); real-client check with Claude Code passed |
| 6 | **Tailwind default styling** | Tailwind v4 source and tokens, built stylesheet inlined into the layout, `./css`, `styles_built` check, staleness guards in tests and `./release`; spec `2026-12-04-tailwind-default-styling-design.md` | 1 | done (on branch tailwind-styling) |

## Decisions shared by all plans

- **New repository**, working name `chat-cms`, at `~/Documents/chat-cms`. Nothing is copied from the prototype repository; its code and structure must not be used as a model (spec, top note). Task 1 of plan 1 copies only the spec and the plans into `docs/`.
- **PHP 8.3+**, `declare(strict_types=1)` in every file, namespace `ChatCms\`, PSR-4 from `app/src/`.
- **Layout** as in spec §5: `app/` (code, `config.php`, `schema.php`, `templates/`, `src/`, `vendor/`, `bin/cms`), `data/`, `public_html/`. `composer.json` sits at the repository root with `vendor-dir: app/vendor`.
- **All commands run in Docker** (`docker compose run --rm dev …`), so no PHP or Composer is needed on the developer's machine. `./t` is the test shortcut.
- **Tests:** PHPUnit 12. Unit tests in `tests/Unit`, tests that touch the filesystem in `tests/Integration` using a fresh temp directory per test, HTTP tests against the Docker host in `tests/Http` (from plan 2).
- **Libraries:** spec §18 item 7.
- **Domain code takes an `Actor`** (user id, display name, role, client name) on every write. Plans 2 and 3 only construct the `Actor`; all permission rules live in the domain services from plan 1.
- **Errors are typed exceptions** under `ChatCms\Error\`, each carrying the data an agent needs to recover. Plan 2 maps them to MCP tool errors.

## Outline of the later plans

**Plan 2: MCP server.** Front controller and routing in `public_html/index.php`; `ToolRegistry` wrapping the MCP SDK's `addTool`; one handler class per tool group (entries, drafts, releases, admin); exception-to-tool-error mapping; server instructions; `describe_site`; role checks through `Actor`; test-only validator enabled by an environment variable that the health check reports as unsafe; HTTP tests for every tool.

**Plan 3: Sign-in.** File-backed repositories for `league/oauth2-server`; key generation; AS metadata and protected-resource metadata; CIMD fetch and cache; dynamic registration with cap and expiry; consent page and consent record; upstream GitHub and OIDC (discovery + userinfo); allow-list mapping; token validator for the MCP SDK middleware that checks the server-side record on every call; refresh rotation with reuse detection and 30 s grace; revoke; browser session; `/_preview/` gate; rate limits.

**Plan 4: Media.** Upload tickets and the upload page; `SafeFetcher` (also used by CIMD in plan 3, so its interface is fixed in plan 3 and its SSRF tests live there); type detection and allow-list; pixel limit; re-encode, orientation, variants with `intervention/image`; dedupe by sha256; media tools; `delete_media` and `purge_media`; abandoned-upload rule.

**Plan 5: Operations and hardening.** `allow_setup` gate and installed marker; health checks; `export_site`; hourly clean-up at end of request; audit-log rotation; `.htaccess` set verified under mod_php and PHP-FPM; canonical host enforcement; CLI parity; README; end-to-end run with Claude Code.

### Hand-off from Plan 3

Sign-in work deliberately left for Plan 5:

- **Clean-up:** opportunistic `AuthStore::purgeExpired()` (taking each kind's lock) that also removes stray `*.tmp.*` files.
- **`cms revoke-user`:** `TokenFamilies::revokeByUser()` plus ending that person's browser sessions (scan kind `sessions`).
- **Health checks:** `data/auth/keys` writable and key files mode 0600; openssl and curl present; upstream reachable; `signin` configured; dev provider or `CHATCMS_DEV_AUTH` with a non-localhost `base_url` is a hard failure; the `Authorization` header reaches PHP; DNS timeout via `RES_OPTIONS`.
- **`.htaccess`:** HSTS and the static security headers.
- **Backups:** exclude `data/auth`; document that keys are regenerated (everyone signs in again).
- **Client IP:** proxy-aware client IP (opt-in only) and IPv6 rate-limit buckets per /64.
- **Audit:** more events (revoke, auth-code reuse, consent given).
- **CIMD:** negative cache for documents that failed to load.
- **OIDC:** tie the identity to the issuer, not only `sub`.
- **CORS** for browser-based MCP clients.
- **HEAD** handling on the auth and preview routes.
- **Known limitation:** one sign-in flow per browser at a time (the flow cookie); document it.

### Hand-off from Plan 4

Media work deliberately left for Plan 5:

- **Clean-up:** schedule `MediaLibrary::sweepAbandoned()` (also clears `media/.staging` folders older than 1 h) and `AuthStore::purgeExpired()` (upload tickets and statuses) in the hourly clean-up.
- **`media/.htaccess`:** verify under PHP-FPM and LiteSpeed (verified under mod_php only); the health-check probe that `media/` answers 200/404, not 500; warn when `exif` is missing.
- **Limits:** report `memory_limit` in `site_health` (below 256M a 12 MP photo is refused; see README).
- **Tall images:** a variant taller than 16383 px cannot be written as WebP; reject such images with `MediaRejected` (or fall back to the original format) instead of an internal error.
- **Tool claims:** give tool handlers the raw claims instead of splitting `Actor::$id` at the first colon (used by `request_upload`).
- **Upload status:** record `rejected`/`not_allowed` when a removed user posts to an upload link; optionally bind `check_upload` to the requester.
