<?php

declare(strict_types=1);

// Used by scripts/release in the dev container: php tools/release-bundle.php <source> <out folder> [<zip file>]
// Without a zip file it only fills the out folder (scripts/release --dir). No autoloader: it runs from the working
// tree and needs only ReleaseBundle.

require __DIR__ . '/ReleaseBundle.php';

if ($argc !== 3 && $argc !== 4) {
    fwrite(STDERR, "usage: php tools/release-bundle.php <source> <out folder> [<zip file>]\n");
    exit(2);
}
try {
    \ChatCms\Tools\ReleaseBundle::assemble($argv[1], $argv[2]);
    if ($argc === 4) {
        \ChatCms\Tools\ReleaseBundle::zip($argv[2], $argv[3]);
    }
} catch (\RuntimeException $e) {
    fwrite(STDERR, 'release: ' . $e->getMessage() . "\n");
    exit(1);
}
