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
}
