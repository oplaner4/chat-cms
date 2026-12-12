<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Draft\DraftService;
use ChatCms\Error\ContentInvalid;
use ChatCms\Error\RenderFailed;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Render\RenderReport;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\VersionMeta;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class RendererTest extends TestCase
{
    private const MEDIA = 'm_0123456789ab';
    private const BASE = 'https://cdn.example.net/site-a';

    private TempSite $site;
    private DraftService $svc;
    private EntryStore $entries;
    private ManifestStore $manifests;
    private Renderer $renderer;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $validator = new ContentValidator($schema);
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->entries = new EntryStore($p);
        $this->manifests = new ManifestStore($p);
        $this->svc = new DraftService($schema, $validator, $this->entries, $this->manifests, new WriteLock($p), new AuditLog($p, $clock), $clock);
        $this->renderer = new Renderer($p, $schema, $validator, $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes()], 'https://example.com', new MediaUrl());

        $this->put('settings', 'settings', ['siteName' => 'Acme', 'menu' => [
            ['label' => 'Home', 'href' => '/'],
            ['label' => 'About', 'href' => '/about/'],
        ]]);
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'hero', 'title' => 'Welcome'],
            ['type' => 'text', 'body' => 'Hello **world**'],
            ['type' => 'cta', 'label' => 'Read more', 'href' => '/about/'],
        ]));
        $this->put('page', 'about', $this->page('about', 'About', [['type' => 'text', 'body' => 'About us']]));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_renders_pages_and_fixed_files(): void
    {
        $r = $this->renderer->render($this->manifest(), $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        self::assertSame(2, $r->pages);
        foreach (['index.html', 'about/index.html', '404.html', 'sitemap.xml', 'robots.txt', '.htaccess'] as $f) {
            self::assertFileExists("$out/$f");
        }
        self::assertStringContainsString('<loc>https://example.com/about/</loc>', file_get_contents("$out/sitemap.xml"));
        self::assertStringContainsString('<loc>https://example.com/</loc>', file_get_contents("$out/sitemap.xml"));
        self::assertSame("User-agent: *\nAllow: /\nSitemap: https://example.com/sitemap.xml", file_get_contents("$out/robots.txt"));
        self::assertStringNotContainsString('noindex', file_get_contents("$out/index.html"));
        self::assertStringContainsString('<strong>world</strong>', file_get_contents("$out/index.html"));
        self::assertStringContainsString('href="/about/"', file_get_contents("$out/index.html"));
    }

    public function test_template_edited_in_the_same_process_is_used(): void
    {
        $this->renderLive();
        $this->site->writeTemplate('blocks/text.html.twig', '<section class="text">NEWTPL {{ block.body|markdown }}</section>');
        self::assertStringContainsString('NEWTPL', file_get_contents($this->renderLive() . '/index.html'));
    }

    public function test_preview_prefixes_links_and_marks_noindex(): void
    {
        $this->renderer->render($this->manifest(), $out = $this->site->paths->preview(), RenderMode::Preview);
        $h = file_get_contents("$out/index.html");
        self::assertStringContainsString('href="/_preview/about/"', $h);
        self::assertStringContainsString('noindex', $h);
        self::assertFileExists("$out/404.html");
        self::assertFileDoesNotExist("$out/sitemap.xml");
        self::assertFileDoesNotExist("$out/robots.txt");
        self::assertFileDoesNotExist("$out/.htaccess");
    }

    public function test_hostile_content_is_inert(): void
    {
        $this->put('settings', 'settings', ['siteName' => '"><svg onload=alert(1)>', 'menu' => [['label' => '<b>x</b>', 'href' => '/about/']]]);
        $this->put('page', 'home', $this->page('', '<script>alert(1)</script>', [
            ['type' => 'hero', 'title' => '{{ 7*7 }}{% include "layout.html.twig" %}'],
            ['type' => 'text', 'body' => "<img src=x onerror=alert(1)> [x](javascript:alert(1))"],
        ]));
        $h = file_get_contents($this->renderLive() . '/index.html');
        foreach (['<script>alert', '<svg', 'onerror=alert(1)>', 'javascript:', '<b>x</b>'] as $bad) {
            self::assertStringNotContainsString($bad, $h);
        }
        self::assertStringContainsString('{{ 7*7 }}', $h);
        self::assertStringNotContainsString('49', $h);
        self::assertStringContainsString('&lt;script&gt;', $h);
    }

    public function test_broken_internal_link_fails_and_writes_nothing(): void
    {
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'cta', 'label' => 'Go', 'href' => '/nope/'],
            ['type' => 'cta', 'label' => 'Again', 'href' => '/nope/'],
        ]));
        try {
            $this->renderLive();
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertSame(['index.html: broken link /nope/'], $e->problems);
        }
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0001') . '/index.html');
    }

    public function test_preview_reports_broken_links_as_written_including_unknown_media(): void
    {
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'cta', 'label' => 'Go', 'href' => '/nope/'],
            ['type' => 'cta', 'label' => 'Pic', 'href' => '/media/missing.jpg'],
            ['type' => 'cta', 'label' => 'Ok', 'href' => '/about#team'],
        ]));
        try {
            $this->renderer->render($this->manifest(), $this->site->paths->preview(), RenderMode::Preview);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertSame(['index.html: broken link /_preview/nope/', 'index.html: broken link /media/missing.jpg'], $e->problems);
        }
    }

    public function test_preview_keeps_content_links_to_media_unprefixed(): void
    {
        $this->site->addMedia($this->manifests, self::MEDIA);
        $file = '/media/' . self::MEDIA . '.jpg';
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'text', 'body' => "[pdf]($file)"],
            ['type' => 'cta', 'label' => 'Pic', 'href' => $file],
        ]));
        $this->renderer->render($this->manifest(), $out = $this->site->paths->preview(), RenderMode::Preview);
        $h = file_get_contents("$out/index.html");
        self::assertSame(2, substr_count($h, 'href="' . $file . '"'));
        self::assertStringNotContainsString('/_preview/media', $h);
    }

    public function test_preview_prefixed_media_url_is_broken(): void
    {
        $this->site->addMedia($this->manifests, self::MEDIA);
        $this->site->writeTemplate('404.html.twig', '<img src="/_preview/media/' . self::MEDIA . '.jpg">');
        try {
            $this->renderer->render($this->manifest(), $this->site->paths->preview(), RenderMode::Preview);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertSame(['404.html: broken link /_preview/media/' . self::MEDIA . '.jpg'], $e->problems);
        }
    }

    public function test_traversal_slug_is_invalid_and_writes_nothing_outside(): void
    {
        $m = $this->manifest();
        $m->entries['page/evil'] = $this->entries->append('page', 'evil', $this->page('../../../escaped', 'E', []), new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        try {
            $this->renderer->render($m, $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertSame(['page/evil'], array_keys($e->byEntry));
            self::assertSame('/slug', $e->byEntry['page/evil'][0]->path);
        }
        self::assertFileDoesNotExist(dirname($this->site->paths->public) . '/escaped/index.html');
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0001') . '/index.html');
    }

    public function test_reserved_slug_is_invalid(): void
    {
        $m = $this->manifest();
        $m->entries['page/api'] = $this->entries->append('page', 'api', $this->page('mcp', 'M', []), new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        try {
            $this->renderer->render($m, $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertSame(['page/api'], array_keys($e->byEntry));
            self::assertSame('/slug', $e->byEntry['page/api'][0]->path);
        }
    }

    public function test_invalid_redirect_is_content_invalid(): void
    {
        $m = $this->manifest();
        $m->redirects = ['mcp' => 'about', 'ok' => '../x'];
        try {
            $this->renderer->render($m, $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertSame(['redirects'], array_keys($e->byEntry));
            self::assertSame(['/mcp', '/ok'], array_map(fn ($f) => $f->path, $e->byEntry['redirects']));
        }
    }

    public function test_redirect_shadowing_a_live_page_is_dropped(): void
    {
        $m = $this->manifest();
        $m->redirects = ['about' => '', 'old' => 'about'];
        $this->renderer->render($m, $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        $ht = file_get_contents("$out/.htaccess");
        self::assertStringNotContainsString(')?/about/', $ht);
        self::assertStringContainsString('RedirectMatch 301 ^(?:/releases/[^/]+)?/old/?$ /about/', $ht);
    }

    public function test_route_with_unsafe_file_name_fails_and_writes_nothing(): void
    {
        $evil = new class implements \ChatCms\Render\RouteProvider {
            public function routes(\ChatCms\Render\ContentSnapshot $c, \Twig\Environment $twig, RenderMode $mode, string $baseUrl): iterable
            {
                foreach (['../x.html', '/abs.html', 'a//b.html', './c.html', ''] as $f) {
                    yield new \ChatCms\Render\Route($f, static fn (): string => 'x');
                }
            }
        };
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $r = new Renderer($p, $schema, new ContentValidator($schema), $this->entries, new TwigFactory($p), [new PageRoutes(), $evil], 'https://example.com', new MediaUrl());
        try {
            $r->render($this->manifest(), $p->rendered('r_0001'), RenderMode::Live);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertSame(['../x.html: invalid output path', '/abs.html: invalid output path', 'a//b.html: invalid output path', './c.html: invalid output path', ': invalid output path'], $e->problems);
        }
        self::assertFileDoesNotExist($p->public . '/releases/x.html');
        self::assertFileDoesNotExist($p->rendered('r_0001') . '/index.html');
    }

    public function test_link_to_redirect_source_and_media_are_accepted(): void
    {
        $this->site->addMedia($this->manifests, self::MEDIA);
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'hero', 'title' => 'Hi', 'image' => self::MEDIA],
            ['type' => 'cta', 'label' => 'Old', 'href' => '/old/?x=1#top'],
            ['type' => 'cta', 'label' => 'Small', 'href' => '/media/' . self::MEDIA . '-480.jpg'],
        ]));
        $m = $this->manifest();
        $m->redirects['old'] = 'about';
        $r = $this->renderer->render($m, $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        self::assertSame(2, $r->pages);
        $h = file_get_contents("$out/index.html");
        self::assertStringContainsString('src="/media/' . self::MEDIA . '.jpg"', $h);
        self::assertStringContainsString('alt="A &quot;cat&quot;"', $h);
    }

    public function test_preview_does_not_prefix_media_urls(): void
    {
        $this->site->addMedia($this->manifests, self::MEDIA);
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'hero', 'title' => 'Hi', 'image' => self::MEDIA]]));
        $this->renderer->render($this->manifest(), $out = $this->site->paths->preview(), RenderMode::Preview);
        self::assertStringContainsString('src="/media/' . self::MEDIA . '.jpg"', file_get_contents("$out/index.html"));
    }

    public function test_invalid_content_lists_every_entry(): void
    {
        $m = $this->manifest();
        foreach (['home' => '', 'about' => 'about'] as $id => $slug) {
            $m->entries["page/$id"] = $this->entries->append('page', $id, ['slug' => $slug, 'description' => 'D', 'blocks' => []], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        }
        try {
            $this->renderer->render($m, $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected ContentInvalid');
        } catch (ContentInvalid $e) {
            self::assertSame(['page/about', 'page/home'], array_keys($e->byEntry));
            self::assertSame('/title', $e->byEntry['page/home'][0]->path);
        }
    }

    public function test_template_error_becomes_render_failed(): void
    {
        $this->site->writeTemplate('blocks/hero.html.twig', '{{ block.missing_field }}');
        try {
            $this->renderLive();
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringStartsWith('index.html: ', $e->problems[0]);
        }
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0001') . '/index.html');
    }

    public function test_redirects_written_to_htaccess(): void
    {
        $m = $this->manifest();
        $m->redirects = ['old' => 'about', 'x/y' => ''];
        $this->renderer->render($m, $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        $ht = file_get_contents("$out/.htaccess");
        self::assertStringContainsString('RedirectMatch 301 ^(?:/releases/[^/]+)?/old/?$ /about/', $ht);
        self::assertStringContainsString('RedirectMatch 301 ^(?:/releases/[^/]+)?/x/y/?$ /', $ht);
        self::assertStringContainsString('ErrorDocument 404 /404.html', $ht);
    }

    public function test_numeric_redirect_source_is_accepted(): void
    {
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'cta', 'label' => 'Y', 'href' => '/2024/']]));
        $m = $this->manifest();
        $m->redirects = ['2024' => 'about'];   // PHP turns the key into int 2024
        $out = $this->site->paths->rendered('r_0001');
        $this->renderer->render($m, $out, RenderMode::Live);
        self::assertStringContainsString('RedirectMatch 301 ^(?:/releases/[^/]+)?/2024/?$ /about/', file_get_contents("$out/.htaccess"));
    }

    public function test_refuses_output_outside_site_folders(): void
    {
        $this->expectException(\LogicException::class);
        $this->renderer->render($this->manifest(), sys_get_temp_dir() . '/elsewhere', RenderMode::Live);
    }

    public function test_refuses_dot_dot_escape(): void
    {
        $this->expectException(\LogicException::class);
        $this->renderer->render($this->manifest(), $this->site->paths->public . '/releases/../evil', RenderMode::Live);
    }

    public function test_refuses_bad_release_folders_and_touches_nothing(): void
    {
        $releases = $this->site->paths->public . '/releases';
        mkdir("$releases/r_0009", 0777, true);
        file_put_contents("$releases/r_0009/keep.html", 'x');
        foreach (["$releases//", "$releases/", $releases, "$releases/x/y", "$releases/r_0001/sub", "$releases/foo", "$releases/r_01", $this->site->paths->preview() . '/sub'] as $dir) {
            try {
                $this->renderer->render($this->manifest(), $dir, RenderMode::Live);
                self::fail("accepted $dir");
            } catch (\LogicException) {
            }
        }
        self::assertFileExists("$releases/r_0009/keep.html");
    }

    public function test_accepts_exact_temp_siblings_for_preview_and_releases(): void
    {
        $preview = $this->site->paths->data . '/preview.tmp.0123456789ab';
        $release = $this->site->paths->public . '/releases/.r_0007.tmp.abcdef012345';
        foreach ([$preview, $release] as $dir) {
            $this->renderer->render($this->manifest(), $dir, $dir === $preview ? RenderMode::Preview : RenderMode::Live);
            self::assertFileExists("$dir/index.html");
        }
    }

    public function test_refuses_temp_siblings_with_wrong_shape_or_symlinks(): void
    {
        $data = $this->site->paths->data;
        $releases = $this->site->paths->public . '/releases';
        mkdir($releases, 0777, true);
        $elsewhere = "$data/elsewhere";
        mkdir($elsewhere, 0777, true);
        symlink($elsewhere, "$data/preview.tmp.aaaaaaaaaaaa");
        $bad = [
            "$data/preview.tmp.0123", "$data/preview.tmp.0123456789AB", "$data/preview.tmp.0123456789abc", "$data/xpreview.tmp.0123456789ab",
            "$data/sub/preview.tmp.0123456789ab", "$releases/preview.tmp.0123456789ab", "$data/.r_0001.tmp.0123456789ab",
            "$releases/.r_01.tmp.0123456789ab", "$releases/r_0001.tmp.0123456789ab", "$releases/.r_0001.tmp.0123456789ab/x",
        ];
        foreach ([...$bad, "$data/preview.tmp.aaaaaaaaaaaa"] as $dir) {
            try {
                $this->renderer->render($this->manifest(), $dir, RenderMode::Preview);
                self::fail("accepted $dir");
            } catch (\LogicException) {
            }
        }
        foreach ($bad as $dir) {
            self::assertFileDoesNotExist($dir);
        }
        self::assertSame([], array_values(array_diff(scandir($elsewhere), ['.', '..'])));
    }

    public function test_refuses_symlinked_releases_folder(): void
    {
        $elsewhere = $this->site->paths->data . '/elsewhere';
        mkdir($elsewhere, 0777, true);
        symlink($elsewhere, $this->site->paths->public . '/releases');
        try {
            $this->renderer->render($this->manifest(), $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected LogicException');
        } catch (\LogicException) {
        }
        self::assertDirectoryDoesNotExist("$elsewhere/r_0001");
    }

    public function test_refuses_symlinked_output_folder(): void
    {
        $elsewhere = $this->site->paths->data . '/elsewhere';
        mkdir($elsewhere, 0777, true);
        mkdir($this->site->paths->public . '/releases', 0777, true);
        symlink($elsewhere, $this->site->paths->rendered('r_0001'));
        $this->expectException(\LogicException::class);
        $this->renderer->render($this->manifest(), $this->site->paths->rendered('r_0001'), RenderMode::Live);
    }

    public function test_rerender_into_same_folder_removes_stale_files(): void
    {
        $out = $this->site->paths->rendered('r_0001');
        $m = $this->manifest();
        $this->renderer->render($m, $out, RenderMode::Live);
        self::assertFileExists("$out/about/index.html");
        unset($m->entries['page/about']);
        $m->redirects['about'] = '';
        $this->renderer->render($m, $out, RenderMode::Live);
        self::assertFileDoesNotExist("$out/about/index.html");
        self::assertFileExists("$out/index.html");
    }

    public function test_emptying_output_does_not_follow_symlinks(): void
    {
        $out = $this->site->paths->rendered('r_0001');
        $outside = $this->site->paths->data . '/keep';
        mkdir($outside, 0777, true);
        file_put_contents("$outside/precious.txt", 'x');
        mkdir($out, 0777, true);
        symlink($outside, "$out/link");
        $this->renderer->render($this->manifest(), $out, RenderMode::Live);
        self::assertFileExists("$outside/precious.txt");
        self::assertFalse(is_link("$out/link"));
    }

    public function test_media_function_gives_based_urls_and_variants(): void
    {
        $this->putFolderMedia();
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'hero', 'title' => 'Hi', 'image' => self::MEDIA]]));
        $this->basedRenderer()->render($this->manifest(), $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        $h = file_get_contents("$out/index.html");
        self::assertStringContainsString('src="' . self::BASE . '/media/' . self::MEDIA . '/original.jpg"', $h);
        self::assertStringContainsString('srcset="' . self::BASE . '/media/' . self::MEDIA . '/480.jpg 480w"', $h);
    }

    public function test_hand_written_media_link_is_rewritten_in_markdown(): void
    {
        $this->putFolderMedia();
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'text', 'body' => '[pic](/media/' . self::MEDIA . '/original.jpg?v=1#x)']]));
        $this->basedRenderer()->render($this->manifest(), $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        self::assertStringContainsString('<a href="' . self::BASE . '/media/' . self::MEDIA . '/original.jpg?v=1#x">pic</a>', file_get_contents("$out/index.html"));
    }

    public function test_url_function_rewrites_a_media_path(): void
    {
        $this->putFolderMedia();
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'cta', 'label' => 'Small', 'href' => '/media/' . self::MEDIA . '/480.jpg']]));
        $this->basedRenderer()->render($this->manifest(), $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        self::assertStringContainsString('href="' . self::BASE . '/media/' . self::MEDIA . '/480.jpg"', file_get_contents("$out/index.html"));
    }

    public function test_listed_download_stays_relative(): void
    {
        $id = 'm_00000000000f';
        $this->svc->putMedia(null, $id, [
            'file' => "$id/a.ifc", 'store' => 'private', 'variants' => [], 'mime' => 'application/octet-stream',
            'bytes' => 8, 'sha256' => str_repeat('b', 64), 'alt' => '',
        ], null, 'media.add');
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'text', 'body' => "[model](/_files/$id/a.ifc)"],
            ['type' => 'cta', 'label' => 'Model', 'href' => "/_files/$id/a.ifc"],
        ]));
        $this->basedRenderer()->render($this->manifest(), $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
        $h = file_get_contents("$out/index.html");
        self::assertSame(2, substr_count($h, "href=\"/_files/$id/a.ifc\""));
        self::assertStringNotContainsString(self::BASE, $h);
    }

    public function test_based_link_to_unknown_media_is_a_broken_link(): void
    {
        $this->putFolderMedia();
        $this->put('page', 'home', $this->page('', 'Home', [['type' => 'text', 'body' => '[gone](/media/m_999999999999/x.jpg)']]));
        try {
            $this->basedRenderer()->render($this->manifest(), $this->site->paths->rendered('r_0001'), RenderMode::Live);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertSame(['index.html: broken link ' . self::BASE . '/media/m_999999999999/x.jpg'], $e->problems);
        }
    }

    public function test_preview_does_not_prefix_a_based_media_link(): void
    {
        $this->putFolderMedia();
        $file = '/media/' . self::MEDIA . '/original.jpg';
        $this->put('page', 'home', $this->page('', 'Home', [
            ['type' => 'text', 'body' => "[pic]($file)"],
            ['type' => 'cta', 'label' => 'Pic', 'href' => $file],
        ]));
        $this->basedRenderer()->render($this->manifest(), $out = $this->site->paths->preview(), RenderMode::Preview);
        $h = file_get_contents("$out/index.html");
        self::assertSame(2, substr_count($h, 'href="' . self::BASE . $file . '"'));
        self::assertStringNotContainsString('/_preview/http', $h);
        self::assertStringContainsString('href="/_preview/about/"', $h);
    }

    private function basedRenderer(): Renderer
    {
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        return new Renderer($p, $schema, new ContentValidator($schema), $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes()], 'https://example.com', new MediaUrl(self::BASE));
    }

    /** A media entry laid out as uploads are today: <id>/original.jpg and <id>/480.jpg. */
    private function putFolderMedia(): void
    {
        $id = self::MEDIA;
        $this->svc->putMedia(null, $id, [
            'file' => "$id/original.jpg", 'variants' => [480 => "$id/480.jpg"], 'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800,
            'bytes' => 1234, 'sha256' => str_repeat('a', 64), 'alt' => 'A cat',
        ], null, 'media.add');
    }

    private function renderLive(bool $returnReport = false): string|RenderReport
    {
        $out = $this->site->paths->rendered('r_0001');
        $r = $this->renderer->render($this->manifest(), $out, RenderMode::Live);
        return $returnReport ? $r : $out;
    }

    private function manifest(): Manifest
    {
        $m = $this->manifests->draft();
        $m->id = 'r_0001';
        return $m;
    }

    /** @param list<array<string, mixed>> $blocks */
    private function page(string $slug, string $title, array $blocks): array
    {
        return ['slug' => $slug, 'title' => $title, 'description' => 'D', 'blocks' => $blocks];
    }

    private function put(string $type, string $id, array $data): void
    {
        $this->svc->save(Actors::editor(), $type, $id, $data, $this->manifests->draft()->version($type, $id));
    }

    public function test_release_htaccess_has_live_headers(): void
    {
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $validator = new ContentValidator($schema);
        $renderer = new Renderer($p, $schema, $validator, $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes(['https://cdn.example'])], 'https://example.com', new MediaUrl());
        $m = $this->manifest();
        $m->redirects = ['old' => 'about'];
        $renderer->render($m, $out = $p->rendered('r_0002'), RenderMode::Live);
        $ht = file_get_contents("$out/.htaccess");
        self::assertStringContainsString('<IfModule mod_headers.c>', $ht);
        self::assertStringContainsString("default-src 'self' https://cdn.example; script-src 'self'; img-src 'self' data: https://cdn.example; style-src 'self' 'unsafe-inline' https://cdn.example; frame-ancestors 'none'; base-uri 'self'; form-action 'self'", $ht);
        self::assertStringContainsString('Header always set X-Content-Type-Options "nosniff"', $ht);
        self::assertStringContainsString('Header always set Referrer-Policy "strict-origin-when-cross-origin"', $ht);
        self::assertStringContainsString('Header always set X-Frame-Options "DENY"', $ht);
        self::assertStringContainsString('ErrorDocument 404 /404.html', $ht);
        self::assertStringContainsString('RedirectMatch 301 ^(?:/releases/[^/]+)?/old/?$ /about/', $ht);
        self::assertStringNotContainsString('Strict-Transport-Security', $ht);

        // Without configured origins the policy is the plain one.
        $renderer = new Renderer($p, $schema, $validator, $this->entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes()], 'https://example.com', new MediaUrl());
        $renderer->render($m, $out2 = $p->rendered('r_0003'), RenderMode::Live);
        self::assertStringContainsString("default-src 'self'; script-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors", file_get_contents("$out2/.htaccess"));
    }
}
