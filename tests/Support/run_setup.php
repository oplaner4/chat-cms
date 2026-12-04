<?php

declare(strict_types=1);

// Child process for SetupTest: runs the first setup on a temp site and prints the outcome.

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Error\AlreadyInstalled;
use ChatCms\Ops\Setup;
use ChatCms\Paths;
use ChatCms\SystemClock;

[, $app, $data, $public] = $argv;
$clock = new SystemClock();
$setup = new Setup(App::boot(new Paths($app, $data, $public), new Config('https://example.com', true, 20, []), $clock), $clock);
try {
    echo 'ok ' . $setup->run()->id;
} catch (AlreadyInstalled) {
    echo 'already';
}
