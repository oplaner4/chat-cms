<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Tools;

use ChatCms\Tools\DevPhpCheck;
use PHPUnit\Framework\TestCase;

final class DevPhpCheckTest extends TestCase
{
    private const array GD_OK = ['JPEG Support' => true, 'WebP Support' => true];

    public function test_qualifying_php_has_no_problems(): void
    {
        self::assertSame([], DevPhpCheck::problems(80600, '8.6.0', fn() => true, self::GD_OK));
    }

    public function test_old_php_reports_only_the_version(): void
    {
        self::assertSame(['PHP 8.2.29 is older than 8.3'], DevPhpCheck::problems(80229, '8.2.29', fn() => false, []));
    }

    public function test_missing_extensions_are_listed_in_required_order(): void
    {
        $loaded = fn(string $e) => !in_array($e, ['gd', 'curl'], true);
        self::assertSame(
            ['PHP 8.6.0 lacks the extensions curl, gd'],
            DevPhpCheck::problems(80600, '8.6.0', $loaded, []),
        );
    }

    public function test_gd_without_webp(): void
    {
        $gd = ['JPEG Support' => true, 'WebP Support' => false];
        self::assertSame(
            ['PHP 8.6.0 has gd without WebP support'],
            DevPhpCheck::problems(80600, '8.6.0', fn() => true, $gd),
        );
    }

    public function test_gd_without_jpeg_and_webp(): void
    {
        self::assertSame(
            ['PHP 8.6.0 has gd without JPEG and WebP support'],
            DevPhpCheck::problems(80600, '8.6.0', fn() => true, []),
        );
    }

    public function test_script_prints_the_version_on_this_php(): void
    {
        exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../../tools/dev-php-check.php'), $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame([PHP_VERSION], $out);
    }
}
