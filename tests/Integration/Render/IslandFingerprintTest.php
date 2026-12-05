<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Render\IslandFingerprint;
use ChatCms\Tests\Support\FingerprintTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class IslandFingerprintTest extends FingerprintTestCase
{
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

    /** scripts/js --fingerprint succeeds and prints the src and build fingerprints PHP computes. */
    private function assertShellMatchesPhp(): void
    {
        [$code, $out] = $this->shellFingerprint('js', $this->root);
        self::assertSame(0, $code, $out);
        self::assertSame('src=' . IslandFingerprint::src($this->paths) . ' build=' . IslandFingerprint::build($this->root), $out);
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

        $this->assertShellMatchesPhp();
    }

    public function test_shell_and_php_agree_when_a_tooling_file_is_missing(): void
    {
        $this->put('app/islands/main.tsx', 'main');
        $this->put('package.json', '{}');
        $this->put('pnpm-lock.yaml', 'lock');
        $this->put('tsconfig.json', 'ts');

        $this->assertShellMatchesPhp();
    }

    public function test_shell_fingerprint_fails_without_the_islands_folder(): void
    {
        [$code, $out] = $this->shellFingerprint('js', $this->root);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('app/islands', $out);
    }

    #[DataProvider('refusedFolderNames')]
    public function test_shell_rejects_a_path_like_php(string $folder, string $holds): void
    {
        $this->putOrSkip("app/islands/$folder/x.ts", 'x', $holds);
        [$code, $out] = $this->shellFingerprint('js', $this->root);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('backslash or a newline', $out);
        $this->expectException(\RuntimeException::class);
        IslandFingerprint::src($this->paths);
    }
}
