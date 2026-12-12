<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Ids;

/**
 * URLs of media files. Listed downloads are always site-relative under /_files/; the rest is under /media/, behind
 * the public base of media.storage when one is set (e.g. https://cdn.example.net/site-a), else site-relative.
 */
final readonly class MediaUrl
{
    /** @param string $base the public base without a trailing slash, or '' for site-relative URLs */
    public function __construct(public string $base = '')
    {
    }

    /** The URL of a media entry's main file. @param array<string,mixed> $entryData */
    public function of(array $entryData): string
    {
        $file = (string) ($entryData['file'] ?? '');
        return ($entryData['store'] ?? null) === 'private' ? '/_files/' . $file : $this->variant($file);
    }

    /** The URL of a stored public file, given as <id>/<name>. */
    public function variant(string $file): string
    {
        return $this->base . '/media/' . $file;
    }

    /**
     * Puts the base in front of an href whose path is exactly /media/<media id>/<file> (a query and a fragment are
     * kept). Anything else, and everything when there is no base, comes back unchanged.
     */
    public function rewrite(string $href): string
    {
        if ($this->base === '' || preg_match('#^/media/([^/?\#]+)/[A-Za-z0-9][A-Za-z0-9._-]*(?:[?\#].*)?$#Ds', $href, $m) !== 1
            || !Ids::isMediaId($m[1])) {
            return $href;
        }
        return $this->base . $href;
    }
}
