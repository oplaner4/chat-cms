# Chat CMS Plan 3: Sign-in Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Real sign-in for chat clients and browsers: the PHP app becomes an OAuth 2.1 authorization server for MCP clients (Client ID Metadata Documents and dynamic registration, consent, PKCE, tokens, refresh, revocation) that delegates the actual login to GitHub or any OIDC provider, checks the allow-list, and gives signed-in people a browser session that unlocks the draft preview at `/_preview/`.

**Architecture:** `league/oauth2-server` issues signed JWT access tokens and encrypted refresh tokens; its repositories are implemented on small file-backed stores under `data/auth/`. Our own controllers wrap it to add what it lacks: client registration and CIMD, consent before the upstream login, the `resource` parameter, the `iss` response parameter, refresh-token reuse detection and revocation. Upstream login goes through an `UpstreamProvider` interface (GitHub, OIDC, and a dev provider for local use). `OAuthTokenValidator` plugs into Plan 2's `TokenValidator` seam and, on every MCP call, also checks the server-side token record, so revocation and allow-list changes apply immediately. A tiny router in the front controller serves the OAuth endpoints, the sign-in pages and `/_preview/`.

**Tech Stack:** PHP 8.3, `league/oauth2-server` 9.5, `league/oauth2-client` 2.10, `league/oauth2-github` 3.1, `ext-curl`, Twig (system pages), existing `mcp/sdk` 0.10, PHPUnit 12, Docker.

**Spec:** `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` — §10 and **§18 items 2–8 win** where they differ. MCP authorization spec revision 2026-07-28 (checked 2026-12-03, see the spec's §18). Roadmap: `docs/superpowers/plans/2026-12-03-chat-cms-roadmap.md`.

## Global Constraints

- Plan 1 and Plan 2 Global Constraints still apply (PHP 8.3, `declare(strict_types=1)`, namespace `ChatCms\`, no DB, Composer never on the host, snake_case for agent-facing names, no paths or secrets in responses).
- **Do not open, copy or imitate `~/Documents/chat-cms-prototype`.**
- `curl` and `openssl` PHP extensions become **required** (CIMD and upstream calls; key generation). Add `ext-curl` and `ext-openssl` to `composer.json`.
- **Every secret at rest is hashed or encrypted.** Stored under the SHA-256 of the secret: browser session ids, consent ids, flow ids and upstream states. Access tokens are verified by signature; their record is stored by `jti`. Refresh tokens and auth codes are league's encrypted payloads; their records are stored by identifier. Private key, encryption key: files under `data/auth/keys/` with mode `0600`.
- **Cookies:** names start with `__Host-`, `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, no `Domain`. Exception for `http://localhost…` base URLs only: drop the `__Host-` prefix and `Secure` (browsers refuse them on plain http); a single `Cookies` helper decides.
- **Every HTML page** this plan serves sends `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' <redirect-origin-if-any>; frame-ancestors 'none'; base-uri 'none'`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Cache-Control: no-store`. No JavaScript.
- **Redirect URIs** are matched exactly (string equality) against the registered or CIMD-declared list; only `https://` or `http://127.0.0.1[:port]/…` / `http://localhost[:port]/…` are accepted.
- **PKCE is required and must be `S256`.** `plain` is refused by our layer before league sees the request.
- **One scope**, `site`, advertised and required. Roles stay server-side (`config.php`).
- Lifetimes: access token 1 h; refresh token 30 days, rotated on every use, reuse after a 30 s grace window revokes the whole family; auth code 60 s single use; flow (authorize → callback) 10 min; upstream state single use within the flow; consent record 30 days; browser session 8 h; unused dynamically registered client deleted after 24 h; CIMD cache ≤ 24 h.
- Caps and rate limits: at most 500 stored clients; per client IP per 10 minutes: 20 registrations, 60 authorize starts, 120 token requests; exceeding → HTTP 429 with `Retry-After`.
- The issuer and every generated URL derive from `Config::$baseUrl` only.
- Errors on OAuth JSON endpoints use RFC 6749 shapes (`{"error": "...", "error_description": "..."}`); errors shown to a person are a generic HTML page with an incident id, details logged to `data/logs/auth-errors.log`.

## Review Focus

1. **A malicious registered client tricks a signed-in owner** (confused deputy): no authorization code may ever be issued without the consent page having been approved in that browser for that exact `client_id` and redirect URI. → Task 7 (`no_code_without_consent`, `consent_is_bound_to_client_and_redirect`).
2. **A stolen refresh token is replayed after the legitimate client already rotated it** → the whole token family (all access and refresh tokens from that grant) is revoked, except a replay within 30 s, which is treated as a client retry. → Task 4 (`refresh_reuse_revokes_family`, `refresh_retry_within_grace_is_allowed`).
3. **A person is removed from `config.php` or their token is revoked** → their very next MCP call fails with 401, and their browser session no longer opens `/_preview/`. → Task 8 (`revoked_or_removed_user_is_refused_immediately`), Task 9 (`preview_requires_current_allow_list`).
4. **A CIMD `client_id` URL points at an internal address, redirects inward, or serves a huge or slow document** → refused without the server connecting anywhere private, within the size and time limits. → Task 2 (`ssrf_cases`), Task 3 (`cimd_rejects_bad_documents`).
5. **The upstream login returns someone not on the allow-list, or an unverified e-mail, or an error** → a clear page for the person, an audit row `signin.denied`, nothing issued. → Task 7 (`denied_identity_gets_nothing`).

---

## File Structure

```
app/src/Auth/
  AuthStore.php              file-backed records with TTL: put/get/delete/purgeExpired, keys hashed when secret
  RateLimiter.php            fixed-window counters per (bucket, ip)
  Keys.php                   creates and loads RSA key pair + encryption key in data/auth/keys
  SafeFetcher.php            SSRF-safe HTTPS GET via curl with pinned DNS (shared with Plan 4)
  FetchResult.php
  Clients/ClientRecord.php   value object
  Clients/ClientRegistry.php DCR + CIMD lookup, cap, unused-client expiry
  Entities/{Client,Scope,AccessToken,RefreshToken,AuthCode,User}Entity.php   league entity classes
  Repositories/{Client,Scope,AccessToken,RefreshToken,AuthCode}Repository.php league repository interfaces on AuthStore
  TokenFamilies.php          family bookkeeping: rotation, reuse detection, revoke by family/user/client
  ServerFactory.php          builds league AuthorizationServer + grants
  Upstream/UpstreamProvider.php   interface
  Upstream/{GitHubProvider,OidcProvider,DevProvider}.php
  Upstream/Identity.php      provider, uid, display name, email, email_verified
  Upstream/UpstreamFactory.php    picks the provider from config
  Sessions/BrowserSessions.php    create/find/destroy (cookie ↔ AuthStore)
  Http/{Router,Html,Cookies,Csrf,SecurityHeaders}.php
  Controllers/MetadataController.php       /.well-known/oauth-authorization-server
  Controllers/RegistrationController.php   POST /oauth/register
  Controllers/AuthorizeController.php      GET /oauth/authorize, POST /oauth/consent
  Controllers/CallbackController.php       GET /oauth/callback, POST /oauth/continue
  Controllers/TokenController.php          POST /oauth/token, POST /oauth/revoke
  Controllers/BrowserSignInController.php  GET /signin, POST /signout
  Controllers/PreviewController.php        GET /_preview/...
  OAuthTokenValidator.php    ChatCms\Mcp\Auth\TokenValidator implementation
  AuthApp.php                wires all of the above from App
app/templates-system/        Twig pages: consent, issued, denied, error, signin, dev-signin (not forker-editable)
public_html/index.php        routes everything through Router
```

---

### Task 1: Dependencies, sign-in config, keys, auth store, rate limiter

**Files:**
- Modify: `composer.json` (+ lock), `app/src/Config.php`, `app/config.example.php`, `tests/Unit/ConfigTest.php`
- Create: `app/src/Auth/{AuthStore,RateLimiter,Keys}.php`
- Test: `tests/Integration/Auth/{AuthStoreTest,RateLimiterTest,KeysTest}.php`

**Interfaces — Produces:**
```php
// Config gains (key 'signin'):
public ?array $signin;   // null (no sign-in configured) or one of:
   // ['provider' => 'github', 'client_id' => string, 'client_secret' => string]
   // ['provider' => 'oidc', 'discovery_url' => https URL, 'client_id' => string, 'client_secret' => string, 'require_verified_email' => bool (default true)]
   // ['provider' => 'dev']   // allowed in config; only usable when CHATCMS_DEV_AUTH=1
final class AuthStore { public function __construct(Paths $p, Clock $c) {}
    public function put(string $kind, string $key, array $data, int $ttlSeconds): void;     // kind matches [a-z_]+; key any string; stored as {data}/auth/{kind}/{sha256(key)}.json with expires_at
    public function get(string $kind, string $key): ?array;                                // null when missing or expired
    public function take(string $kind, string $key): ?array;                               // get + delete atomically under a lock (single-use values)
    public function delete(string $kind, string $key): void;
    public function count(string $kind): int;                                              // unexpired records
    /** @return iterable<array> */ public function all(string $kind): iterable;            // unexpired records (for family/user scans)
    public function purgeExpired(): int; }
final class RateLimiter { public function __construct(AuthStore $s, Clock $c) {}
    /** @return int seconds to wait, 0 when allowed */ public function hit(string $bucket, string $ip, int $limit, int $windowSeconds): int; }
final class Keys { public function __construct(Paths $p) {}
    public function privateKeyPath(): string; public function publicKeyPath(): string; public function encryptionKey(): string; }   // generated on first use: RSA 2048, mode 0600, encryption key = base64 of 32 random bytes; generation under a lock
```
`Config::fromFile` validates `signin` (unknown provider, missing fields, non-https discovery URL → `SchemaError` that never echoes the secret). Composer: `league/oauth2-server:^9.5`, `league/oauth2-client:^2.10`, `league/oauth2-github:^3.1`, `ext-curl`, `ext-openssl`.

- [ ] **Step 1: Add dependencies** (`docker compose run --rm dev composer require …`); suite stays green.
- [ ] **Step 2: Write the failing tests**

```php
// ConfigTest
public function test_signin_variants(): void { /* github ok; oidc ok with https discovery and default require_verified_email true; dev ok; missing client_secret → SchemaError not containing the given secret value; http discovery → SchemaError; unknown provider → SchemaError; absent → null */ }
// AuthStoreTest (FixedClock)
public function test_put_get_expire_and_hashed_names(): void { $s->put('sessions', 'secret-id', ['u' => 1], 60); self::assertSame(['u' => 1], $s->get('sessions', 'secret-id'));
    self::assertSame([], glob($p->data.'/auth/sessions/*secret-id*')); $clock->advance('PT61S'); self::assertNull($s->get('sessions', 'secret-id')); self::assertSame(1, $s->purgeExpired()); }
public function test_take_is_single_use(): void { $s->put('states', 'abc', ['x' => 1], 60); self::assertSame(['x' => 1], $s->take('states', 'abc')); self::assertNull($s->take('states', 'abc')); }
public function test_rejects_bad_kind(): void { $this->expectException(\InvalidArgumentException::class); $s->put('../x', 'k', [], 1); }
// RateLimiterTest
public function test_window_limits_and_reset(): void { foreach (range(1, 3) as $_) self::assertSame(0, $r->hit('register', '1.2.3.4', 3, 600));
    self::assertGreaterThan(0, $r->hit('register', '1.2.3.4', 3, 600)); self::assertSame(0, $r->hit('register', '5.6.7.8', 3, 600)); $clock->advance('PT601S'); self::assertSame(0, $r->hit('register', '1.2.3.4', 3, 600)); }
// KeysTest
public function test_keys_generated_once_with_strict_permissions(): void { $k = new Keys($p); $priv = $k->privateKeyPath(); self::assertSame(0600, fileperms($priv) & 0777);
    self::assertSame(file_get_contents($priv), file_get_contents((new Keys($p))->privateKeyPath())); self::assertSame(32, strlen(base64_decode($k->encryptionKey(), true))); }
```
- [ ] **Step 3: Run** → FAIL. **Step 4: Implement.** **Step 5: Run** → PASS; `./t` green.
- [ ] **Step 6: Commit** — `feat(auth): add sign-in config, key material, auth store and rate limiter`

---

### Task 2: SSRF-safe fetcher

**Files:** Create `app/src/Auth/{SafeFetcher,FetchResult}.php`, `app/src/Error/FetchRefused.php`; Test `tests/Unit/Auth/SafeFetcherAddressTest.php`, `tests/Integration/Auth/SafeFetcherTest.php`

**Interfaces — Produces:**
```php
final readonly class FetchResult { public function __construct(public int $status, /** @var array<string,string> lower-case names */ public array $headers, public string $body) {} }
final class SafeFetcher { public function __construct(?\Closure $resolver = null /* (string $host): list<string> IPs, default gethostbynamel + AAAA via dns_get_record */) {}
    /** @throws FetchRefused (new ChatCms\Error\FetchRefused(string $reason), a DomainError) */
    public function get(string $url, int $maxBytes, int $timeoutSeconds, bool $allowHttp = false): FetchResult;
    public static function isPublicAddress(string $ip): bool; }
```
Rules: scheme `https` (or `http` only when `$allowHttp`); no userinfo; port 443/80 default or explicit 1–65535; resolve the host, refuse if **any** resolved address is not public (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` plus explicit refusal of 0.0.0.0/8, 100.64.0.0/10, 169.254.0.0/16, 127.0.0.0/8, ::1, fc00::/7, fe80::/10, ::ffff:0:0/96 mapped private, 64:ff9b::/96); connect with `CURLOPT_RESOLVE` pinned to the first checked address; `CURLOPT_FOLLOWLOCATION` off — follow up to 3 redirects manually, each re-validated and re-pinned; `CURLOPT_PROTOCOLS`/`REDIR_PROTOCOLS` limited to http(s); abort when the body exceeds `$maxBytes` (write callback) or after `$timeoutSeconds`; no cookies; `User-Agent: chat-cms`.

- [ ] **Step 1: Write the failing tests**

```php
// SafeFetcherAddressTest
#[DataProvider('addresses')] public function test_public_address(string $ip, bool $public): void { self::assertSame($public, SafeFetcher::isPublicAddress($ip)); }
public static function addresses(): array { return [['93.184.216.34', true], ['2606:4700::1111', true], ['127.0.0.1', false], ['10.0.0.5', false], ['172.16.3.4', false], ['192.168.1.1', false],
    ['169.254.169.254', false], ['100.64.0.1', false], ['0.0.0.0', false], ['::1', false], ['fd00::1', false], ['fe80::1', false], ['::ffff:127.0.0.1', false], ['64:ff9b::7f00:1', false]]; }
// SafeFetcherTest (resolver injected; a local php -S test server bound to 127.0.0.1 is used only via allowHttp + a resolver that maps a public-looking name to it is NOT possible — so: refusal cases need no server)
public function test_ssrf_cases(): void {   // Review Focus 4
    foreach (['http://example.com/' => 'only https', 'https://user:pw@example.com/' => 'credentials', 'https://internal.test/' => 'private address', 'ftp://example.com/' => 'only https'] as $url => $reason) {
        try { $this->fetcher(['internal.test' => ['10.0.0.1'], 'example.com' => ['93.184.216.34']])->get($url, 1000, 2); self::fail($url); }
        catch (FetchRefused $e) { self::assertStringContainsString($reason, $e->getMessage()); } } }
public function test_mixed_public_and_private_answers_are_refused(): void { /* resolver returns ['93.184.216.34', '127.0.0.1'] → FetchRefused 'private address' */ }
```
(Redirect, size and timeout behaviour are covered in Task 3's CIMD tests through an injected fetch seam, and by one opt-in test against a real public URL that is skipped unless `CHATCMS_NETWORK_TESTS=1`.)
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add SSRF-safe fetcher`

---

### Task 3: Clients — dynamic registration, CIMD, league client and scope repositories

**Files:** Create `app/src/Auth/Clients/{ClientRecord,ClientRegistry}.php`, `app/src/Auth/Entities/{ClientEntity,ScopeEntity}.php`, `app/src/Auth/Repositories/{ClientRepository,ScopeRepository}.php`, `app/src/Auth/Controllers/RegistrationController.php`; Test `tests/Integration/Auth/{ClientRegistryTest,RegistrationControllerTest}.php`

**Interfaces — Produces:**
```php
final readonly class ClientRecord { public function __construct(public string $clientId, public string $name, /** @var list<string> */ public array $redirectUris, public string $kind /* 'registered'|'cimd' */, public ?string $logoUri = null) {} }
final class ClientRegistry { public function __construct(AuthStore $s, Clock $c, \Closure $fetch /* (string $url): FetchResult, default SafeFetcher->get($url, 65536, 5) */) {}
    /** @throws ValidationFailed (paths /redirect_uris, /client_name …) */ public function register(array $metadata): ClientRecord;   // DCR
    public function find(string $clientId): ?ClientRecord;   // registered id, or https URL → CIMD fetch/validate/cache
    public function markUsed(string $clientId): void;        // keeps a registered client beyond 24 h
    public static function isAllowedRedirect(string $uri): bool; }
final class RegistrationController { public function __invoke(ServerRequestInterface $r): ResponseInterface; }   // POST /oauth/register
// league adapters: ClientRepository implements ClientRepositoryInterface (getClientEntity → ClientEntity; validateClient: public clients only, grant types authorization_code|refresh_token)
// ScopeRepository implements ScopeRepositoryInterface (only 'site'; finalizeScopes returns ['site'] whatever was asked)
```
DCR request JSON: `redirect_uris` (1–5, each `isAllowedRedirect`), `client_name` (1–100 chars, default `Unnamed client`), optional `logo_uri` (ignored, not stored), `token_endpoint_auth_method` must be absent or `none`, `grant_types` ⊆ {authorization_code, refresh_token}, `response_types` ⊆ {code}. Response 201: `{client_id, client_name, redirect_uris, token_endpoint_auth_method: "none", grant_types, response_types, client_id_issued_at}`. Client ids: `c_` + 24 hex. Cap 500 → 503 `{"error":"temporarily_unavailable"}`. Rate limit 20/10 min/IP → 429. Registered clients never used are stored with a 24 h TTL; `markUsed` re-stores them with a 400-day TTL.
CIMD (`find` with an `https://…/path` id): fetch with the fetch closure (max 64 KiB, 5 s); require HTTP 200 and `application/json`; document must have `client_id` exactly equal to the URL, `client_name` (string), `redirect_uris` (non-empty list, each allowed); cache in AuthStore kind `cimd` for `min(max-age from Cache-Control, 86400)` seconds (default 3600); any failure → `null` (the authorize step then answers `invalid_client`).

- [ ] **Step 1: Write the failing tests**

```php
public function test_registration_validates_and_returns_public_client(): void { /* valid DCR → 201, client_id ^c_[0-9a-f]{24}$, auth method none; find(id) returns the record */ }
#[DataProvider('badRedirects')] public function test_redirect_rules(string $uri, bool $ok): void { self::assertSame($ok, ClientRegistry::isAllowedRedirect($uri)); }
public static function badRedirects(): array { return [['https://claude.ai/api/mcp/auth_callback', true], ['http://127.0.0.1:33418/callback', true], ['http://localhost/cb', true],
    ['http://example.com/cb', false], ['https://example.com/cb#frag', false], ['javascript:alert(1)', false], ['https://user@example.com/cb', false], ['http://127.0.0.1.evil.com/cb', false]]; }
public function test_cap_and_rate_limit(): void { /* 500 stored → 503; 21st registration from one IP within 10 min → 429 with Retry-After */ }
public function test_unused_registered_client_expires_used_one_stays(): void { /* register two; markUsed one; advance 25 h; find unused → null, used → record */ }
public function test_cimd_document_is_validated_and_cached(): void { /* fetch closure returns a good doc with Cache-Control max-age=60 → find() record kind cimd; second find within 60 s does not fetch; after 61 s fetches again */ }
public function test_cimd_rejects_bad_documents(): void {   // Review Focus 4
    foreach (['client_id mismatch', 'missing redirect_uris', 'http redirect', 'not json', 'status 404', 'fetch refused (private address)'] as $case) { /* fetch closure set per case → find() === null */ } }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add client registration and client ID metadata documents`

---

### Task 4: Tokens — repositories, families, server factory

**Files:** Create `app/src/Auth/Entities/{AccessTokenEntity,RefreshTokenEntity,AuthCodeEntity,UserEntity}.php`, `app/src/Auth/Repositories/{AccessTokenRepository,RefreshTokenRepository,AuthCodeRepository}.php`, `app/src/Auth/{TokenFamilies,ServerFactory}.php`; Test `tests/Integration/Auth/{TokenFamiliesTest,ServerFactoryTest}.php`

**Interfaces — Produces:**
```php
final class TokenFamilies { public function __construct(AuthStore $s, Clock $c) {}
    public function start(string $userId, string $clientId, string $resource): string;          // family id f_ + 24 hex, record 30 days
    public function addAccessToken(string $familyId, string $jti, int $expiresAt): void;
    public function addRefreshToken(string $familyId, string $refreshId, int $expiresAt): void;
    /** Called when a refresh token is presented. @return 'ok'|'grace'|'reused'|'unknown' */ public function presentRefreshToken(string $refreshId): string;
    public function rotate(string $oldRefreshId): void;                // marks rotated_at = now
    public function isAccessTokenActive(string $jti): bool;            // exists, not expired, family not revoked
    public function familyOfAccessToken(string $jti): ?array;          // {family_id, user_id, client_id, resource}
    public function revokeFamily(string $familyId, string $reason): void;
    public function revokeByUser(string $userId): int;                 // for Plan 5 `revoke-user`
    public function revokeToken(string $tokenIdOrJti): void; }        // RFC 7009 target
final class ServerFactory { public function __construct(Paths $p, Config $c, AuthStore $s, TokenFamilies $f, ClientRegistry $clients, Clock $clock) {}
    public function authorizationServer(): \League\OAuth2\Server\AuthorizationServer;   // auth code grant (60 s codes, refresh 30 d) + refresh grant (revokeRefreshTokens true), access token TTL 1 h
    public function publicKeyPath(): string; }
```
- User identifiers inside league are `"{provider}:{uid}"` (e.g. `github:1234567`).
- The pending authorization carries `resource`; the auth code record stores it; `AuthCodeRepository` + `AccessTokenRepository` copy it so a family is started on the code exchange and continued on refresh.
- **Reuse detection** (`presentRefreshToken`): a refresh id that was rotated more than 30 s ago → `'reused'` → `revokeFamily(…, 'refresh token reuse')` and audit `oauth.refresh_reuse`; rotated within 30 s → `'grace'` (league is allowed to issue a new pair, both children stay in the family); never seen or expired → `'unknown'`. `RefreshTokenRepository::isRefreshTokenRevoked` returns true for `'reused'` and `'unknown'` and for revoked families.
- League's `CryptKey` is used with `keyPermissionsCheck` true (Keys writes 0600).

- [ ] **Step 1: Write the failing tests**

```php
public function test_code_exchange_starts_family_and_tokens_validate(): void { /* drive league AuthorizationServer: build an AuthorizationRequest for a registered client with user github:7, approve, complete → code; POST token with verifier → access_token (JWT) + refresh_token; isAccessTokenActive(jti) */ }
public function test_refresh_rotation(): void { /* refresh once → new pair; old refresh id rotated */ }
public function test_refresh_retry_within_grace_is_allowed(): void {   // Review Focus 2
    /* refresh with R1 → R2; refresh again with R1 after 10 s → succeeds (grace) */ }
public function test_refresh_reuse_revokes_family(): void {   // Review Focus 2
    /* refresh with R1 → R2; after 31 s present R1 → invalid_grant; R2 refresh → invalid_grant; access tokens of the family inactive; audit oauth.refresh_reuse */ }
public function test_plain_pkce_is_not_issued(): void { /* covered at controller level in Task 7; here assert ServerFactory's grant rejects a missing code_challenge for public clients */ }
public function test_revoke_by_user(): void { /* two families for github:7, one for github:8 → revokeByUser('github:7') === 2; github:8 still active */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add token storage with rotation, reuse detection and revocation`

---

### Task 5: Upstream identity providers

**Files:** Create `app/src/Auth/Upstream/{UpstreamProvider,Identity,GitHubProvider,OidcProvider,DevProvider,UpstreamFactory}.php`, `app/src/Error/UpstreamFailed.php`; Test `tests/Unit/Auth/Upstream/{GitHubProviderTest,OidcProviderTest,DevProviderTest}.php`

**Interfaces — Produces:**
```php
final readonly class Identity { public function __construct(public string $provider, public string $uid, public string $displayName, public ?string $email = null, public ?bool $emailVerified = null) {} }
interface UpstreamProvider { public function name(): string;   // 'github'|'oidc'|'dev'
    /** @return array{url:string, verifier:string} */ public function authorizationUrl(string $state, string $redirectUri): array;   // PKCE S256 towards the upstream where supported
    /** @throws UpstreamFailed (DomainError, message safe to show) */ public function identity(string $code, string $verifier, string $redirectUri): Identity; }
final class UpstreamFactory { public function __construct(Config $c, bool $devAuth, ?\Closure $httpClientFactory = null) {} public function provider(): UpstreamProvider; }   // throws SchemaError when signin is null, or 'dev' without dev auth
```
- **GitHub** (`league/oauth2-github`): scope `read:user`; uid = numeric `id` as string; displayName = `login`.
- **OIDC**: discovery document fetched once per request from the configured URL (https only, via Guzzle from league/oauth2-client; cache in AuthStore kind `oidc` 1 h); `GenericProvider` with discovered endpoints, scopes `openid email profile`, PKCE S256; identity from the `userinfo` endpoint: uid = `sub`, provider = `oidc`, displayName = `name` ?? `preferred_username` ?? `email` ?? `sub`; when `require_verified_email` and `email_verified !== true` → `UpstreamFailed('Your e-mail address is not verified with the sign-in provider.')`. The configured issuer (`iss` from discovery) is recorded in the audit details. Allow-list entries for OIDC use `provider: 'oidc'` and `id: <sub>`.
- **Dev**: only when `CHATCMS_DEV_AUTH=1`; `authorizationUrl` points at `{base_url}/signin/dev?state=…` — a page listing allow-listed users as buttons (Task 9 serves it); `identity()` reads the chosen user from the single-use code it minted.
- HTTP clients are injectable (`$httpClientFactory` returns a Guzzle client) so tests use Guzzle's `MockHandler`.

- [ ] **Step 1: Write the failing tests** — GitHub: authorization URL contains client id, state, `read:user`; `identity()` with mocked token + `/user` responses → `Identity('github', '1234567', 'alice')`; upstream error response → `UpstreamFailed`. OIDC: discovery mocked; userinfo with `email_verified` false and the default config → `UpstreamFailed`; with true → identity `('oidc', sub, name)`. Dev: refused when dev auth is off.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add GitHub, OIDC and dev upstream sign-in providers`

---

### Task 6: HTTP kit — router, cookies, CSRF, HTML pages, browser sessions

**Files:** Create `app/src/Auth/Http/{Router,Html,Cookies,Csrf,SecurityHeaders}.php`, `app/src/Auth/Sessions/BrowserSessions.php`, `app/templates-system/{base,error,denied}.html.twig`; Test `tests/Unit/Auth/Http/{RouterTest,CookiesTest,CsrfTest}.php`, `tests/Integration/Auth/BrowserSessionsTest.php`

**Interfaces — Produces:**
```php
final class Router { public function add(string $method, string $path, callable $handler): void;          // exact path match; '/_preview/*' prefix form allowed for one route
    public function dispatch(ServerRequestInterface $r): ResponseInterface; }                              // 404 text/plain 'Not found', 405 with Allow header
final class Cookies { public function __construct(Config $c) {}
    public function name(string $base): string;                                                           // '__Host-'.$base or plain $base on http://localhost
    public function set(ResponseInterface $r, string $base, string $value, int $maxAge): ResponseInterface;
    public function clear(ResponseInterface $r, string $base): ResponseInterface;
    public function read(ServerRequestInterface $r, string $base): ?string; }
final class Csrf { public static function token(): string; public static function matches(?string $expected, ?string $given): bool; }   // 32 random bytes hex; hash_equals
final class Html { public function __construct(Paths $p) {}   // Twig over app/templates-system, autoescape on
    public function page(string $template, array $context, int $status = 200, ?string $formActionOrigin = null): ResponseInterface; }   // adds SecurityHeaders
final class SecurityHeaders { public static function apply(ResponseInterface $r, ?string $formActionOrigin = null): ResponseInterface; }
final class BrowserSessions { public function __construct(AuthStore $s, Cookies $c, Clock $clock) {}
    public function start(ResponseInterface $r, Identity $who): ResponseInterface;     // cookie 'chatcms_session', 8 h
    /** @return array{provider:string, uid:string, name:string}|null */ public function current(ServerRequestInterface $r): ?array;
    public function end(ServerRequestInterface $r, ResponseInterface $resp): ResponseInterface; }
```
- [ ] **Step 1: Write the failing tests** — router exact match (`/oauth/token` ≠ `/oauth/token/`), 405 with Allow; cookie attributes for https vs localhost base URLs; CSRF mismatch; every `Html::page` response carries the CSP, `X-Frame-Options: DENY`, `Cache-Control: no-store`; session start/current/end and expiry after 8 h; a forged cookie value finds nothing.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add router, cookies, CSRF, system pages and browser sessions`

---

### Task 7: The authorization flow — metadata, authorize, consent, upstream, callback, token, revoke

**Files:** Create `app/src/Auth/Controllers/{MetadataController,AuthorizeController,CallbackController,TokenController}.php`, `app/src/Auth/AuthApp.php`, `app/templates-system/{consent,issued}.html.twig`; Test `tests/Integration/Auth/{MetadataTest,AuthorizeFlowTest,TokenEndpointTest}.php`, helpers `tests/Support/{OAuthHarness,FakeUpstream}.php`

**Interfaces — Produces:**
```php
final class AuthApp { public static function boot(App $app, bool $devAuth, ?UpstreamProvider $upstream = null /* tests inject a fake */): self;
    public function routes(Router $r): void;   // registers every route below
    public readonly ClientRegistry $clients; public readonly TokenFamilies $families; public readonly BrowserSessions $sessions; public readonly ServerFactory $server; }
// tests/Support
final class OAuthHarness { public static function create(): self;   // installed TempSite, users alice github:7 publisher, bob github:8 editor; FakeUpstream returning a chosen Identity
    public function request(string $method, string $uri, array $body = [], array $cookies = [], array $headers = []): ResponseInterface;   // goes through Router
    public function registerClient(string $redirect = 'http://127.0.0.1:33418/cb'): string;
    public function signInAs(?Identity $who): void;   // what the fake upstream returns next
    /** Runs register → authorize → consent → upstream → callback → continue → token. @return array{access_token:string, refresh_token:string} */ public function fullLogin(Identity $who): array; }
```
**Routes and behaviour:**
- `GET /.well-known/oauth-authorization-server` (and `/.well-known/openid-configuration` with the same body, for clients that try it): `{issuer, authorization_endpoint, token_endpoint, registration_endpoint, revocation_endpoint, response_types_supported: ["code"], grant_types_supported: ["authorization_code","refresh_token"], code_challenge_methods_supported: ["S256"], token_endpoint_auth_methods_supported: ["none"], scopes_supported: ["site"], client_id_metadata_document_supported: true, authorization_response_iss_parameter_supported: true}`.
- `GET /oauth/authorize`: rate limit; `ClientRegistry::find`; refuse with an error page (never a redirect) when the client or redirect URI is unknown/mismatched; otherwise redirect errors to the client per RFC 6749 for: missing/`plain` PKCE (`invalid_request`), `resource` missing or ≠ `{base_url}/mcp` (`invalid_target`), `response_type` ≠ `code`. Valid → league `validateAuthorizationRequest`; store a **flow** (`flows`, 10 min) with client id, redirect URI, state, code challenge, scopes, resource; set cookie `chatcms_flow` = flow id; **if a consent record for this browser matches this `client_id` and redirect URI** (cookie `chatcms_consent` → `consents` record with `client_id`, `redirect_uris_hash`) skip to the upstream redirect, else render `consent.html.twig`: client name, kind (registered/CIMD — for CIMD show the client-id URL's host), the full redirect URI with its host highlighted, an extra warning when the redirect host is `localhost`/`127.0.0.1`, what is granted ("Edit this website's content. Your role comes from this site's allow-list."), Approve/Deny buttons with a CSRF token stored in the flow.
- `POST /oauth/consent`: flow from cookie; CSRF must match; Deny → redirect to client with `error=access_denied` (+`iss`, `state`); Approve → store consent (30 days) and cookie, generate the upstream `state` (stored as `states` with the flow id, single use), redirect to `UpstreamProvider::authorizationUrl` (upstream PKCE verifier kept in the flow).
- `GET /oauth/callback`: `take` the state; it must belong to the flow in this browser's `chatcms_flow` cookie (else error page); upstream error/denial → `denied.html.twig`; `identity()`; allow-list lookup via `ActorResolver` semantics (provider + uid) → not allowed: `denied.html.twig` ("This account is not allowed to edit this site."), audit `signin.denied {provider, uid, display_name}`; allowed: audit `signin {provider, uid, client_id}`, start a browser session, render `issued.html.twig` showing who signed in, their role and the client name, with a **Continue** button (POST `/oauth/continue`, CSRF).
- `POST /oauth/continue`: completes the league authorization request rebuilt from the flow (user `provider:uid`, approved), deletes the flow, `markUsed(client)`, and redirects with `code`, `state` and `iss={base_url}`.
- `POST /oauth/token`: rate limit; if `resource` is present it must equal `{base_url}/mcp` (`invalid_target`); delegate to league; JSON errors per RFC 6749; `Cache-Control: no-store`.
- `POST /oauth/revoke` (RFC 7009): `token` (+ optional `token_type_hint`); refresh tokens are decrypted with the encryption key to find their id; access tokens are parsed (signature verified) for `jti`; revoke the family; always answer 200.

- [ ] **Step 1: Write the failing tests**

```php
public function test_metadata(): void { /* both well-known paths 200 with the exact keys and values above, issuer = base_url */ }
public function test_full_login_issues_working_tokens(): void { $t = $this->h->fullLogin(new Identity('github', '7', 'alice')); self::assertNotEmpty($t['access_token']); self::assertNotEmpty($t['refresh_token']); }
public function test_no_code_without_consent(): void {   // Review Focus 1
    /* authorize → consent page; skip POST /oauth/consent; forge GET /oauth/callback with any state → error page, no Location with code; POST /oauth/continue without a completed flow → error page */ }
public function test_consent_is_bound_to_client_and_redirect(): void {   // Review Focus 1
    /* approve client A; authorize client B in the same browser → consent page again; same client A with a different registered redirect URI → consent page again; same A + same URI → straight to upstream */ }
public function test_csrf_and_flow_cookie_required(): void { /* POST /oauth/consent with wrong CSRF → 400 page; without flow cookie → 400 page */ }
public function test_pkce_plain_and_missing_are_refused(): void { /* redirect to client with error=invalid_request; no flow created */ }
public function test_resource_must_be_this_server(): void { /* resource=https://other/mcp → error=invalid_target */ }
public function test_unknown_client_or_redirect_never_redirects(): void { /* 400 HTML page, no Location header */ }
public function test_denied_identity_gets_nothing(): void {   // Review Focus 5
    /* fake upstream returns github:999 → denied page, audit signin.denied, no session cookie, flow can't be continued; fake upstream throws UpstreamFailed → denied page with its message */ }
public function test_response_has_iss_and_state(): void { /* Location of /oauth/continue has code, state, iss=http://localhost:8080 */ }
public function test_token_endpoint_resource_and_errors(): void { /* wrong verifier → 400 invalid_grant JSON; resource mismatch → invalid_target; code reuse → invalid_grant */ }
public function test_revoke_endpoint(): void { /* revoke refresh token → 200; refresh with it → invalid_grant; access token of family inactive */ }
public function test_rate_limits(): void { /* 61st authorize from one IP in 10 min → 429 */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(auth): add the OAuth authorization flow with consent before sign-in`

---

### Task 8: Real tokens on the MCP endpoint

**Files:** Create `app/src/Auth/OAuthTokenValidator.php`, `app/src/Mcp/Auth/CompositeTokenValidator.php`; Modify `app/src/Mcp/McpEndpoint.php`, `app/src/App.php`; Test `tests/Integration/Auth/OAuthTokenValidatorTest.php`, `tests/Integration/Mcp/McpEndpointOAuthTest.php`

**Interfaces — Produces:**
```php
final class OAuthTokenValidator implements \ChatCms\Mcp\Auth\TokenValidator { public function __construct(string $publicKeyPath, TokenFamilies $f, ClientRegistry $clients, Config $c) {}
    public function validate(string $bearer): ?array; }   // JWT signature + expiry + aud/client, jti active, family resource === base_url/mcp → claims {provider, uid, client: client name}; any failure → null
final class CompositeTokenValidator implements TokenValidator { public function __construct(TokenValidator ...$validators) {} }   // first non-null wins
// App::mcp(bool $devAuth): dev validator (if enabled) + OAuth validator
```
`McpEndpoint` adds the SDK `ScopePolicy` requiring `site` (insufficient scope → 403 per the SDK). Claims are re-checked against the allow-list by the existing `ActorResolver` on each call (unchanged).

- [ ] **Step 1: Write the failing tests**

```php
public function test_oauth_access_token_calls_tools(): void { $t = $this->h->fullLogin(new Identity('github', '8', 'bob')); /* POST /mcp tools/call describe_site with Bearer → you.name bob, you.role editor */ }
public function test_revoked_or_removed_user_is_refused_immediately(): void {   // Review Focus 3
    /* revoke via /oauth/revoke → next /mcp call 401; separate login, then rewrite config without bob → next /mcp call: tool error NotAllowed (token valid, user gone) */ }
public function test_expired_tampered_or_foreign_tokens(): void { /* +61 min → 401; flipped signature byte → 401; token signed by another key → 401 */ }
public function test_dev_tokens_still_work_when_enabled(): void { /* composite: dev token with CHATCMS_DEV_AUTH on → ok; off → 401 */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(mcp): accept OAuth access tokens on the MCP endpoint`

---

### Task 9: Browser sign-in, preview route, front controller, docs

**Files:** Create `app/src/Auth/Controllers/{BrowserSignInController,PreviewController}.php`, `app/templates-system/{signin,dev-signin}.html.twig`; Modify `public_html/index.php`, `public_html/.htaccess`, `README.md`, `tests/Http/SmokeTest.php`; Test `tests/Integration/Auth/{BrowserSignInTest,PreviewControllerTest}.php`

**Behaviour:**
- `GET /signin?return=<site-relative path>` → upstream login with a browser-only flow (no OAuth client involved; same `states`/flow machinery, flow kind `browser`); the callback, on success, starts a session and redirects to `return` (only site-relative paths starting with `/` and not `//` are honoured, else `/`). `POST /signout` (CSRF from a hidden form on the signin page) ends the session.
- `GET /signin/dev` (DevProvider only, dev auth on): lists allow-listed users as buttons; choosing one mints a single-use code for `DevProvider::identity`.
- `GET /_preview/…`: requires a current browser session **and** that the session's identity is still on the allow-list (re-checked each request); otherwise redirect to `/signin?return=<path>`. Serves files from `Paths::preview()` only: path normalised, no `..`, directories map to `index.html`, content types for html/xml/txt/css/js/svg/png/jpg/webp/gif/pdf, `X-Robots-Tag: noindex`, `Cache-Control: no-store`, the security headers. Missing file → 404.
- `public_html/index.php` routes **everything it receives** through `Router` (`AuthApp::routes` + `/mcp` + metadata paths); Apache `.htaccess` sends `mcp`, `oauth/*`, `.well-known/*`, `signin`, `signin/dev`, `signout`, `_preview/*` to `index.php`; everything else stays on `releases/current/`.
- README: "Sign in with GitHub" setup (create an OAuth app; callback URL `{base_url}/oauth/callback`; put client id/secret in `config.php` under `signin`; add yourself to `users` with your numeric GitHub id — how to find it: `https://api.github.com/users/<login>`), the OIDC variant, the dev provider for local testing, and adding the site as a custom connector in claude.ai (URL `{base_url}/mcp`).
- Smoke test additions (php -S): `GET /.well-known/oauth-authorization-server` 200; dev-provider full browser sign-in → `/_preview/` 200 after `preview` was rendered; without a session → 302 to `/signin`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_preview_requires_session(): void { /* no cookie → 302 Location /signin?return=%2F_preview%2F */ }
public function test_preview_requires_current_allow_list(): void {   // Review Focus 3
    /* sign in bob via dev provider; render preview; GET /_preview/ → 200; rewrite config without bob → 302 to /signin */ }
public function test_preview_path_safety(): void { /* /_preview/../app/config.php, /_preview/%2e%2e/x, /_preview//etc/passwd → 404; /_preview/about/ → about/index.html */ }
public function test_return_parameter_is_site_relative_only(): void { /* return=https://evil.example → redirected to / after sign-in; return=//evil.example → / */ }
public function test_signout(): void { /* POST /signout with CSRF → session cookie cleared; /_preview/ → 302 */ }
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green (incl. Http).
- [ ] **Step 5: See it work** on the Apache dev host with the dev provider: `/.well-known/oauth-authorization-server` 200; complete a browser sign-in at `http://localhost:8080/signin`; `/_preview/` shows the draft; record outputs; `docker compose down`.
- [ ] **Step 6: Commit** — `feat(auth): add browser sign-in and the signed-in draft preview`

---

## Self-review notes

- **Spec coverage:** §10 endpoints (protected-resource metadata already from Plan 2; AS metadata; DCR with cap/expiry/rate limit; authorize with PKCE S256 and `resource`; consent; callback with allow-list; token with rotation and reuse detection; revoke), upstream GitHub/OIDC, allow-list and roles (existing ActorResolver), browser sessions; §18 items 2 (CIMD + DCR), 3 (consent before upstream, `__Host-` consent cookie bound to client), 4 (`iss`, `code_challenge_methods_supported`), 6 (scope `site` required), 8 (JWT tokens + server-side record checked on every call). §8 preview served only to signed-in users.
- **Deferred:** clean-up scheduling of expired auth records and stale CIMD cache (Plan 5 calls `AuthStore::purgeExpired`), `cms revoke-user` (Plan 5 uses `TokenFamilies::revokeByUser`), health checks for keys/curl (Plan 5), media upload pages that reuse `BrowserSessions` (Plan 4).
