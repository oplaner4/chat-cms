<?php

declare(strict_types=1);

namespace ChatCms\Store;

/** @internal */
final class LockFile
{
    /** @return resource */
    public static function open(string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
        $h = @fopen($path, 'c');
        if ($h === false) {
            throw new \RuntimeException("Cannot open lock file $path");
        }
        return $h;
    }
}
