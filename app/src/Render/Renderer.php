<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Error\ContentInvalid;
use ChatCms\Error\RenderFailed;
use ChatCms\Media\MediaUrl;
use ChatCms\Paths;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;

final class Renderer
{
    private const array FIXED_PATHS = ['/404.html', '/sitemap.xml', '/robots.txt'];

    /**
     * @param list<RouteProvider> $providers
     * @param ?string $timezone PHP's default time zone while a render runs; null leaves it alone
     */
    public function __construct(
        private Paths $paths,
        private SchemaRegistry $schema,
        private ContentValidator $validator,
        private EntryStore $entries,
        private TwigFactory $twig,
        private array $providers,
        private string $baseUrl,
        private MediaUrl $urls,
        private ?string $timezone = null,
    ) {
    }

    /** @throws ContentInvalid @throws RenderFailed */
    public function render(Manifest $m, string $outDir, RenderMode $mode): RenderReport
    {
        if ($this->timezone === null) {
            return $this->renderNow($m, $outDir, $mode);
        }
        // Not Twig's own setTimezone(): Twig reads '2027-06-12' in PHP's default zone and then converts it, so the
        // day would shift wherever the two zones differ.
        $before = date_default_timezone_get();
        date_default_timezone_set($this->timezone);
        try {
            return $this->renderNow($m, $outDir, $mode);
        } finally {
            date_default_timezone_set($before);
        }
    }

    private function renderNow(Manifest $m, string $outDir, RenderMode $mode): RenderReport
    {
        $this->guardOutDir($outDir);
        $snapshot = ContentSnapshot::load($m, $this->entries, $this->schema, $this->validator, $this->urls);
        $twig = $this->twig->create($snapshot, $mode);

        /** @var array<string, string> $out file => content */
        $out = [];
        $problems = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->routes($snapshot, $twig, $mode, $this->baseUrl) as $route) {
                if (!self::isSafeRelative($route->file)) {
                    $problems[] = "$route->file: invalid output path";
                    continue;
                }
                try {
                    $out[$route->file] = ($route->render)();
                } catch (\Twig\Error\Error $e) {
                    $problems[] = "$route->file: " . $e->getMessage();
                }
            }
        }
        if ($problems === []) {
            $media = $snapshot->mediaUrls();
            foreach (array_keys($out) as $file) {
                if (str_starts_with($file, 'assets/')) {
                    $media['/' . $file] = true;
                }
            }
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
        $path = (string) preg_replace('/[?#].*$/s', '', $href);
        if ($this->urls->base !== '' && str_starts_with($path, $this->urls->base . '/media/')) {
            return isset($media[$path]);   // a based media link must be a file of a media entry, like a relative one
        }
        if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return true;   // not site-relative
        }
        $prefix = $mode->prefix();
        if ($prefix !== '' && ($path === $prefix || str_starts_with($path, "$prefix/"))) {
            $path = substr($path, strlen($prefix));
            $path = $path === '' ? '/' : $path;
            if (Links::isMedia($path)) {
                return false;   // media (/media/ and /_files/) is served from the site root only, never under the preview prefix
            }
        }
        // A relative /media/ link still resolves when the media base is set: the site answers it from the bucket.
        if (in_array($path, self::FIXED_PATHS, true) || isset($media[$path]) || isset($media[$this->urls->rewrite($path)])) {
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

    /**
     * Only {preview}, its temp sibling {data}/preview.tmp.{12 hex}, {public}/releases/r_NNNN or its temp sibling
     * {public}/releases/.r_NNNN.tmp.{12 hex}, with no symlink in the last two levels.
     */
    private function guardOutDir(string $dir): void
    {
        $releases = $this->paths->public . '/releases';
        $data = $this->paths->data;
        if ($dir === $this->paths->preview()) {
            $parent = dirname($dir);
        } elseif (dirname($dir) === $data && dirname($this->paths->preview()) === $data
            && preg_match('/^preview\.tmp\.[0-9a-f]{12}$/D', basename($dir)) === 1) {
            $parent = $data;
        } elseif (dirname($dir) === $releases && preg_match('/^(r_[0-9]{4,}|\.r_[0-9]{4,}\.tmp\.[0-9a-f]{12})$/D', basename($dir)) === 1) {
            $parent = $releases;
        } else {
            throw new \LogicException("Refusing to render into $dir");
        }
        if (is_link($dir) || is_link($parent)) {
            throw new \LogicException("Refusing to render into $dir: symlink in path");
        }
        if (file_exists($parent)) {
            $grand = realpath(dirname($parent));
            if ($grand === false || realpath($parent) !== $grand . '/' . basename($parent)) {
                throw new \LogicException("Refusing to render into $dir: $parent does not resolve to itself");
            }
        }
    }

    /** A route file must be a plain relative path: no empty, '.' or '..' segments, no leading '/'. */
    private static function isSafeRelative(string $file): bool
    {
        foreach (explode('/', $file) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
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
        if (!self::isSafeRelative($file)) {
            throw new \LogicException("Refusing to write $file");
        }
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
