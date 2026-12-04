<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Mcp\Tools\OpsTools;
use ChatCms\Ops\Health\HealthCheck;
use ChatCms\Ops\Health\HttpProbes;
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

        // The harness runs the real probes against an address nobody listens on: the HTTP checks fail, never throw.
        $r = $this->h->call('site_health');
        self::assertFalse($r['is_error'], $r['text']);
        $s = $r['structured'];
        self::assertSame('fail', $s['status']);
        $byId = array_column($s['checks'], null, 'id');
        self::assertSame('fail', $byId['reachable']['status']);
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
        $ok = static fn (string $m, string $u, array $h): array => ['status' => 404, 'headers' => [], 'body' => ''];
        $probes = new HttpProbes($this->h->app->config, $ok, 'http://probe.invalid');
        $tool = new OpsTools($this->h->app, new HealthCheck($this->h->app->localChecks(), $probes));
        $out = $tool->definitions()[0]->handler->__invoke(new \ChatCms\Mcp\ToolArgs([]), new \ChatCms\Actor('github:7', 'alice', \ChatCms\Role::Publisher, 'test'));
        self::assertSame('fail', $out['status']);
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
