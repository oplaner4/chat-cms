<?php

declare(strict_types=1);

namespace ChatCms\Render;

/**
 * The file hashing shared by StyleFingerprint and IslandFingerprint (and implemented in the css and js shell
 * scripts): sorted relative paths, sha256 over the lines "<sha256 of file>  <path>\n", dotfiles ignored; and
 * the reading of the banner the scripts write on the first line of a built file.
 */
final class FileFingerprint
{
    /**
     * The files below $root, relative path (with $prefix/) => absolute path, dotfiles and dot folders skipped.
     *
     * @param string $what names the kind of path in the error for a backslash or newline, e.g. 'An island path'
     * @param list<string> $skip relative paths (with prefix) to leave out
     * @return array<string, string>
     * @throws \RuntimeException for a path with a backslash or a newline
     */
    public static function collect(string $root, string $prefix, string $what, array $skip = []): array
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
            if (in_array($rel, $skip, true)) {
                continue;
            }
            if (str_contains($rel, '\\') || str_contains($rel, "\n")) {
                throw new \RuntimeException("$what may not contain a backslash or a newline: " . json_encode($rel));
            }
            $files[$rel] = $f->getPathname();
        }
        return $files;
    }

    /**
     * @param array<string, string> $files relative path => absolute path
     * @throws \RuntimeException when a file cannot be read
     */
    public static function hash(array $files): string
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

    /**
     * The matches of $pattern on the first line of $file (the banner), or null without the file or the banner.
     *
     * @return array<int, string>|null
     */
    public static function banner(string $file, string $pattern): ?array
    {
        if (!is_file($file) || ($h = @fopen($file, 'rb')) === false) {
            return null;
        }
        $line = fgets($h, 200);
        fclose($h);
        return $line !== false && preg_match($pattern, $line, $m) === 1 ? $m : null;
    }
}
