<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Mcp\ErrorPresenter;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Mcp\ToolRunner;
use ChatCms\Mcp\Tools\AdminTools;
use ChatCms\Mcp\Tools\DraftTools;
use ChatCms\Mcp\Tools\EntryTools;
use ChatCms\Mcp\Tools\MediaTools;
use ChatCms\Mcp\Tools\OpsTools;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Health\HealthCheck;
use ChatCms\Ops\Health\HttpProbes;
use ChatCms\Render\FixedRoutes;
use ChatCms\Mcp\Tools\ReleaseTools;
use ChatCms\Mcp\Tools\SiteTools;
use ChatCms\Mcp\Tools\UserTools;

/**
 * An installed temp site with config users alice (github 7, publisher), bob (github 8, editor) and carol (github 9,
 * admin), and a runner over all tools. dave (github 10) and erin (github 11) are not in config.php: tests link them
 * as people added from the chat.
 */
final class McpHarness
{
    private const CLAIMS = [
        'alice' => ['provider' => 'github', 'uid' => '7', 'client' => 'test'],
        'bob' => ['provider' => 'github', 'uid' => '8', 'client' => 'test'],
        'carol' => ['provider' => 'github', 'uid' => '9', 'client' => 'test'],
        'dave' => ['provider' => 'github', 'uid' => '10', 'client' => 'test'],
        'erin' => ['provider' => 'github', 'uid' => '11', 'client' => 'test'],
    ];

    /** The HTTP transport behind site_health: a healthy site by default, replaceable per test; no test opens a socket. */
    public \Closure $transport;

    /** Whether ext-zip counts as loaded for export_site and describe_site; the real check by default. */
    public \Closure $zipAvailable;

    /** Whether ext-exif counts as loaded for describe_site; the real check by default. */
    public \Closure $exifAvailable;

    /** @var array<string, ToolDefinition> */
    private array $tools = [];

    private function __construct(public App $app, public TempSite $site, private ToolRunner $runner)
    {
        $this->zipAvailable = static fn (): bool => class_exists(\ZipArchive::class);
        $this->exifAvailable = static fn (): bool => function_exists('exif_read_data');
        $csp = FixedRoutes::csp([]);
        $this->transport = static fn (string $method, string $url, array $headers): array => match (parse_url($url, PHP_URL_PATH)) {
            '/.well-known/oauth-protected-resource' => ['status' => 200, 'headers' => [], 'body' => '{"resource":"http://localhost:8080/mcp"}'],
            '/' => ['status' => 200, 'headers' => ['Content-Type' => 'text/html', 'Content-Security-Policy' => $csp, 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY'], 'body' => ''],
            '/_health/auth' => ['status' => 200, 'headers' => [], 'body' => '{"authorization_seen":true}'],
            default => ['status' => 404, 'headers' => [], 'body' => ''],
        };
        foreach ($this->definitions() as $d) {
            $this->tools[$d->name] = $d;
        }
    }

    /**
     * @param ?SafeFetcher $fetcher for import_media_from_url; tests pass one with fake resolver/transport
     * @param array<string,mixed> $config config.php keys that replace the defaults (such as signin or users)
     */
    public static function create(?SafeFetcher $fetcher = null, array $config = []): self
    {
        $site = TempSite::createDemo();
        $users = [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
            ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
            ['provider' => 'github', 'id' => 9, 'name' => 'carol', 'role' => 'admin'],
        ];
        $config = array_replace(['base_url' => 'http://localhost:8080', 'users' => $users], $config);
        file_put_contents($site->paths->app . '/config.php', '<?php return ' . var_export($config, true) . ';');
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $app = App::boot($site->paths, Config::fromFile($site->paths->app . '/config.php'), $clock, $fetcher);
        $app->installer->install();
        $runner = new ToolRunner(new ActorResolver($app->config, $app->users), new ErrorPresenter($app->paths, $clock));
        return new self($app, $site, $runner);
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return [
            ...(new SiteTools($this->app, $this->exporter(), fn (): bool => ($this->exifAvailable)()))->definitions(),
            ...(new EntryTools($this->app))->definitions(),
            ...(new DraftTools($this->app))->definitions(),
            ...(new MediaTools($this->app))->definitions(),
            ...(new ReleaseTools($this->app))->definitions(),
            ...(new AdminTools($this->app))->definitions(),
            ...(new UserTools($this->app))->definitions(),
            ...(new OpsTools($this->app, new HealthCheck($this->app->localChecks(), new HttpProbes($this->app->config, fn (string $m, string $u, array $h): array => ($this->transport)($m, $u, $h), 'http://probe.invalid', fn (): ?string => $this->app->live->liveId())), $this->exporter()))->definitions(),
        ];
    }

    private function exporter(): SiteExporter
    {
        return new SiteExporter($this->app, new AuthStore($this->app->paths, $this->app->clock), $this->app->clock, fn (): bool => ($this->zipAvailable)());
    }

    /** @param array<string,mixed> $args @return array{is_error:bool, structured:array<mixed>, text:string} */
    public function call(string $tool, array $args = [], string $as = 'alice'): array
    {
        return $this->runner->call($this->definition($tool), $args, self::CLAIMS[$as]);
    }

    public function definition(string $tool): ToolDefinition
    {
        return $this->tools[$tool] ?? throw new \InvalidArgumentException("No tool $tool");
    }

    public function destroy(): void
    {
        $this->site->destroy();
    }
}
