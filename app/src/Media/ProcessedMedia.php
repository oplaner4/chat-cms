<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** The result of MediaProcessor::finish(); file names are the names given to the MediaSink. */
final readonly class ProcessedMedia
{
    /**
     * @param ?string $sha256 of the received bytes; null when they never passed through PHP
     * @param string $md5 of the received bytes
     * @param int $bytes size of the stored original
     * @param string $file the stored original's name inside the staging dir, e.g. 'original.jpg' or 'price-list.pdf'
     * @param array<int,string> $variants width => file name inside the staging dir, e.g. 800 => 'w800.webp'
     * @param list<string> $warnings e.g. 'orientation_not_checked'
     * @param bool $private a listed download: kept out of the public media folder and served by PHP
     */
    public function __construct(
        public string $mime,
        public string $ext,
        public string $file,
        public ?int $width,
        public ?int $height,
        public ?string $sha256,
        public string $md5,
        public int $bytes,
        public array $variants,
        public array $warnings,
        public bool $private = false,
    ) {
    }
}
