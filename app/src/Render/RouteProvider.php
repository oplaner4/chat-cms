<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Environment;

interface RouteProvider
{
    /** @return iterable<Route> */
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable;
}
