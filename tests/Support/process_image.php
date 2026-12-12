<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/vendor/autoload.php';

use ChatCms\Config;
use ChatCms\Media\IncomingFile;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Tests\Support\ImageFixtures;

// Runs MediaProcessor::process() under this process's real memory_limit on the largest 4:3
// image the pixel budget allows at that limit, and prints the result and the peak memory as JSON.
[, $kind, $stagingDir] = $argv;
$limits = new MediaLimits(new Config('http://localhost', false, 5, []));
$max = $limits->maxPixels();
$w = (int) floor(sqrt($max * 4 / 3));
$h = intdiv($max, $w);
$bytes = match ($kind) {
    'png_alpha' => ImageFixtures::png($w, $h, true),
    'jpeg_rotated' => ImageFixtures::jpegWithOrientation($w, $h, 6),
    'jpeg' => ImageFixtures::jpeg($w, $h),
    'webp' => ImageFixtures::webp($w, $h),
    'gif' => ImageFixtures::gif($w, $h),
};
$incoming = tempnam(sys_get_temp_dir(), 'img');
file_put_contents($incoming, $bytes);
$file = new IncomingFile($incoming, null, strlen($bytes), hash('sha256', $bytes), hash('md5', $bytes));
unset($bytes);
gc_collect_cycles();
memory_reset_peak_usage();
$before = memory_get_usage();
$p = (new MediaProcessor($limits))->process($file, $stagingDir);
echo json_encode([
    'max_pixels' => $max,
    'pixels' => $w * $h,
    'width' => $p->width,
    'height' => $p->height,
    'variants' => $p->variants,
    'before' => $before,
    'peak' => memory_get_peak_usage(),
]);
