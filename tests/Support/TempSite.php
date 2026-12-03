<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Paths;

final class TempSite
{
    private function __construct(public Paths $paths, private string $root)
    {
    }

    public static function create(): self
    {
        $root = sys_get_temp_dir() . '/chatcms-' . bin2hex(random_bytes(8));
        foreach (['app', 'data', 'public_html'] as $d) {
            mkdir("$root/$d", 0777, true);
        }
        self::copyTree(__DIR__ . '/../fixtures/site', "$root/app");
        return new self(new Paths("$root/app", "$root/data", "$root/public_html"), $root);
    }

    /** Like create(), but with the shipped app/schema.php and app/templates/ instead of the fixtures. */
    public static function createFromShipped(): self
    {
        $root = sys_get_temp_dir() . '/chatcms-' . bin2hex(random_bytes(8));
        foreach (['app/templates', 'data', 'public_html'] as $d) {
            mkdir("$root/$d", 0777, true);
        }
        $app = dirname(__DIR__, 2) . '/app';
        copy("$app/schema.php", "$root/app/schema.php");
        self::copyTree("$app/templates", "$root/app/templates");
        return new self(new Paths("$root/app", "$root/data", "$root/public_html"), $root);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function writeSchema(array $schema): void
    {
        file_put_contents($this->paths->schemaFile(), '<?php return ' . var_export($schema, true) . ';');
    }

    public function writeTemplate(string $rel, string $twig): void
    {
        $file = $this->paths->templates() . '/' . $rel;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $twig);
    }

    public function destroy(): void
    {
        self::removeTree($this->root);
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($from)) {
            return;
        }
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f")
                ? (is_dir("$to/$f") || mkdir("$to/$f", 0777, true)) && self::copyTree("$from/$f", "$to/$f")
                : copy("$from/$f", "$to/$f");
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $f) {
            if ($f !== '.' && $f !== '..') {
                self::removeTree("$path/$f");
            }
        }
        rmdir($path);
    }
}
