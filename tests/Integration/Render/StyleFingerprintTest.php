<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Paths;
use ChatCms\Render\StyleFingerprint;
use PHPUnit\Framework\TestCase;

final class StyleFingerprintTest extends TestCase
{
    private string $root;
    private Paths $paths;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-style-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/app/styles', 0777, true);
        mkdir($this->root . '/app/templates', 0777, true);
        $this->paths = new Paths($this->root . '/app', $this->root . '/data', $this->root . '/public_html');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function put(string $rel, string $content): void
    {
        $file = $this->paths->app . '/' . $rel;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    public function test_current_is_null_without_styles_source(): void
    {
        $this->put('templates/layout.html.twig', 'b');
        self::assertNull(StyleFingerprint::current($this->paths));
        self::assertTrue(StyleFingerprint::isCurrent($this->paths));
    }

    public function test_current_matches_the_documented_algorithm(): void
    {
        $this->put('styles/site.css', 'a');
        $this->put('templates/layout.html.twig', 'b');
        $this->put('templates/site.css', 'anything');
        $this->put('templates/.hidden', 'c');
        $this->put('styles/.hidden/x', 'd');

        $expected = hash(
            'sha256',
            hash('sha256', 'a') . "  styles/site.css\n" . hash('sha256', 'b') . "  templates/layout.html.twig\n",
        );
        self::assertSame($expected, StyleFingerprint::current($this->paths));
    }

    public function test_changing_a_template_changes_the_fingerprint(): void
    {
        $this->put('styles/site.css', 'a');
        $this->put('templates/layout.html.twig', 'b');
        $before = StyleFingerprint::current($this->paths);
        $this->put('templates/layout.html.twig', 'b2');
        self::assertNotSame($before, StyleFingerprint::current($this->paths));
    }

    public function test_islands_sources_count_and_the_built_island_files_do_not(): void
    {
        $this->put('styles/site.css', 'a');
        $this->put('templates/layout.html.twig', 'b');
        $before = StyleFingerprint::current($this->paths);

        $this->put('templates/islands.js', 'js');
        $this->put('templates/islands.css', 'css');
        self::assertSame($before, StyleFingerprint::current($this->paths));

        $this->put('islands/x.tsx', 'tsx');
        $withIsland = StyleFingerprint::current($this->paths);
        self::assertNotSame($before, $withIsland);
        $this->put('islands/x.tsx', 'tsx2');
        self::assertNotSame($withIsland, StyleFingerprint::current($this->paths));
    }

    public function test_built_reads_the_banner_and_is_null_without_it(): void
    {
        self::assertNull(StyleFingerprint::built($this->paths));

        $hash = str_repeat('ab', 32);
        $this->put('templates/site.css', "/*! chat-cms-styles $hash */\n.x{}");
        self::assertSame($hash, StyleFingerprint::built($this->paths));

        $this->put('templates/site.css', ".x{color:red}\n");
        self::assertNull(StyleFingerprint::built($this->paths));
    }

    public function test_is_current_compares_banner_with_sources(): void
    {
        $this->put('styles/site.css', 'a');
        $this->put('templates/layout.html.twig', 'b');
        self::assertFalse(StyleFingerprint::isCurrent($this->paths), 'no built file yet');

        $this->put('templates/site.css', '/*! chat-cms-styles ' . StyleFingerprint::current($this->paths) . " */\n.x{}");
        self::assertTrue(StyleFingerprint::isCurrent($this->paths));

        $this->put('templates/layout.html.twig', 'changed');
        self::assertFalse(StyleFingerprint::isCurrent($this->paths));

        $this->put('templates/site.css', "/*! chat-cms-styles 0 */\n");
        self::assertFalse(StyleFingerprint::isCurrent($this->paths));
    }

    public function test_path_with_backslash_is_rejected(): void
    {
        $this->put('styles/site.css', 'a');
        if (@file_put_contents($this->paths->app . '/templates/a\\b.twig', 'x') === false) {
            self::markTestSkipped('This file system refuses backslashes in names.');
        }
        $this->expectException(\RuntimeException::class);
        StyleFingerprint::current($this->paths);
    }

    public function test_shell_and_php_agree(): void
    {
        $this->put('styles/site.css', '@import "tailwindcss";');
        $this->put('templates/layout.html.twig', 'b');
        $this->put('templates/a b.twig', 'spaces');
        $this->put('templates/sub dir/deep file.twig', 'nested');
        $this->put('templates/sub dir/Zed.twig', 'upper');
        $this->put('templates/site.css', 'ignored');
        $this->put('templates/islands.js', 'ignored');
        $this->put('templates/islands.css', 'ignored');
        $this->put('islands/main.tsx', 'island');
        $this->put('islands/sub dir/a b.tsx', 'nested');
        $this->put('islands/.hidden', 'ignored');
        $this->put('templates/.hidden', 'ignored');
        $this->put('templates/blocks/.cache/x', 'ignored');
        $this->put('shared/x.twig', 'linked');
        symlink('../shared/x.twig', $this->paths->app . '/templates/partial.twig');
        symlink('../shared', $this->paths->app . '/templates/linked-dir');
        symlink('missing.twig', $this->paths->app . '/templates/broken.twig');

        $script = dirname(__DIR__, 3) . '/scripts/css';
        $out = [];
        $code = 0;
        exec('sh ' . escapeshellarg($script) . ' --fingerprint ' . escapeshellarg($this->paths->app) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame(StyleFingerprint::current($this->paths), trim(implode("\n", $out)));
    }

    private function shellFingerprint(): array
    {
        $out = [];
        $code = 0;
        exec('sh ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/css') . ' --fingerprint ' . escapeshellarg($this->paths->app) . ' 2>&1', $out, $code);
        return [$code, trim(implode("\n", $out))];
    }

    public function test_directory_with_backslash_is_rejected_by_both(): void
    {
        $this->put('styles/site.css', 'a');
        $dir = $this->paths->app . '/templates/a\\b';
        if (!@mkdir($dir) || @file_put_contents($dir . '/x.twig', 'x') === false) {
            self::markTestSkipped('This file system refuses backslashes in names.');
        }
        [$code] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        $this->expectException(\RuntimeException::class);
        StyleFingerprint::current($this->paths);
    }

    public function test_directory_with_newline_is_rejected_by_both(): void
    {
        $this->put('styles/site.css', 'a');
        $dir = $this->paths->app . "/templates/a\nb";
        if (!@mkdir($dir) || @file_put_contents($dir . '/x.twig', 'x') === false) {
            self::markTestSkipped('This file system refuses newlines in names.');
        }
        [$code] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        $this->expectException(\RuntimeException::class);
        StyleFingerprint::current($this->paths);
    }

    public function test_unreadable_file_fails_the_shell_fingerprint(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root can read everything.');
        }
        $this->put('styles/site.css', 'a');
        $this->put('templates/secret.twig', 'x');
        chmod($this->paths->app . '/templates/secret.twig', 0000);
        [$code, $out] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        self::assertDoesNotMatchRegularExpression('/^[0-9a-f]{64}$/m', $out);
    }
}
