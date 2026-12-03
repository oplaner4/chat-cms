<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\RateLimiter;
use ChatCms\Paths;
use ChatCms\SystemClock;

[, $app, $data, $public, $n] = $argv;
$clock = new SystemClock();
$r = new RateLimiter(new AuthStore(new Paths($app, $data, $public), $clock), $clock);
$allowed = 0;
for ($i = 0; $i < (int) $n; $i++) {
    if ($r->hit('burst', '9.9.9.9', 5, 600) === 0) {
        $allowed++;
    }
}
echo $allowed;
