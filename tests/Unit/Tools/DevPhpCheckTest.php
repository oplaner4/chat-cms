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

    /** @return array<string, array{string}> */
    public static function neededByTheSuiteOrTools(): array
    {
        return ['zip (export, restore, release bundle)' => ['zip'], 'dom (PHPUnit)' => ['dom'],
            'xmlwriter (PHPUnit)' => ['xmlwriter'], 'tokenizer (PHPUnit, phpcs)' => ['tokenizer']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('neededByTheSuiteOrTools')]
    public function test_extensions_the_suite_or_tools_need_are_required(string $ext): void
    {
        $loaded = fn(string $e) => $e !== $ext;
        self::assertSame(
            ["PHP 8.6.0 lacks the extensions $ext"],
            DevPhpCheck::problems(80600, '8.6.0', $loaded, self::GD_OK),
        );
    }

    public function test_class_parses_on_php_older_than_8_3(): void
    {
        // Typed class constants are PHP 8.3 syntax: on PHP 8.2 the check would die with a parse error instead of
        // saying "older than 8.3".
        foreach ((new \ReflectionClass(DevPhpCheck::class))->getReflectionConstants() as $const) {
            self::assertFalse($const->hasType(), $const->getName() . ' must not be typed');
        }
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
        $problems = DevPhpCheck::problems(PHP_VERSION_ID, PHP_VERSION, 'extension_loaded', function_exists('gd_info') ? gd_info() : []);
        if ($problems !== []) {
            self::markTestSkipped('this PHP cannot run the tests: ' . implode('; ', $problems));
        }
        exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../../tools/dev-php-check.php'), $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame([PHP_VERSION], $out);
    }
}
