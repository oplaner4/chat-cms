<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class DraftToolsTest extends TestCase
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

    private function rev(): int
    {
        return $this->h->app->manifests->draft()->revision;
    }

    private function version(string $type, string $id): int
    {
        return $this->h->app->manifests->draft()->version($type, $id);
    }

    private function editAbout(string $title = 'New', string $as = 'alice'): array
    {
        return $this->h->call('patch_entry', ['type' => 'page', 'id' => 'about', 'ops' => [['op' => 'set', 'path' => '/title', 'value' => $title]], 'base_version' => $this->version('page', 'about')], $as);
    }

    public function test_preview_returns_url_and_revision(): void
    {
        $r = $this->h->call('preview')['structured'];
        self::assertSame('http://localhost:8080/_preview/', $r['url']);
        self::assertSame($this->rev(), $r['draft_revision']);
        self::assertSame(2, $r['pages']);
    }

    public function test_changes_since(): void
    {
        $this->editAbout('X', 'bob');
        $r = $this->h->call('get_draft_changes')['structured'];
        self::assertSame($this->rev(), $r['draft_revision']);
        self::assertSame('page/about', $r['changes'][0]['key']);
        self::assertSame('modified', $r['changes'][0]['kind']);
        self::assertSame('bob', $r['changes'][0]['by']);
        self::assertArrayHasKey('at', $r['changes'][0]);
        $none = $this->h->call('get_draft_changes', ['since_revision' => $this->rev()])['structured'];
        self::assertSame([], $none['changes']);
    }
}
