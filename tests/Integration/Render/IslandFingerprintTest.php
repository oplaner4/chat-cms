<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Paths;
use ChatCms\Render\IslandFingerprint;
use PHPUnit\Framework\TestCase;

final class IslandFingerprintTest extends TestCase
{
    private string $root;
    private Paths $paths;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/chatcms-island-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/app/templates', 0777, true);
        $this->paths = new Paths($this->root . '/app', $this->root . '/data', $this->root . '/public_html');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function put(string $rel, string $content): void
    {
        $file = $this->root . '/' . $rel;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    private function banner(string $src, string $build): string
    {
        return "/*! chat-cms-islands src=$src build=$build */\n";
    }

    private function built(string $src, string $build): void
    {
        $this->put('app/templates/islands.js', $this->banner($src, $build) . 'x');
        $this->put('app/templates/islands.css', $this->banner($src, $build) . '.x{}');
    }

    public function test_src_is_null_without_the_folder(): void
    {
        self::assertNull(IslandFingerprint::src($this->paths));
        self::assertNull(IslandFingerprint::build($this->root));
        self::assertTrue(IslandFingerprint::isCurrent($this->paths));
    }

    public function test_src_matches_the_documented_algorithm_and_changes_with_a_file(): void
    {
        $this->put('app/islands/main.tsx', 'a');
        $this->put('app/islands/.hidden', 'ignored');
        $this->put('app/islands/.git/x', 'ignored');
        $expected = hash('sha256', hash('sha256', 'a') . "  islands/main.tsx\n");
        self::assertSame($expected, IslandFingerprint::src($this->paths));

        $this->put('app/islands/main.tsx', 'a2');
        self::assertNotSame($expected, IslandFingerprint::src($this->paths));
    }

    public function test_build_covers_the_tooling_files_but_src_does_not(): void
    {
        $this->put('app/islands/main.tsx', 'a');
        $this->put('pnpm-lock.yaml', 'lock1');
        $src = IslandFingerprint::src($this->paths);
        $build = IslandFingerprint::build($this->root);
        $expected = hash('sha256', hash('sha256', 'a') . "  app/islands/main.tsx\n" . hash('sha256', 'lock1') . "  pnpm-lock.yaml\n");
        self::assertSame($expected, $build);

        $this->put('pnpm-lock.yaml', 'lock2');
        self::assertSame($src, IslandFingerprint::src($this->paths));
        self::assertNotSame($build, IslandFingerprint::build($this->root));
    }

    public function test_built_reads_the_banner_of_both_files(): void
    {
        self::assertNull(IslandFingerprint::built($this->paths));
        $s = str_repeat('ab', 32);
        $b = str_repeat('cd', 32);
        $this->built($s, $b);
        self::assertSame(['src' => $s, 'build' => $b], IslandFingerprint::built($this->paths));

        $this->put('app/templates/islands.css', $this->banner($s, str_repeat('ef', 32)) . '.x{}');
        self::assertNull(IslandFingerprint::built($this->paths), 'banners differ');

        $this->built($s, $b);
        unlink($this->root . '/app/templates/islands.css');
        self::assertNull(IslandFingerprint::built($this->paths), 'one file missing');

        $this->put('app/templates/islands.css', '.x{}');
        self::assertNull(IslandFingerprint::built($this->paths), 'no banner');
    }

    public function test_is_current_compares_src_and_build(): void
    {
        $this->put('app/islands/main.tsx', 'a');
        self::assertFalse(IslandFingerprint::isCurrent($this->paths), 'not built yet');

        $src = (string) IslandFingerprint::src($this->paths);
        $this->built($src, str_repeat('0', 64));
        self::assertTrue(IslandFingerprint::isCurrent($this->paths), 'build is not compared without a repo root');
        self::assertFalse(IslandFingerprint::isCurrent($this->paths, $this->root), 'stale build');

        $this->built($src, (string) IslandFingerprint::build($this->root));
        self::assertTrue(IslandFingerprint::isCurrent($this->paths, $this->root));

        $this->put('app/islands/main.tsx', 'changed');
        self::assertFalse(IslandFingerprint::isCurrent($this->paths));
    }
    /** @return array{0: int, 1: string} exit code and output of scripts/js --fingerprint on the temp repo */
    private function shellFingerprint(): array
    {
        $out = [];
        $code = 0;
        exec('sh ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/js') . ' --fingerprint ' . escapeshellarg($this->root) . ' 2>&1', $out, $code);
        return [$code, trim(implode("\n", $out))];
    }

    private function expectedShell(): string
    {
        return 'src=' . IslandFingerprint::src($this->paths) . ' build=' . IslandFingerprint::build($this->root);
    }

    public function test_shell_and_php_agree(): void
    {
        $this->put('app/islands/main.tsx', 'main');
        $this->put('app/islands/Lightbox.tsx', 'lightbox');
        $this->put('app/islands/sub dir/a b.tsx', 'nested');
        $this->put('app/islands/.hidden', 'ignored');
        $this->put('app/islands/.cache/x', 'ignored');
        $this->put('shared/x.ts', 'linked');
        symlink('../../shared/x.ts', $this->root . '/app/islands/linked.ts');
        symlink('../../shared', $this->root . '/app/islands/linked-dir');
        $this->put('package.json', '{}');
        $this->put('pnpm-lock.yaml', 'lock');
        $this->put('vite.config.ts', 'vite');
        $this->put('tsconfig.json', 'ts');
        $this->put('app/templates/islands.js', 'ignored');
        $this->put('node_modules/x/index.js', 'ignored');

        [$code, $out] = $this->shellFingerprint();
        self::assertSame(0, $code, $out);
        self::assertSame($this->expectedShell(), $out);
    }

    public function test_shell_and_php_agree_when_a_tooling_file_is_missing(): void
    {
        $this->put('app/islands/main.tsx', 'main');
        $this->put('package.json', '{}');
        $this->put('pnpm-lock.yaml', 'lock');
        $this->put('tsconfig.json', 'ts');

        [$code, $out] = $this->shellFingerprint();
        self::assertSame(0, $code, $out);
        self::assertSame($this->expectedShell(), $out);
    }

    public function test_shell_fingerprint_fails_without_the_islands_folder(): void
    {
        [$code, $out] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        self::assertStringContainsString('app/islands', $out);
    }

    public function test_shell_rejects_a_path_with_a_newline_like_php(): void
    {
        $dir = $this->root . "/app/islands/a\nb";
        if (!@mkdir($dir, 0777, true) || @file_put_contents($dir . '/x.ts', 'x') === false) {
            self::markTestSkipped('This file system refuses newlines in names.');
        }
        [$code] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        $this->expectException(\RuntimeException::class);
        IslandFingerprint::src($this->paths);
    }

    public function test_shell_rejects_a_path_with_a_backslash_like_php(): void
    {
        $dir = $this->root . '/app/islands/a\\b';
        if (!@mkdir($dir, 0777, true) || @file_put_contents($dir . '/x.ts', 'x') === false) {
            self::markTestSkipped('This file system refuses backslashes in names.');
        }
        [$code, $out] = $this->shellFingerprint();
        self::assertNotSame(0, $code);
        self::assertStringContainsString('backslash', $out);
        $this->expectException(\RuntimeException::class);
        IslandFingerprint::src($this->paths);
    }
}
