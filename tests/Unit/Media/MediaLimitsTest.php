<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Config;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\StorageConfig;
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

    public function test_direct_ignores_php_upload_limits(): void
    {
        $ini = static fn (string $n): string => '2M';
        $media = ['max_bytes' => 3_000_000_000, 'max_pixels' => 25_000_000, 'variant_widths' => [800], 'allow_http_import' => false];
        $storage = static fn (string $access): StorageConfig => new StorageConfig('s3', 'https://s3.example.org', 'eu-central-1', 'b', 'k', 's', 'https://cdn.example.net', '', false, $access);
        $direct = new Config('https://example.com', false, 20, [], [], null, $media, [], [], 200_000_000, $storage('direct'));
        $server = new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 10_000_000] + $media, [], [], 200_000_000, $storage('server'));
        self::assertSame(3_000_000_000, (new MediaLimits($direct, $ini))->maxBytes());
        self::assertSame(2097152, (new MediaLimits($server, $ini))->maxBytes());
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

    /** @param list<string> $set records the values passed to setIni */
    private function memory(string $limit, bool $canRaise = false, array &$set = [], int $maxPixels = 25_000_000): MediaLimits
    {
        $ini = ['memory_limit' => $limit];
        $c = new Config('https://example.com', false, 20, [], [], null, ['max_bytes' => 10_000_000, 'max_pixels' => $maxPixels, 'variant_widths' => [800], 'allow_http_import' => false]);
        return new MediaLimits(
            $c,
            static function (string $n) use (&$ini): string { return $ini[$n] ?? '-1'; },
            null,
            static function (string $n, string $v) use (&$ini, &$set, $canRaise): bool {
                $set[] = $v;
                if ($canRaise) {
                    $ini[$n] = $v;
                }
                return $canRaise;
            },
        );
    }

    public function test_image_byte_cap(): void
    {
        self::assertSame(100_000_000, $this->memory('512M')->imageByteCap());
    }

    public function test_fits_within_memory_limit(): void
    {
        self::assertTrue($this->memory('512M')->imageFits(5_000_000, 1_000_000));
    }

    public function test_raises_the_limit_when_allowed(): void
    {
        $set = [];
        self::assertTrue($this->memory('64M', true, $set)->imageFits(5_000_000, 4_000_000));
        self::assertSame([(string) (MediaLimits::MEMORY_HEADROOM + 48_000_000)], $set);
    }

    public function test_does_not_fit_when_the_limit_cannot_be_raised(): void
    {
        self::assertFalse($this->memory('64M')->imageFits(50_000_000, 4_000_000));
    }

    public function test_unlimited(): void
    {
        self::assertTrue($this->memory('-1')->imageFits(90_000_000, 25_000_000));
    }

    public function test_nothing_accepted_today_is_refused(): void
    {
        foreach (['128M', '256M', '512M'] as $limit) {
            $l = $this->memory($limit);
            self::assertTrue($l->imageFits(10_000_000, $l->maxPixels()), $limit);
        }
    }

    public function test_largest_image_file(): void
    {
        foreach ([1_000_000, 4_000_000] as $p) {
            $l = $this->memory('128M');
            $largest = $l->largestImageFile($p);
            self::assertTrue($l->imageFits($largest, $p));
            self::assertFalse($l->imageFits($largest + 1_000_000, $p));
        }
    }

    public function test_variant_widths_ascending_and_caps(): void
    {
        self::assertSame([800, 1600], $this->limits(media: ['variant_widths' => [1600, 800]])->variantWidths());
        self::assertTrue($this->limits(caps: static fn (): array => ['webp' => true])->webp());
        self::assertFalse($this->limits(caps: static fn (): array => ['webp' => false])->webp());
    }
}
