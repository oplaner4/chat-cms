<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TwigFactory
{
    public function __construct(public readonly Paths $paths)
    {
    }

    public function create(ContentSnapshot $c, RenderMode $mode): Environment
    {
        $twig = new Environment(new FilesystemLoader($this->paths->templates()), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => $this->paths->cache() . '/twig',
            'auto_reload' => true,
        ]);
        $markdown = new Markdown($mode->prefix());
        $prefix = $mode->prefix();
        $twig->addFilter(new TwigFilter('markdown', static fn (string $md): string => $markdown->toHtml($md), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('url', static fn (mixed $path): string => is_string($path) && Links::isAllowed($path) ? Links::withPrefix($path, $prefix) : '#'));
        $twig->addFunction(new TwigFunction('media', static fn (mixed $id): ?array => is_string($id) ? $c->media($id) : null));
        $twig->addGlobal('settings', $c->singleton('settings') ?? []);
        $twig->addGlobal('preview', $mode === RenderMode::Preview);
        $twig->addGlobal('release', $c->releaseId);
        return $twig;
    }
}
