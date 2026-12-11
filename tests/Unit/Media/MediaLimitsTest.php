<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Config;
use ChatCms\Media\MediaLimits;
use PHPUnit\Framework\TestCase;

final class MediaLimitsTest extends TestCase
{
    /** @param array<string,string> $ini */
    private function limits(array $ini = [], array $media = [], ?\Closure $caps = null): MediaLimits
    {
        $m = $media + ['max_bytes' => 10_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800, 1600], 'allow_http_import' => false];
        $c = new Config('https://example.com', false, 20, [], [], null, $m);
        return new MediaLimits($c, static fn (string $n): string => $ini[$n] ?? '-1', $caps);
    }

    public function test_ini_bytes(): void
    {
        self::assertSame(8388608, MediaLimits::iniBytes('8M'));
        self::assertSame(1073741824, MediaLimits::iniBytes('1G'));
        self::assertSame(524288, MediaLimits::iniBytes('512K'));
        self::assertSame(-1, MediaLimits::iniBytes('-1'));
        self::assertSame(1000, MediaLimits::iniBytes('1000'));
        self::assertSame(0, MediaLimits::iniBytes('0'));
        self::assertSame(8388608, MediaLimits::iniBytes(' 8m '));
    }

    public function test_max_bytes_is_capped_by_php_limits(): void
    {
        self::assertSame(2097152, $this->limits(['post_max_size' => '8M', 'upload_max_filesize' => '2M'])->maxBytes());
        self::assertSame(10_000_000, $this->limits(['post_max_size' => '0', 'upload_max_filesize' => '0'])->maxBytes());
        self::assertSame(10_000_000, $this->limits(['post_max_size' => '-1', 'upload_max_filesize' => '-1'])->maxBytes());
        self::assertSame(10_000_000, $this->limits(['post_max_size' => '64M', 'upload_max_filesize' => '64M'])->maxBytes());
    }

    public function test_max_pixels_follows_memory_limit(): void
    {
        // ⌊(memory_limit − 48 MiB) / 12⌋: processing peaks at up to 8.7 bytes per pixel
        self::assertSame(6_990_506, $this->limits(['memory_limit' => '128M'])->maxPixels());
        self::assertSame(18_175_317, $this->limits(['memory_limit' => '256M'])->maxPixels());
        self::assertSame(0, $this->limits(['memory_limit' => '48M'])->maxPixels());
        self::assertSame(25_000_000, $this->limits(['memory_limit' => '1G'])->maxPixels());
        self::assertSame(25_000_000, $this->limits(['memory_limit' => '-1'])->maxPixels());
    }

    public function test_a_low_memory_limit_is_raised_for_the_configured_pixels(): void
    {
        $ini = ['memory_limit' => '128M'];
        $set = [];
        $l = new MediaLimits(
            new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 10_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800], 'allow_http_import' => false]),
            static function (string $n) use (&$ini): string { return $ini[$n] ?? '-1'; },
            null,
            static function (string $n, string $v) use (&$ini, &$set): bool { $set[] = [$n, $v]; $ini[$n] = $v; return true; },
        );
        self::assertSame(25_000_000, $l->maxPixels());
        // 48 MiB headroom + 12 bytes for each of 25 megapixels
        self::assertSame([['memory_limit', (string) (48 * 1048576 + 300_000_000)]], $set);
    }

    public function test_memory_limit_kept_when_it_cannot_be_raised_or_is_enough(): void
    {
        $set = [];
        $refuse = static function (string $n, string $v) use (&$set): bool { $set[] = $v; return false; };
        $c = new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 10_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800], 'allow_http_import' => false]);
        self::assertSame(6_990_506, (new MediaLimits($c, static fn (string $n): string => '128M', null, $refuse))->maxPixels());
        self::assertCount(1, $set);
        $set = [];
        self::assertSame(25_000_000, (new MediaLimits($c, static fn (string $n): string => '1G', null, $refuse))->maxPixels());
        self::assertSame(25_000_000, (new MediaLimits($c, static fn (string $n): string => '-1', null, $refuse))->maxPixels());
        self::assertSame([], $set);
    }

    public function test_variant_widths_ascending_and_caps(): void
    {
        self::assertSame([800, 1600], $this->limits(media: ['variant_widths' => [1600, 800]])->variantWidths());
        $l = $this->limits(caps: static fn (): array => ['webp' => true, 'exif' => false]);
        self::assertTrue($l->webp());
        self::assertFalse($l->exif());
        $l = $this->limits(caps: static fn (): array => ['webp' => false, 'exif' => true]);
        self::assertFalse($l->webp());
        self::assertTrue($l->exif());
    }
}
