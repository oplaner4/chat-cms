<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\Actor;
use ChatCms\Draft\DraftService;
use ChatCms\Error\Conflict;
use ChatCms\Paths;
use ChatCms\Role;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;
use ChatCms\SystemClock;

[, $app, $data, $public, $type, $id, $slug, $base] = $argv;
$paths = new Paths($app, $data, $public);
$schema = SchemaRegistry::fromFile($paths->schemaFile());
$svc = new DraftService($schema, new ContentValidator($schema), new EntryStore($paths), new ManifestStore($paths), new WriteLock($paths), new AuditLog($paths, new SystemClock()), new SystemClock());
try {
    $svc->save(new Actor('github:p' . getmypid(), 'p' . getmypid(), Role::Editor, 'test'), $type, $id, ['slug' => $slug, 'title' => 'T', 'description' => 'D', 'blocks' => []], (int) $base);
    echo "ok";
} catch (Conflict) {
    echo "conflict";
}
