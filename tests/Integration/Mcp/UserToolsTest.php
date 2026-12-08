<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Actor;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Role;
use ChatCms\Tests\Support\McpHarness;
use ChatCms\Users\ManagedUser;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class UserToolsTest extends TestCase
{
    private const GITHUB = ['provider' => 'github', 'client_id' => 'cid', 'client_secret' => 'secret', 'trusted_email_domains' => ['example.com']];

    private McpHarness $h;

    protected function setUp(): void
    {
        $this->h = McpHarness::create(null, ['signin' => self::GITHUB]);
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** A person added from the chat who has already signed in once. */
    private function link(McpHarness $h, string $email, Role $role, string $uid, string $name): void
    {
        $h->app->users->update(static function (array $all) use ($email, $role, $uid, $name): array {
            $all[] = new ManagedUser($email, $role, $name, 'github', $uid, 'github:9', '2026-12-01T10:00:00Z', '2026-12-02T10:00:00Z');
            return [$all, null];
        });
    }

    /** @return array<string, array<mixed>> list_users entries by e-mail, or by id when there is none */
    private function listed(string $as = 'carol'): array
    {
        $r = $this->h->call('list_users', [], $as);
        self::assertFalse($r['is_error'], $r['text']);
        $out = [];
        foreach ($r['structured']['users'] as $u) {
            $out[$u['email'] ?? $u['id']] = $u;
        }
        return $out;
    }

    /** @return list<string> the user.* audit actions, newest first */
    private function userActions(): array
    {
        $actions = array_column($this->h->app->audit->read(200), 'action');
        return array_values(array_filter($actions, static fn (string $a): bool => str_starts_with($a, 'user.')));
    }

    private function assertError(array $r, string $error, ?string $message = null): void
    {
        self::assertTrue($r['is_error'], $r['text']);
        self::assertSame($error, $r['structured']['error'], $r['text']);
        if ($message !== null) {
            self::assertStringContainsString($message, $r['structured']['message']);
        }
    }

    public function test_editor_and_publisher_get_forbidden(): void
    {
        $calls = [
            'list_users' => [],
            'add_user' => ['email' => 'jana@example.com', 'role' => 'editor'],
            'set_user_role' => ['user' => 'github:8', 'role' => 'publisher'],
            'remove_user' => ['user' => 'github:8'],
        ];
        foreach ($calls as $tool => $args) {
            self::assertSame(Role::Admin, $this->h->definition($tool)->minRole, $tool);
            foreach (['bob', 'alice'] as $as) {
                $r = $this->h->call($tool, $args, $as);
                $this->assertError($r, 'Forbidden');
                self::assertSame('admin', $r['structured']['details']['required_role'], "$tool as $as");
            }
        }
        self::assertFileDoesNotExist($this->h->app->users->file());
        self::assertTrue($this->h->definition('list_users')->annotations['read_only'] ?? false);
        self::assertTrue($this->h->definition('remove_user')->annotations['destructive'] ?? false);
    }

    public function test_add_list_set_remove_flow(): void
    {
        $added = $this->h->call('add_user', ['email' => ' Jana@Example.COM ', 'role' => 'editor'], 'carol');
        self::assertFalse($added['is_error'], $added['text']);
        self::assertSame(['name' => null, 'email' => 'jana@example.com', 'role' => 'editor', 'id' => null, 'source' => 'chat', 'status' => 'pending', 'added_by' => 'github:9', 'added_at' => '2026-12-03T10:00:00Z'], $added['structured']['user']);

        $list = $this->listed();
        self::assertSame(['github:7', 'github:8', 'github:9', 'jana@example.com'], array_keys($list));
        self::assertSame(['name' => 'carol', 'email' => null, 'role' => 'admin', 'id' => 'github:9', 'source' => 'config', 'status' => 'active'], $list['github:9']);
        self::assertSame('pending', $list['jana@example.com']['status']);

        $set = $this->h->call('set_user_role', ['user' => 'jana@example.com', 'role' => 'publisher'], 'carol');
        self::assertFalse($set['is_error'], $set['text']);
        self::assertSame('publisher', $set['structured']['user']['role']);
        self::assertSame('publisher', $this->listed()['jana@example.com']['role']);

        $removed = $this->h->call('remove_user', ['user' => 'JANA@example.com'], 'carol');
        self::assertFalse($removed['is_error'], $removed['text']);
        self::assertSame('jana@example.com', $removed['structured']['removed']['email']);
        self::assertArrayNotHasKey('jana@example.com', $this->listed());
        self::assertSame([], $this->h->app->users->all());

        self::assertSame(['user.removed', 'user.role_changed', 'user.added'], $this->userActions());
        $changed = $this->h->app->audit->read(1, null, 'user.role_changed')[0];
        self::assertSame('github:9', $changed['userId']);
        self::assertSame('editor', $changed['details']['from']);
        self::assertSame('publisher', $changed['details']['to']);
    }

    public function test_add_rejects_duplicate_and_invalid(): void
    {
        self::assertFalse($this->h->call('add_user', ['email' => 'jana@example.com', 'role' => 'editor'], 'carol')['is_error']);
        $this->link($this->h, 'dave@example.com', Role::Editor, '10', 'dave');

        $cases = [
            [['email' => ' JANA@example.com', 'role' => 'publisher'], '/email'],
            [['email' => 'dave@example.com', 'role' => 'editor'], '/email'],
            [['email' => 'not-an-email', 'role' => 'editor'], '/email'],
            [['email' => 'kim@example.com', 'role' => 'owner'], '/role'],
        ];
        foreach ($cases as [$args, $path]) {
            $r = $this->h->call('add_user', $args, 'carol');
            $this->assertError($r, 'ValidationFailed');
            self::assertSame($path, $r['structured']['details']['errors'][0]['path'], $r['text']);
        }
        self::assertCount(2, $this->h->app->users->all());
        self::assertSame(['user.added'], $this->userActions());
    }

    public function test_config_user_cannot_be_changed(): void
    {
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:8', 'role' => 'publisher'], 'carol'), 'NotAllowed', 'bob is set in config.php; change them there');
        $this->assertError($this->h->call('remove_user', ['user' => 'github:7'], 'carol'), 'NotAllowed', 'alice is set in config.php; change them there');
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:9', 'role' => 'editor'], 'carol'), 'NotAllowed', 'carol is set in config.php');
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:99', 'role' => 'editor'], 'carol'), 'NotFound', 'user github:99');
        $this->assertError($this->h->call('remove_user', ['user' => 'nobody@example.com'], 'carol'), 'NotFound', 'user nobody@example.com');
        $bad = $this->h->call('set_user_role', ['user' => 'github:8', 'role' => 'boss'], 'carol');
        $this->assertError($bad, 'ValidationFailed');
        self::assertSame('/role', $bad['structured']['details']['errors'][0]['path']);
        self::assertSame([], $this->userActions());
    }

    public function test_admin_cannot_change_self(): void
    {
        $this->link($this->h, 'dave@example.com', Role::Admin, '10', 'dave');
        $self = 'You cannot change your own access; ask another admin';
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:10', 'role' => 'editor'], 'dave'), 'NotAllowed', $self);
        $this->assertError($this->h->call('remove_user', ['user' => 'dave@example.com'], 'dave'), 'NotAllowed', $self);
        self::assertSame(Role::Admin, $this->h->app->users->findByEmail('dave@example.com')?->role);

        // Another admin can.
        self::assertFalse($this->h->call('set_user_role', ['user' => 'dave@example.com', 'role' => 'editor'], 'carol')['is_error']);
        self::assertSame(Role::Editor, $this->h->app->users->findByEmail('dave@example.com')?->role);
    }

    public function test_last_admin_is_protected_when_config_has_none(): void
    {
        $this->h->destroy();
        $this->h = McpHarness::create(null, ['signin' => self::GITHUB, 'users' => [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
        ]]);
        $this->link($this->h, 'dave@example.com', Role::Admin, '10', 'dave');
        $this->link($this->h, 'erin@example.com', Role::Admin, '11', 'erin');
        // A pending admin cannot sign in yet, so it does not count.
        $this->h->app->users->update(static function (array $all): array {
            $all[] = new ManagedUser('pat@example.com', Role::Admin, null, null, null, 'github:10', '2026-12-01T10:00:00Z', null);
            return [$all, null];
        });

        self::assertFalse($this->h->call('set_user_role', ['user' => 'erin@example.com', 'role' => 'editor'], 'dave')['is_error']);

        // erin's call was authorised while she was still an admin; the check runs on the current list.
        $stale = new Actor('github:11', 'erin', Role::Admin, 'test');
        foreach ([['set_user_role', ['user' => 'github:10', 'role' => 'publisher']], ['remove_user', ['user' => 'github:10']]] as [$tool, $args]) {
            try {
                ($this->h->definition($tool)->handler)(new ToolArgs($args), $stale);
                $refused = null;
            } catch (NotAllowed $e) {
                $refused = $e->reason;
            }
            self::assertSame('dave is the last admin', $refused, $tool);
        }
        self::assertSame(Role::Admin, $this->h->app->users->findByEmail('dave@example.com')?->role);

        // The last admin cannot step down either.
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:10', 'role' => 'editor'], 'dave'), 'NotAllowed', 'dave is the last admin');
        $this->assertError($this->h->call('remove_user', ['user' => 'github:10'], 'dave'), 'NotAllowed', 'dave is the last admin');
        self::assertCount(3, $this->h->app->users->all());
    }

    public function test_remove_revokes_and_next_call_is_refused(): void
    {
        $this->link($this->h, 'dave@example.com', Role::Editor, '10', 'dave');
        $app = $this->h->app;
        $store = new AuthStore($app->paths, $app->clock);
        $family = (new TokenFamilies($store, $app->clock, $app->audit))->start('github:10', 'client-1', 'http://localhost:8080/mcp');
        (new BrowserSessions($store, new Cookies($app->config), $app->clock))->start(new Response(), new Identity('github', '10', 'dave'));
        self::assertFalse($this->h->call('describe_site', [], 'dave')['is_error']);

        $r = $this->h->call('remove_user', ['user' => 'github:10'], 'carol');
        self::assertFalse($r['is_error'], $r['text']);
        self::assertSame(['families' => 1, 'sessions' => 1], $r['structured']['revoked']);
        self::assertNotNull($store->get('oauth_families', $family)['revoked_at'] ?? null);
        self::assertSame(0, $store->count('sessions'));

        self::assertSame(['user.revoked', 'user.removed'], $this->userActions());
        $this->assertError($this->h->call('describe_site', [], 'dave'), 'NotAllowed');
        $this->expectException(NotAllowed::class);
        (new ActorResolver($app->config, $app->users))->resolve(['provider' => 'github', 'uid' => '10', 'client' => 'test']);
    }

    public function test_person_in_both_places(): void
    {
        $this->link($this->h, 'bob@example.com', Role::Publisher, '8', 'bob');
        $app = $this->h->app;
        $family = (new TokenFamilies(new AuthStore($app->paths, $app->clock), $app->clock, $app->audit))->start('github:8', 'client-1', 'http://localhost:8080/mcp');

        $list = $this->listed();
        self::assertSame(['github:7', 'bob@example.com', 'github:9'], array_keys($list));
        self::assertSame(['name' => 'bob', 'email' => 'bob@example.com', 'role' => 'editor', 'id' => 'github:8', 'source' => 'config', 'status' => 'active', 'also_in_chat' => true], $list['bob@example.com']);

        $this->assertError($this->h->call('set_user_role', ['user' => 'bob@example.com', 'role' => 'admin'], 'carol'), 'NotAllowed', 'bob is set in config.php');
        $this->assertError($this->h->call('set_user_role', ['user' => 'github:8', 'role' => 'admin'], 'carol'), 'NotAllowed', 'bob is set in config.php');

        $r = $this->h->call('remove_user', ['user' => 'github:8'], 'carol');
        self::assertFalse($r['is_error'], $r['text']);
        self::assertNull($r['structured']['revoked']);
        self::assertSame([], $app->users->all());
        self::assertSame(['user.removed'], $this->userActions());
        $record = (new AuthStore($app->paths, $app->clock))->get('oauth_families', $family);
        self::assertIsArray($record);
        self::assertNull($record['revoked_at']);
        self::assertSame('editor', $this->h->call('describe_site', [], 'bob')['structured']['you']['role']);
        self::assertSame(['name' => 'bob', 'email' => null, 'role' => 'editor', 'id' => 'github:8', 'source' => 'config', 'status' => 'active'], $this->listed()['github:8']);
    }

    public function test_add_refused_with_dev_signin(): void
    {
        foreach ([['signin' => ['provider' => 'dev']], []] as $config) {
            $h = McpHarness::create(null, $config);
            try {
                $r = $h->call('add_user', ['email' => 'jana@example.com', 'role' => 'editor'], 'carol');
                $this->assertError($r, 'NotAllowed', 'signin');
                self::assertStringContainsString('trusted_email_domains', $r['structured']['message']);
                self::assertFileDoesNotExist($h->app->users->file());
                self::assertSame([], $h->app->audit->read(10, null, 'user.added'));
            } finally {
                $h->destroy();
            }
        }
    }

    public function test_github_message_names_the_primary_verified_address(): void
    {
        $text = $this->h->call('add_user', ['email' => 'kim@other.org', 'role' => 'editor'], 'carol')['structured']['message'];
        self::assertStringContainsString('primary, verified e-mail of their GitHub account', $text);
    }

    public function test_message_contains_connector_url(): void
    {
        $trusted = $this->h->call('add_user', ['email' => 'jana@example.com', 'role' => 'editor'], 'carol')['structured']['message'];
        self::assertStringContainsString('http://localhost:8080/mcp', $trusted);
        self::assertStringContainsString('sign in with jana@example.com', $trusted);
        self::assertStringNotContainsString('Access starts once', $trusted);

        $other = $this->h->call('add_user', ['email' => 'Kim@Other.org', 'role' => 'publisher'], 'carol')['structured']['message'];
        self::assertStringContainsString('http://localhost:8080/mcp', $other);
        self::assertStringContainsString('sign in with kim@other.org', $other);
        self::assertStringContainsString('Access starts once your sign-in provider confirms this address.', $other);
    }
}
