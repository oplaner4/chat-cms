<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Site-relative URL of a media entry's main file: listed downloads are served under /_files/, the rest under /media/. */
final class MediaUrl
{
    /** @param array<string,mixed> $entryData */
    public static function of(array $entryData): string
    {
        $prefix = ($entryData['store'] ?? null) === 'private' ? '/_files/' : '/media/';
        return $prefix . (string) ($entryData['file'] ?? '');
    }
}
