<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Install\SeedFile;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\RenderMode;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\VersionMeta;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/**
 * The demo theme chat-cms ships, frozen in tests/fixtures/demo/: its blocks, seed, templates, lightbox island and
 * preview bar. A fork's own site in app/ is checked by ShippedThemeTest instead, which works for any theme.
 */
final class DemoThemeTest extends TestCase
{
    private const DEMO = __DIR__ . '/../fixtures/demo';
    private const MEDIA = 'm_00112233aabb';
    private const X = '<i>x</i>';
    private const X_ESCAPED = '&lt;i&gt;x&lt;/i&gt;';

    private TempSite $site;
    private App $app;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $this->app = App::boot($this->site->paths, new Config('https://example.com', false, 20, []), new FixedClock('2026-12-03T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_demo_schema_loads(): void
    {
        $schema = SchemaRegistry::fromFile(self::DEMO . '/schema.php');
        self::assertSame(['hero', 'text', 'gallery', 'cta', 'columns'], $schema->blockTypes());
        self::assertSame('publisher', $schema->type('guidelines')->writeRole->value);
    }

    public function test_demo_seed_is_valid_against_demo_schema(): void
    {
        $schema = SchemaRegistry::fromFile(self::DEMO . '/schema.php');
        $validator = new \ChatCms\Schema\ContentValidator($schema);
        $keys = [];
        foreach (SeedFile::load(self::DEMO . '/seed.php') as $e) {
            self::assertSame([], $validator->validate($e['type'], $e['data'], static fn (): bool => false), "{$e['type']}/{$e['id']}");
            $keys[] = "{$e['type']}/{$e['id']}";
        }
        self::assertSame(['settings/settings', 'guidelines/guidelines', 'page/home', 'page/about'], $keys);
    }

    public function test_every_block_type_renders_and_escapes(): void
    {
        $this->app->installer->install();
        $this->addMedia();
        $x = self::X;
        $this->app->draft->save(Actors::publisher(), 'page', 'all', [
            'slug' => 'all', 'title' => $x, 'description' => $x,
            'blocks' => [
                ['type' => 'hero', 'title' => $x, 'subtitle' => $x, 'image' => self::MEDIA],
                ['type' => 'text', 'body' => "**b** $x"],
                ['type' => 'gallery', 'images' => [self::MEDIA]],
                ['type' => 'cta', 'label' => $x, 'href' => '/about/'],
                ['type' => 'columns', 'columns' => [['heading' => $x, 'body' => '**b**'], ['body' => '**b**']]],
            ],
        ], null);
        $m = $this->app->releases->publish(Actors::publisher(), 'All blocks', $this->app->manifests->draft()->revision);

        $h = (string) file_get_contents($this->site->paths->rendered($m->id) . '/all/index.html');
        self::assertStringNotContainsString(self::X, $h);
        self::assertStringContainsString(self::X_ESCAPED, $h);
        self::assertStringContainsString('<strong>b</strong>', $h);
        self::assertSame(1, substr_count($h, '<h1'), 'exactly one h1 per page');
        self::assertStringContainsString('src="/media/' . self::MEDIA . '.jpg"', $h);
        self::assertStringContainsString('/media/' . self::MEDIA . '-480.jpg 480w', $h);
        self::assertStringContainsString('alt="A &quot;cat&quot;"', $h);
        foreach (['hero', 'text', 'gallery', 'cta', 'columns'] as $block) {
            self::assertStringContainsString('block-' . $block, $h);
        }
    }

    public function test_demo_templates_use_raw_only_after_markdown(): void
    {
        $root = self::DEMO . '/templates';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $f) {
            $count++;
            if (!str_ends_with((string) $f, '.twig')) {
                continue;
            }
            $src = (string) file_get_contents((string) $f);
            preg_match_all('/\{\{[^}]*\|\s*raw[^}]*\}\}/', $src, $m);
            foreach ($m[0] as $expr) {
                self::assertMatchesRegularExpression('/\|\s*markdown\s*\|\s*raw\s*\}\}$/', $expr, (string) $f);
            }
            self::assertStringNotContainsString('autoescape false', $src, (string) $f);
        }
        self::assertSame(12, $count, 'eight Twig templates, components/button.html.twig, site.css, islands.js and islands.css');
    }

    public function test_layout_has_no_external_requests_or_scripts(): void
    {
        $this->app->installer->install();
        $h = (string) file_get_contents($this->site->paths->rendered('r_0001') . '/index.html');
        self::assertStringNotContainsString('<script', $h, 'a page without an island links no script');
        self::assertStringNotContainsString('rel="stylesheet"', $h, 'a page without an island links no island stylesheet');
        self::assertStringNotContainsString('data-island', $h);
        self::assertDoesNotMatchRegularExpression('#(src|href)="https?://#', $h);
        self::assertDoesNotMatchRegularExpression('#(src|href)="//#', $h);
        self::assertStringNotContainsString('@import', $h);
        self::assertSame(1, substr_count($h, '<style'));
        self::assertStringContainsString('<main id="content"', $h);
        self::assertStringContainsString('href="#content"', $h);
        self::assertMatchesRegularExpression('/prefers-color-scheme:\s*dark/', $h);
        self::assertStringContainsString('chat-cms-styles', $h);
        self::assertStringContainsString('.prose', $h);
    }

    public function test_gallery_is_wrapped_in_a_lightbox_island(): void
    {
        $this->app->installer->install();
        $this->addMedia();
        $this->publishGallery('g', [self::MEDIA]);

        $h = (string) file_get_contents($this->site->paths->rendered('r_0002') . '/g/index.html');
        self::assertMatchesRegularExpression('#<div data-island="Lightbox" data-island-id="i1">\s*<section class="block block-gallery#', $h);
        self::assertMatchesRegularExpression('#</section>\s*</div><script type="application/json" id="i1">#', $h);
        self::assertStringContainsString('"url":"\\/media\\/' . self::MEDIA . '.jpg"', $h, 'the data element holds the image URL');
        self::assertStringContainsString('src="/media/' . self::MEDIA . '.jpg"', $h);

        preg_match_all('#<script\b[^>]*>#', $h, $tags);
        $module = [];
        $data = [];
        foreach ($tags[0] as $tag) {
            if (str_contains($tag, 'type="application/json"')) {
                $data[] = $tag;
            } else {
                $module[] = $tag;
            }
        }
        self::assertCount(1, $data);
        self::assertCount(1, $module, 'no other inline script');
        self::assertMatchesRegularExpression('#^<script type="module" src="/assets/islands-[0-9a-f]{16}\.js">$#', $module[0]);
        self::assertSame(1, substr_count($h, '<style'), 'islands.css is a linked asset, not inlined');
        self::assertSame(1, preg_match_all('#<link rel="stylesheet" href="(/assets/islands-[0-9a-f]{16}\.css)">#', $h, $links));
        self::assertSame(1, substr_count($h, '<link'), 'no other link element');
        self::assertFileExists($this->site->paths->rendered('r_0002') . $links[1][0], 'the linked stylesheet is in the release');
    }

    public function test_gallery_without_resolvable_images_renders_no_island(): void
    {
        // The renderer refuses dangling media ids, so the block template is rendered with the production Twig
        // environment over a snapshot in which media() finds nothing.
        $h = $this->renderGallery([], ['m_ffffffffffff']);

        self::assertStringContainsString('block-gallery', $h);
        self::assertStringNotContainsString('data-island', $h);
        self::assertStringNotContainsString('<figure', $h);
    }

    public function test_gallery_with_a_dropped_middle_image_passes_a_json_list(): void
    {
        $h = $this->renderGallery(['m_000000000001', 'm_000000000003'], ['m_000000000001', 'm_000000000002', 'm_000000000003']);

        self::assertSame(2, substr_count($h, '<figure'));
        self::assertSame(1, preg_match('#<script type="application/json" id="i1">(.*?)</script>#s', $h, $m));
        $props = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue(array_is_list($props['images']), 'images must be a JSON array, not an object keyed by position');
        self::assertCount(2, $props['images']);
        self::assertSame('/media/m_000000000003.jpg', $props['images'][1]['url']);
    }

    /**
     * Renders the demo gallery block with the production Twig environment.
     *
     * @param list<string> $existing media ids the snapshot knows
     * @param list<string> $ids the gallery's image ids
     */
    private function renderGallery(array $existing, array $ids): string
    {
        $paths = $this->site->paths;
        $store = new EntryStore($paths);
        $manifest = new Manifest();
        foreach ($existing as $id) {
            $manifest->entries['media/' . $id] = $store->append('media', $id, [
                'file' => $id . '.jpg', 'variants' => [], 'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800,
                'bytes' => 1234, 'sha256' => str_repeat('a', 64), 'alt' => 'x', 'caption' => '', 'hidden' => false,
            ], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        }
        $schema = SchemaRegistry::fromFile($paths->schemaFile());
        $snapshot = ContentSnapshot::load($manifest, $store, $schema, new ContentValidator($schema));
        $twig = (new TwigFactory($paths))->create($snapshot, RenderMode::Live);

        return $twig->render('blocks/gallery.html.twig', ['block' => ['images' => $ids]]);
    }

    /** @param list<string> $images */
    private function publishGallery(string $slug, array $images): void
    {
        $this->app->draft->save(Actors::publisher(), 'page', $slug, [
            'slug' => $slug, 'title' => 'G', 'description' => 'G',
            'blocks' => [['type' => 'gallery', 'images' => $images]],
        ], null);
        $this->app->releases->publish(Actors::publisher(), 'Gallery', $this->app->manifests->draft()->revision);
    }

    public function test_preview_shows_the_preview_bar(): void
    {
        $this->app->installer->install();
        $this->app->preview->render();
        $h = (string) file_get_contents($this->site->paths->preview() . '/index.html');
        self::assertMatchesRegularExpression('/class="preview-bar[ "]/', $h);
        self::assertStringContainsString('noindex', $h);
        $live = (string) file_get_contents($this->site->paths->rendered('r_0001') . '/index.html');
        self::assertStringNotContainsString('preview-bar', $live);
        self::assertSame(RenderMode::Preview->prefix(), '/_preview');
        self::assertStringContainsString('href="/_preview/about/"', $h);
    }

    private function addMedia(): void
    {
        $v = (new EntryStore($this->site->paths))->append('media', self::MEDIA, [
            'file' => self::MEDIA . '.jpg',
            'variants' => [480 => self::MEDIA . '-480.jpg'],
            'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800, 'bytes' => 1234,
            'sha256' => str_repeat('a', 64), 'alt' => 'A "cat"', 'caption' => '', 'hidden' => false,
        ], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        $d = $this->app->manifests->draft();
        $d->entries['media/' . self::MEDIA] = $v;
        $d->revision++;
        $this->app->manifests->saveDraft($d);
    }
}
