<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;
use Twig\Environment;

/** The islands bundle and its stylesheet, and for the live site the rule that makes it cacheable for a year. */
final class AssetRoutes implements RouteProvider
{
    public function __construct(private readonly Paths $paths)
    {
    }

    #[\Override]
    public function routes(ContentSnapshot $c, Environment $twig, RenderMode $mode, string $baseUrl): iterable
    {
        $assets = [
            [IslandAssets::file($this->paths), '/islands.js'],
            [IslandAssets::stylesheet($this->paths), '/islands.css'],
        ];
        $any = false;
        foreach ($assets as [$file, $source]) {
            if ($file === null) {
                continue;
            }
            $any = true;
            $source = $this->paths->templates() . $source;
            yield new Route($file, static function () use ($source): string {
                $content = file_get_contents($source);
                if ($content === false) {
                    throw new \RuntimeException("Cannot read $source");
                }
                return $content;
            });
        }
        if ($any && $mode === RenderMode::Live) {
            yield new Route('assets/.htaccess', static fn (): string => "<IfModule mod_headers.c>\n"
                . "Header set Cache-Control \"public, max-age=31536000, immutable\"\n"
                . "</IfModule>\n");
        }
    }
}
