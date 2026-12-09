<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Render\SystemStyleFingerprint;
use ChatCms\Tests\Support\FingerprintTestCase;

final class SystemStyleFingerprintTest extends FingerprintTestCase
{
    public function test_current_is_null_without_the_source(): void
    {
        $this->put('app/templates-system/base.html.twig', 'b');
        self::assertNull(SystemStyleFingerprint::current($this->paths));
        self::assertFalse(SystemStyleFingerprint::isCurrent($this->paths));
    }

    public function test_current_matches_the_documented_algorithm(): void
    {
        $this->put('app/styles-system/system.css', 'a');
        $this->put('app/templates-system/base.html.twig', 'b');
        $this->put('app/templates-system/system.css', 'the build output');
        $this->put('app/templates-system/.hidden', 'c');
        // The site's stylesheet and templates are not the system pages' business.
        $this->put('app/styles/site.css', 'x');
        $this->put('app/templates/layout.html.twig', 'y');

        $expected = hash(
            'sha256',
            hash('sha256', 'a') . "  styles-system/system.css\n" . hash('sha256', 'b') . "  templates-system/base.html.twig\n",
        );
        self::assertSame($expected, SystemStyleFingerprint::current($this->paths));
    }

    public function test_is_current_compares_banner_with_sources(): void
    {
        $this->put('app/styles-system/system.css', 'a');
        $this->put('app/templates-system/upload.js', 'js counts: it sets classes');
        self::assertFalse(SystemStyleFingerprint::isCurrent($this->paths), 'no build yet');

        $fp = SystemStyleFingerprint::current($this->paths);
        $this->put('app/templates-system/system.css', "/*! chat-cms-system-styles $fp */\nbody{}");
        self::assertSame($fp, SystemStyleFingerprint::built($this->paths));
        self::assertTrue(SystemStyleFingerprint::isCurrent($this->paths));

        $this->put('app/templates-system/upload.js', 'changed');
        self::assertFalse(SystemStyleFingerprint::isCurrent($this->paths));
    }

    public function test_shell_and_php_agree(): void
    {
        $this->put('app/styles-system/system.css', '@import "tailwindcss";');
        $this->put('app/templates-system/base.html.twig', 'b');
        $this->put('app/templates-system/a b.twig', 'spaces');
        $this->put('app/templates-system/sub dir/Zed.twig', 'nested');
        $this->put('app/templates-system/system.css', 'ignored');
        $this->put('app/templates-system/.hidden', 'ignored');
        $this->put('app/templates/layout.html.twig', 'not counted');

        $out = [];
        $code = 0;
        exec('sh ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/css') . ' --fingerprint-system ' . escapeshellarg($this->paths->app) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame(SystemStyleFingerprint::current($this->paths), trim(implode("\n", $out)));
    }
}
