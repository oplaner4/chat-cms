<?php

declare(strict_types=1);

namespace ChatCms\Draft;

final class Redirects
{
    /**
     * @param array<string,string> $map old path => new path (no leading slash, "" is home)
     * @param list<string> $liveSlugs slugs of all pages after the change
     * @return array<string,string>
     */
    public static function afterSlugChange(array $map, string $old, string $new, array $liveSlugs): array
    {
        $live = array_map('strval', $liveSlugs);
        $out = [];
        foreach ($map as $from => $to) {
            $out[(string) $from] = (string) $to === $old ? $new : (string) $to;
        }
        if ($old !== $new) {
            $out[$old] = $new;
        }
        return self::pruneLive($out, $live);
    }

    /**
     * Drops redirects whose source is a live slug or equals its target.
     * @param array<string,string> $map
     * @param list<string> $liveSlugs
     * @return array<string,string>
     */
    public static function pruneLive(array $map, array $liveSlugs): array
    {
        $live = array_map('strval', $liveSlugs);
        $result = [];
        foreach ($map as $from => $to) {
            $from = (string) $from;
            if ($from === (string) $to || in_array($from, $live, true)) {
                continue;
            }
            $result[$from] = (string) $to;
        }
        return $result;
    }

    /**
     * Only prunes: a deleted page gets no redirect.
     * @param array<string,string> $map
     * @param list<string> $liveSlugs
     * @return array<string,string>
     */
    public static function afterDelete(array $map, array $liveSlugs): array
    {
        $live = array_map('strval', $liveSlugs);
        $result = [];
        foreach ($map as $from => $to) {
            $from = (string) $from;
            if (in_array($from, $live, true) || !in_array((string) $to, $live, true)) {
                continue;
            }
            $result[$from] = (string) $to;
        }
        return $result;
    }
}
