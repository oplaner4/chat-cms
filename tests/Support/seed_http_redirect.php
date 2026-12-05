<?php

declare(strict_types=1);

// Used by scripts/test-http after `cms init`: moves the about page of the demo site (tests/fixtures/demo/) to
// /about-us/ and publishes, so the live release carries a redirect from its manifest (/about/ -> /about-us/) for
// HtaccessTest to request.
// Argument: the site's app/ folder (data/ and the web root are found from it, as the CLI does).

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Config;
use ChatCms\Paths;
use ChatCms\Role;

$appDir = rtrim($argv[1] ?? '', '/');
require $appDir . '/vendor/autoload.php';

$app = App::boot(Paths::fromApp($appDir), Config::fromFile("$appDir/config.php"));
$actor = new Actor('system', 'CLI', Role::Publisher, 'cli');
$about = $app->draft->get('page', 'about');
$app->draft->save($actor, 'page', 'about', ['slug' => 'about-us'] + $about->data, $about->version);
$release = $app->releases->publish($actor, 'Move the about page', $app->manifests->draft()->revision);
echo "Published {$release->id} with a redirect from /about/\n";
