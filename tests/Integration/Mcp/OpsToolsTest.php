<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\TestCase;

final class OpsToolsTest extends TestCase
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

    public function test_site_health_tool(): void
    {
        $def = $this->h->definition('site_health');
        self::assertTrue($def->annotations['read_only'] ?? false);

        // The harness's transport is a fake: no socket is opened. A healthy site apart from local warnings.
        $r = $this->h->call('site_health');
        self::assertFalse($r['is_error'], $r['text']);
        $s = $r['structured'];
        $byId = array_column($s['checks'], null, 'id');
        self::assertSame('ok', $byId['reachable']['status']);
        self::assertSame('ok', $byId['live_page']['status'], $byId['live_page']['message']);
        self::assertSame('ok', $byId['php_version']['status']);
        self::assertSame('2026-12-03T10:00:00Z', $s['checked_at']);
        foreach ($s['checks'] as $c) {
            self::assertSame(['id', 'message', 'status'], $this->sorted(array_keys($c)));
            self::assertContains($c['status'], ['ok', 'warn', 'fail']);
        }
        self::assertStringNotContainsString($this->h->site->paths->data, json_encode($s));
        self::assertStringNotContainsString($this->h->site->paths->app, json_encode($s));
    }

    public function test_status_is_the_worst_check(): void
    {
        $healthy = $this->h->transport;
        // Local checks of the harness site may warn on their own; compare against the all-local baseline.
        $local = array_column(array_map(static fn ($c) => (array) $c, $this->h->app->localChecks()->run()), 'status');
        $baseline = in_array('fail', $local, true) ? 'fail' : (in_array('warn', $local, true) ? 'warn' : 'ok');

        $r = $this->h->call('site_health')['structured'];
        self::assertSame($baseline, $r['status']);

        // One probe warns (an unexpected media status): status is at least warn.
        $this->h->transport = static fn (string $m, string $u, array $h): array => str_contains($u, '/media/') ? ['status' => 200, 'headers' => [], 'body' => ''] : $healthy($m, $u, $h);
        $w = $this->h->call('site_health')['structured'];
        self::assertSame('warn', array_column($w['checks'], null, 'id')['media_folder']['status']);
        self::assertSame($baseline === 'fail' ? 'fail' : 'warn', $w['status']);

        // One probe fails: status fail.
        $this->h->transport = static fn (string $m, string $u, array $h): array => str_contains($u, '/app/') ? ['status' => 200, 'headers' => [], 'body' => ''] : $healthy($m, $u, $h);
        self::assertSame('fail', $this->h->call('site_health')['structured']['status']);
    }

    public function test_editor_is_forbidden(): void
    {
        $r = $this->h->call('site_health', [], 'bob');
        self::assertTrue($r['is_error']);
        self::assertSame('Forbidden', $r['structured']['error']);
    }

    private function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
