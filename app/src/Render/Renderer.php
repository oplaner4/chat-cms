<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Error\ContentInvalid;
use ChatCms\Error\RenderFailed;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;

final class Renderer
{
    private const FIXED_PATHS = ['/404.html', '/sitemap.xml', '/robots.txt'];

    /** @param list<RouteProvider> $providers */
    public function __construct(
        private SchemaRegistry $schema,
        private ContentValidator $validator,
        private EntryStore $entries,
        private TwigFactory $twig,
        private array $providers,
        private string $baseUrl,
    ) {
    }

    /** @throws ContentInvalid @throws RenderFailed */
    public function render(Manifest $m, string $outDir, RenderMode $mode): RenderReport
    {
        $this->guardOutDir($outDir);
        $snapshot = ContentSnapshot::load($m, $this->entries, $this->schema, $this->validator);
        $twig = $this->twig->create($snapshot, $mode);

        /** @var array<string, string> $out file => content */
        $out = [];
        $problems = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->routes($snapshot, $twig, $mode, $this->baseUrl) as $route) {
                try {
                    $out[$route->file] = ($route->render)();
                } catch (\Twig\Error\Error $e) {
                    $problems[] = "$route->file: " . $e->getMessage();
                }
            }
        }
        if ($problems === []) {
            $media = $snapshot->mediaUrls();
            foreach ($out as $file => $html) {
                if (str_ends_with($file, '.html')) {
                    foreach ($this->brokenLinks($html, $snapshot, $media, $mode) as $href) {
                        $problems[] = "$file: broken link $href";
                    }
                }
            }
        }
        if ($problems !== []) {
            throw new RenderFailed($problems);
        }

        $this->emptyDir($outDir);
        foreach ($out as $file => $content) {
            self::writeAtomic($outDir, $file, $content);
        }
        return new RenderReport(count($snapshot->pages()), array_keys($out));
    }

    /**
     * @param array<string, true> $media
     * @return list<string> broken hrefs as written, each once, in document order
     */
    private function brokenLinks(string $html, ContentSnapshot $c, array $media, RenderMode $mode): array
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        $broken = [];
        foreach ((new \DOMXPath($doc))->query('//@href | //@src') ?: [] as $attr) {
            $href = (string) $attr->nodeValue;
            if (!isset($broken[$href]) && !$this->resolves($href, $c, $media, $mode)) {
                $broken[$href] = true;
            }
        }
        return array_map('strval', array_keys($broken));
    }

    /** @param array<string, true> $media */
    private function resolves(string $href, ContentSnapshot $c, array $media, RenderMode $mode): bool
    {
        if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return true;   // not site-relative
        }
        $path = (string) preg_replace('/[?#].*$/s', '', $href);
        $prefix = $mode->prefix();
        if ($prefix !== '' && ($path === $prefix || str_starts_with($path, "$prefix/"))) {
            $path = substr($path, strlen($prefix));
            $path = $path === '' ? '/' : $path;
        }
        if (in_array($path, self::FIXED_PATHS, true) || isset($media[$path])) {
            return true;
        }
        $slug = substr($path, 1);
        if (str_ends_with($slug, '/')) {
            $slug = substr($slug, 0, -1);
        }
        if ($c->hasPath($slug)) {
            return true;
        }
        foreach (array_keys($c->redirects()) as $old) {
            if ((string) $old === $slug) {
                return true;
            }
        }
        return false;
    }

    private function guardOutDir(string $dir): void
    {
        $segments = explode('/', $dir);
        $ok = !in_array('..', $segments, true) && !in_array('.', $segments, true)
            && ($dir === $this->twig->paths->preview()
                || (str_starts_with($dir, $this->twig->paths->public . '/releases/') && strlen($dir) > strlen($this->twig->paths->public . '/releases/')));
        if (!$ok || is_link($dir)) {
            throw new \LogicException("Refusing to render into $dir");
        }
    }

    /** Removes everything inside $dir; symlinks are removed, never followed. */
    private function emptyDir(string $dir): void
    {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create directory $dir");
            }
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::remove("$dir/$f");
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path) && (is_link($path) || file_exists($path))) {
                throw new \RuntimeException("Cannot remove $path");
            }
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::remove("$path/$f");
            }
        }
        if (!@rmdir($path)) {
            throw new \RuntimeException("Cannot remove $path");
        }
    }

    private static function writeAtomic(string $outDir, string $file, string $content): void
    {
        $path = "$outDir/$file";
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory $dir");
        }
        $tmp = "$dir/.render.tmp." . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $path");
        }
    }
}
