<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class AdminToolsTest extends TestCase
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

    public function test_audit_log_is_publisher_only_and_filters(): void
    {
        self::assertSame('Forbidden', $this->h->call('get_audit_log', [], 'bob')['structured']['error']);
        $this->editAbout('X', 'bob');
        $r = $this->h->call('get_audit_log', ['user' => 'github:8'])['structured'];
        self::assertSame('entry.save', $r['entries'][0]['action']);
        self::assertSame('bob', $r['entries'][0]['user']);
        self::assertSame('github:8', $r['entries'][0]['user_id']);
        self::assertSame('editor', $r['entries'][0]['role']);
        self::assertSame('test', $r['entries'][0]['client']);
        self::assertSame([], $this->h->call('get_audit_log', ['user' => 'github:8', 'action' => 'nope'])['structured']['entries']);
        $bad = $this->h->call('get_audit_log', ['limit' => 500])['structured'];
        self::assertSame('/limit', $bad['details']['errors'][0]['path']);
        self::assertSame('must be between 1 and 200', $bad['details']['errors'][0]['message']);
    }

    public function test_user_filter_round_trips_from_describe_site_and_entries(): void
    {
        $this->editAbout('X', 'bob');
        $this->editAbout('Y', 'alice');
        $me = $this->h->call('describe_site')['structured']['you']['id'];
        $mine = $this->h->call('get_audit_log', ['user' => $me])['structured']['entries'];
        self::assertNotEmpty($mine);
        self::assertSame([$me], array_values(array_unique(array_column($mine, 'user_id'))));
        $bobId = null;
        foreach ($this->h->call('get_audit_log')['structured']['entries'] as $e) {
            if ($e['user'] === 'bob') {
                $bobId = $e['user_id'];
            }
        }
        self::assertSame('github:8', $bobId);
        self::assertSame(['bob'], array_values(array_unique(array_column($this->h->call('get_audit_log', ['user' => $bobId])['structured']['entries'], 'user'))));
        $schema = $this->h->definition('get_audit_log')->inputSchema;
        self::assertStringContainsString('user_id', $schema['properties']['user']['description'] ?? '');
        self::assertStringContainsString('describe_site', $schema['properties']['user']['description'] ?? '');
    }

    public function test_empty_details_serialise_as_object(): void
    {
        $this->h->app->audit->append(null, 'x.y');
        $e = $this->h->call('get_audit_log', ['action' => 'x.y'])['structured']['entries'][0];
        self::assertSame('{}', json_encode($e['details']));
    }
}
