<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Render\ContentSnapshot;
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

final class InlineCssTest extends TestCase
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

    public function test_inlines_the_file_unescaped(): void
    {
        $css = "/*! banner */\na>b{content:\"x\"}\n.c[data-x=\"y\"]>p{color:red}";
        $this->site->writeTemplate('x.css', $css);
        self::assertSame($css, $this->render('x.css'));
    }

    public function test_missing_file_is_empty(): void
    {
        self::assertSame('', $this->render('nope.css'));
    }

    /** @return iterable<string, array{string}> */
    public static function badNames(): iterable
    {
        yield 'parent folder' => ['../x.css'];
        yield 'not css' => ['x.twig'];
        yield 'upper case' => ['X.css'];
    }

    #[DataProvider('badNames')]
    public function test_rejects_bad_names(string $name): void
    {
        $this->site->writeTemplate('x.twig', 'a{}');
        $this->site->writeTemplate('X.css', 'a{}');
        $this->expectException(RuntimeError::class);
        $this->render($name);
    }

    public function test_rejects_closing_style_tag(): void
    {
        $this->site->writeTemplate('x.css', 'a{content:"</STYLE><script>alert(1)</script>"}');
        $this->expectException(RuntimeError::class);
        $this->render('x.css');
    }

    private function render(string $name): string
    {
        $p = $this->site->paths;
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $snapshot = ContentSnapshot::load(new Manifest(), new EntryStore($p), $schema, new ContentValidator($schema), new \ChatCms\Media\MediaUrl());
        $twig = (new TwigFactory($p))->create($snapshot, RenderMode::Live);
        return $twig->createTemplate('{{ inline_css(name) }}')->render(['name' => $name]);
    }
}
