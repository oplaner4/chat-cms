<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\Paths;
use ChatCms\Store\EntryStore;
use ChatCms\Store\VersionMeta;
use ChatCms\Store\WriteLock;

[, $app, $data, $public, $n] = $argv;
$paths = new Paths($app, $data, $public);
$store = new EntryStore($paths);
$meta = new VersionMeta('github:w', 'w', '2026-12-03T10:00:00Z', 'test');
for ($i = 1; $i <= 10; $i++) {
    (new WriteLock($paths))->run(fn() => $store->append('page', 'home', ['n' => "$n-$i"], $meta));
}
