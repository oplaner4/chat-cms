<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Psr\Http\Message\ResponseInterface;

final class SecurityHeaders
{
    public static function apply(ResponseInterface $r, ?string $formActionOrigin = null): ResponseInterface
    {
        $formAction = "'self'";
        if ($formActionOrigin !== null) {
            if (preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#D', $formActionOrigin) !== 1) {
                throw new \InvalidArgumentException('Invalid form-action origin');
            }
            $formAction .= ' ' . $formActionOrigin;
        }
        return $r
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action $formAction; frame-ancestors 'none'; base-uri 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
