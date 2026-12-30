<?php

declare(strict_types=1);

namespace ChatCms;

final class Fs
{
    /**
     * Removes a file or folder tree without following symlinks: a symlink, wherever it is, is only unlinked,
     * so nothing outside the tree is ever touched. A missing path is fine; failures are silent (best effort).
     */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::removeTree("$path/$f");
            }
        }
        @rmdir($path);
    }

    /** Whether two folders hold the same files (dotfiles too) with the same bytes. False when either holds a link or is none. */
    public static function sameTree(string $a, string $b): bool
    {
        if (is_link($a) || is_link($b)) {
            return false;
        }
        if (is_file($a) && is_file($b)) {
            return filesize($a) === filesize($b) && file_get_contents($a) === file_get_contents($b);
        }
        if (!is_dir($a) || !is_dir($b)) {
            return false;
        }
        $names = scandir($a);
        if ($names === false || $names !== scandir($b)) {
            return false;
        }
        foreach ($names as $f) {
            if ($f !== '.' && $f !== '..' && !self::sameTree("$a/$f", "$b/$f")) {
                return false;
            }
        }
        return true;
    }
}
