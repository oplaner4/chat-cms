<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Config;
use ChatCms\Error\SchemaError;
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
}
