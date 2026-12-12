<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Fs;
use ChatCms\Ids;
use ChatCms\Paths;

/** Media folders on the local disk: public_html/media/<id>/ and data/files/<id>/. */
final class LocalStore implements MediaStore
{
    public function __construct(private Paths $p)
    {
    }

    public function put(string $id, MediaTier $tier, string $stagingDir, ?\Closure $onProgress = null): void
    {
        if (!@rename($stagingDir, $this->root($tier) . "/$id")) {
            throw new \RuntimeException('Cannot move the staged media into place');
        }
    }

    public function exists(string $id): bool
    {
        return file_exists($this->p->media() . "/$id") || file_exists($this->p->files() . "/$id");
    }

    public function tierOf(string $id): ?MediaTier
    {
        foreach (MediaTier::cases() as $tier) {
            $folder = $this->root($tier) . "/$id";
            if (is_dir($folder) && !is_link($folder)) {
                return $tier;
            }
        }
        return null;
    }

    public function remove(string $id): void
    {
        foreach (MediaTier::cases() as $tier) {
            $folder = $this->root($tier) . "/$id";
            if (is_link($folder) || !is_dir($folder)) {
                continue;
            }
            Fs::removeTree($folder);
            if (file_exists($folder)) {
                throw new \RuntimeException("Cannot remove the media folder of $id");
            }
        }
    }

    public function stored(): array
    {
        $out = [];
        foreach (MediaTier::cases() as $tier) {
            $root = $this->root($tier);
            foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $name) {
                $folder = "$root/$name";
                if (Ids::isMediaId($name) && !is_link($folder) && is_dir($folder)) {
                    $out[$name] = (int) filemtime($folder);
                }
            }
        }
        return $out;
    }

    public function sweepEvery(): int
    {
        return 0;
    }

    private function root(MediaTier $tier): string
    {
        return $tier === MediaTier::Private ? $this->p->files() : $this->p->media();
    }
}
