<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Environment;

/** '404.html' always; 'sitemap.xml', 'robots.txt' and '.htaccess' for the live site only. */
final class FixedRoutes implements RouteProvider
{
    /** @param list<string> $cspOrigins https origins appended to the CSP's default-src, img-src and style-src */
    public function __construct(private readonly array $cspOrigins = [])
    {
    }

    #[\Override]
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        yield new Route('404.html', static fn (): string => $twig->render('404.html.twig'));
        if ($mode !== RenderMode::Live) {
            return;
        }
        $base = rtrim($baseUrl, '/');
        yield new Route('sitemap.xml', static fn (): string => self::sitemap($c, $base));
        yield new Route('robots.txt', static fn (): string => "User-agent: *\nAllow: /\nSitemap: $base/sitemap.xml");
        $origins = $this->cspOrigins;
        yield new Route('.htaccess', static fn (): string => self::htaccess($c, $origins));
    }

    private static function sitemap(ContentSnapshot $c, string $base): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($c->pages() as $page) {
            $slug = (string) $page['data']['slug'];
            $url = $base . '/' . ($slug === '' ? '' : "$slug/");
            $xml .= '<url><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
        }
        return $xml . "</urlset>\n";
    }

    /** The live site's Content-Security-Policy (also what the health check expects). @param list<string> $cspOrigins */
    public static function csp(array $cspOrigins): string
    {
        $extra = $cspOrigins === [] ? '' : ' ' . implode(' ', $cspOrigins);
        return "default-src 'self'$extra; script-src 'self'; img-src 'self' data:$extra; style-src 'self' 'unsafe-inline'$extra; "
            . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
    }

    /** @param list<string> $cspOrigins */
    private static function htaccess(ContentSnapshot $c, array $cspOrigins): string
    {
        $csp = self::csp($cspOrigins);
        $out = "ErrorDocument 404 /404.html\n\n"
            . "<IfModule mod_headers.c>\n"
            . "Header always set Content-Security-Policy \"$csp\"\n"
            . "Header always set X-Content-Type-Options \"nosniff\"\n"
            . "Header always set Referrer-Policy \"strict-origin-when-cross-origin\"\n"
            . "Header always set X-Frame-Options \"DENY\"\n"
            . "</IfModule>\n\n";
        // The root .htaccess has already rewritten the request into releases/current/ (or releases/r_<N>/ with the
        // .htaccess pointer), and mod_alias matches the rewritten path here: the optional prefix covers both.
        foreach ($c->redirects() as $old => $new) {
            $old = (string) $old;
            $target = $new === '' ? '/' : "/$new/";
            $out .= 'RedirectMatch 301 ^(?:/releases/[^/]+)?/' . preg_quote($old) . "/?$ $target\n";
        }
        return $out;
    }
}
