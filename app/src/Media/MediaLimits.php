<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Config;

final class MediaLimits
{
    private \Closure $ini;
    private \Closure $caps;

    /**
     * @param ?\Closure(string): string $ini ini_get by default
     * @param ?\Closure(): array{webp:bool, exif:bool} $caps
     */
    public function __construct(private readonly Config $config, ?\Closure $ini = null, ?\Closure $caps = null)
    {
        $this->ini = $ini ?? static fn (string $name): string => (string) ini_get($name);
        $this->caps = $caps ?? static fn (): array => [
            'webp' => function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0,
            'exif' => function_exists('exif_read_data'),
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

    public function maxPixels(): int
    {
        $max = $this->config->media['max_pixels'];
        $mem = self::iniBytes(($this->ini)('memory_limit'));
        if ($mem > 0) {
            $max = min($max, max(0, intdiv($mem - 48 * 1048576, 10)));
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

    public function webp(): bool
    {
        return ($this->caps)()['webp'];
    }

    public function exif(): bool
    {
        return ($this->caps)()['exif'];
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
