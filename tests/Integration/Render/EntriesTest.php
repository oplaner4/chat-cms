<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Render;

use ChatCms\Error\RenderFailed;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\EntryFunctions;
use ChatCms\Render\RenderMode;
use ChatCms\Store\VersionMeta;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** entries() and entry() in templates, and the page's own _id, _type and _url. */
final class EntriesTest extends TestCase
{
    private TempSite $site;
    private SiteServices $s;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->site->writeSchema(EventsSchema::array([
            'link' => ['kind' => 'collection', 'fields' => ['page' => ['type' => 'reference', 'to' => 'page']]],
            'empty' => ['kind' => 'collection', 'fields' => []],
        ]));
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-26T10:00:00Z'));
        $this->save('settings', 'settings', ['siteName' => 'S', 'menu' => []]);
        $this->save('page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [['type' => 'text', 'body' => 'x']]]);
        $this->save('page', 'about', ['slug' => 'about', 'title' => 'About', 'description' => 'D', 'blocks' => []]);
        $this->save('venue', 'hall', ['name' => 'Town hall']);
        $this->save('event', 'old', ['title' => 'Old', 'date' => '2026-05-01']);
        $this->save('event', 'late', ['title' => 'Late', 'date' => '2027-09-30']);
        $this->save('event', '2024', ['title' => '<b>x</b>', 'date' => '2027-06-02', 'venue' => 'hall']);
        $this->save('event', 'last', ['title' => 'Last', 'date' => '2027-10-01']);
        $this->save('link', 'to-about', ['page' => 'about']);
        $this->save('link', 'to-home', ['page' => 'home']);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function save(string $type, string $id, array $data): void
    {
        $this->s->draft->save(Actors::editor(), $type, $id, $data, null);
    }

    /** Renders the site with $twig as the page template and returns a file of it. */
    private function render(string $twig, RenderMode $mode = RenderMode::Live, string $file = 'index.html'): string
    {
        $this->site->writeTemplate('page.html.twig', $twig);
        return $this->rendered($mode, $file);
    }

    private function rendered(RenderMode $mode = RenderMode::Live, string $file = 'index.html'): string
    {
        $m = $this->s->manifests->draft();
        $m->id = 'r_0001';
        $out = $mode === RenderMode::Live ? $this->site->paths->rendered('r_0001') : $this->site->paths->preview();
        $this->s->renderer->render($m, $out, $mode);
        return (string) file_get_contents("$out/$file");
    }

    public function test_lists_sorts_and_limits(): void
    {
        $twig = "{% for e in entries('event', {where: {date: {from: '2027-01-01'}}, sort: 'date', limit: 2}) %}"
            . "[{{ e._id }}|{{ e._type }}|{{ e.date|date('j. n. Y') }}|{{ e._url is null ? 'none' : 'url' }}]{% endfor %}";
        self::assertSame('[2024|event|2. 6. 2027|none][late|event|30. 9. 2027|none]', $this->render($twig));
    }

    public function test_page_urls_live_and_in_the_preview(): void
    {
        $twig = "{{ entries('page')|map(p => p._url)|join(' ') }}";
        self::assertSame('/about/ /', $this->render($twig));
        self::assertSame('/_preview/about/ /_preview/', $this->render($twig, RenderMode::Preview));
    }

    public function test_page_urls_are_working_links(): void
    {
        $twig = "{% for p in entries('page') %}<a href=\"{{ p._url }}\">{{ p.title }}</a>{% endfor %}";
        self::assertStringContainsString('<a href="/about/">About</a>', $this->render($twig));
        self::assertStringContainsString('<a href="/_preview/about/">About</a>', $this->render($twig, RenderMode::Preview));
    }

    public function test_a_page_url_passed_through_url_again_is_reported_in_the_preview(): void
    {
        try {
            $this->render("<a href=\"{{ url((entries('page')|first)._url) }}\">x</a>", RenderMode::Preview);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString('broken link /_preview/_preview/about/', implode("\n", $e->problems));
        }
    }

    public function test_entry_follows_a_reference(): void
    {
        self::assertSame('Town hall', $this->render("{% for e in entries('event', {where: {venue: 'hall'}}) %}{{ entry('venue', e.venue).name }}{% endfor %}"));
        self::assertSame('null null null', $this->render("{{ entry('venue', null) is null ? 'null' }} {{ entry('venue', 'ghost') is null ? 'null' }} {{ entry('venue', 7) is null ? 'null' }}"));
        self::assertSame('2024 event 2027-06-02', $this->render("{% set e = entry('event', '2024') %}{{ e._id }} {{ e._type }} {{ e.date }}"));
        self::assertSame('/about/', $this->render("{{ entry('page', 'about')._url }}"));
    }

    public function test_page_knows_its_own_id(): void
    {
        $twig = "{{ page._id }} {{ page._type }} {{ page._url }}{% for l in entries('link', {where: {page: page._id}}) %} {{ l._id }}{% endfor %}";
        self::assertSame('about page /about/ to-about', $this->render($twig, file: 'about/index.html'));
        self::assertSame('home page /_preview/ to-home', $this->render($twig, RenderMode::Preview));
    }

    public function test_a_declared_type_without_entries_is_an_empty_list(): void
    {
        self::assertSame('none', $this->render("{% for e in entries('empty') %}x{% else %}none{% endfor %}"));
    }

    public function test_content_is_escaped(): void
    {
        self::assertSame('&lt;b&gt;x&lt;/b&gt;', $this->render("{{ entry('event', '2024').title }}"));
    }

    public function test_works_in_the_layout_blocks_and_404(): void
    {
        $this->site->writeTemplate('layout.html.twig', "layout {{ entries('event')|length }} {% block content %}{% endblock %}");
        $this->site->writeTemplate('blocks/text.html.twig', "block {{ entries('event')|length }}");
        $this->site->writeTemplate('404.html.twig', "404 {{ entries('event')|length }}");
        $h = $this->render("{% extends 'layout.html.twig' %}{% block content %}{% for block in blocks %}{% include 'blocks/text.html.twig' with {block: block} only %}{% endfor %}{% endblock %}");
        self::assertSame('layout 4 block 4', $h);
        self::assertSame('404 4', $this->rendered(file: '404.html'));
    }

    /** A list in the layout is asked for once per page: it must not be sorted anew each time, or publishing gets slow. */
    public function test_the_same_list_on_every_page_is_worked_out_once(): void
    {
        $m = $this->s->manifests->draft();
        for ($i = 0; $i < 600; $i++) {
            $data = ['title' => 'Title ' . $i * 7919 % 600, 'date' => sprintf('2027-%02d-%02d', $i % 12 + 1, $i % 28 + 1)];
            $m->entries["event/e$i"] = $this->s->entries->append('event', "e$i", $data, new VersionMeta('t', 't', '2026-12-26T10:00:00Z', 'test'));
        }
        $functions = new EntryFunctions(ContentSnapshot::load($m, $this->s->entries, $this->s->schema, $this->s->validator, new MediaUrl()), '');
        $start = hrtime(true);
        for ($page = 0; $page < 600; $page++) {
            $list = $functions->entries('event', ['sort' => ['-date', 'title'], 'limit' => 3]);
        }
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9, 'seconds for 600 pages');
        self::assertCount(3, $list);
        self::assertCount(2, $functions->entries('event', ['sort' => ['-date', 'title'], 'limit' => 2]), 'other options are another list');
        self::assertNotSame($list, $functions->entries('event', ['sort' => 'title', 'limit' => 3]));
    }

    /** @return list<array{string, string}> */
    public static function mistakes(): array
    {
        return [
            ["{{ entries('evnt')|length }}", "entries(): 'evnt' is not a page or collection type"],
            ["{{ entries('settings')|length }}", "entries(): 'settings' is not a page or collection type"],
            ["{{ entry('media', 'x') }}", "entry(): 'media' is not a page or collection type"],
            ["{{ entries('event', {sort: 'dat'})|length }}", "entries('event'): /sort: 'dat' is not a field of 'event'"],
            ["{{ entries('event', {top: 3})|length }}", "entries('event'): /top: is not an option; use where, sort, limit or offset"],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_mistakes_stop_the_render(string $twig, string $part): void
    {
        try {
            $this->render($twig);
            self::fail('expected RenderFailed');
        } catch (RenderFailed $e) {
            self::assertStringContainsString($part, $e->problems[0]);
            self::assertStringContainsString('page.html.twig', $e->problems[0]);
        }
    }
}
