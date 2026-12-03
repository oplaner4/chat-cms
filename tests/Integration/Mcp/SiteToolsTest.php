<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Mcp\Instructions;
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

    public function test_describe_site_as_editor(): void
    {
        self::assertSame(['id' => 'github:8', 'name' => 'bob', 'role' => 'editor'], $this->h->call('describe_site', [], 'bob')['structured']['you']);
    }

    public function test_instructions_cover_the_workflow(): void
    {
        foreach (['describe_site', 'base_version', 'preview', 'publish', 'rollback', 'delete_entry', 'Conflict'] as $w) {
            self::assertStringContainsString($w, Instructions::TEXT);
        }
        self::assertLessThanOrEqual(1200, strlen(Instructions::TEXT));
    }
}
