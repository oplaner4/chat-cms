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
        $mem = self::iniBytes(($this->ini)('memory_limit'));
        $needed = self::MEMORY_HEADROOM + $max * self::BYTES_PER_PIXEL;
        if ($mem > 0 && $mem < $needed && ($this->setIni)('memory_limit', (string) $needed)) {
            $mem = self::iniBytes(($this->ini)('memory_limit'));
        }
        if ($mem > 0) {
            $max = min($max, max(0, intdiv($mem - self::MEMORY_HEADROOM, self::BYTES_PER_PIXEL)));
        }
        return $max;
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
