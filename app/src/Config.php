<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\SchemaError;
use ChatCms\Media\DownloadExtensions;
use ChatCms\Media\MediaTypes;
use ChatCms\Media\S3\StorageConfig;

final readonly class Config
{
    public const array MEDIA_DEFAULTS = ['max_bytes' => 10_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800, 1600], 'allow_http_import' => false, 'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf'], 'download_extensions' => []];

    public const int EXPORT_MAX_MEDIA_BYTES = 200_000_000;

    /**
     * @param list<array{provider:string,id:string|int,name:string,role:string}> $users
     * @param array<string, array{provider:string, id:string|int, client:string}> $devTokens token => identity
     * @param array{provider:string, client_id?:string, client_secret?:string, discovery_url?:string, require_verified_email?:bool, trusted_email_domains:list<string>}|array{provider:'dev', trusted_email_domains:list<string>}|null $signin
     * @param array{max_bytes:int, max_pixels:int, variant_widths:list<int>, allow_http_import:bool, types:list<string>, download_extensions:list<string>} $media
     * @param list<string> $cspOrigins extra https origins for the live site's Content-Security-Policy
     * @param list<string> $trustedProxies IP addresses or CIDR ranges of reverse proxies allowed to set X-Forwarded-*
     */
    public function __construct(
        public string $baseUrl,
        public bool $allowSetup,
        public int $retention,
        public array $users,
        public array $devTokens = [],
        public ?array $signin = null,
        public array $media = self::MEDIA_DEFAULTS,
        public array $cspOrigins = [],
        public array $trustedProxies = [],
        public int $exportMaxMediaBytes = self::EXPORT_MAX_MEDIA_BYTES,
        public ?StorageConfig $storage = null,
    ) {
    }

    /** @return string public base URL media is served from when it lives in S3 with a public URL, else '' */
    public function mediaBase(): string
    {
        return $this->storage !== null && $this->storage->isS3() ? ($this->storage->publicUrl ?? '') : '';
    }

    /** @return string the https origin of mediaBase() (scheme, host and port), '' without one */
    public function mediaOrigin(): string
    {
        return preg_match('#^https://[^/]+#', $this->mediaBase(), $m) === 1 ? $m[0] : '';
    }

    /** @return list<string> cspOrigins plus mediaOrigin(), without duplicates */
    public function siteCspOrigins(): array
    {
        $origins = $this->cspOrigins;
        $origin = $this->mediaOrigin();
        if ($origin !== '' && !in_array($origin, $origins, true)) {
            $origins[] = $origin;
        }
        return $origins;
    }

    /** @return list<string> lower-case domains whose e-mail addresses may be let in on first sign-in; none without sign-in */
    public function trustedEmailDomains(): array
    {
        return $this->signin['trusted_email_domains'] ?? [];
    }

    public static function fromFile(string $file): self
    {
        $raw = self::load($file);
        $base = self::baseUrl($raw);
        $retention = $raw['retention'] ?? 20;
        if (!is_int($retention) || $retention < 1) {
            throw new SchemaError('Config: retention must be a positive integer');
        }
        $users = $raw['users'] ?? [];
        if (!is_array($users)) {
            throw new SchemaError('Config: users must be a list');
        }
        $media = $raw['media'] ?? [];
        $storage = null;
        if (is_array($media) && array_key_exists('storage', $media)) {
            $storage = self::storage($media['storage'], $base);
            unset($media['storage']);
        }
        $media = self::media($media);
        self::directMaxBytes($storage, $media['max_bytes']);
        return new self($base, (bool) ($raw['allow_setup'] ?? false), $retention, self::users($users), self::devTokens($raw['dev_tokens'] ?? []), self::signin($raw['signin'] ?? null), $media, self::cspOrigins($raw['csp_origins'] ?? []), self::trustedProxies($raw['trusted_proxies'] ?? []), self::exportMaxMediaBytes($raw['export_max_media_bytes'] ?? self::EXPORT_MAX_MEDIA_BYTES), $storage);
    }

    /** @return array<mixed> the array the config file returns */
    private static function load(string $file): array
    {
        if (!is_file($file)) {
            throw new SchemaError("Config file not found: $file");
        }
        $raw = require $file;
        if (!is_array($raw)) {
            throw new SchemaError('Config file must return an array');
        }
        return $raw;
    }

    /** @param array<mixed> $raw */
    private static function baseUrl(array $raw): string
    {
        $base = $raw['base_url'] ?? null;
        if (!is_string($base) || $base === '') {
            throw new SchemaError('Config: base_url is required');
        }
        $ok = preg_match('#^https://[^/\s]+$#D', $base) === 1
            || preg_match('#^http://localhost(:[0-9]+)?$#D', $base) === 1;
        if (!$ok) {
            throw new SchemaError("Config: base_url must be https://host with no path or trailing slash (http://localhost allowed), got: $base");
        }
        return $base;
    }

    /**
     * @param array<mixed> $raw
     * @return list<array{provider:string,id:string|int,name:string,role:string}>
     */
    private static function users(array $raw): array
    {
        $out = [];
        foreach (array_values($raw) as $i => $u) {
            if (!is_array($u)) {
                throw new SchemaError("Config: users[$i] must be an array with provider, id, name and role");
            }
            $provider = $u['provider'] ?? null;
            if (!is_string($provider) || $provider === '') {
                throw new SchemaError("Config: users[$i].provider must be a non-empty string");
            }
            $id = $u['id'] ?? null;
            if (!(is_int($id) || (is_string($id) && $id !== ''))) {
                throw new SchemaError("Config: users[$i].id must be an integer or a non-empty string");
            }
            $name = $u['name'] ?? null;
            if (!is_string($name) || $name === '') {
                throw new SchemaError("Config: users[$i].name must be a non-empty string");
            }
            $role = $u['role'] ?? null;
            if (!is_string($role) || Role::tryFrom($role) === null) {
                throw new SchemaError("Config: users[$i].role must be 'editor', 'publisher' or 'admin'");
            }
            $out[] = $u;
        }
        return $out;
    }

    /** @return array<string, array{provider:string, id:string|int, client:string}> */
    private static function devTokens(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: dev_tokens must be an array of token => identity');
        }
        $out = [];
        foreach ($raw as $token => $v) {
            $token = (string) $token;
            if (strlen($token) < 32) {
                throw new SchemaError('Config: every dev_tokens key must be at least 32 characters');
            }
            // The bearer token charset (RFC 6750 b64token) the MCP SDK accepts.
            if (preg_match('#^[A-Za-z0-9\-._~+/]+=*$#D', $token) !== 1) {
                throw new SchemaError('Config: every dev_tokens key may only use A-Z a-z 0-9 - . _ ~ + / with trailing = padding');
            }
            if (!is_array($v)) {
                throw new SchemaError('Config: every dev_tokens value must be an array with provider and id');
            }
            $provider = $v['provider'] ?? null;
            if (!is_string($provider) || $provider === '') {
                throw new SchemaError('Config: dev_tokens provider must be a non-empty string');
            }
            $id = $v['id'] ?? null;
            if (!(is_int($id) || (is_string($id) && $id !== ''))) {
                throw new SchemaError('Config: dev_tokens id must be an integer or a non-empty string');
            }
            $client = $v['client'] ?? 'dev';
            if (!is_string($client)) {
                throw new SchemaError('Config: dev_tokens client must be a string');
            }
            $out[$token] = ['provider' => $provider, 'id' => $id, 'client' => $client];
        }
        return $out;
    }

    /** @return list<string> */
    private static function cspOrigins(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new SchemaError('Config: csp_origins must be a list of https://host origins');
        }
        foreach ($raw as $i => $origin) {
            if (!is_string($origin) || preg_match('#^https://[a-z0-9.-]+(:[0-9]+)?$#D', $origin) !== 1) {
                throw new SchemaError("Config: csp_origins[$i] must be https://host[:port] in lower case, with no path");
            }
        }
        return $raw;
    }

    /** @return list<string> */
    private static function trustedProxies(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new SchemaError('Config: trusted_proxies must be a list of IP addresses or CIDR ranges');
        }
        foreach ($raw as $i => $entry) {
            $ok = false;
            if (is_string($entry)) {
                [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
                $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
                $v6 = !$v4 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
                $ok = ($v4 || $v6) && ($prefix === null
                    || (preg_match('/^(0|[1-9][0-9]{0,2})$/D', $prefix) === 1 && (int) $prefix <= ($v4 ? 32 : 128)));
            }
            if (!$ok) {
                throw new SchemaError("Config: trusted_proxies[$i] must be an IPv4 or IPv6 address or a CIDR range");
            }
        }
        return $raw;
    }

    private static function exportMaxMediaBytes(mixed $raw): int
    {
        if (!is_int($raw) || $raw < 1) {
            throw new SchemaError('Config: export_max_media_bytes must be a positive integer');
        }
        return $raw;
    }

    /** S3 takes a single PUT of 5 GB at most; direct uploads are one PUT. Checked with any driver so the switch to s3 cannot fail on it. */
    private static function directMaxBytes(?StorageConfig $storage, int $maxBytes): void
    {
        if ($storage !== null && $storage->access === 'direct' && $maxBytes > 5_000_000_000) {
            throw new SchemaError("Config: media.max_bytes can be at most 5000000000 (5 GB) with media.storage.access 'direct'");
        }
    }

    /** @return list<string> the origins a browser may upload to straight from the page (direct mode), else none */
    public function uploadOrigins(): array
    {
        $s = $this->storage;
        return $s !== null && $s->isDirect() ? [$s->bucketOrigin($s->incomingBucket())] : [];
    }

    private static function storage(mixed $raw, string $baseUrl): StorageConfig
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: media.storage must be an array');
        }
        return StorageConfig::fromArray($raw, $baseUrl);
    }

    /** @return array{max_bytes:int, max_pixels:int, variant_widths:list<int>, allow_http_import:bool, types:list<string>, download_extensions:list<string>} */
    private static function media(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: media must be an array');
        }
        $out = self::MEDIA_DEFAULTS;
        foreach (['max_bytes', 'max_pixels'] as $k) {
            if (!array_key_exists($k, $raw)) {
                continue;
            }
            if (!is_int($raw[$k]) || $raw[$k] < 1) {
                throw new SchemaError("Config: media.$k must be a positive integer");
            }
            $out[$k] = $raw[$k];
        }
        if (array_key_exists('variant_widths', $raw)) {
            $out['variant_widths'] = self::variantWidths($raw['variant_widths']);
        }
        if (array_key_exists('allow_http_import', $raw)) {
            if (!is_bool($raw['allow_http_import'])) {
                throw new SchemaError('Config: media.allow_http_import must be true or false');
            }
            $out['allow_http_import'] = $raw['allow_http_import'];
        }
        if (array_key_exists('types', $raw)) {
            $out['types'] = self::mediaTypes($raw['types']);
        }
        if (array_key_exists('download_extensions', $raw)) {
            $out['download_extensions'] = self::downloadExtensions($raw['download_extensions']);
        }
        return $out;
    }

    /** @return list<int> */
    private static function variantWidths(mixed $w): array
    {
        $valid = is_array($w) && array_is_list($w) && count($w) >= 1 && count($w) <= 4
            && count(array_unique($w)) === count($w);
        foreach ($valid ? $w : [] as $n) {
            $valid = $valid && is_int($n) && $n >= 100 && $n <= 4000;
        }
        if (!$valid) {
            throw new SchemaError('Config: media.variant_widths must be 1 to 4 distinct integers between 100 and 4000');
        }
        return $w;
    }

    /** @return list<string> */
    private static function downloadExtensions(mixed $list): array
    {
        $msg = DownloadExtensions::configError($list);
        if ($msg !== null) {
            throw new SchemaError('Config: ' . $msg);
        }
        return $list;
    }

    /** @return list<string> */
    private static function mediaTypes(mixed $t): array
    {
        $known = MediaTypes::catalogueNames();
        $valid = is_array($t) && $t !== [] && array_is_list($t);
        foreach ($valid ? $t : [] as $name) {
            $valid = $valid && is_string($name) && in_array($name, $known, true);
        }
        if (!$valid || count(array_unique($t)) !== count($t)) {
            throw new SchemaError('Config: media.types must be a non-empty list of distinct names from: ' . implode(', ', $known));
        }
        return $t;
    }

    /** @return array<string, mixed>|null */
    private static function signin(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw new SchemaError('Config: signin must be an array');
        }
        $provider = $raw['provider'] ?? null;
        if ($provider === 'dev') {
            return ['provider' => 'dev', 'trusted_email_domains' => []];
        }
        if ($provider !== 'github' && $provider !== 'oidc') {
            throw new SchemaError("Config: signin.provider must be 'github', 'oidc' or 'dev'");
        }
        $out = ['provider' => $provider];
        if ($provider === 'oidc') {
            $out['discovery_url'] = self::signinDiscoveryUrl($raw);
        }
        foreach (['client_id', 'client_secret'] as $f) {
            $out[$f] = self::signinSecret($raw, $f);
        }
        if ($provider === 'oidc') {
            $out['require_verified_email'] = self::signinRequireVerifiedEmail($raw);
        }
        $out['trusted_email_domains'] = self::trustedEmailDomainList($raw['trusted_email_domains'] ?? []);
        return $out;
    }

    /** @param array<mixed> $raw */
    private static function signinDiscoveryUrl(array $raw): string
    {
        $url = $raw['discovery_url'] ?? null;
        if (!is_string($url) || preg_match('#^https://[^\s/]+\S*$#D', $url) !== 1) {
            throw new SchemaError('Config: signin.discovery_url must be an https:// URL');
        }
        return $url;
    }

    /** @param array<mixed> $raw */
    private static function signinSecret(array $raw, string $f): string
    {
        $v = $raw[$f] ?? null;
        if (!is_string($v) || $v === '') {
            throw new SchemaError("Config: signin.$f must be a non-empty string");
        }
        return $v;
    }

    /** @param array<mixed> $raw */
    private static function signinRequireVerifiedEmail(array $raw): bool
    {
        $verified = $raw['require_verified_email'] ?? true;
        if (!is_bool($verified)) {
            throw new SchemaError('Config: signin.require_verified_email must be true or false');
        }
        return $verified;
    }

    /** @return list<string> */
    private static function trustedEmailDomainList(mixed $raw): array
    {
        $valid = is_array($raw) && array_is_list($raw);
        if ($valid) {
            foreach ($raw as $domain) {
                if (!is_string($domain) || preg_match('#^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#D', $domain) !== 1) {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            throw new SchemaError('Config: signin.trusted_email_domains must be a list of lower-case domain names');
        }
        return $raw;
    }
}
