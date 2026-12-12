<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Config;

final class MediaLimits
{
    /** Memory kept free for the request itself and the received bytes (up to max_bytes, plus copies). */
    public const int MEMORY_HEADROOM = 48 * 1048576;

    /**
     * Bytes of memory_limit budgeted per pixel. MediaProcessor peaks at up to 8.7 bytes per pixel
     * (two full-size bitmaps while decoding a PNG or WebP, or while rotating a JPEG; measured by
     * MediaProcessorTest at 256M); 12 leaves a margin of about 38 %.
     */
    public const int BYTES_PER_PIXEL = 12;

    /**
     * Bytes of file the headroom already covers: it was measured with files of up to 10 MB (the default max_bytes),
     * held as a string plus the decoder's copy, so only bytes beyond that are added.
     */
    public const int FILE_ALLOWANCE = 20_000_000;

    private \Closure $ini;
    private \Closure $setIni;
    private \Closure $caps;

    /**
     * @param ?\Closure(string): string $ini ini_get by default
     * @param ?\Closure(): array{webp:bool} $caps
     * @param ?\Closure(string, string): bool $setIni ini_set by default; when $ini is replaced, nothing is changed
     */
    public function __construct(private readonly Config $config, ?\Closure $ini = null, ?\Closure $caps = null, ?\Closure $setIni = null)
    {
        $this->setIni = $setIni ?? ($ini === null
            ? static fn (string $name, string $value): bool => function_exists('ini_set') && @ini_set($name, $value) !== false
            : static fn (): bool => false);
        $this->ini = $ini ?? static fn (string $name): string => (string) ini_get($name);
        $this->caps = $caps ?? static fn (): array => [
            'webp' => function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0,
        ];
    }

    public function maxBytes(): int
    {
        $max = $this->config->media['max_bytes'];
        if ($this->config->storage?->isDirect() === true) {
            return $max;
        }
        foreach (['post_max_size', 'upload_max_filesize'] as $name) {
            $v = self::iniBytes(($this->ini)($name));
            if ($v > 0) {
                $max = min($max, $v);
            }
        }
        return $max;
    }

    /**
     * The largest image this request can process. A memory_limit too low for media.max_pixels is first raised for
     * this request (most hosts allow it; where ini_set is refused, the limit follows the memory_limit as it is).
     */
    public function maxPixels(): int
    {
        $max = $this->config->media['max_pixels'];
        $mem = $this->ensureMemory(self::MEMORY_HEADROOM + $max * self::BYTES_PER_PIXEL);
        if ($mem > 0) {
            $max = min($max, max(0, intdiv($mem - self::MEMORY_HEADROOM, self::BYTES_PER_PIXEL)));
        }
        return $max;
    }

    /** The most bytes an image file may have: media.max_pixels at 4 bytes per pixel. */
    public function imageByteCap(): int
    {
        return $this->config->media['max_pixels'] * 4;
    }

    /** Whether an image of this file size and pixel count can be read and processed whole within memory_limit. */
    public function imageFits(int $fileBytes, int $pixels): bool
    {
        $mem = $this->ensureMemory(self::imageMemory($fileBytes, $pixels));
        return $mem <= 0 || $mem >= self::imageMemory($fileBytes, $pixels);
    }

    /** The largest file size that still fits for this pixel count (for the message). */
    public function largestImageFile(int $pixels): int
    {
        $base = self::imageMemory(0, $pixels);
        $mem = $this->ensureMemory($base);
        if ($mem <= 0) {
            return PHP_INT_MAX;
        }
        return max(0, intdiv($mem - $base + self::FILE_ALLOWANCE, 2));
    }

    private static function imageMemory(int $fileBytes, int $pixels): int
    {
        return self::MEMORY_HEADROOM + $pixels * self::BYTES_PER_PIXEL + max(0, 2 * $fileBytes - self::FILE_ALLOWANCE);
    }

    /** memory_limit in bytes (0 or -1: none), raised to $needed for this request first when it is lower and allowed. */
    private function ensureMemory(int $needed): int
    {
        $mem = self::iniBytes(($this->ini)('memory_limit'));
        if ($mem > 0 && $mem < $needed && ($this->setIni)('memory_limit', (string) $needed)) {
            $mem = self::iniBytes(($this->ini)('memory_limit'));
        }
        return $mem;
    }

    /** @return list<int> */
    public function variantWidths(): array
    {
        $w = $this->config->media['variant_widths'];
        sort($w);
        return $w;
    }

    /** The file types this site accepts (media.types). */
    public function types(): MediaTypes
    {
        return new MediaTypes($this->config->media['types'], $this->config->media['download_extensions']);
    }

    /** The file name extensions served without a content check (media.download_extensions). */
    public function downloads(): DownloadExtensions
    {
        return new DownloadExtensions($this->config->media['download_extensions']);
    }

    public function webp(): bool
    {
        return ($this->caps)()['webp'];
    }

    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
