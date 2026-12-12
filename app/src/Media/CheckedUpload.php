<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * An upload that passed MediaProcessor::check(): its decided type and, for an image, its pixel size from the header.
 * $private: a listed download (stored unchanged, served by PHP); $image: re-encoded under the image memory rule.
 */
final readonly class CheckedUpload
{
    public function __construct(
        public Upload $in,
        public string $mime,
        public string $ext,
        public bool $private,
        public bool $image,
        public ?int $width,
        public ?int $height,
    ) {
    }
}
