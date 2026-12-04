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

    /** A folder that looks like a chat-cms app/ (autoloader and sources). */
    private function app(string $dir): void
    {
        mkdir("$dir/vendor", 0777, true);
        mkdir("$dir/src", 0777, true);
        touch("$dir/vendor/autoload.php");
        touch("$dir/src/App.php");
    }

    public function test_from_public_finds_app_next_to_or_inside(): void
    {
        // app/ next to the web root: data/ sits next to app/, outside the web root.
        $this->app("{$this->root}/next/app");
        $this->app("{$this->root}/next/public_html/app"); // ignored: next to wins
        $p = Paths::fromPublic("{$this->root}/next/public_html");
        self::assertSame("{$this->root}/next/app", $p->app);
        self::assertSame("{$this->root}/next/data", $p->data);
        self::assertSame("{$this->root}/next/public_html", $p->public);

        // Everything under the web root: app/ and data/ inside it.
        $this->app("{$this->root}/inside/www/app");
        $p = Paths::fromPublic("{$this->root}/inside/www");
        self::assertSame("{$this->root}/inside/www/app", $p->app);
        self::assertSame("{$this->root}/inside/www/data", $p->data);
        self::assertSame("{$this->root}/inside/www", $p->public);

        // An unrelated app/ next to the web root is not ours: the one inside wins.
        mkdir("{$this->root}/other/app/src", 0777, true);
        $this->app("{$this->root}/other/www/app");
        $p = Paths::fromPublic("{$this->root}/other/www");
        self::assertSame("{$this->root}/other/www/app", $p->app);
        self::assertSame("{$this->root}/other/www/data", $p->data);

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

    public function test_from_app_resolves_relative_to_the_known_app(): void
    {
        // public_html/ next to app/.
        $this->app("{$this->root}/next/app");
        mkdir("{$this->root}/next/public_html");
        $p = Paths::fromApp("{$this->root}/next/app");
        self::assertSame(["{$this->root}/next/app", "{$this->root}/next/data", "{$this->root}/next/public_html"], [$p->app, $p->data, $p->public]);

        // app/ inside the web root, even with an unrelated app/ next to that web root.
        mkdir("{$this->root}/other/app", 0777, true);
        $this->app("{$this->root}/other/www/app");
        $p = Paths::fromApp("{$this->root}/other/www/app");
        self::assertSame(["{$this->root}/other/www/app", "{$this->root}/other/www/data", "{$this->root}/other/www"], [$p->app, $p->data, $p->public]);

        putenv('CHATCMS_DATA=/srv/d');
        putenv('CHATCMS_PUBLIC=/srv/p');
        $p = Paths::fromApp("{$this->root}/next/app");
        self::assertSame(["{$this->root}/next/app", '/srv/d', '/srv/p'], [$p->app, $p->data, $p->public]);
    }
}
