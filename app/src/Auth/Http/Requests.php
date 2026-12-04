<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Psr\Http\Message\ServerRequestInterface;

/** Small readers for the auth endpoints. */
final class Requests
{
    private const int MAX_FORM = 65536;

    /**
     * The client IP for rate limits: REMOTE_ADDR, unless that is a trusted proxy (an IP or CIDR in $trustedProxies);
     * then the right-most X-Forwarded-For address that is not itself trusted (what a client sends stays to its left).
     *
     * @param list<string> $trustedProxies
     */
    public static function ip(ServerRequestInterface $r, array $trustedProxies = []): string
    {
        $remote = $r->getServerParams()['REMOTE_ADDR'] ?? null;
        if (!is_string($remote) || $remote === '') {
            return 'unknown';
        }
        if ($trustedProxies === [] || !self::trusted($remote, $trustedProxies)) {
            return $remote;
        }
        $hops = array_reverse(array_map('trim', explode(',', implode(',', $r->getHeader('X-Forwarded-For')))));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) !== false && !self::trusted($hop, $trustedProxies)) {
                return $hop;
            }
        }
        return $remote;
    }

    /** @param list<string> $list IP addresses or CIDR ranges */
    private static function trusted(string $ip, array $list): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($list as $entry) {
            [$net, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
            $netBin = @inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = $prefix === null ? strlen($bin) * 8 : (int) $prefix;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The form fields of a POST: the parsed body if the stack parsed one, otherwise an
     * application/x-www-form-urlencoded body read here (at most 64 KiB).
     *
     * @return array<mixed>
     */
    public static function form(ServerRequestInterface $r): array
    {
        $parsed = $r->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }
        $type = strtolower(trim(explode(';', $r->getHeaderLine('Content-Type'), 2)[0]));
        if ($type !== 'application/x-www-form-urlencoded') {
            return is_array($parsed) ? $parsed : [];
        }
        $stream = $r->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = '';
        while (!$stream->eof() && strlen($body) <= self::MAX_FORM) {
            $chunk = $stream->read(8192);
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        if (strlen($body) > self::MAX_FORM) {
            return [];
        }
        parse_str($body, $fields);
        return $fields;
    }

    /** A string parameter, or null when absent or not a string. @param array<mixed> $from */
    public static function str(array $from, string $name): ?string
    {
        $v = $from[$name] ?? null;
        return is_string($v) ? $v : null;
    }
}
