<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Render;

use ChatCms\Render\Markdown;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private function h(string $md, string $p = ''): string
    {
        return trim((new Markdown($p))->toHtml($md));
    }

    public function test_basic_formatting(): void
    {
        self::assertSame('<p>Hello <strong>bold</strong> and <em>it</em></p>', $this->h('Hello **bold** and *it*'));
        self::assertStringContainsString('<h2>Title</h2>', $this->h('## Title'));
        self::assertStringContainsString('<li>one</li>', $this->h("- one\n- two"));
        self::assertStringContainsString('<ol>', $this->h("1. one\n2. two"));
    }

    public function test_headings_are_clamped(): void
    {
        self::assertStringContainsString('<h2>A</h2>', $this->h('# A'));
        self::assertStringContainsString('<h3>B</h3>', $this->h('##### B'));
        self::assertStringContainsString('<h3>C</h3>', $this->h('#### C'));
    }

    public function test_raw_html_is_escaped(): void
    {
        $o = $this->h("<script>alert(1)</script>\n\nHi <img src=x onerror=alert(1)>");
        self::assertStringNotContainsString('<script', $o);
        self::assertStringNotContainsString('<img', $o);
        self::assertStringContainsString('&lt;script&gt;', $o);
    }

    public function test_unsafe_links_become_text(): void
    {
        $o = $this->h('[click](javascript:alert(1)) [d](data:text/html,x) [ok](https://a.example)');
        self::assertStringNotContainsString('javascript:', $o);
        self::assertStringNotContainsString('data:', $o);
        self::assertStringContainsString('click', $o);
        self::assertStringContainsString('<a href="https://a.example" rel="noopener noreferrer">ok</a>', $o);
    }

    public function test_images_become_alt_text(): void
    {
        $o = $this->h('![a cat](https://a.example/c.png)');
        self::assertStringNotContainsString('<img', $o);
        self::assertStringContainsString('a cat', $o);
    }

    public function test_internal_links_get_prefix(): void
    {
        self::assertStringContainsString('<a href="/_preview/about/">x</a>', $this->h('[x](/about/)', '/_preview'));
    }

    public function test_mailto_and_tel_have_no_rel(): void
    {
        $o = $this->h('[m](mailto:a@b.cz) [t](tel:+420123)');
        self::assertStringContainsString('<a href="mailto:a@b.cz">m</a>', $o);
        self::assertStringNotContainsString('target', $o);
    }

    public function test_twig_syntax_is_plain_text(): void
    {
        self::assertStringContainsString('{{ 7*7 }}', $this->h('{{ 7*7 }} {% include "x" %}'));
    }

    public function test_code_and_quotes_become_paragraphs(): void
    {
        $o = $this->h("```\n<b>x</b>\n```\n\n    <i>y</i>\n\n> quoted <u>z</u>");
        self::assertStringNotContainsString('<pre', $o);
        self::assertStringNotContainsString('<code', $o);
        self::assertStringNotContainsString('<blockquote', $o);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $o);
        self::assertStringContainsString('&lt;i&gt;y&lt;/i&gt;', $o);
        self::assertStringContainsString('quoted', $o);
    }

    public function test_soft_break_and_reusable_instance(): void
    {
        $m = new Markdown();
        self::assertSame("<p>a\nb</p>", trim($m->toHtml("a\nb")));
        self::assertSame("<p>a\nb</p>", trim($m->toHtml("a\nb")));
    }

    public function test_deep_nesting_does_not_hang(): void
    {
        $t = microtime(true);
        $this->h(str_repeat('> ', 5000) . 'x');
        self::assertLessThan(2.0, microtime(true) - $t);
    }

    public function test_autolinks_and_reference_links_are_checked(): void
    {
        self::assertStringNotContainsString('href="javascript', $this->h("<javascript:alert(1)>\n\n[a][1]\n\n[1]: javascript:alert(1)"));
    }

    public static function hostile(): array
    {
        return array_map(fn ($s) => [$s], [
            '<script>alert(1)</script>',
            '<img src=x onerror=alert(1)>',
            '"><img src=x onerror=alert(1)>',
            '<svg/onload=alert(1)>',
            '<iframe src="javascript:alert(1)"></iframe>',
            '<div style="x:y" onclick="alert(1)">hi</div>',
            '<a href="javascript:alert(1)">x</a>',
            '<a href="/ok" onmouseover="alert(1)">x</a>',
            '[x](javascript:alert(1))',
            '[x](javascript&colon;alert(1))',
            '[x](jav&#x09;ascript:alert(1))',
            '[x](&#106;avascript:alert(1))',
            '[x](  JaVaScRiPt:alert(1))',
            '[x](<javascript:alert(1)>)',
            "[a][1]\n\n[1]: javascript:alert(1)",
            '<javascript:alert(1)>',
            '[[x](javascript:alert(1))](https://a.example)',
            '[a [b](https://b.example)](https://a.example)',
            '<!-- <script>alert(1)</script> -->',
            '![x](javascript:alert(1))',
            '![" onerror="alert(1)](x.png)',
            '![x"><img src=x onerror=alert(1)>](https://a.example/c.png)',
            "```html\n<script>alert(1)</script>\n```",
            "> <img src=x onerror=alert(1)>",
            '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>',
            '[x](data:text/html,<script>alert(1)</script>)',
            '[x](vbscript:msgbox(1))',
            "[x](https://a.example \"t\" onclick=\"alert(1)\")",
            '[x](https://a.example "\" onmouseover=\"alert(1)")',
            '# <script>alert(1)</script>',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostile')]
    public function test_hostile_inputs_are_inert(string $md): void
    {
        foreach (['', '/_preview'] as $prefix) {
            $o = strtolower($this->h($md, $prefix));
            // no dangerous element can be opened anywhere in the output
            foreach (['<img', '<script', '<iframe', '<svg', '<style', '<object', '<embed'] as $bad) {
                self::assertStringNotContainsString($bad, $o, $md);
            }
            // every real tag carries only href/rel; escaped text such as `style=` or `javascript:` is inert
            preg_match_all('/<([a-z0-9]+)([^>]*)>/', $o, $tags, PREG_SET_ORDER);
            foreach ($tags as [, $name, $attrs]) {
                self::assertContains($name, ['p', 'a', 'em', 'strong', 'code', 'h2', 'h3', 'ul', 'ol', 'li', 'hr', 'br'], $md);
                preg_match_all('/\s([a-z-]+)="([^"]*)"/', $attrs, $pairs, PREG_SET_ORDER);
                self::assertSame('', preg_replace('/\s[a-z-]+="[^"]*"/', '', $attrs), $md);
                foreach ($pairs as [, $attr, $value]) {
                    self::assertContains($attr, ['href', 'rel'], $md);
                    if ($attr === 'href') {
                        self::assertMatchesRegularExpression('#^(https?://|mailto:|tel:|/)#', $value, $md);
                    }
                }
            }
        }
    }
}
