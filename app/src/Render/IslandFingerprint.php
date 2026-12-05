<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/**
 * Fingerprints of what the islands bundle (templates/islands.js and islands.css) is built from. scripts/js writes
 * both as the banner on the first line of each built file:
 *   src   = islands/** (paths relative to app/), the part a host can check;
 *   build = app/islands/**, package.json, pnpm-lock.yaml, vite.config.ts and tsconfig.json (paths relative to the
 *           repo root), the part only a checkout can check.
 * The algorithm is StyleFingerprint's: sorted relative paths, sha256 over lines "<sha256 of file>  <path>\n",
 * dotfiles ignored.
 */
final class IslandFingerprint
{
    public const string BANNER_PATTERN = '#^/\*! chat-cms-islands src=([0-9a-f]{64}) build=([0-9a-f]{64}) \*/#';

    private const array BUILD_FILES = ['package.json', 'pnpm-lock.yaml', 'vite.config.ts', 'tsconfig.json'];

    /** The fingerprint of app/islands/**, or null when the folder does not exist (islands not used). */
    public static function src(Paths $p): ?string
    {
        if (!is_dir($p->islands())) {
            return null;
        }
        return self::hash(self::collect($p->islands(), 'islands'));
    }

    /** The fingerprint of everything the bundle is built from, or null without $repoRoot/app/islands. */
    public static function build(string $repoRoot): ?string
    {
        $repoRoot = rtrim($repoRoot, '/');
        if (!is_dir($repoRoot . '/app/islands')) {
            return null;
        }
        $files = self::collect($repoRoot . '/app/islands', 'app/islands');
        foreach (self::BUILD_FILES as $name) {
            if (is_file($repoRoot . '/' . $name)) {
                $files[$name] = $repoRoot . '/' . $name;
            }
        }
        return self::hash($files);
    }

    /** The banner hashes when islands.js and islands.css both exist and carry the same banner, else null. */
    public static function built(Paths $p): ?array
    {
        $js = self::banner($p->templates() . '/islands.js');
        $css = self::banner($p->templates() . '/islands.css');
        return $js !== null && $js === $css ? $js : null;
    }

    /**
     * True when islands are not used, or the built files carry the fingerprint of the current sources; the build
     * fingerprint is compared too when the repo root is given.
     */
    public static function isCurrent(Paths $p, ?string $repoRoot = null): bool
    {
        $src = self::src($p);
        if ($src === null) {
            return true;
        }
        $built = self::built($p);
        if ($built === null || $built['src'] !== $src) {
            return false;
        }
        return $repoRoot === null || $built['build'] === self::build($repoRoot);
    }

    /** @return array{src: string, build: string}|null */
    private static function banner(string $file): ?array
    {
        if (!is_file($file) || ($h = @fopen($file, 'rb')) === false) {
            return null;
        }
        $line = fgets($h, 200);
        fclose($h);
        return $line !== false && preg_match(self::BANNER_PATTERN, $line, $m) === 1 ? ['src' => $m[1], 'build' => $m[2]] : null;
    }

    /** @return array<string, string> relative path (with $prefix) => absolute path, dotfiles skipped */
    private static function collect(string $root, string $prefix): array
    {
        $files = [];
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
            $rel = $prefix . '/' . substr($f->getPathname(), strlen($root) + 1);
            if (str_contains($rel, '\\') || str_contains($rel, "\n")) {
                throw new \RuntimeException('An island path may not contain a backslash or a newline: ' . json_encode($rel));
            }
            $files[$rel] = $f->getPathname();
        }
        return $files;
    }

    /** @param array<string, string> $files */
    private static function hash(array $files): string
    {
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
}
