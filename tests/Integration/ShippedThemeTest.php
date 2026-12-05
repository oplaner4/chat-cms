<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Install\SeedContent;
use ChatCms\Render\RenderMode;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\VersionMeta;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ShippedThemeTest extends TestCase
{
    private const MEDIA = 'm_00112233aabb';
    private const X = '<i>x</i>';
    private const X_ESCAPED = '&lt;i&gt;x&lt;/i&gt;';

    private TempSite $site;
    private App $app;

    protected function setUp(): void
    {
        $this->site = TempSite::createFromShipped();
        $this->app = App::boot($this->site->paths, new Config('https://example.com', false, 20, []), new FixedClock('2026-12-03T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_shipped_schema_loads(): void
    {
        $schema = SchemaRegistry::fromFile(dirname(__DIR__, 2) . '/app/schema.php');
        self::assertSame(['hero', 'text', 'gallery', 'cta', 'columns'], $schema->blockTypes());
        self::assertSame('publisher', $schema->type('guidelines')->writeRole->value);
    }

    public function test_seed_content_is_valid_against_shipped_schema(): void
    {
        $schema = SchemaRegistry::fromFile(dirname(__DIR__, 2) . '/app/schema.php');
        $validator = new \ChatCms\Schema\ContentValidator($schema);
        $keys = [];
        foreach (SeedContent::entries() as $e) {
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

    public function test_shipped_templates_use_raw_only_after_markdown(): void
    {
        $root = dirname(__DIR__, 2) . '/app/templates';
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
        self::assertStringContainsString('<style>/*', $h);
        self::assertStringContainsString('.yarl__', $h, 'islands.css is inlined');
        self::assertSame(1, substr_count($h, '<style'));
    }

    public function test_gallery_without_resolvable_images_renders_no_island(): void
    {
        // The renderer refuses dangling media ids, so the block template is rendered with a media() that finds nothing.
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 2) . '/app/templates/blocks'), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addFunction(new \Twig\TwigFunction('media', static fn (mixed $id): ?array => null));
        $twig->addFunction(new \Twig\TwigFunction('island', static fn (): string => '<ISLAND>', ['is_safe' => ['html']]));
        $twig->addFunction(new \Twig\TwigFunction('end_island', static fn (): string => '</ISLAND>', ['is_safe' => ['html']]));

        $h = $twig->render('gallery.html.twig', ['block' => ['images' => ['m_ffffffffffff']]]);

        self::assertStringContainsString('block-gallery', $h);
        self::assertStringNotContainsString('ISLAND', $h);
        self::assertStringNotContainsString('<figure', $h);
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
