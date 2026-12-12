<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Mcp\ErrorPresenter;
use ChatCms\Mcp\ToolRunner;
use ChatCms\Mcp\Tools\OpsTools;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Tests\Support\FakeBucket;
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

    /** @return list<string> */
    private function exports(): array
    {
        $dir = $this->h->app->paths->data . '/exports';
        return is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [];
    }

    public function test_export_tool_without_zip(): void
    {
        $this->h->zipAvailable = static fn (): bool => false;
        $r = $this->h->call('export_site');
        self::assertFalse($r['is_error'], $r['text']);
        self::assertSame(['available' => false, 'message' => 'The zip extension is not installed; copy data/ (with data/files/) and public_html/media/ by FTP instead.'], $r['structured']);
        self::assertSame([], $this->exports());

        $d = $this->h->call('describe_site')['structured'];
        self::assertContains('export_site', array_column($d['disabled_features'], 'feature'));
        foreach ($d['disabled_features'] as $f) {
            self::assertSame(['feature', 'reason'], array_keys($f));
            self::assertNotSame('', $f['reason']);
        }

        // With zip nothing is disabled.
        $this->h->zipAvailable = static fn (): bool => true;
        self::assertSame([], $this->h->call('describe_site')['structured']['disabled_features']);
    }

    public function test_export_tool_without_signin_points_to_cli_and_ftp(): void
    {
        $r = $this->h->call('export_site');
        self::assertFalse($r['is_error'], $r['text']);
        $s = $r['structured'];
        self::assertNull($s['url']);
        self::assertTrue($s['media_included']);
        self::assertGreaterThan(0, $s['bytes']);
        self::assertStringContainsString('browser sign-in', $s['message']);
        self::assertStringContainsString('cms backup', $s['message']);
        self::assertStringContainsString('FTP', $s['message']);
        self::assertStringNotContainsString($this->h->site->root(), json_encode($s));
        self::assertCount(1, $this->exports());
    }

    public function test_export_tool_with_signin_gives_a_one_time_link(): void
    {
        $p = $this->h->app->paths;
        $config = require $p->app . '/config.php';
        $config['signin'] = ['provider' => 'dev'];
        $config['export_max_media_bytes'] = 1;
        file_put_contents($p->app . '/config.php', '<?php return ' . var_export($config, true) . ';');
        mkdir($p->media() . '/m_000000000001', 0777, true);
        file_put_contents($p->media() . '/m_000000000001/original.png', 'png bytes');
        $app = App::boot($p, Config::fromFile($p->app . '/config.php'), $this->h->app->clock);
        $exporter = new SiteExporter($app->paths, $app->config, $app->manifests, new AuthStore($p, $app->clock), $app->clock);
        $tools = array_column((new OpsTools($app->config, $app->clock, $app->healthCheck(), $exporter))->definitions(), null, 'name');
        $runner = new ToolRunner(new ActorResolver($app->config, $app->users), new ErrorPresenter($p, $app->clock));

        $def = $tools['export_site'];
        self::assertFalse($def->annotations['read_only'] ?? false);
        $r = $runner->call($def, [], ['provider' => 'github', 'uid' => '7', 'client' => 'test']);
        self::assertFalse($r['is_error'], $r['text']);
        $s = $r['structured'];
        self::assertMatchesRegularExpression('#^http://localhost:8080/export\?t=[0-9a-f]{64}$#D', $s['url']);
        self::assertSame('2026-12-03T10:15:00Z', $s['expires_at']);
        self::assertFalse($s['media_included']);
        self::assertStringContainsString('FTP', $s['message']);
        self::assertStringContainsString('media', $s['message']);
        // The link is the requesting publisher's.
        $token = substr($s['url'], strlen('http://localhost:8080/export?t='));
        self::assertNull($exporter->claimDownload($token, 'github:8'));
        self::assertNotNull($exporter->claimDownload($token, 'github:7'));

        // Editors may not export.
        $bob = $runner->call($def, [], ['provider' => 'github', 'uid' => '8', 'client' => 'test']);
        self::assertTrue($bob['is_error']);
        self::assertSame('Forbidden', $bob['structured']['error']);
    }

    public function test_export_tool_of_an_s3_site_says_the_media_are_in_the_bucket(): void
    {
        $storage = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket',
            'access_key' => 'AKIAEXAMPLEACCESS1', 'secret_key' => 'secretExampleKey0123456789'];
        $h = McpHarness::create(null, ['media' => ['storage' => $storage]], new FakeBucket());
        try {
            mkdir($h->app->paths->media() . '/m_000000000001', 0777, true);
            file_put_contents($h->app->paths->media() . '/m_000000000001/original.png', 'png bytes');
            $r = $h->call('export_site');
            self::assertFalse($r['is_error'], $r['text']);
            $s = $r['structured'];
            self::assertFalse($s['media_included']);
            self::assertStringEndsWith(' The uploaded media and listed downloads are in the S3 bucket and are not part of this backup. Turn on versioning for the bucket to protect them.', $s['message']);
            self::assertStringNotContainsString('FTP as well', $s['message']);
            self::assertStringNotContainsString('AKIAEXAMPLEACCESS1', $r['text']);
            self::assertStringNotContainsString('secretExampleKey', $r['text']);
        } finally {
            $h->destroy();
        }
    }

    private function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
