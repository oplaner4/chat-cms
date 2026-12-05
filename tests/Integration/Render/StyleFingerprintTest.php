<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Render\StyleFingerprint;
use ChatCms\Tests\Support\FingerprintTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class StyleFingerprintTest extends FingerprintTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->root . '/app/styles');
    }

    public function test_current_is_null_without_styles_source(): void
    {
        $this->put('app/templates/layout.html.twig', 'b');
        self::assertNull(StyleFingerprint::current($this->paths));
        self::assertTrue(StyleFingerprint::isCurrent($this->paths));
    }

    public function test_current_matches_the_documented_algorithm(): void
    {
        $this->put('app/styles/site.css', 'a');
        $this->put('app/templates/layout.html.twig', 'b');
        $this->put('app/templates/site.css', 'anything');
        $this->put('app/templates/.hidden', 'c');
        $this->put('app/styles/.hidden/x', 'd');

        $expected = hash(
            'sha256',
            hash('sha256', 'a') . "  styles/site.css\n" . hash('sha256', 'b') . "  templates/layout.html.twig\n",
        );
        self::assertSame($expected, StyleFingerprint::current($this->paths));
    }

    public function test_changing_a_template_changes_the_fingerprint(): void
    {
        $this->put('app/styles/site.css', 'a');
        $this->put('app/templates/layout.html.twig', 'b');
        $before = StyleFingerprint::current($this->paths);
        $this->put('app/templates/layout.html.twig', 'b2');
        self::assertNotSame($before, StyleFingerprint::current($this->paths));
    }

    public function test_islands_sources_count_and_the_built_island_files_do_not(): void
    {
        $this->put('app/styles/site.css', 'a');
        $this->put('app/templates/layout.html.twig', 'b');
        $before = StyleFingerprint::current($this->paths);

        $this->put('app/templates/islands.js', 'js');
        $this->put('app/templates/islands.css', 'css');
        self::assertSame($before, StyleFingerprint::current($this->paths));

        $this->put('app/islands/x.tsx', 'tsx');
        $withIsland = StyleFingerprint::current($this->paths);
        self::assertNotSame($before, $withIsland);
        $this->put('app/islands/x.tsx', 'tsx2');
        self::assertNotSame($withIsland, StyleFingerprint::current($this->paths));
    }

    public function test_built_reads_the_banner_and_is_null_without_it(): void
    {
        self::assertNull(StyleFingerprint::built($this->paths));

        $hash = str_repeat('ab', 32);
        $this->put('app/templates/site.css', "/*! chat-cms-styles $hash */\n.x{}");
        self::assertSame($hash, StyleFingerprint::built($this->paths));

        $this->put('app/templates/site.css', ".x{color:red}\n");
        self::assertNull(StyleFingerprint::built($this->paths));
    }

    public function test_is_current_compares_banner_with_sources(): void
    {
        $this->put('app/styles/site.css', 'a');
        $this->put('app/templates/layout.html.twig', 'b');
        self::assertFalse(StyleFingerprint::isCurrent($this->paths), 'no built file yet');

        $this->put('app/templates/site.css', '/*! chat-cms-styles ' . StyleFingerprint::current($this->paths) . " */\n.x{}");
        self::assertTrue(StyleFingerprint::isCurrent($this->paths));

        $this->put('app/templates/layout.html.twig', 'changed');
        self::assertFalse(StyleFingerprint::isCurrent($this->paths));

        $this->put('app/templates/site.css', "/*! chat-cms-styles 0 */\n");
        self::assertFalse(StyleFingerprint::isCurrent($this->paths));
    }

    public function test_path_with_backslash_is_rejected(): void
    {
        $this->put('app/styles/site.css', 'a');
        if (@file_put_contents($this->paths->app . '/templates/a\\b.twig', 'x') === false) {
            self::markTestSkipped('This file system refuses backslashes in names.');
        }
        $this->expectException(\RuntimeException::class);
        StyleFingerprint::current($this->paths);
    }

    public function test_shell_and_php_agree(): void
    {
        $this->put('app/styles/site.css', '@import "tailwindcss";');
        $this->put('app/templates/layout.html.twig', 'b');
        $this->put('app/templates/a b.twig', 'spaces');
        $this->put('app/templates/sub dir/deep file.twig', 'nested');
        $this->put('app/templates/sub dir/Zed.twig', 'upper');
        $this->put('app/templates/site.css', 'ignored');
        $this->put('app/templates/islands.js', 'ignored');
        $this->put('app/templates/islands.css', 'ignored');
        $this->put('app/islands/main.tsx', 'island');
        $this->put('app/islands/sub dir/a b.tsx', 'nested');
        $this->put('app/islands/.hidden', 'ignored');
        $this->put('app/templates/.hidden', 'ignored');
        $this->put('app/templates/blocks/.cache/x', 'ignored');
        $this->put('app/shared/x.twig', 'linked');
        symlink('../shared/x.twig', $this->paths->app . '/templates/partial.twig');
        symlink('../shared', $this->paths->app . '/templates/linked-dir');
        symlink('missing.twig', $this->paths->app . '/templates/broken.twig');

        [$code, $out] = $this->shellFingerprint('css', $this->paths->app);
        self::assertSame(0, $code, $out);
        self::assertSame(StyleFingerprint::current($this->paths), $out);
    }

    #[DataProvider('refusedFolderNames')]
    public function test_directory_is_rejected_by_both(string $folder, string $holds): void
    {
        $this->put('app/styles/site.css', 'a');
        $this->putOrSkip("app/templates/$folder/x.twig", 'x', $holds);
        [$code, $out] = $this->shellFingerprint('css', $this->paths->app);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('backslash or a newline', $out);
        $this->expectException(\RuntimeException::class);
        StyleFingerprint::current($this->paths);
    }

    public function test_unreadable_file_fails_the_shell_fingerprint(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root can read everything.');
        }
        $this->put('app/styles/site.css', 'a');
        $this->put('app/templates/secret.twig', 'x');
        chmod($this->paths->app . '/templates/secret.twig', 0000);
        [$code, $out] = $this->shellFingerprint('css', $this->paths->app);
        self::assertNotSame(0, $code);
        self::assertDoesNotMatchRegularExpression('/^[0-9a-f]{64}$/m', $out);
    }
}
