<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Error\RenderFailed;
use ChatCms\Render\AssetRoutes;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class AssetRoutesTest extends TestCase
{
    private const string BUNDLE = "/*! test bundle */\nconsole.log('islands');\n";
    private const string STYLES = "/*! test styles */\n.demo{color:red}\n";

    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_live_render_emits_bundle_and_cache_rule(): void
    {
        $this->writeBundle();
        $out = $this->render('<p>x</p>', RenderMode::Live);

        self::assertSame(self::BUNDLE, file_get_contents("$out/" . $this->bundleFile()));
        self::assertSame(self::STYLES, file_get_contents("$out/" . $this->stylesFile()));
        $htaccess = (string) file_get_contents("$out/assets/.htaccess");
        self::assertStringContainsString('Header set Cache-Control "public, max-age=31536000, immutable"', $htaccess);
        self::assertStringNotContainsString('always', $htaccess, 'error responses must not be cached immutable');
    }

    public function test_page_with_island_links_bundle_and_renders(): void
    {
        $this->writeBundle();
        $out = $this->render("{{ island('Demo') }}{{ end_island() }}{{ islands_script() }}", RenderMode::Live);

        self::assertStringContainsString(
            '<link rel="stylesheet" href="/' . $this->stylesFile() . '"><script type="module" src="/' . $this->bundleFile() . '"></script>',
            (string) file_get_contents("$out/404.html"),
        );
    }

    public function test_page_without_island_links_neither_script_nor_stylesheet(): void
    {
        $this->writeBundle();
        $out = $this->render('<p>x</p>[{{ islands_script() }}]', RenderMode::Live);

        self::assertStringContainsString('<p>x</p>[]', (string) file_get_contents("$out/404.html"));
    }

    public function test_without_stylesheet_only_the_script_is_linked(): void
    {
        $this->site->writeTemplate('islands.js', self::BUNDLE);
        $out = $this->render("{{ island('Demo') }}{{ end_island() }}{{ islands_script() }}", RenderMode::Live);

        $html = (string) file_get_contents("$out/404.html");
        self::assertStringNotContainsString('<link', $html);
        self::assertStringContainsString('<script type="module" src="/' . $this->bundleFile() . '">', $html);
        self::assertFileDoesNotExist("$out/" . $this->stylesFile());
    }

    public function test_preview_prefixes_script_but_not_media(): void
    {
        $this->writeBundle();
        $out = $this->render(
            "{{ island('Demo', {src: '/media/a.jpg'}) }}{{ end_island() }}{{ islands_script() }}",
            RenderMode::Preview,
        );

        $html = (string) file_get_contents("$out/404.html");
        self::assertStringContainsString(
            '<script type="module" src="' . RenderMode::Preview->prefix() . '/' . $this->bundleFile() . '"></script>',
            $html,
        );
        self::assertStringContainsString(
            '<link rel="stylesheet" href="' . RenderMode::Preview->prefix() . '/' . $this->stylesFile() . '">',
            $html,
        );
        self::assertStringContainsString('\/media\/a.jpg', $html);
        self::assertFileExists("$out/" . $this->stylesFile());
        self::assertFileExists("$out/" . $this->bundleFile());
        self::assertFileDoesNotExist("$out/assets/.htaccess");
    }

    public function test_without_bundle_no_asset_no_script(): void
    {
        $out = $this->render("{{ island('Demo') }}{{ end_island() }}[{{ islands_script() }}]", RenderMode::Live);

        self::assertDirectoryDoesNotExist("$out/assets");
        self::assertStringContainsString('[]', (string) file_get_contents("$out/404.html"));
    }

    public function test_other_asset_paths_are_broken_links(): void
    {
        $this->writeBundle();
        try {
            $this->render('<img src="/assets/other.png">', RenderMode::Live);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('/assets/other.png', $e->getMessage());
        }
    }

    public function test_the_stylesheet_asset_passes_the_broken_link_check(): void
    {
        $this->writeBundle();
        $out = $this->render('<link rel="stylesheet" href="/' . $this->stylesFile() . '">', RenderMode::Live);

        self::assertFileExists("$out/" . $this->stylesFile());
    }

    private function writeBundle(): void
    {
        $this->site->writeTemplate('islands.js', self::BUNDLE);
        $this->site->writeTemplate('islands.css', self::STYLES);
    }

    private function bundleFile(): string
    {
        return 'assets/islands-' . substr(hash('sha256', self::BUNDLE), 0, 16) . '.js';
    }

    private function stylesFile(): string
    {
        return 'assets/islands-' . substr(hash('sha256', self::STYLES), 0, 16) . '.css';
    }

    private function render(string $twig, RenderMode $mode): string
    {
        $p = $this->site->paths;
        $this->site->writeTemplate('404.html.twig', $twig);
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $renderer = new Renderer($p, $schema, new ContentValidator($schema), new EntryStore($p), new TwigFactory($p), [new PageRoutes(), new FixedRoutes(), new AssetRoutes($p)], 'https://example.com');
        $out = $mode === RenderMode::Live ? $p->rendered('r_0001') : $p->preview();
        $renderer->render(new Manifest(), $out, $mode);
        return $out;
    }
}
