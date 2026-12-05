<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/**
 * Fingerprint of everything the built stylesheet depends on: styles/**, templates/** and islands/** (the class
 * names in island sources count; dotfiles and the build outputs templates/site.css, islands.js and islands.css ignored). scripts/css writes it as the first line of templates/site.css;
 * the same algorithm is implemented in the css shell script.
 */
final class StyleFingerprint
{
    public const string BANNER_PATTERN = '#^/\*! chat-cms-styles ([0-9a-f]{64}) \*/#';

    private const array BUILD_OUTPUTS = ['templates/site.css', 'templates/islands.js', 'templates/islands.css'];

    /** The fingerprint of the sources, or null when styles/site.css does not exist (Tailwind not in use). */
    public static function current(Paths $p): ?string
    {
        if (!is_file($p->styles() . '/site.css')) {
            return null;
        }
        $files = [];
        foreach (['styles' => $p->styles(), 'templates' => $p->templates(), 'islands' => $p->islands()] as $name => $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    static fn (\SplFileInfo $f): bool => !str_starts_with($f->getFilename(), '.'),
                ),
            );
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if (!$f->isFile()) {
                    continue;
                }
                $rel = $name . '/' . substr($f->getPathname(), strlen($root) + 1);
                if (in_array($rel, self::BUILD_OUTPUTS, true)) {
                    continue;
                }
                if (str_contains($rel, '\\') || str_contains($rel, "\n")) {
                    throw new \RuntimeException('A style or template path may not contain a backslash or a newline: ' . json_encode($rel));
                }
                $files[$rel] = $f->getPathname();
            }
        }
        ksort($files, SORT_STRING);
        $ctx = hash_init('sha256');
        foreach ($files as $rel => $abs) {
            $hash = @hash_file('sha256', $abs);
            if ($hash === false) {
                throw new \RuntimeException("Cannot read $abs");
            }
            hash_update($ctx, $hash . '  ' . $rel . "\n");
        }
        return hash_final($ctx);
    }

    /** The hash in the banner on the first line of templates/site.css, or null without the file or the banner. */
    public static function built(Paths $p): ?string
    {
        $file = $p->templates() . '/site.css';
        if (!is_file($file)) {
            return null;
        }
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return null;
        }
        $line = fgets($h, 200);
        fclose($h);
        return $line !== false && preg_match(self::BANNER_PATTERN, $line, $m) === 1 ? $m[1] : null;
    }

    /** True when Tailwind is not in use, or the built stylesheet carries the fingerprint of the current sources. */
    public static function isCurrent(Paths $p): bool
    {
        $current = self::current($p);
        return $current === null || $current === self::built($p);
    }
}
