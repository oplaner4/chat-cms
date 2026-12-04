<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\App;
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
use ChatCms\Mcp\Tools\ReleaseTools;
use ChatCms\Mcp\Tools\SiteTools;

/** An installed temp site with users alice (github 7, publisher) and bob (github 8, editor), and a runner over all tools. */
final class McpHarness
{
    private const CLAIMS = [
        'alice' => ['provider' => 'github', 'uid' => '7', 'client' => 'test'],
        'bob' => ['provider' => 'github', 'uid' => '8', 'client' => 'test'],
    ];

    /** @var array<string, ToolDefinition> */
    private array $tools = [];

    private function __construct(public App $app, public TempSite $site, private ToolRunner $runner)
    {
        foreach ($this->definitions() as $d) {
            $this->tools[$d->name] = $d;
        }
    }

    /** @param ?SafeFetcher $fetcher for import_media_from_url; tests pass one with fake resolver/transport */
    public static function create(?SafeFetcher $fetcher = null): self
    {
        $site = TempSite::createFromShipped();
        $users = [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
            ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
        ];
        file_put_contents($site->paths->app . '/config.php', '<?php return ' . var_export(['base_url' => 'http://localhost:8080', 'users' => $users], true) . ';');
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $app = App::boot($site->paths, Config::fromFile($site->paths->app . '/config.php'), $clock, $fetcher);
        $app->installer->install();
        $runner = new ToolRunner(new ActorResolver($app->config), new ErrorPresenter($app->paths, $clock));
        return new self($app, $site, $runner);
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return [
            ...(new SiteTools($this->app))->definitions(),
            ...(new EntryTools($this->app))->definitions(),
            ...(new DraftTools($this->app))->definitions(),
            ...(new MediaTools($this->app))->definitions(),
            ...(new ReleaseTools($this->app))->definitions(),
            ...(new AdminTools($this->app))->definitions(),
            ...(new OpsTools($this->app))->definitions(),
        ];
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
