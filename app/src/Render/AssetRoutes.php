<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;
use Twig\Environment;

/** The islands bundle, and for the live site the rule that makes it cacheable for a year. */
final class AssetRoutes implements RouteProvider
{
    public function __construct(private readonly Paths $paths)
    {
    }

    #[\Override]
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        $file = IslandAssets::file($this->paths);
        if ($file === null) {
            return;
        }
        $source = $this->paths->templates() . '/islands.js';
        yield new Route($file, static function () use ($source): string {
            $js = file_get_contents($source);
            if ($js === false) {
                throw new \RuntimeException("Cannot read $source");
            }
            return $js;
        });
        if ($mode === RenderMode::Live) {
            yield new Route('assets/.htaccess', static fn (): string => "<IfModule mod_headers.c>\n"
                . "Header always set Cache-Control \"public, max-age=31536000, immutable\"\n"
                . "</IfModule>\n");
        }
    }
}
