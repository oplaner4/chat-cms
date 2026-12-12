<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Error\SchemaError;

/** The validated `media.storage` section of the site config. */
final readonly class StorageConfig
{
    private const array KEYS = ['driver', 'access', 'endpoint', 'region', 'bucket', 'access_key', 'secret_key', 'public_url', 'prefix', 'path_style', 'private_bucket'];

    public function __construct(
        public string $driver,
        public string $endpoint,
        public string $region,
        public string $bucket,
        #[\SensitiveParameter] public string $accessKey,
        #[\SensitiveParameter] public string $secretKey,
        public ?string $publicUrl = null,
        public string $prefix = '',
        public bool $pathStyle = false,
        public string $access = 'server',
        public ?string $privateBucket = null,
    ) {
    }

    public function isS3(): bool
    {
        return $this->driver === 's3';
    }

    public function isDirect(): bool
    {
        return $this->driver === 's3' && $this->access === 'direct';
    }

    /** The bucket the browser uploads into: the private one when there is one. */
    public function incomingBucket(): string
    {
        return $this->privateBucket ?? $this->bucket;
    }

    /** The scheme and host (and port) the browser talks to for this bucket. */
    public function bucketOrigin(string $bucket): string
    {
        if ($this->pathStyle) {
            return $this->endpoint;
        }
        $parts = explode('://', $this->endpoint, 2);
        return $parts[0] . '://' . $bucket . '.' . $parts[1];
    }

    public function objectUrl(string $bucket, string $key): string
    {
        $base = $this->bucketOrigin($bucket);
        return $this->pathStyle ? "$base/$bucket/$key" : "$base/$key";
    }

    /**
     * @param array<mixed> $raw
     * @throws SchemaError
     */
    public static function fromArray(array $raw, string $baseUrl): self
    {
        self::checkKeys($raw);
        $driver = self::driver($raw['driver'] ?? 's3');
        $access = self::access($raw['access'] ?? 'server');
        $bucket = self::bucket($raw['bucket'] ?? null, 'bucket');
        $publicUrl = array_key_exists('public_url', $raw) ? self::publicUrl($raw['public_url'], $baseUrl) : null;
        return new self(
            $driver,
            self::endpoint($raw['endpoint'] ?? null),
            self::pattern($raw, 'region', '/^[a-z0-9-]+$/D', 'lower-case letters, digits and hyphens'),
            $bucket,
            self::secret($raw, 'access_key'),
            self::secret($raw, 'secret_key'),
            self::directPublicUrl($access, $publicUrl),
            self::prefix($raw['prefix'] ?? ''),
            self::pathStyle($raw['path_style'] ?? false),
            $access,
            self::privateBucket($raw, $access, $bucket),
        );
    }

    /** @param array<mixed> $raw */
    private static function checkKeys(array $raw): void
    {
        foreach (array_keys($raw) as $key) {
            $key = (string) $key;
            if (!in_array($key, self::KEYS, true)) {
                throw new SchemaError("Config: media.storage.$key is not a known key; known keys: " . implode(', ', self::KEYS));
            }
        }
    }

    private static function driver(mixed $v): string
    {
        if ($v !== 'local' && $v !== 's3') {
            throw new SchemaError("Config: media.storage.driver must be 'local' or 's3'");
        }
        return $v;
    }

    private static function access(mixed $v): string
    {
        if ($v !== 'server' && $v !== 'direct') {
            throw new SchemaError("Config: media.storage.access must be 'server' or 'direct'");
        }
        return $v;
    }

    private static function directPublicUrl(string $access, ?string $publicUrl): ?string
    {
        if ($access === 'direct' && $publicUrl === null) {
            throw new SchemaError("Config: media.storage.public_url is required with access 'direct': the public address of the bucket (with the prefix)");
        }
        return $publicUrl;
    }

    /** @param array<mixed> $raw */
    private static function privateBucket(array $raw, string $access, string $bucket): ?string
    {
        if (!array_key_exists('private_bucket', $raw)) {
            return null;
        }
        if ($access !== 'direct') {
            throw new SchemaError("Config: media.storage.private_bucket is only for access 'direct': with 'server' nothing in the bucket is public");
        }
        $private = self::bucket($raw['private_bucket'], 'private_bucket');
        if ($private === $bucket) {
            throw new SchemaError('Config: media.storage.private_bucket must differ from bucket');
        }
        return $private;
    }

    private static function endpoint(mixed $v): string
    {
        $ok = is_string($v) && (
            preg_match('#^https://[a-z0-9.-]+(:[0-9]{1,5})?$#D', $v) === 1
            || preg_match('#^http://(localhost|127\.0\.0\.1)(:[0-9]{1,5})?$#D', $v) === 1
        );
        if (!$ok) {
            throw new SchemaError('Config: media.storage.endpoint must be https://host[:port] with no path, query or user (http:// only for localhost and 127.0.0.1)');
        }
        return $v;
    }

    /** @param array<mixed> $raw */
    private static function pattern(array $raw, string $key, string $regex, string $what): string
    {
        $v = $raw[$key] ?? null;
        if (!is_string($v) || preg_match($regex, $v) !== 1) {
            throw new SchemaError("Config: media.storage.$key must use only $what");
        }
        return $v;
    }

    private static function bucket(mixed $v, string $key): string
    {
        if (!is_string($v) || preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $v) !== 1) {
            throw new SchemaError("Config: media.storage.$key must be 3 to 63 characters of a-z, 0-9, dot and hyphen, starting and ending with a letter or digit");
        }
        return $v;
    }

    /** @param array<mixed> $raw */
    private static function secret(array $raw, string $key): string
    {
        $v = $raw[$key] ?? null;
        if (!is_string($v) || $v === '') {
            throw new SchemaError("Config: media.storage.$key must be a non-empty string");
        }
        return $v;
    }

    private static function publicUrl(mixed $v, string $baseUrl): string
    {
        $shape = 'https://host[:port][/path] with a lower-case host, no trailing slash, query or fragment';
        if (!is_string($v) || preg_match('#^https://([a-z0-9.-]+)(:[0-9]{1,5})?(/[A-Za-z0-9._~%/-]*[A-Za-z0-9._~%-])?$#D', $v, $m) !== 1) {
            throw new SchemaError("Config: media.storage.public_url must be $shape");
        }
        if (strcasecmp($m[1], (string) parse_url($baseUrl, PHP_URL_HOST)) === 0) {
            throw new SchemaError("Config: media.storage.public_url must be on a different host than base_url ($shape)");
        }
        return $v;
    }

    private static function prefix(mixed $v): string
    {
        if (!is_string($v) || ($v !== '' && preg_match('#^([a-z0-9-]+/)+$#D', $v) !== 1)) {
            throw new SchemaError("Config: media.storage.prefix must be empty or one or more 'segment/' parts of a-z, 0-9 and hyphen");
        }
        return $v;
    }

    private static function pathStyle(mixed $v): bool
    {
        if (!is_bool($v)) {
            throw new SchemaError('Config: media.storage.path_style must be true or false');
        }
        return $v;
    }
}
