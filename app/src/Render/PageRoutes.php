<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Environment;

/** One route per page: '{slug}/index.html', or 'index.html' for the home page. */
final class PageRoutes implements RouteProvider
{
    #[\Override]
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        foreach ($c->pages() as $page) {
            $slug = (string) $page['data']['slug'];
            $template = $c->template($page['type']);
            $data = $page['data'];
            $view = EntryView::of($c->type($page['type']), $page['id'], $data, $mode->prefix());
            yield new Route(
                $slug === '' ? 'index.html' : "$slug/index.html",
                static fn (): string => $twig->render($template, ['page' => $view, 'blocks' => $data['blocks'] ?? []]),
            );
        }
    }
}
