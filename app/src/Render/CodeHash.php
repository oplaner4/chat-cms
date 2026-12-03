<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;

/** Fingerprint of the forker-written code a render depends on: schema.php and templates/** (dotfiles ignored). */
final class CodeHash
{
    public static function current(Paths $p): string
    {
        $files = [];
        if (is_file($p->schemaFile())) {
            $files['schema.php'] = $p->schemaFile();
        }
        $root = $p->templates();
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    static fn (\SplFileInfo $f): bool => !str_starts_with($f->getFilename(), '.'),
                ),
            );
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isFile()) {
                    $files['templates/' . substr($f->getPathname(), strlen($root) + 1)] = $f->getPathname();
                }
            }
        }
        ksort($files, SORT_STRING);
        $ctx = hash_init('sha256');
        foreach ($files as $rel => $abs) {
            $hash = hash_file('sha256', $abs);
            if ($hash === false) {
                throw new \RuntimeException("Cannot read $abs");
            }
            hash_update($ctx, $rel . "\0" . $hash . "\n");
        }
        return hash_final($ctx);
    }
}
