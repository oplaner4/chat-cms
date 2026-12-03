<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Environment;

/** '404.html' always; 'sitemap.xml', 'robots.txt' and '.htaccess' for the live site only. */
final class FixedRoutes implements RouteProvider
{
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        yield new Route('404.html', static fn (): string => $twig->render('404.html.twig'));
        if ($mode !== RenderMode::Live) {
            return;
        }
        $base = rtrim($baseUrl, '/');
        yield new Route('sitemap.xml', static fn (): string => self::sitemap($c, $base));
        yield new Route('robots.txt', static fn (): string => "User-agent: *\nAllow: /\nSitemap: $base/sitemap.xml");
        yield new Route('.htaccess', static fn (): string => self::htaccess($c));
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

    private static function htaccess(ContentSnapshot $c): string
    {
        $out = "ErrorDocument 404 /404.html\n";
        foreach ($c->redirects() as $old => $new) {
            $old = (string) $old;
            $target = $new === '' ? '/' : "/$new/";
            $out .= 'RedirectMatch 301 ^/' . preg_quote($old) . "/?$ $target\n";
        }
        return $out;
    }
}
