<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Mcp;

use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Role;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Users\ManagedUser;
use ChatCms\Users\UserStore;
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
        return new ActorResolver(Config::fromFile($file), $this->store());
    }

    private function store(): UserStore
    {
        return new UserStore($this->site->paths, new WriteLock($this->site->paths));
    }

    /** @param list<ManagedUser> $users */
    private function seed(array $users): void
    {
        $this->store()->update(static fn (array $before): array => [$users, null]);
    }

    private function managed(?string $provider, ?string $uid, Role $role = Role::Editor, ?string $name = 'Carol'): ManagedUser
    {
        return new ManagedUser('carol@example.com', $role, $name, $provider, $uid, 'github:7', '2026-12-01T10:00:00Z', $provider === null ? null : '2026-12-02T10:00:00Z');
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

    public function test_linked_managed_user_resolves_with_its_role(): void
    {
        $r = $this->resolver();
        $this->seed([$this->managed('github', '42', Role::Admin)]);
        $a = $r->resolve(['provider' => 'github', 'uid' => '42', 'client' => 'Claude']);
        self::assertSame('github:42', $a->id);
        self::assertSame('Carol', $a->name);
        self::assertSame(Role::Admin, $a->role);
    }

    public function test_managed_actor_without_name_uses_email(): void
    {
        $r = $this->resolver();
        $this->seed([$this->managed('github', '42', Role::Editor, null)]);
        self::assertSame('carol@example.com', $r->resolve(['provider' => 'github', 'uid' => '42', 'client' => 'x'])->name);
    }

    public function test_pending_entry_never_resolves(): void
    {
        $r = $this->resolver();
        $this->seed([$this->managed(null, null)]);
        $this->expectException(NotAllowed::class);
        $r->resolve(['provider' => 'github', 'uid' => '', 'client' => 'x']);
    }

    public function test_config_wins_over_managed_entry(): void
    {
        $r = $this->resolver();
        $this->seed([$this->managed('github', '7', Role::Admin, 'Mallory')]);
        $a = $r->resolve(['provider' => 'github', 'uid' => '7', 'client' => 'x']);
        self::assertSame(Role::Publisher, $a->role);
        self::assertSame('alice', $a->name);
    }

    public function test_config_user_lookup(): void
    {
        $r = $this->resolver();
        self::assertSame('alice', $r->configUser('github', '7')['name'] ?? null);
        self::assertNull($r->configUser('github', '99'));
    }

    public function test_config_users_resolve_when_users_json_is_corrupt(): void
    {
        $r = $this->resolver();
        file_put_contents($this->store()->file(), '{not json');
        self::assertSame('alice', $r->resolve(['provider' => 'github', 'uid' => '7', 'client' => 'x'])->name);
        $thrown = null;
        try {
            $r->resolve(['provider' => 'github', 'uid' => '42', 'client' => 'x']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(\RuntimeException::class, $thrown, 'a corrupt users.json must fail the lookup');
        self::assertNotInstanceOf(NotAllowed::class, $thrown, 'a corrupt users.json must not read as "not allowed"');
    }
}
