<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Paths;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TwigFactory
{
    public function __construct(private Paths $paths)
    {
    }

    public function create(ContentSnapshot $c, RenderMode $mode): Environment
    {
        $twig = new Environment(new ContentKeyedLoader($this->paths->templates()), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => $this->paths->cache() . '/twig',
            'auto_reload' => true,
        ]);
        $markdown = new Markdown($mode->prefix(), $c->urls);
        $prefix = $mode->prefix();
        $urls = $c->urls;
        $twig->addFilter(new TwigFilter('markdown', static fn (string $md): string => $markdown->toHtml($md), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('url', static fn (mixed $path): string => is_string($path) && Links::isAllowed($path) ? Links::forSite($path, $prefix, $urls) : '#'));
        $twig->addFunction(new TwigFunction('media', static fn (mixed $id): ?array => is_string($id) ? $c->media($id) : null));
        $entries = new EntryFunctions($c, $prefix);
        $twig->addFunction(new TwigFunction('entries', $entries->entries(...)));
        $twig->addFunction(new TwigFunction('entry', $entries->entry(...)));
        $templates = $this->paths->templates();
        $twig->addFunction(new TwigFunction('inline_css', static fn (string $name): string => self::inlineCss($templates, $name), ['is_safe' => ['html']]));
        $bundle = IslandAssets::file($this->paths);
        $styles = IslandAssets::stylesheet($this->paths);
        $islands = new Islands(
            $bundle === null ? null : Links::withPrefix('/' . $bundle, $prefix),
            $styles === null ? null : Links::withPrefix('/' . $styles, $prefix),
        );
        $twig->addFunction(new TwigFunction('island', static fn (string $name, mixed $props = []): string => $islands->open($name, $props), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('end_island', static fn (): string => $islands->close(), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('islands_script', static fn (): string => $islands->script(), ['is_safe' => ['html']]));
        $twig->addGlobal('settings', $c->singleton('settings') ?? []);
        $twig->addGlobal('preview', $mode === RenderMode::Preview);
        $twig->addGlobal('release', $c->releaseId);
        return $twig;
    }

    /** A stylesheet from the templates folder, for a <style> element: '' when it doesn't exist (e.g. a forker removed Tailwind). */
    private static function inlineCss(string $templates, string $name): string
    {
        if (preg_match('/^[a-z0-9-]+\.css$/D', $name) !== 1) {
            throw new RuntimeError("inline_css: '$name' is not a stylesheet name like site.css");
        }
        $file = "$templates/$name";
        if (!is_file($file)) {
            return '';
        }
        $css = file_get_contents($file);
        if ($css === false) {
            throw new RuntimeError("inline_css: $name can't be read");
        }
        if (stripos($css, '</style') !== false) {
            throw new RuntimeError("inline_css: $name contains '</style', which would end the <style> element");
        }
        return $css;
    }
}
