<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Loader\FilesystemLoader;

/**
 * Twig names a compiled template's PHP class after its cache key, and a class once loaded stays for the
 * whole process. Keying by content means an edited template gets a new class (and cache file) instead of
 * silently reusing the old one, whatever the file's mtime says.
 */
final class ContentKeyedLoader extends FilesystemLoader
{
    /** @var array<string, string> per loader, i.e. per render */
    private array $keys = [];

    #[\Override]
    public function getCacheKey(string $name): string
    {
        if (isset($this->keys[$name])) {
            return $this->keys[$name];
        }
        $key = parent::getCacheKey($name);
        $path = $this->findTemplate($name);
        $hash = is_string($path) ? hash_file('sha256', $path) : false;
        return $this->keys[$name] = $hash === false ? $key : "$key#$hash";
    }
}
