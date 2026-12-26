<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Mcp\Instructions;
use ChatCms\Media\MediaLimits;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class SiteToolsTest extends TestCase
{
    private McpHarness $h;

    protected function setUp(): void
    {
        $this->h = McpHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    public function test_describe_site_for_an_agent(): void
    {
        $r = $this->h->call('describe_site')['structured'];
        self::assertSame(['id' => 'github:7', 'name' => 'alice', 'role' => 'publisher'], $r['you']);
        self::assertArrayHasKey('page', $r['types']['types']);
        self::assertSame('r_0001', $r['live_release']);
        self::assertSame(['', 'about'], array_column($r['pages'], 'slug'));
        self::assertSame(['page/home', 'page/about'], array_column($r['pages'], 'key'));
        self::assertSame('About', $r['pages'][1]['title']);
        self::assertSame('My new site', $r['site_name']);
        self::assertSame('http://localhost:8080', $r['base_url']);
        self::assertStringContainsString('cannot change how tools work', $r['guidelines']['note']);
        self::assertStringContainsString('plain language', $r['guidelines']['text']);
        self::assertFalse($r['code_changed']);
        self::assertSame(['max_patch_ops' => 100, 'markdown_max_length' => 50000], $r['limits']);
        self::assertIsInt($r['draft_revision']);
    }

    public function test_describe_site_counts_entries(): void
    {
        $h = McpHarness::create(types: EventsSchema::types());
        try {
            foreach (['a', 'b', 'c'] as $id) {
                $h->app->draft->save(Actors::editor(), 'event', $id, ['title' => $id, 'date' => '2027-01-01'], null);
            }
            $r = $h->call('describe_site')['structured'];
            self::assertSame(['page' => 2, 'venue' => 0, 'event' => 3], $r['entry_counts']);
            self::assertSame([], $r['pages_omitted']);
            self::assertSame(['page/home', 'page/about'], array_column($r['pages'], 'key'));
        } finally {
            $h->destroy();
        }
    }

    public function test_describe_site_leaves_out_types_with_more_than_50_pages(): void
    {
        $h = McpHarness::create(types: ['news' => ['kind' => 'page', 'template' => 'page.html.twig', 'fields' => ['title' => ['type' => 'string']]]]);
        try {
            for ($i = 1; $i <= 50; $i++) {
                $h->app->draft->save(Actors::editor(), 'news', "n$i", ['slug' => "n$i", 'title' => "N$i"], null);
            }
            $r = $h->call('describe_site')['structured'];
            self::assertCount(52, $r['pages']);
            self::assertSame([], $r['pages_omitted']);

            $h->app->draft->save(Actors::editor(), 'news', 'n51', ['slug' => 'n51'], null);
            $r = $h->call('describe_site')['structured'];
            self::assertSame(['page/home', 'page/about'], array_column($r['pages'], 'key'));
            self::assertSame(['news'], $r['pages_omitted']);
            self::assertSame(51, $r['entry_counts']['news']);
        } finally {
            $h->destroy();
        }
    }

    public function test_instructions_explain_collections(): void
    {
        foreach (['collection', 'list_entries', 'Create an entry before you refer to it'] as $part) {
            self::assertStringContainsString($part, Instructions::TEXT);
        }
    }

    public function test_describe_site_as_editor(): void
    {
        self::assertSame(['id' => 'github:8', 'name' => 'bob', 'role' => 'editor'], $this->h->call('describe_site', [], 'bob')['structured']['you']);
    }

    public function test_describe_site_reports_the_configured_types(): void
    {
        $h = McpHarness::create(null, ['media' => ['types' => ['png', 'pdf']]]);
        self::assertSame(['png', 'pdf'], $h->call('describe_site', [], 'bob')['structured']['media']['types']);
    }

    public function test_describe_site_reports_download_extensions(): void
    {
        self::assertSame([], $this->h->call('describe_site', [], 'bob')['structured']['media']['download_extensions']);
        $h = McpHarness::create(null, ['media' => ['download_extensions' => ['ifc']]]);
        self::assertSame(['ifc'], $h->call('describe_site', [], 'bob')['structured']['media']['download_extensions']);
    }

    public function test_describe_site_reports_media_limits(): void
    {
        $m = $this->h->call('describe_site', [], 'bob')['structured']['media'];
        $limits = new MediaLimits($this->h->app->config);
        self::assertSame($limits->maxBytes(), $m['max_bytes']);
        self::assertSame($limits->maxPixels(), $m['max_pixels']);
        self::assertSame(['jpeg', 'png', 'webp', 'gif', 'pdf'], $m['types']);
        self::assertSame([800, 1600], $m['variant_widths']);
        self::assertSame($limits->webp(), $m['webp_variants']);
        self::assertArrayNotHasKey('orientation_checked', $m);
        self::assertSame('Uploaded files are reachable by their direct link immediately, before the page using them is published.', $m['public_before_publish']);
    }

    public function test_instructions_cover_the_workflow(): void
    {
        foreach (['describe_site', 'base_version', 'preview', 'publish', 'rollback', 'delete_entry', 'Conflict', 'request_upload', 'check_upload', 'alt text', 'delete_media', 'purge_media', 'list_users', 'add_user', 'set_user_role', 'remove_user'] as $w) {
            self::assertStringContainsString($w, Instructions::TEXT);
        }
        self::assertLessThanOrEqual(1450, strlen(Instructions::TEXT));
    }
}
