<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Psr\Http\Message\ServerRequestInterface;

/** Small readers for the auth endpoints. */
final class Requests
{
    private const MAX_FORM = 65536;

    /** The client IP for rate limits: REMOTE_ADDR only, never X-Forwarded-For. */
    public static function ip(ServerRequestInterface $r): string
    {
        $ip = $r->getServerParams()['REMOTE_ADDR'] ?? null;
        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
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
