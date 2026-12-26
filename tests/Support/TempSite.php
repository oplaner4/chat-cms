<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Fs;
use ChatCms\Media\MediaUrl;
use ChatCms\Media\S3\Bucket;
use ChatCms\Paths;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Render\RouteProvider;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\Kind;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\VersionMeta;

final class TempSite
{
    private function __construct(public Paths $paths, private string $root)
    {
    }

    public static function create(): self
    {
        $root = sys_get_temp_dir() . '/chatcms-' . bin2hex(random_bytes(8));
        foreach (['app', 'data', 'public_html'] as $d) {
            mkdir("$root/$d", 0777, true);
        }
        self::copyTree(__DIR__ . '/../fixtures/site', "$root/app");
        return new self(new Paths("$root/app", "$root/data", "$root/public_html"), $root);
    }

    /**
     * Like create(), but with the demo site frozen in tests/fixtures/demo/ (schema.php, seed.php and templates/ with
     * the built site.css and islands bundle): a seeded site for the core tests, whatever site the fork ships in app/.
     */
    public static function createDemo(): self
    {
        return self::createFrom(dirname(__DIR__) . '/fixtures/demo');
    }

    /** Like createDemo(), but with the fork's own app/schema.php, app/seed.php and app/templates/ (the Shipped* tests). */
    public static function createFromShipped(): self
    {
        return self::createFrom(dirname(__DIR__, 2) . '/app');
    }

    private static function createFrom(string $app): self
    {
        $root = sys_get_temp_dir() . '/chatcms-' . bin2hex(random_bytes(8));
        foreach (['app/templates', 'data', 'public_html'] as $d) {
            mkdir("$root/$d", 0777, true);
        }
        copy("$app/schema.php", "$root/app/schema.php");
        copy("$app/seed.php", "$root/app/seed.php");
        self::copyTree("$app/templates", "$root/app/templates");
        return new self(new Paths("$root/app", "$root/data", "$root/public_html"), $root);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function writeSchema(array $schema): void
    {
        file_put_contents($this->paths->schemaFile(), '<?php return ' . var_export($schema, true) . ';');
    }

    public function writeTemplate(string $rel, string $twig): void
    {
        $file = $this->paths->templates() . '/' . $rel;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $twig);
    }

    /**
     * The app on this site, with the clock fixed at 2026-12-03T10:00:00Z: by default for https://example.com, with no
     * users; `$bucket` stands in for the bucket of `$config`'s media.storage, `$privateBucket` for its private_bucket.
     */
    public function boot(?Config $config = null, ?Bucket $bucket = null, ?Bucket $privateBucket = null): App
    {
        return App::boot($this->paths, $config ?? new Config('https://example.com', false, 20, []), new FixedClock('2026-12-03T10:00:00Z'), null, $bucket, $privateBucket);
    }

    /**
     * Adds the JPEG media entry $id (1200x800, a 480w variant, alt 'A "cat"') to the draft. The image files are not
     * written.
     */
    public function addMedia(ManifestStore $manifests, string $id): void
    {
        $v = (new EntryStore($this->paths))->append('media', $id, [
            'file' => $id . '.jpg',
            'variants' => [480 => $id . '-480.jpg'],
            'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800, 'bytes' => 1234,
            'sha256' => str_repeat('a', 64), 'alt' => 'A "cat"', 'caption' => '', 'hidden' => false,
        ], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        $d = $manifests->draft();
        $d->entries['media/' . $id] = $v;
        $d->revision++;
        $manifests->saveDraft($d);
    }

    /**
     * Puts a sample entry of every page and collection type in the draft, all at once: entries that need each other
     * cannot be saved one by one. The next publish validates them.
     *
     * @return list<string> the slugs of the sample pages
     */
    public function addSamples(App $app, SampleContent $sample): array
    {
        $slugs = [];
        $d = $app->manifests->draft();
        foreach ($app->schema->types() as $type) {
            if (!in_array($type->kind, [Kind::Page, Kind::Collection], true)) {
                continue;
            }
            $id = SampleContent::id($type->name);
            $data = $sample->entry($type->name);
            if ($type->kind === Kind::Page) {
                $data = ['slug' => $id] + $data;
                $slugs[] = $id;
            }
            $d->entries["$type->name/$id"] = $app->entries->append($type->name, $id, $data, new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        }
        $d->revision++;
        $app->manifests->saveDraft($d);
        return $slugs;
    }

    /**
     * Writes $twig as templates/404.html.twig and renders an empty manifest with the page and fixed routes (and
     * $routes): into release r_0001 when live, else into the preview. Returns the output folder.
     *
     * @param list<RouteProvider> $routes
     */
    public function render404(string $twig, RenderMode $mode = RenderMode::Live, array $routes = []): string
    {
        $p = $this->paths;
        $this->writeTemplate('404.html.twig', $twig);
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $renderer = new Renderer($p, $schema, new ContentValidator($schema), new EntryStore($p), new TwigFactory($p), [new PageRoutes(), new FixedRoutes(), ...$routes], 'https://example.com', new MediaUrl());
        $out = $mode === RenderMode::Live ? $p->rendered('r_0001') : $p->preview();
        $renderer->render(new Manifest(), $out, $mode);
        return $out;
    }

    public function destroy(): void
    {
        Fs::removeTree($this->root);
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($from)) {
            return;
        }
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f")
                ? (is_dir("$to/$f") || mkdir("$to/$f", 0777, true)) && self::copyTree("$from/$f", "$to/$f")
                : copy("$from/$f", "$to/$f");
        }
    }
}
