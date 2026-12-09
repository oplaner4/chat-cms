<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/**
 * Fingerprint of everything the stylesheet of chat-cms's own pages depends on: styles-system/** and
 * templates-system/** (dotfiles and the build output templates-system/system.css ignored). scripts/css writes it as
 * the first line of templates-system/system.css; the same algorithm is implemented in the css shell script
 * (`--fingerprint-system`, see FileFingerprint).
 */
final class SystemStyleFingerprint
{
    public const string BANNER_PATTERN = '#^/\*! chat-cms-system-styles ([0-9a-f]{64}) \*/#';

    private const string BUILD_OUTPUT = 'templates-system/system.css';

    /** The fingerprint of the sources, or null when styles-system/system.css does not exist. */
    public static function current(Paths $p): ?string
    {
        if (!is_file(self::source($p))) {
            return null;
        }
        $files = [];
        foreach (['styles-system', 'templates-system'] as $name) {
            $root = $p->app . '/' . $name;
            if (is_dir($root)) {
                $files += FileFingerprint::collect($root, $name, 'A system style or template path', [self::BUILD_OUTPUT]);
            }
        }
        return FileFingerprint::hash($files);
    }

    /** The hash in the banner on the first line of templates-system/system.css, or null without the file or the banner. */
    public static function built(Paths $p): ?string
    {
        return FileFingerprint::banner(self::output($p), self::BANNER_PATTERN)[1] ?? null;
    }

    /** True when the built stylesheet exists and carries the fingerprint of the current sources. */
    public static function isCurrent(Paths $p): bool
    {
        $built = self::built($p);
        return $built !== null && $built === self::current($p);
    }

    public static function source(Paths $p): string
    {
        return $p->app . '/styles-system/system.css';
    }

    public static function output(Paths $p): string
    {
        return $p->app . '/' . self::BUILD_OUTPUT;
    }
}
