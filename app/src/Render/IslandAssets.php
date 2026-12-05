<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/** The React islands bundle (script and stylesheet) as release assets: content-hashed file names, so they can be cached forever. */
final class IslandAssets
{
    /** 'assets/islands-<hash16>.js', or null when the site has no committed templates/islands.js. */
    public static function file(Paths $p): ?string
    {
        return self::named($p, 'js');
    }

    /** 'assets/islands-<hash16>.css', or null when the site has no committed templates/islands.css. */
    public static function stylesheet(Paths $p): ?string
    {
        return self::named($p, 'css');
    }

    private static function named(Paths $p, string $ext): ?string
    {
        $path = $p->templates() . '/islands.' . $ext;
        if (!is_file($path)) {
            return null;
        }
        $hash = hash_file('sha256', $path);
        return $hash === false ? null : 'assets/islands-' . substr($hash, 0, 16) . '.' . $ext;
    }
}
