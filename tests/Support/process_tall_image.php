<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\Config;
use ChatCms\Media\IncomingFile;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Tests\Support\ImageFixtures;

// Processes a real 200x40000 image (8 MP) with variant_widths [100] under this process's memory_limit
// and prints the variants as JSON. The 100x20000 variant is above WebP's 16 383 px limit.
[, $kind, $stagingDir] = $argv;
$config = new Config('http://localhost', false, 5, [], [], null, ['variant_widths' => [100]] + Config::MEDIA_DEFAULTS);
$bytes = $kind === 'png' ? ImageFixtures::png(200, 40000) : ImageFixtures::jpeg(200, 40000);
$incoming = tempnam(sys_get_temp_dir(), 'img');
file_put_contents($incoming, $bytes);
$file = new IncomingFile($incoming, null, strlen($bytes), hash('sha256', $bytes), hash('md5', $bytes));
$p = (new MediaProcessor(new MediaLimits($config)))->process($file, $stagingDir);
$files = [];
foreach ($p->variants as $w => $name) {
    $info = getimagesize("$stagingDir/$name");
    $files[$w] = ['file' => $name, 'mime' => $info['mime'], 'size' => [$info[0], $info[1]]];
}
echo json_encode(['variants' => $files, 'warnings' => $p->warnings]);
