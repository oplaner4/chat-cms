<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Error\FetchRefused;

/** Resolves the Location of a redirect against the URL it came from. */
final class UrlReference
{
    /** RFC 3986 section 5.2 reference resolution against an already validated absolute URL. */
    public static function resolve(string $base, string $ref): string
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $ref) === 1) {
            return $ref;
        }
        $b = parse_url($base);
        if ($b === false || !isset($b['scheme'], $b['host'])) {
            throw new FetchRefused('invalid url');
        }
        if (str_starts_with($ref, '//')) {
            return $b['scheme'] . ':' . $ref;
        }
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        $ref = explode('#', $ref, 2)[0];
        [$refPath, $refQuery] = array_pad(explode('?', $ref, 2), 2, null);
        $basePath = $b['path'] ?? '/';

        if ($refPath === '') {
            $path = $basePath;
            $query = $refQuery ?? ($b['query'] ?? null);
        } else {
            $merged = str_starts_with($refPath, '/') ? $refPath : substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $refPath;
            $path = self::removeDotSegments($merged);
            $query = $refQuery;
        }
        return $origin . $path . ($query !== null ? '?' . $query : '');
    }

    private static function removeDotSegments(string $path): string
    {
        $out = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if ($seg === '.' || $seg === '..') {
                if ($seg === '..' && count($out) > 1) {
                    array_pop($out);
                }
                if ($i === $last) {
                    $out[] = '';
                }
                continue;
            }
            $out[] = $seg;
        }
        $result = implode('/', $out);
        return str_starts_with($result, '/') ? $result : '/' . $result;
    }
}
