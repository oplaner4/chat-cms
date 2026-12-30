<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Config;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Error\SchemaError;
use ChatCms\Role;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private ?TempSite $site = null;

    protected function tearDown(): void
    {
        $this->site?->destroy();
        $this->site = null;
    }

    private function cfg(array $data): string
    {
        $this->site ??= TempSite::create();
        $file = $this->site->paths->app . '/config.php';
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        return $file;
    }

    public function test_loads_defaults(): void
    {
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
        self::assertSame(20, $c->retention);
        self::assertFalse($c->allowSetup);
        self::assertSame([], $c->users);
    }

    public function test_media_defaults_and_validation(): void
    {
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
        self::assertSame(['max_bytes' => 10_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800, 1600], 'allow_http_import' => false, 'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf'], 'download_extensions' => []], $c->media);

        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['max_bytes' => 5, 'allow_http_import' => true]]));
        self::assertSame(5, $c->media['max_bytes']);
        self::assertTrue($c->media['allow_http_import']);
        self::assertSame([800, 1600], $c->media['variant_widths']);

        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['types' => ['pdf', 'png']]]));
        self::assertSame(['pdf', 'png'], $c->media['types']);

        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['download_extensions' => ['ifc']]]));
        self::assertSame(['ifc'], $c->media['download_extensions']);

        $bad = [
            'media.download_extensions' => ['download_extensions' => ['php']],
            'media.variant_widths' => ['variant_widths' => [50]],
            'media.variant_widths ' => ['variant_widths' => [800, 800]],
            'media.variant_widths  ' => ['variant_widths' => []],
            'media.variant_widths   ' => ['variant_widths' => [100, 200, 300, 400, 500]],
            'media.variant_widths    ' => ['variant_widths' => [4001]],
            'media.max_bytes' => ['max_bytes' => 0],
            'media.max_pixels' => ['max_pixels' => -3],
            'media.allow_http_import' => ['allow_http_import' => 'yes'],
        ];
        foreach ($bad as $key => $media) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => $media]));
                self::fail("Expected SchemaError for $key");
            } catch (SchemaError $e) {
                self::assertStringContainsString(trim($key), $e->getMessage());
            }
        }
        $this->expectException(SchemaError::class);
        Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => 'x']));
    }

    public function test_media_types_must_name_catalogue_types(): void
    {
        foreach ([[], ['svg'], ['html'], ['pdf', 'pdf'], 'pdf', ['a' => 'pdf'], [1]] as $types) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['types' => $types]]));
                self::fail('Expected SchemaError for ' . var_export($types, true));
            } catch (SchemaError $e) {
                self::assertStringStartsWith('Config: media.types must be a non-empty list of distinct names from: jpeg, png, webp, gif, pdf', $e->getMessage());
            }
        }
    }

    #[DataProvider('badBaseUrls')]
    public function test_rejects_base_url(string $u): void
    {
        $this->expectException(SchemaError::class);
        Config::fromFile($this->cfg(['base_url' => $u]));
    }

    public static function badBaseUrls(): array
    {
        return [['http://example.com'], ['https://example.com/'], ['https://example.com/site'], ['example.com'], ['']];
    }

    public function test_rejects_missing_base_url(): void
    {
        $this->expectException(SchemaError::class);
        Config::fromFile($this->cfg([]));
    }

    public function test_allows_http_localhost(): void
    {
        self::assertSame('http://localhost:8000', Config::fromFile($this->cfg(['base_url' => 'http://localhost:8000']))->baseUrl);
    }

    public function test_dev_tokens_default_empty_and_validated(): void
    {
        self::assertSame([], Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080']))->devTokens);
        $t = str_repeat('a', 32);
        $c = Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080', 'dev_tokens' => [$t => ['provider' => 'github', 'id' => 7]]]));
        self::assertSame(['provider' => 'github', 'id' => 7, 'client' => 'dev'], $c->devTokens[$t]);
    }

    public function test_short_dev_token_rejected_without_echoing_it(): void
    {
        try {
            Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080', 'dev_tokens' => ['short-secret' => ['provider' => 'github', 'id' => 7]]]));
            self::fail();
        } catch (SchemaError $e) {
            self::assertStringContainsString('at least 32 characters', $e->getMessage());
            self::assertStringNotContainsString('short-secret', $e->getMessage());
        }
    }

    public function test_bad_dev_token_entry_rejected_without_echoing_it(): void
    {
        $t = 'tok-' . str_repeat('z', 40);
        foreach ([['provider' => '', 'id' => 7], ['provider' => 'github', 'id' => ''], ['provider' => 'github', 'id' => 1.5], ['provider' => 'github', 'id' => 7, 'client' => 3], 'x'] as $v) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080', 'dev_tokens' => [$t => $v]]));
                self::fail();
            } catch (SchemaError $e) {
                self::assertStringNotContainsString($t, $e->getMessage());
            }
        }
    }

    #[DataProvider('badUsers')]
    public function test_rejects_bad_user_entry(mixed $entry, string $message): void
    {
        $ok = ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'];
        try {
            Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'users' => [$ok, $ok, $entry]]));
            self::fail('expected SchemaError');
        } catch (SchemaError $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public static function badUsers(): array
    {
        $ok = ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'];
        return [
            'not an array' => ['x', 'users[2] must be an array'],
            'missing provider' => [array_diff_key($ok, ['provider' => 1]), 'users[2].provider must be a non-empty string'],
            'empty provider' => [['provider' => ''] + $ok, 'users[2].provider must be a non-empty string'],
            'missing id' => [array_diff_key($ok, ['id' => 1]), 'users[2].id must be an integer or a non-empty string'],
            'empty id' => [['id' => ''] + $ok, 'users[2].id must be an integer or a non-empty string'],
            'float id' => [['id' => 1.5] + $ok, 'users[2].id must be an integer or a non-empty string'],
            'missing name' => [array_diff_key($ok, ['name' => 1]), 'users[2].name must be a non-empty string'],
            'int name' => [['name' => 3] + $ok, 'users[2].name must be a non-empty string'],
            'missing role' => [array_diff_key($ok, ['role' => 1]), "users[2].role must be 'editor', 'publisher' or 'admin'"],
            'bad role' => [['role' => 'root'] + $ok, "users[2].role must be 'editor', 'publisher' or 'admin'"],
        ];
    }

    public function test_valid_users_load(): void
    {
        $users = [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'], ['provider' => 'google', 'id' => 'abc', 'name' => 'bob', 'role' => 'editor']];
        self::assertSame($users, Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'users' => $users]))->users);
    }

    public function test_dev_token_with_bad_characters_rejected_without_echoing_it(): void
    {
        foreach (['bad token ' . str_repeat('x', 32), 'bad"token' . str_repeat('x', 32), str_repeat('x', 32) . '=abc', "tok\n" . str_repeat('x', 32)] as $t) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080', 'dev_tokens' => [$t => ['provider' => 'github', 'id' => 7]]]));
                self::fail('expected SchemaError');
            } catch (SchemaError $e) {
                self::assertStringContainsString('dev_tokens', $e->getMessage());
                self::assertStringNotContainsString($t, $e->getMessage());
                self::assertStringNotContainsString(str_repeat('x', 32), $e->getMessage());
            }
        }
        $ok = 'Ab0-._~+/' . str_repeat('z', 30) . '==';
        self::assertArrayHasKey($ok, Config::fromFile($this->cfg(['base_url' => 'http://localhost:8080', 'dev_tokens' => [$ok => ['provider' => 'github', 'id' => 7]]]))->devTokens);
    }

    public function test_admin_role_is_accepted(): void
    {
        $users = [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'admin']];
        $config = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'users' => $users]));
        self::assertSame(Role::Admin, Role::from($config->users[0]['role']));
    }

    public function test_trusted_email_domains_default_and_validation(): void
    {
        $base = ['base_url' => 'https://example.com'];
        $gh = ['provider' => 'github', 'client_id' => 'id', 'client_secret' => 's3cret'];
        self::assertSame([], Config::fromFile($this->cfg($base))->trustedEmailDomains());
        self::assertSame([], Config::fromFile($this->cfg($base + ['signin' => $gh]))->trustedEmailDomains());
        $domains = ['dlubal.com', 'mail.example.org'];
        self::assertSame($domains, Config::fromFile($this->cfg($base + ['signin' => $gh + ['trusted_email_domains' => $domains]]))->trustedEmailDomains());

        foreach ([['Dlubal.com'], ['localhost'], ['a b.com'], [5], 'dlubal.com', ['a.com' => 'b.com']] as $bad) {
            try {
                Config::fromFile($this->cfg($base + ['signin' => $gh + ['trusted_email_domains' => $bad]]));
                self::fail('expected SchemaError');
            } catch (SchemaError $e) {
                self::assertStringContainsString('Config: signin.trusted_email_domains must be a list of lower-case domain names', $e->getMessage());
            }
        }
    }

    public function test_signin_absent_is_null(): void
    {
        self::assertNull(Config::fromFile($this->cfg(['base_url' => 'https://example.com']))->signin);
    }

    public function test_signin_variants(): void
    {
        $base = ['base_url' => 'https://example.com'];
        $gh = ['provider' => 'github', 'client_id' => 'id', 'client_secret' => 's3cret'];
        self::assertSame($gh + ['trusted_email_domains' => []], Config::fromFile($this->cfg($base + ['signin' => $gh]))->signin);

        $oidc = ['provider' => 'oidc', 'discovery_url' => 'https://idp.example/.well-known/openid-configuration', 'client_id' => 'id', 'client_secret' => 's3cret'];
        self::assertSame($oidc + ['require_verified_email' => true, 'trusted_email_domains' => []], Config::fromFile($this->cfg($base + ['signin' => $oidc]))->signin);
        self::assertFalse(Config::fromFile($this->cfg($base + ['signin' => $oidc + ['require_verified_email' => false]]))->signin['require_verified_email']);

        self::assertSame(['provider' => 'dev', 'trusted_email_domains' => []], Config::fromFile($this->cfg($base + ['signin' => ['provider' => 'dev']]))->signin);
    }

    /** @param array<string,mixed> $signin */
    #[DataProvider('badSignin')]
    public function test_signin_rejects(array $signin, string $field): void
    {
        try {
            Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'signin' => $signin]));
            self::fail('expected SchemaError');
        } catch (SchemaError $e) {
            self::assertStringContainsString($field, $e->getMessage());
            self::assertStringNotContainsString('TOPSECRET', $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function badSignin(): iterable
    {
        yield 'missing secret' => [['provider' => 'github', 'client_id' => 'id'], 'client_secret'];
        yield 'empty id' => [['provider' => 'github', 'client_id' => '', 'client_secret' => 'TOPSECRET'], 'client_id'];
        yield 'non-string secret' => [['provider' => 'github', 'client_id' => 'id', 'client_secret' => 5], 'client_secret'];
        yield 'http discovery' => [['provider' => 'oidc', 'discovery_url' => 'http://idp.example/x', 'client_id' => 'id', 'client_secret' => 'TOPSECRET'], 'discovery_url'];
        yield 'missing discovery' => [['provider' => 'oidc', 'client_id' => 'id', 'client_secret' => 'TOPSECRET'], 'discovery_url'];
        yield 'unknown provider' => [['provider' => 'facebook', 'client_id' => 'id', 'client_secret' => 'TOPSECRET'], 'provider'];
        yield 'bad verified flag' => [['provider' => 'oidc', 'discovery_url' => 'https://i.example/x', 'client_id' => 'id', 'client_secret' => 'TOPSECRET', 'require_verified_email' => 'yes'], 'require_verified_email'];
    }

    public function test_csp_origins_validation(): void
    {
        self::assertSame([], Config::fromFile($this->cfg(['base_url' => 'https://example.com']))->cspOrigins);
        $ok = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'csp_origins' => ['https://cdn.example', 'https://a.b-c.example:8443']]));
        self::assertSame(['https://cdn.example', 'https://a.b-c.example:8443'], $ok->cspOrigins);
        foreach (['http://x', 'https://x/path', 'https://CDN.example', 'https://x/', 'cdn.example', 5] as $bad) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'csp_origins' => [$bad]]));
                self::fail('accepted ' . var_export($bad, true));
            } catch (SchemaError) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(SchemaError::class);
        Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'csp_origins' => 'https://cdn.example']));
    }

    public function test_trusted_proxies_validation(): void
    {
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
        self::assertSame([], $c->trustedProxies);
        $ok = ['10.0.0.1', '10.0.0.0/8', '::1', '2001:db8::/32', '192.168.0.0/0', '1.2.3.4/32'];
        self::assertSame($ok, Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'trusted_proxies' => $ok]))->trustedProxies);
        foreach (['example.com', '10.0.0.0/33', '::1/129', '10.0.0.0/', '10.0.0.0/-1', '10.0.0.0/8/8', '999.1.1.1', '', 5] as $bad) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'trusted_proxies' => [$bad]]));
                self::fail('accepted ' . var_export($bad, true));
            } catch (SchemaError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_export_max_media_bytes(): void
    {
        self::assertSame(200_000_000, Config::fromFile($this->cfg(['base_url' => 'https://example.com']))->exportMaxMediaBytes);
        self::assertSame(5, Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'export_max_media_bytes' => 5]))->exportMaxMediaBytes);
        foreach ([0, -1, '5', 1.5] as $bad) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'export_max_media_bytes' => $bad]));
                self::fail('accepted ' . var_export($bad, true));
            } catch (SchemaError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, string> */
    private static function validStorage(): array
    {
        return ['endpoint' => 'https://s3.example.org', 'region' => 'eu-central-1', 'bucket' => 'my-bucket', 'access_key' => 'AKIAEXAMPLE', 'secret_key' => 'sEcReT-value'];
    }

    private function storageCfg(array $storage, array $extra = []): string
    {
        return $this->cfg(['base_url' => 'https://example.com', 'media' => ['storage' => $storage]] + $extra);
    }

    public function test_no_storage_section(): void
    {
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'csp_origins' => ['https://a.example.org']]));
        self::assertNull($c->storage);
        self::assertSame('', $c->mediaBase());
        self::assertSame(['https://a.example.org'], $c->siteCspOrigins());
        self::assertSame(Config::MEDIA_DEFAULTS, $c->media);
    }

    public function test_full_storage_section(): void
    {
        $c = Config::fromFile($this->storageCfg(self::validStorage()));
        $s = $c->storage;
        self::assertNotNull($s);
        self::assertSame('s3', $s->driver);
        self::assertTrue($s->isS3());
        self::assertSame('https://s3.example.org', $s->endpoint);
        self::assertSame('eu-central-1', $s->region);
        self::assertSame('my-bucket', $s->bucket);
        self::assertSame('AKIAEXAMPLE', $s->accessKey);
        self::assertSame('sEcReT-value', $s->secretKey);
        self::assertNull($s->publicUrl);
        self::assertSame('', $s->prefix);
        self::assertFalse($s->pathStyle);
        self::assertSame(Config::MEDIA_DEFAULTS, $c->media);

        $c = Config::fromFile($this->storageCfg(self::validStorage() + ['public_url' => 'https://cdn.example.net/a', 'prefix' => 'site-a/x/', 'path_style' => true, 'access' => 'server']));
        self::assertSame('https://cdn.example.net/a', $c->storage?->publicUrl);
        self::assertSame('site-a/x/', $c->storage?->prefix);
        self::assertTrue($c->storage?->pathStyle);
    }

    public function test_driver_local_with_settings_is_allowed(): void
    {
        $c = Config::fromFile($this->storageCfg(['driver' => 'local', 'public_url' => 'https://cdn.example.net'] + self::validStorage()));
        self::assertFalse($c->storage?->isS3());
        self::assertSame('', $c->mediaBase());
    }

    public function test_media_base_and_csp_origin(): void
    {
        $c = Config::fromFile($this->storageCfg(self::validStorage() + ['public_url' => 'https://cdn.example.net/site-a']));
        self::assertSame('https://cdn.example.net/site-a', $c->mediaBase());
        self::assertSame(['https://cdn.example.net'], $c->siteCspOrigins());

        $c = Config::fromFile($this->storageCfg(self::validStorage() + ['public_url' => 'https://cdn.example.net:8443/site-a'], ['csp_origins' => ['https://x.example.org', 'https://cdn.example.net:8443']]));
        self::assertSame(['https://x.example.org', 'https://cdn.example.net:8443'], $c->siteCspOrigins());

        $c = Config::fromFile($this->storageCfg(self::validStorage() + ['public_url' => 'https://cdn.example.net'], ['csp_origins' => ['https://x.example.org']]));
        self::assertSame(['https://x.example.org', 'https://cdn.example.net'], $c->siteCspOrigins());
    }

    /** @return array<string, string> */
    private static function directStorage(): array
    {
        return ['access' => 'direct', 'public_url' => 'https://cdn.example.net/site-a'] + self::validStorage();
    }

    public function test_direct_needs_a_public_url(): void
    {
        $c = Config::fromFile($this->storageCfg(self::directStorage()));
        self::assertSame('direct', $c->storage?->access);
        self::assertTrue($c->storage?->isDirect());
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage("Config: media.storage.public_url is required with access 'direct': the public address of the bucket (with the prefix)");
        Config::fromFile($this->storageCfg(['access' => 'direct'] + self::validStorage()));
    }

    public function test_private_bucket_only_with_direct(): void
    {
        $c = Config::fromFile($this->storageCfg(self::directStorage() + ['private_bucket' => 'my-private']));
        self::assertSame('my-private', $c->storage?->privateBucket);
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage("Config: media.storage.private_bucket is only for access 'direct': with 'server' nothing in the bucket is public");
        Config::fromFile($this->storageCfg(self::validStorage() + ['private_bucket' => 'my-private']));
    }

    public function test_private_bucket_differs_from_bucket(): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('media.storage.private_bucket must differ from bucket');
        Config::fromFile($this->storageCfg(self::directStorage() + ['private_bucket' => 'my-bucket']));
    }

    public function test_direct_caps_max_bytes_at_5_gb(): void
    {
        $ok = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['max_bytes' => 5_000_000_000, 'storage' => self::directStorage()]]));
        self::assertSame(5_000_000_000, $ok->media['max_bytes']);
        foreach ([self::directStorage(), ['driver' => 'local'] + self::directStorage()] as $storage) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['max_bytes' => 5_000_000_001, 'storage' => $storage]]));
                self::fail('accepted');
            } catch (SchemaError $e) {
                self::assertSame("Config: media.max_bytes can be at most 5000000000 (5 GB) with media.storage.access 'direct'", $e->getMessage());
            }
        }
        $server = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['max_bytes' => 6_000_000_000, 'storage' => self::validStorage()]]));
        self::assertSame(6_000_000_000, $server->media['max_bytes']);
    }

    public function test_is_direct_needs_driver_s3(): void
    {
        $local = Config::fromFile($this->storageCfg(['driver' => 'local'] + self::directStorage()));
        self::assertFalse($local->storage?->isDirect());
        self::assertSame([], $local->uploadOrigins());
    }

    public function test_object_url(): void
    {
        $mk = static fn (string $endpoint, bool $pathStyle): StorageConfig => new StorageConfig('s3', $endpoint, 'eu-central-1', 'b', 'k', 's', null, '', $pathStyle);
        self::assertSame('https://s3.example.com/b/incoming/x', $mk('https://s3.example.com', true)->objectUrl('b', 'incoming/x'));
        self::assertSame('https://b.s3.example.com/incoming/x', $mk('https://s3.example.com', false)->objectUrl('b', 'incoming/x'));
        self::assertSame('http://127.0.0.1:19000/b/k', $mk('http://127.0.0.1:19000', true)->objectUrl('b', 'k'));
        self::assertSame('http://b.localhost:19000/k', $mk('http://localhost:19000', false)->objectUrl('b', 'k'));
        self::assertSame('https://s3.example.com', $mk('https://s3.example.com', true)->bucketOrigin('b'));
        self::assertSame('https://b.s3.example.com', $mk('https://s3.example.com', false)->bucketOrigin('b'));
    }

    public function test_incoming_bucket_is_the_private_one_when_set(): void
    {
        $c = Config::fromFile($this->storageCfg(self::directStorage()));
        self::assertSame('my-bucket', $c->storage?->incomingBucket());
        $c = Config::fromFile($this->storageCfg(self::directStorage() + ['private_bucket' => 'my-private']));
        self::assertSame('my-private', $c->storage?->incomingBucket());
    }

    public function test_upload_origins(): void
    {
        self::assertSame([], Config::fromFile($this->cfg(['base_url' => 'https://example.com']))->uploadOrigins());
        self::assertSame([], Config::fromFile($this->storageCfg(self::validStorage()))->uploadOrigins());
        self::assertSame(['https://my-bucket.s3.example.org'], Config::fromFile($this->storageCfg(self::directStorage()))->uploadOrigins());
        self::assertSame(['https://my-private.s3.example.org'], Config::fromFile($this->storageCfg(self::directStorage() + ['private_bucket' => 'my-private']))->uploadOrigins());
        self::assertSame(['https://s3.example.org'], Config::fromFile($this->storageCfg(self::directStorage() + ['path_style' => true]))->uploadOrigins());
    }

    #[DataProvider('invalidStorage')]
    public function test_invalid_storage(mixed $storage, string $message): void
    {
        try {
            Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['storage' => $storage]]));
            self::fail('accepted');
        } catch (SchemaError $e) {
            self::assertStringStartsWith('Config: media.storage', $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidStorage(): iterable
    {
        $v = self::validStorage();
        yield 'not an array' => ['s3', 'media.storage must be an array'];
        yield 'unknown key' => [$v + ['bukcet' => 'x'], 'media.storage.bukcet'];
        yield 'private_bucket server' => [$v + ['private_bucket' => 'my-private'], "private_bucket is only for access 'direct'"];
        yield 'private_bucket bad' => [['access' => 'direct', 'public_url' => 'https://cdn.example.net', 'private_bucket' => 'X'] + $v, 'media.storage.private_bucket must be 3 to 63'];
        yield 'private_bucket same' => [['access' => 'direct', 'public_url' => 'https://cdn.example.net', 'private_bucket' => 'my-bucket'] + $v, 'private_bucket must differ from bucket'];
        yield 'driver' => [['driver' => 'ftp'] + $v, 'media.storage.driver'];
        yield 'access direct no url' => [['access' => 'direct'] + $v, "media.storage.public_url is required with access 'direct': the public address of the bucket (with the prefix)"];
        yield 'access other' => [['access' => 'x'] + $v, 'media.storage.access'];
        yield 'endpoint missing' => [array_diff_key($v, ['endpoint' => 1]), 'media.storage.endpoint'];
        yield 'endpoint path' => [['endpoint' => 'https://s3.example.org/x'] + $v, 'media.storage.endpoint'];
        yield 'endpoint query' => [['endpoint' => 'https://s3.example.org?a=1'] + $v, 'media.storage.endpoint'];
        yield 'endpoint user' => [['endpoint' => 'https://u@s3.example.org'] + $v, 'media.storage.endpoint'];
        yield 'endpoint http public' => [['endpoint' => 'http://s3.example.org'] + $v, 'media.storage.endpoint'];
        yield 'region' => [['region' => 'EU_1'] + $v, 'media.storage.region'];
        yield 'bucket short' => [['bucket' => 'ab'] + $v, 'media.storage.bucket'];
        yield 'bucket upper' => [['bucket' => 'My-Bucket'] + $v, 'media.storage.bucket'];
        yield 'bucket edge' => [['bucket' => '-bucket'] + $v, 'media.storage.bucket'];
        yield 'bucket long' => [['bucket' => str_repeat('a', 64)] + $v, 'media.storage.bucket'];
        yield 'access_key missing' => [array_diff_key($v, ['access_key' => 1]), 'media.storage.access_key'];
        yield 'secret_key empty' => [['secret_key' => ''] + $v, 'media.storage.secret_key'];
        yield 'public_url host' => [$v + ['public_url' => 'https://example.com/m'], 'media.storage.public_url'];
        yield 'public_url slash' => [$v + ['public_url' => 'https://cdn.example.net/'], 'media.storage.public_url'];
        yield 'public_url query' => [$v + ['public_url' => 'https://cdn.example.net/a?x=1'], 'media.storage.public_url'];
        yield 'public_url upper' => [$v + ['public_url' => 'https://CDN.example.net'], 'media.storage.public_url'];
        yield 'public_url http' => [$v + ['public_url' => 'http://cdn.example.net'], 'media.storage.public_url'];
        yield 'prefix no slash' => [$v + ['prefix' => 'a'], 'media.storage.prefix'];
        yield 'prefix upper' => [$v + ['prefix' => 'A/'], 'media.storage.prefix'];
        yield 'path_style' => [$v + ['path_style' => 'yes'], 'media.storage.path_style'];
    }

    public function test_http_endpoint_allowed_for_localhost(): void
    {
        foreach (['http://localhost:9000', 'http://127.0.0.1:9000', 'http://localhost'] as $e) {
            self::assertSame($e, Config::fromFile($this->storageCfg(['endpoint' => $e] + self::validStorage()))->storage?->endpoint);
        }
    }

    public function test_keys_never_in_messages(): void
    {
        $v = self::validStorage();
        $cases = [
            ['secret_key' => ''] + $v,
            ['access_key' => 123] + $v,
            ['bucket' => 'X'] + $v,
            ['access' => 'direct'] + $v,
            ['access' => 'direct', 'public_url' => 'https://cdn.example.net', 'private_bucket' => 'my-bucket'] + $v,
            $v + ['private_bucket' => 'my-private'],
            ['access' => 'direct', 'public_url' => 'https://cdn.example.net', 'private_bucket' => 'X'] + $v,
            $v + ['bukcet' => 'x'],
        ];
        foreach ($cases as $storage) {
            try {
                Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'media' => ['storage' => $storage]]));
                self::fail('accepted');
            } catch (SchemaError $e) {
                self::assertStringNotContainsString('123', $e->getMessage());
                self::assertStringNotContainsString('AKIAEXAMPLE', $e->getMessage());
                self::assertStringNotContainsString('sEcReT-value', $e->getMessage());
            }
        }
    }

    public function test_timezone_and_daily_rerender(): void
    {
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
        self::assertNull($c->timezone);
        self::assertFalse($c->dailyRerender);
        self::assertSame(date_default_timezone_get(), $c->zone()->getName());
        $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'timezone' => 'Europe/Prague', 'daily_rerender' => true]));
        self::assertSame('Europe/Prague', $c->zone()->getName());
        self::assertTrue($c->dailyRerender);
    }

    #[DataProvider('badTimezones')]
    public function test_rejects_bad_timezone(mixed $zone): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessageMatches('/^Config: timezone must be/');
        Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'timezone' => $zone]));
    }

    public static function badTimezones(): array
    {
        return [['Mars/Base'], [''], ['+02:00'], [5]];
    }

    #[DataProvider('badDailyRerender')]
    public function test_rejects_bad_daily_rerender(mixed $value): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('Config: daily_rerender must be true or false');
        Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'daily_rerender' => $value]));
    }

    public static function badDailyRerender(): array
    {
        return [[1], ['yes']];
    }
}
