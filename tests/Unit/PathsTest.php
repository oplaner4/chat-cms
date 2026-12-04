<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Paths;
use PHPUnit\Framework\TestCase;

final class PathsTest extends TestCase
{
    private string $root;
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-paths-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
        foreach (['CHATCMS_DATA', 'CHATCMS_PUBLIC'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_from_public_finds_app_next_to_or_inside(): void
    {
        // app/ next to the web root: data/ sits next to app/, outside the web root.
        mkdir("{$this->root}/next/app", 0777, true);
        mkdir("{$this->root}/next/public_html/app", 0777, true); // ignored: next to wins
        $p = Paths::fromPublic("{$this->root}/next/public_html");
        self::assertSame("{$this->root}/next/app", $p->app);
        self::assertSame("{$this->root}/next/data", $p->data);
        self::assertSame("{$this->root}/next/public_html", $p->public);

        // Everything under the web root: app/ and data/ inside it.
        mkdir("{$this->root}/inside/www/app", 0777, true);
        $p = Paths::fromPublic("{$this->root}/inside/www");
        self::assertSame("{$this->root}/inside/www/app", $p->app);
        self::assertSame("{$this->root}/inside/www/data", $p->data);
        self::assertSame("{$this->root}/inside/www", $p->public);

        // Environment overrides win; empty values are ignored.
        putenv('CHATCMS_DATA=/srv/elsewhere/data/');
        putenv('CHATCMS_PUBLIC=/srv/elsewhere/public');
        $p = Paths::fromPublic("{$this->root}/inside/www");
        self::assertSame("{$this->root}/inside/www/app", $p->app);
        self::assertSame('/srv/elsewhere/data', $p->data);
        self::assertSame('/srv/elsewhere/public', $p->public);

        putenv('CHATCMS_DATA=');
        putenv('CHATCMS_PUBLIC=');
        $p = Paths::fromPublic("{$this->root}/next/public_html");
        self::assertSame("{$this->root}/next/data", $p->data);
        self::assertSame("{$this->root}/next/public_html", $p->public);
    }
}
