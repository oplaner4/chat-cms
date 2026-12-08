<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Config;
use ChatCms\Error\Conflict;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Mcp\ErrorPresenter;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Mcp\ToolRunner;
use ChatCms\Role;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Builder;
use PHPUnit\Framework\TestCase;

final class ToolRunnerTest extends TestCase
{
    private const ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'Claude'];
    private const BOB = ['provider' => 'github', 'uid' => '8', 'client' => 'Claude'];

    private TempSite $site;
    private ToolRunner $runner;
    private ToolDefinition $echo;
    private ToolDefinition $publisherOnlyEcho;
    private ToolDefinition $conflictTool;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $this->writeConfig([
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
            ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
        ]);
        $this->runner = $this->freshRunner();
        $echo = static fn (ToolArgs $args, Actor $actor): array => ['who' => $actor->name, 'n' => $args->int('n')];
        $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n']];
        $this->echo = new ToolDefinition('echo', 'Echo', 'Echoes n.', $schema, ['read_only' => true], Role::Editor, $echo);
        $this->publisherOnlyEcho = new ToolDefinition('echo_pub', 'Echo', 'Echoes n.', $schema, [], Role::Publisher, $echo);
        $this->conflictTool = $this->tool(static fn (): array => throw new Conflict(3, 'ann', '2026-12-03T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function tool(\Closure $handler): ToolDefinition
    {
        return new ToolDefinition('t', 'T', 'Test tool.', ['type' => 'object', 'properties' => new \stdClass()], [], Role::Editor, $handler);
    }

    /** @param list<array<string,mixed>> $users */
    private function writeConfig(array $users): void
    {
        file_put_contents($this->site->paths->app . '/config.php', '<?php return ' . var_export(['base_url' => 'https://example.com', 'users' => $users], true) . ';');
    }

    private function rewriteConfigWithoutBob(): void
    {
        $this->writeConfig([['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher']]);
    }

    /** A runner built from the config file as it is now, as every HTTP request does. */
    private function freshRunner(): ToolRunner
    {
        $config = Config::fromFile($this->site->paths->app . '/config.php');
        $app = App::boot($this->site->paths, $config, new FixedClock('2026-12-03T10:00:00Z'));
        return new ToolRunner(new ActorResolver($app->config, $app->users), new ErrorPresenter($app->paths, new FixedClock('2026-12-03T10:00:00Z')));
    }

    public function test_success_result(): void
    {
        $r = $this->runner->call($this->echo, ['n' => 2], self::ALICE);
        self::assertFalse($r['is_error']);
        self::assertSame(['who' => 'alice', 'n' => 2], $r['structured']);
        self::assertSame($r['structured'], json_decode($r['text'], true));
    }

    public function test_missing_claims_and_role(): void
    {
        self::assertSame('NotAllowed', $this->runner->call($this->echo, ['n' => 1], null)['structured']['error']);
        $r = $this->runner->call($this->publisherOnlyEcho, ['n' => 1], self::BOB);
        self::assertTrue($r['is_error']);
        self::assertSame('Forbidden', $r['structured']['error']);
        self::assertSame(['required_role' => 'publisher'], $r['structured']['details']);
        self::assertFalse($this->runner->call($this->publisherOnlyEcho, ['n' => 1], self::ALICE)['is_error']);
    }

    public function test_removed_user_is_refused_on_next_call(): void
    {
        self::assertFalse($this->runner->call($this->echo, ['n' => 1], self::BOB)['is_error']);
        $this->rewriteConfigWithoutBob();
        $runner = $this->freshRunner();
        $r = $runner->call($this->echo, ['n' => 1], self::BOB);
        self::assertTrue($r['is_error']);
        self::assertSame('NotAllowed', $r['structured']['error']);
    }

    public function test_empty_success_result_text_is_an_empty_object(): void
    {
        $r = $this->runner->call($this->tool(static fn (): array => []), [], self::ALICE);
        self::assertFalse($r['is_error']);
        self::assertSame('{}', $r['text']);
    }

    public function test_a_list_result_is_an_internal_error(): void
    {
        $r = $this->runner->call($this->tool(static fn (): array => [1, 2]), [], self::ALICE);
        self::assertTrue($r['is_error']);
        self::assertSame('InternalError', $r['structured']['error']);
    }

    public function test_handler_does_not_run_when_refused(): void
    {
        $ran = false;
        $tool = new ToolDefinition('w', 'W', 'Writes.', ['type' => 'object', 'properties' => new \stdClass()], [], Role::Publisher,
            static function () use (&$ran): array {
                $ran = true;
                return [];
            });
        $this->runner->call($tool, [], null);
        $this->runner->call($tool, [], ['provider' => 'github', 'uid' => '99', 'client' => 'x']);
        $this->runner->call($tool, [], self::BOB);
        $this->runner->call($tool, ['extra' => 1], self::ALICE);
        self::assertFalse($ran);
    }

    public function test_bad_argument_shapes_become_tool_errors(): void
    {
        foreach ([[['n' => 'two'], '/n: must be an integer'], [[], '/n: is required'], [['n' => 1, 'extra' => true], '/extra: is not a known argument']] as [$args, $msg]) {
            $r = $this->runner->call($this->echo, $args, self::ALICE);
            self::assertTrue($r['is_error']);
            self::assertSame('ValidationFailed', $r['structured']['error']);
            $e = $r['structured']['details']['errors'][0];
            self::assertSame($msg, $e['path'] . ': ' . $e['message']);
        }
    }

    public function test_unknown_arguments_with_empty_properties(): void
    {
        $r = $this->runner->call($this->tool(static fn (): array => ['ok' => true]), ['x' => 1], self::ALICE);
        self::assertSame('/x', $r['structured']['details']['errors'][0]['path']);
    }

    public function test_domain_error_text_is_readable(): void
    {
        $r = $this->runner->call($this->conflictTool, [], self::ALICE);
        self::assertTrue($r['is_error']);
        self::assertStringStartsWith('Conflict: ', $r['text']);
        self::assertStringContainsString('"current_version": 3', $r['text']);
    }

    public function test_error_without_details_is_one_line(): void
    {
        $r = $this->runner->call($this->echo, ['n' => 1], null);
        self::assertSame('NotAllowed: Not allowed: sign-in required', $r['text']);
    }

    public function test_unexpected_errors_never_escape(): void
    {
        foreach ([
            static fn (): array => throw new \RuntimeException('disk full at /secret/path'),
            static fn (ToolArgs $a): array => ['x' => strlen([])],   // a PHP TypeError inside a handler
        ] as $handler) {
            $r = $this->runner->call($this->tool($handler), [], self::ALICE);
            self::assertTrue($r['is_error']);
            self::assertSame('InternalError', $r['structured']['error']);
            self::assertStringNotContainsString('/secret/path', $r['text']);
        }
        // Malformed claims (missing keys) must not throw either.
        self::assertTrue($this->runner->call($this->echo, ['n' => 1], ['provider' => 'github'])['is_error']);
    }

    public function test_register_glue_over_the_sdk(): void
    {
        $builder = new Builder();
        $builder->setServerInfo('test', '1');
        $this->runner->register($builder, $this->echo);
        $protocol = $builder->buildStateless();
        $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            'io.modelcontextprotocol/clientInfo' => ['name' => 'c', 'version' => '1']];
        $send = static function (string $method, array $params, ?AccessToken $token) use ($protocol, $meta): array {
            $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + ['_meta' => $meta]]);
            $headers = ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => $method, 'mcp-name' => $params['name'] ?? ''];
            return json_decode($protocol->handle($body, $headers, $token)->toJson(), true);
        };
        $alice = new AccessToken([], self::ALICE);

        $tool = $send('tools/list', [], $alice)['result']['tools'][0];
        self::assertSame(['echo', 'Echo', ['readOnlyHint' => true]], [$tool['name'], $tool['title'], $tool['annotations']]);

        $r = $send('tools/call', ['name' => 'echo', 'arguments' => ['n' => 2]], $alice)['result'];
        self::assertFalse($r['isError']);
        self::assertSame(['who' => 'alice', 'n' => 2], $r['structuredContent']);
        self::assertSame(['who' => 'alice', 'n' => 2], json_decode($r['content'][0]['text'], true));

        $r = $send('tools/call', ['name' => 'echo', 'arguments' => ['n' => 1, 'extra' => true]], $alice)['result'];
        self::assertTrue($r['isError']);
        self::assertSame('/extra', $r['structuredContent']['details']['errors'][0]['path']);

        $r = $send('tools/call', ['name' => 'echo', 'arguments' => ['n' => 1]], null)['result'];
        self::assertTrue($r['isError']);
        self::assertSame('NotAllowed', $r['structuredContent']['error']);
    }
}
