<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Error\RenderFailed;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\Islands;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Error\RuntimeError;

final class IslandsTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_island_wraps_markup_and_emits_props(): void
    {
        $html = $this->render("{{ island('Demo', {a: 1}) }}<p>x</p>{{ end_island() }}");
        self::assertStringContainsString(
            '<div data-island="Demo" data-island-id="i1"><p>x</p></div><script type="application/json" id="i1">{"a":1}</script>',
            $html,
        );
    }

    public function test_props_cannot_end_the_data_element(): void
    {
        $original = "</script><!-- \"'& \u{00e9}";
        $html = $this->render("{{ island('Demo', {s: s}) }}{{ end_island() }}", ['s' => $original]);
        self::assertSame(1, preg_match('#<script type="application/json" id="i1">(.*?)</script>#s', $html, $m));
        foreach (['<', '>', '&', "'"] as $c) {
            self::assertStringNotContainsString($c, $m[1]);
        }
        // The only double quotes left are the JSON syntax around the key and value; the one in the value is escaped.
        self::assertSame(4, substr_count($m[1], '"'));
        self::assertStringContainsString('\\u0022', $m[1]);
        self::assertSame(['s' => $original], json_decode($m[1], true));
    }

    public function test_ids_are_unique_and_script_linked_once(): void
    {
        $islands = new Islands('/assets/x.js');
        $one = $islands->open('A', []) . $islands->close();
        $two = $islands->open('B', ['k' => 'v']) . $islands->close();
        self::assertStringContainsString('data-island-id="i1"', $one);
        self::assertStringContainsString('data-island-id="i2"', $two);
        self::assertSame('<script type="module" src="/assets/x.js"></script>', $islands->script());
    }

    public function test_page_without_island_links_nothing(): void
    {
        $islands = new Islands('/assets/x.js');
        self::assertSame('', $islands->script());

        $islands->open('A', []);
        $islands->close();
        self::assertNotSame('', $islands->script());
        self::assertSame('', $islands->script());
        self::assertStringContainsString('data-island-id="i1"', $islands->open('A', []), 'the id counter restarts');
    }

    public function test_no_bundle_links_nothing(): void
    {
        $islands = new Islands(null);
        $islands->open('A', []);
        $islands->close();
        self::assertSame('', $islands->script());
    }

    public function test_islands_script_function_renders_the_link_after_an_island(): void
    {
        $html = $this->render("{{ island('Demo') }}{{ end_island() }}[{{ islands_script() }}]");
        self::assertStringContainsString('[]', $html, 'TwigFactory has no bundle yet');
    }

    /** @return iterable<string, array{string}> */
    public static function badNames(): iterable
    {
        yield 'lower case' => ['lightbox'];
        yield 'dash' => ['Light-box'];
        yield 'empty' => [''];
        yield 'trailing newline' => ["Demo\n"];
    }

    #[DataProvider('badNames')]
    public function test_invalid_name_is_a_template_error(string $name): void
    {
        try {
            $this->render('{{ island(n) }}{{ end_island() }}', ['n' => $name]);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('island', $e->getMessage());
        }
    }

    public function test_nesting_fails(): void
    {
        $this->expectException(RenderFailed::class);
        $this->render("{{ island('A') }}{{ island('B') }}{{ end_island() }}{{ end_island() }}");
    }

    public function test_end_island_alone_fails(): void
    {
        $this->expectException(RenderFailed::class);
        $this->render('{{ end_island() }}');
    }

    public function test_unclosed_island_fails_the_page_naming_it(): void
    {
        try {
            $this->render("{{ island('Demo') }}<p>x</p>{{ islands_script() }}");
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString("island 'Demo' was not closed with end_island()", implode("\n", $e->problems));
        }
    }

    public function test_script_with_an_open_island_throws_and_resets(): void
    {
        $islands = new Islands('/assets/x.js');
        $islands->open('A', []);
        try {
            $islands->script();
            self::fail('expected RuntimeError');
        } catch (RuntimeError $e) {
            self::assertStringContainsString("island 'A' was not closed with end_island()", $e->getMessage());
        }
        self::assertSame('', $islands->script(), 'the next page starts clean');
        self::assertStringContainsString('data-island-id="i1"', $islands->open('B', []));
        $islands->close();
    }

    public function test_class_throws_runtime_errors(): void
    {
        $islands = new Islands(null);
        try {
            $islands->close();
            self::fail('expected RuntimeError');
        } catch (RuntimeError) {
        }
        $islands->open('A', []);
        $this->expectException(RuntimeError::class);
        $islands->open('B', []);
    }

    /** @param array<string, mixed> $vars */
    private function render(string $twig, array $vars = []): string
    {
        $p = $this->site->paths;
        $this->site->writeTemplate('404.html.twig', $twig);
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $renderer = new Renderer($p, $schema, new ContentValidator($schema), new EntryStore($p), new TwigFactory($p), [new PageRoutes(), new FixedRoutes()], 'https://example.com');
        if ($vars !== []) {
            $sets = '';
            foreach ($vars as $k => $v) {
                $sets .= "{% set $k = " . json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . ' %}';
            }
            $this->site->writeTemplate('404.html.twig', $sets . $twig);
        }
        $out = $p->rendered('r_0001');
        $renderer->render(new Manifest(), $out, RenderMode::Live);
        return (string) file_get_contents("$out/404.html");
    }
}
