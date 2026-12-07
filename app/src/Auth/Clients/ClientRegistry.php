<?php

declare(strict_types=1);

namespace ChatCms\Auth\Clients;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\FetchResult;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Clock;
use ChatCms\Error\Busy;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;

/**
 * OAuth clients: dynamically registered ones (RFC 7591), stored in AuthStore kind 'clients',
 * and Client ID Metadata Documents (client_id is an https URL), cached in kind 'cimd'; a document that
 * failed to load or validate is remembered for 5 minutes in kind 'cimd_failed'.
 */
final class ClientRegistry
{
    public const int MAX_CLIENTS = 500;
    public const int UNUSED_TTL = 86400;
    public const int USED_TTL = 400 * 86400;
    public const int CIMD_MAX_BYTES = 65536;
    public const int CIMD_TIMEOUT_SECONDS = 5;
    public const string DEFAULT_NAME = 'Unnamed client';
    public const array GRANT_TYPES = ['authorization_code', 'refresh_token'];
    public const array RESPONSE_TYPES = ['code'];

    private const int MAX_NAME = 100;
    private const int MAX_DCR_REDIRECTS = 5;
    private const int MAX_CIMD_REDIRECTS = 10;
    private const int MAX_URI = 2000;
    private const int CIMD_FAILED_TTL = 300;
    /** Refusals by SafeFetcher's URL and address checks: free to repeat, so never worth a cache file. */
    private const array GUARD_REASONS = ['invalid url', 'only https', 'credentials', 'could not resolve host', 'private address'];
    private const int CIMD_DEFAULT_TTL = 3600;
    private const int CIMD_MIN_TTL = 60;
    private const int CIMD_MAX_TTL = 86400;
    private const string REGISTERED_ID = '/^c_[0-9a-f]{24}$/D';

    private readonly \Closure $fetch;

    /** @param ?\Closure $fetch (string $url): FetchResult, may throw; default SafeFetcher with the CIMD limits */
    public function __construct(private readonly AuthStore $store, private readonly Clock $clock, ?\Closure $fetch = null)
    {
        $this->fetch = $fetch ?? self::fetchWith(new SafeFetcher());
    }

    /**
     * The fetch closure for CIMD documents: at most 64 KiB, 5 s, no redirects (an open redirect on the
     * client's host must not let another document speak for that client_id).
     */
    public static function fetchWith(SafeFetcher $fetcher): \Closure
    {
        return static fn (string $url): FetchResult => $fetcher->get($url, self::CIMD_MAX_BYTES, self::CIMD_TIMEOUT_SECONDS, maxRedirects: 0);
    }

    /**
     * Dynamic client registration. Unknown metadata (logo_uri, client_uri, ...) is ignored.
     *
     * @param array<mixed> $metadata
     * @throws ValidationFailed
     * @throws Busy when the client cap is reached
     */
    public function register(array $metadata): ClientRecord
    {
        $errors = [];

        $redirects = self::redirectList($metadata['redirect_uris'] ?? null, self::MAX_DCR_REDIRECTS);
        if ($redirects === null) {
            $errors[] = new FieldError('/redirect_uris', 'must be a list of 1 to ' . self::MAX_DCR_REDIRECTS
                . ' https URLs (or http://127.0.0.1 / http://localhost / http://[::1]) without fragments or credentials');
        }

        $name = self::DEFAULT_NAME;
        if (array_key_exists('client_name', $metadata)) {
            $name = self::name($metadata['client_name']);
            if ($name === null) {
                $errors[] = new FieldError('/client_name', 'must be a string of 1 to ' . self::MAX_NAME . ' characters');
            }
        }

        // token_endpoint_auth_method: whatever is asked, the client is registered as public ("none", no
        // secret, PKCE); the response says so, which RFC 7591 §3.2.1 allows the server to substitute.
        $lists = [];
        foreach (['grant_types' => self::GRANT_TYPES, 'response_types' => self::RESPONSE_TYPES] as $field => $allowed) {
            $lists[$field] = array_key_exists($field, $metadata) ? self::canonicalSubset($metadata[$field], $allowed) : $allowed;
            if ($lists[$field] === null || !in_array($allowed[0], $lists[$field], true)) {
                $errors[] = new FieldError("/$field", 'must be a subset of ' . implode(', ', $allowed) . ' including ' . $allowed[0]);
            }
        }

        if ($errors !== [] || $redirects === null || $name === null) {
            throw new ValidationFailed($errors);
        }
        if ($this->store->count('clients') >= self::MAX_CLIENTS) {
            throw new Busy('Too many registered clients');
        }

        $clientId = 'c_' . bin2hex(random_bytes(12));
        $this->store->put('clients', $clientId, [
            'client_id' => $clientId,
            'client_name' => $name,
            'redirect_uris' => $redirects,
            'grant_types' => $lists['grant_types'],
            'response_types' => $lists['response_types'],
            'issued_at' => $this->clock->now()->getTimestamp(),
            'used' => false,
        ], self::UNUSED_TTL);

        return new ClientRecord($clientId, $name, $redirects, 'registered');
    }

    /** A registered client by id, or a CIMD client by its https URL; null when unknown or invalid. */
    public function find(string $clientId): ?ClientRecord
    {
        if (preg_match(self::REGISTERED_ID, $clientId) === 1) {
            return self::recordFrom($this->store->get('clients', $clientId), $clientId, 'registered', self::MAX_DCR_REDIRECTS);
        }
        if (self::isCimdUrl($clientId)) {
            return $this->findCimd($clientId);
        }
        return null;
    }

    /**
     * The RFC 7591 fields of a registered client that ClientRecord does not carry.
     *
     * @return array{client_id_issued_at: int, grant_types: list<string>, response_types: list<string>}|null
     */
    public function registeredMetadata(string $clientId): ?array
    {
        if (preg_match(self::REGISTERED_ID, $clientId) !== 1) {
            return null;
        }
        $data = $this->store->get('clients', $clientId);
        if ($data === null || !is_int($data['issued_at'] ?? null)) {
            return null;
        }
        return [
            'client_id_issued_at' => $data['issued_at'],
            'grant_types' => self::canonicalSubset($data['grant_types'] ?? null, self::GRANT_TYPES) ?? self::GRANT_TYPES,
            'response_types' => self::canonicalSubset($data['response_types'] ?? null, self::RESPONSE_TYPES) ?? self::RESPONSE_TYPES,
        ];
    }

    /** Keeps a registered client beyond the 24 h given to clients that were never used. */
    public function markUsed(string $clientId): void
    {
        if (preg_match(self::REGISTERED_ID, $clientId) !== 1) {
            return;
        }
        $data = $this->store->get('clients', $clientId);
        if ($data === null || ($data['used'] ?? false) === true
            || self::recordFrom($data, $clientId, 'registered', self::MAX_DCR_REDIRECTS) === null) {
            return;
        }
        $data['used'] = true;
        $this->store->put('clients', $clientId, $data, self::USED_TTL);
    }

    /**
     * The registered URI that $asked matches, or null. https (and anything else) by exact string equality;
     * an http loopback URI (127.0.0.1, localhost, [::1]) ignoring the port (RFC 8252 §7.3): scheme, host,
     * path and query must still be equal.
     *
     * @param list<string> $registered
     */
    public static function matchRedirect(string $asked, array $registered): ?string
    {
        if (!self::isAllowedRedirect($asked)) {
            return null;
        }
        if (in_array($asked, $registered, true)) {
            return $asked;
        }
        $key = self::redirectKey($asked);
        if ($key === $asked) {
            return null;
        }
        foreach ($registered as $uri) {
            if (self::redirectKey($uri) === $key) {
                return $uri;
            }
        }
        return null;
    }

    /** The URI as redirect matching compares it: an http loopback URI without its port, anything else as is. */
    public static function redirectKey(string $uri): string
    {
        return (string) preg_replace('#^(http://(?:127\.0\.0\.1|localhost|\[::1\]))(?::\d*)?(?=[/?]|$)#D', '$1', $uri);
    }

    /**
     * https URLs, or http with host exactly 127.0.0.1, localhost or [::1] (any port, any path).
     * No fragment, no userinfo, no whitespace or control characters, at most 2000 characters.
     */
    public static function isAllowedRedirect(string $uri): bool
    {
        // Printable ASCII only, no backslash, no '#': keeps every parser agreeing on the parts.
        if ($uri === '' || strlen($uri) > self::MAX_URI || preg_match('/[^\x21-\x7e]|[\\\\#]/', $uri) === 1) {
            return false;
        }
        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*)://([^/?]*)#', $uri, $m) !== 1 || str_contains($m[2], '@')) {
            return false;
        }
        $p = parse_url($uri);
        if ($p === false || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return false;
        }
        $scheme = strtolower($p['scheme']);
        $host = $p['host'];
        if ($scheme === 'http') {
            return $host === '127.0.0.1' || $host === 'localhost' || $host === '[::1]';
        }
        return $scheme === 'https' && self::isValidHost($host);
    }

    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }
        // DNS name, no trailing dot, last label starts with a letter.
        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $host) === 1;
    }

    /** A CIMD client_id: https, a host, a path other than '/', no userinfo, fragment or dot segments. */
    private static function isCimdUrl(string $id): bool
    {
        if (!str_starts_with($id, 'https://') || !self::isAllowedRedirect($id)) {
            return false;
        }
        $path = (string) parse_url($id, PHP_URL_PATH);
        if ($path === '' || $path === '/') {
            return false;
        }
        // Dot segments, also percent-encoded ('%2e', any case): the URL must name the document as is.
        return preg_match('#/(?:\.|%2e){1,2}(?:/|$)#i', $path) !== 1;
    }

    private function findCimd(string $url): ?ClientRecord
    {
        $cached = $this->store->get('cimd', $url);
        if ($cached !== null) {
            return self::recordFrom($cached, $url, 'cimd', self::MAX_CIMD_REDIRECTS);
        }
        if ($this->store->get('cimd_failed', $url) !== null) {
            return null; // failed a moment ago: do not let one bad client_id make every request fetch again
        }
        $guarded = false;
        $record = $this->fetchCimd($url, $guarded);
        if ($record === null && !$guarded) {
            $this->store->put('cimd_failed', $url, ['failed' => true], self::CIMD_FAILED_TTL);
        }
        return $record;
    }

    /** Fetches, validates and caches the document; null when it cannot be loaded or is not valid. */
    private function fetchCimd(string $url, bool &$guarded): ?ClientRecord
    {
        try {
            $result = ($this->fetch)($url);
        } catch (\Throwable $e) {
            $guarded = $e instanceof FetchRefused && in_array($e->reason, self::GUARD_REASONS, true);
            return null; // FetchRefused (SSRF guard, limits, network) or anything else
        }
        if (!$result instanceof FetchResult || $result->status !== 200 || !self::isJsonMediaType($result->headers['content-type'] ?? '')) {
            return null;
        }
        try {
            $doc = json_decode($result->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($doc) || array_is_list($doc)) {
            return null;
        }
        if (!self::canBePublic($doc)) {
            return null;
        }
        $record = self::recordFrom($doc, $url, 'cimd', self::MAX_CIMD_REDIRECTS);
        if ($record === null) {
            return null;
        }
        $this->store->put('cimd', $url, [
            'client_id' => $record->clientId,
            'client_name' => $record->name,
            'redirect_uris' => $record->redirectUris,
        ], self::cacheTtl($result->headers['cache-control'] ?? ''));
        return $record;
    }

    /**
     * Whether the client can use the token endpoint without a secret, the only way this server offers
     * (token_endpoint_auth_methods_supported: ["none"]): its preferred method is absent or 'none', or it
     * prefers another but lists 'none' among the methods it supports (ChatGPT prefers private_key_jwt).
     *
     * @param array<mixed> $doc
     */
    private static function canBePublic(array $doc): bool
    {
        if (!array_key_exists('token_endpoint_auth_method', $doc) || $doc['token_endpoint_auth_method'] === 'none') {
            return true;
        }
        $supported = $doc['token_endpoint_auth_methods_supported'] ?? null;
        return is_array($supported) && array_is_list($supported) && in_array('none', $supported, true);
    }

    private static function isJsonMediaType(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }

    private static function cacheTtl(string $cacheControl): int
    {
        if (preg_match('/(?:^|[,\s])max-age\s*=\s*"?(\d{1,10})"?/i', $cacheControl, $m) !== 1) {
            return self::CIMD_DEFAULT_TTL;
        }
        return max(self::CIMD_MIN_TTL, min((int) $m[1], self::CIMD_MAX_TTL));
    }

    /** @param array<mixed>|null $data */
    private static function recordFrom(?array $data, string $clientId, string $kind, int $maxRedirects): ?ClientRecord
    {
        if ($data === null || ($data['client_id'] ?? null) !== $clientId) {
            return null;
        }
        $name = self::name($data['client_name'] ?? null);
        $redirects = self::redirectList($data['redirect_uris'] ?? null, $maxRedirects);
        if ($name === null || $redirects === null) {
            return null;
        }
        return new ClientRecord($clientId, $name, $redirects, $kind);
    }

    private static function name(mixed $value): ?string
    {
        // No control or format characters (bidi overrides, zero-width): the name is shown on the consent page.
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1) {
            return null;
        }
        $value = trim($value);
        $len = mb_strlen($value, 'UTF-8');
        return $len >= 1 && $len <= self::MAX_NAME ? $value : null;
    }

    /** @return list<string>|null */
    private static function redirectList(mixed $value, int $max): ?array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > $max) {
            return null;
        }
        foreach ($value as $uri) {
            if (!is_string($uri) || !self::isAllowedRedirect($uri)) {
                return null;
            }
        }
        return array_values(array_unique($value));
    }

    /**
     * @param list<string> $allowed
     * @return list<string>|null the values in the order of $allowed, deduplicated; null when not a subset
     */
    private static function canonicalSubset(mixed $value, array $allowed): ?array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return null;
        }
        foreach ($value as $v) {
            if (!is_string($v) || !in_array($v, $allowed, true)) {
                return null;
            }
        }
        return array_values(array_intersect($allowed, $value));
    }
}
