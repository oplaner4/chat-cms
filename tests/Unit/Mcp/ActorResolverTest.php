<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Mcp;

use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Role;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ActorResolverTest extends TestCase
{
    private ?TempSite $site = null;

    protected function tearDown(): void
    {
        $this->site?->destroy();
    }

    private function resolver(): ActorResolver
    {
        $this->site = TempSite::create();
        $file = $this->site->paths->app . '/config.php';
        file_put_contents($file, '<?php return ' . var_export([
            'base_url' => 'https://example.com',
            'users' => [
                ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
                ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
            ],
        ], true) . ';');
        return new ActorResolver(Config::fromFile($file));
    }

    public function test_resolves_current_role_and_name(): void
    {
        $a = $this->resolver()->resolve(['provider' => 'github', 'uid' => '7', 'client' => 'Claude']);
        self::assertSame('github:7', $a->id);
        self::assertSame('alice', $a->name);
        self::assertSame(Role::Publisher, $a->role);
        self::assertSame('Claude', $a->client);
    }

    public function test_unknown_user_or_provider_is_not_allowed(): void
    {
        foreach ([['provider' => 'github', 'uid' => '9'], ['provider' => 'oidc', 'uid' => '7']] as $c) {
            try {
                $this->resolver()->resolve($c + ['client' => 'x']);
                self::fail();
            } catch (NotAllowed $e) {
                self::assertStringContainsString('allow-list', $e->getMessage());
            }
        }
    }
}
