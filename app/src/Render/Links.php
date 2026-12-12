<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Media\MediaUrl;

final class Links
{
    private const int MAX_LENGTH = 2000;

    public static function isAllowed(string $href): bool
    {
        if (strlen($href) > self::MAX_LENGTH || $href === '') {
            return false;
        }
        // whitespace (incl. Unicode) and control characters; also fails (false) on invalid UTF-8
        if (preg_match('/[\s\p{Z}\p{Cc}\p{Cf}]/u', $href) !== 0) {
            return false;
        }
        if (self::isSiteRelative($href)) {
            return true;
        }
        if (preg_match('#^https?://([^/?\#]*)#i', $href, $m) === 1) {
            return $m[1] !== '' && !str_starts_with($m[1], '@');
        }
        return preg_match('/^(mailto|tel):/i', $href) === 1;
    }

    public static function withPrefix(string $href, string $prefix): string
    {
        if ($prefix === '' || !self::isAllowed($href) || !self::isSiteRelative($href) || self::isMedia($href)) {
            return $href;
        }
        return rtrim($prefix, '/') . $href;
    }

    /** An allowed link as the site writes it: a media file behind the media base (never prefixed), else withPrefix(). */
    public static function forSite(string $href, string $prefix, MediaUrl $urls): string
    {
        $based = $urls->rewrite($href);
        return $based !== $href ? $based : self::withPrefix($href, $prefix);
    }

    /** Media files are served from /media/ and /_files/ in every mode, so they never get a prefix. */
    public static function isMedia(string $href): bool
    {
        $path = (string) preg_replace('/[?#].*$/s', '', $href);
        return $path === '/media' || str_starts_with($path, '/media/')
            || $path === '/_files' || str_starts_with($path, '/_files/');
    }

    private static function isSiteRelative(string $href): bool
    {
        return str_starts_with($href, '/') && !str_starts_with($href, '//') && !str_starts_with($href, '/\\');
    }
}
