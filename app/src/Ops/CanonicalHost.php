<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\Config;

/** The one decision whether a request's Host header is the site's own (host and port of base_url). */
final class CanonicalHost
{
    public static function matches(Config $c, string $hostHeader): bool
    {
        $parts = parse_url($c->baseUrl);
        $expected = strtolower($parts['host'] ?? '');
        $default = ($parts['scheme'] ?? '') === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $default;
        $host = strtolower($hostHeader);
        // parse_url keeps the brackets of an IPv6 literal, as does the Host header.
        return $expected !== '' && ($host === $expected . ':' . $port || ($port === $default && $host === $expected));
    }
}
