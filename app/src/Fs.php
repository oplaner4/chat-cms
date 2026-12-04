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
}
