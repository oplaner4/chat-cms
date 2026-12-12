<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Psr\Http\Message\ResponseInterface;

final class SecurityHeaders
{
    /**
     * @param string|list<string>|null $formActionOrigin origins a form on the page may reach, also through
     *                                                   the redirect that answers its POST (Chrome checks those)
     * @param list<string> $inlineScripts the page's inline scripts, exactly as they stand between <script> and
     *                                    </script>: only these may run, each allowed by its SHA-256; they may
     *                                    connect to this origin and show blob: images
     */
    public static function apply(ResponseInterface $r, string|array|null $formActionOrigin = null, array $inlineScripts = []): ResponseInterface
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
        $scriptSrc = '';
        if ($inlineScripts !== []) {
            $hashes = array_map(static fn (string $s): string => "'sha256-" . base64_encode(hash('sha256', $s, true)) . "'", $inlineScripts);
            // Such a script may send to this site only (connect-src), and preview a file the person chose
            // (URL.createObjectURL, img-src blob:), which reaches no network.
            $scriptSrc = 'script-src ' . implode(' ', array_unique($hashes)) . "; connect-src 'self'; img-src blob:; ";
        }
        return $r
            ->withHeader('Content-Security-Policy', "default-src 'none'; {$scriptSrc}style-src 'unsafe-inline'; form-action $formAction; frame-ancestors 'none'; base-uri 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * For the draft preview: the site's own pages, with their scripts, stylesheets, inline styles, images and fonts
     * from this origin; no forms, no framing. The other headers as for system pages. With $mediaOrigin (the origin
     * of the media base), images and audio/video from there too.
     */
    public static function preview(ResponseInterface $r, string $mediaOrigin = ''): ResponseInterface
    {
        $media = $mediaOrigin === '' ? "img-src 'self'" : "img-src 'self' $mediaOrigin; media-src $mediaOrigin";
        return self::apply($r)
            ->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; $media; style-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            ->withHeader('X-Robots-Tag', 'noindex');
    }
}
