<?php

declare(strict_types=1);

// Can this PHP run the tests and lint? Prints PHP_VERSION and exits 0 when it can; otherwise prints what is missing
// (problems joined with "; ") and exits 1. Used by scripts/lib/dev-php.sh. No autoloader: it must work before
// `composer install`.

require __DIR__ . '/DevPhpCheck.php';

$problems = \ChatCms\Tools\DevPhpCheck::problems(
    PHP_VERSION_ID,
    PHP_VERSION,
    'extension_loaded',
    function_exists('gd_info') ? gd_info() : [],
);
if ($problems === []) {
    echo PHP_VERSION, "\n";
    exit(0);
}
echo implode('; ', $problems), "\n";
exit(1);
