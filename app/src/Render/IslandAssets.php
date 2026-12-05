<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/** The React islands bundle as a release asset: a content-hashed file name, so it can be cached forever. */
final class IslandAssets
{
    /** 'assets/islands-<hash16>.js', or null when the site has no committed templates/islands.js. */
    public static function file(Paths $p): ?string
    {
        $path = $p->templates() . '/islands.js';
        if (!is_file($path)) {
            return null;
        }
        $hash = hash_file('sha256', $path);
        return $hash === false ? null : 'assets/islands-' . substr($hash, 0, 16) . '.js';
    }
}
