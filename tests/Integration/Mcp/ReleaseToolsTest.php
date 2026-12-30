<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class ReleaseToolsTest extends TestCase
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

    public function test_stale_publish_then_retry_succeeds(): void
    {
        $rev = $this->h->call('preview')['structured']['draft_revision'];
        $this->editAbout('New', 'bob');
        $r = $this->h->call('publish', ['note' => 'x', 'draft_revision' => $rev]);
        self::assertSame('StaleDraft', $r['structured']['error']);
        self::assertSame('page/about', $r['structured']['details']['changes_since'][0]['key']);
        self::assertSame('bob', $r['structured']['details']['changes_since'][0]['by']);
        $ok = $this->h->call('publish', ['note' => 'x', 'draft_revision' => $r['structured']['details']['current_revision']])['structured'];
        self::assertSame('r_0002', $ok['release']);
        self::assertTrue($ok['live']);
        self::assertSame('http://localhost:8080/', $ok['url']);
        self::assertSame($this->rev(), $ok['draft_revision']);
    }

    public function test_editor_cannot_publish(): void
    {
        $r = $this->h->call('publish', ['note' => 'x', 'draft_revision' => $this->rev()], 'bob');
        self::assertSame('Forbidden', $r['structured']['error']);
    }

    public function test_rollback_confirmation_flow(): void
    {
        $this->editAbout('One');
        $this->h->call('publish', ['note' => 'one', 'draft_revision' => $this->rev()]);
        $this->editAbout('Two', 'bob');
        $first = $this->h->call('rollback', ['release' => 'r_0001'])['structured'];
        self::assertSame('DraftHasChanges', $first['error']);
        $rev = $first['details']['draft_revision'];
        self::assertSame('page/about', $first['details']['changes'][0]['key']);
        $bad = $this->h->call('rollback', ['release' => 'r_0001', 'discard_draft' => true])['structured'];
        self::assertSame('ValidationFailed', $bad['error']);
        self::assertSame('/draft_revision', $bad['details']['errors'][0]['path']);
        $ok = $this->h->call('rollback', ['release' => 'r_0001', 'discard_draft' => true, 'draft_revision' => $rev])['structured'];
        self::assertSame('r_0001', $ok['release']);
        self::assertTrue($ok['live']);
        self::assertSame($this->rev(), $ok['draft_revision']);
        self::assertSame('r_0001', $this->h->call('list_releases')['structured']['live_release']);
    }

    public function test_list_and_diff(): void
    {
        $this->editAbout('One');
        $this->h->call('publish', ['note' => 'one', 'draft_revision' => $this->rev()]);
        $l = $this->h->call('list_releases')['structured'];
        self::assertSame('r_0002', $l['live_release']);
        self::assertSame('r_0002', $l['releases'][0]['id']);
        self::assertTrue($l['releases'][0]['live']);
        self::assertFalse($l['releases'][1]['live']);
        self::assertSame('alice', $l['releases'][0]['by']);
        self::assertSame('one', $l['releases'][0]['note']);
        self::assertCount(1, $this->h->call('list_releases', ['limit' => 1])['structured']['releases']);
        $bad = $this->h->call('list_releases', ['limit' => 101])['structured'];
        self::assertSame('/limit', $bad['details']['errors'][0]['path']);
        self::assertSame('must be between 1 and 100', $bad['details']['errors'][0]['message']);
        $d = $this->h->call('diff_releases', ['from' => 'r_0001', 'to' => 'r_0002'])['structured'];
        self::assertSame('page/about', $d['changes'][0]['key']);
        self::assertSame('modified', $d['changes'][0]['kind']);
    }

    public function test_rerender_reports_from(): void
    {
        $r = $this->h->call('rerender')['structured'];
        self::assertSame('r_0002', $r['release']);
        self::assertSame('r_0001', $r['from']);
        self::assertTrue($r['live']);
    }

    public function test_list_releases_marks_automatic_ones(): void
    {
        $manifests = $this->h->app->manifests;
        $m = $manifests->release('r_0001');
        $m->id = 'r_0002';
        $m->automatic = true;
        $manifests->saveRelease($m);
        $rows = $this->h->call('list_releases')['structured']['releases'];
        self::assertSame(['r_0002' => true, 'r_0001' => false], array_column($rows, 'automatic', 'id'));
    }
}
