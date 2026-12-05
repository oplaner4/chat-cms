<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Psr\Http\Message\ResponseInterface;

final class SecurityHeaders
{
    /**
     * @param string|list<string>|null $formActionOrigin origins a form on the page may reach, also through
     *                                                   the redirect that answers its POST (Chrome checks those)
     */
    public static function apply(ResponseInterface $r, string|array|null $formActionOrigin = null): ResponseInterface
    {
        $sources = ["'self'"];
        foreach ((array) $formActionOrigin as $origin) {
            if (!is_string($origin) || preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#D', $origin) !== 1) {
                throw new \InvalidArgumentException('Invalid form-action origin');
            }
            if (!in_array($origin, $sources, true)) {
                $sources[] = $origin;
            }
        }
        $formAction = implode(' ', $sources);
        return $r
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action $formAction; frame-ancestors 'none'; base-uri 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * For the draft preview: the site's own pages, with their scripts, stylesheets, inline styles, images and fonts
     * from this origin; no forms, no framing. The other headers as for system pages.
     */
    public static function preview(ResponseInterface $r): ResponseInterface
    {
        return self::apply($r)
            ->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; img-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            ->withHeader('X-Robots-Tag', 'noindex');
    }
}
