<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Users;

use ChatCms\Auth\Controllers\CallbackController;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Auth\Upstream\UpstreamProvider;
use ChatCms\Role;
use ChatCms\Tests\Support\OAuthHarness;
use ChatCms\Users\ManagedUser;
use ChatCms\Users\UserLinker;
use Nyholm\Psr7\Factory\Psr17Factory;

use PHPUnit\Framework\TestCase;

final class UserLinkingTest extends TestCase
{
    private const REDIRECT = 'http://127.0.0.1:33418/cb';

    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = OAuthHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    private function addPending(string $email, Role $role = Role::Editor): void
    {
        $this->h->app->users->update(static fn (array $all): array => [
            [...$all, new ManagedUser($email, $role, null, null, null, 'github:7', '2026-12-08T09:00:00Z', null)],
            null,
        ]);
    }

    /** @return array{0:int, 1:string} callback status and body for a fresh browser flow */
    private function callbackFor(Identity $who): array
    {
        $this->h->jar = [];
        $client = $this->h->registerClient(self::REDIRECT);
        [, $challenge] = OAuthHarness::pkce();
        $res = $this->h->browse('GET', OAuthHarness::authorizeUri($client, self::REDIRECT, $challenge));
        if ($res->getStatusCode() === 200) {
            $res = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($res), 'decision' => 'approve']);
        }
        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $this->h->signInAs($who);
        $cb = $this->h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $state]));
        return [$cb->getStatusCode(), (string) $cb->getBody()];
    }

    /**
     * Like callbackFor(), but the callback goes to a CallbackController wired like AuthApp's with $link
     * as its linker.
     * @param \Closure(Identity): bool $link
     * @return array{0:int, 1:string}
     */
    private function callbackWithLinker(Identity $who, \Closure $link): array
    {
        $this->h->jar = [];
        $client = $this->h->registerClient(self::REDIRECT);
        [, $challenge] = OAuthHarness::pkce();
        $res = $this->h->browse('GET', OAuthHarness::authorizeUri($client, self::REDIRECT, $challenge));
        if ($res->getStatusCode() === 200) {
            $res = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($res), 'decision' => 'approve']);
        }
        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $this->h->signInAs($who);

        $a = $this->h->auth;
        $app = $this->h->app;
        $upstream = $this->h->upstream;
        $controller = new CallbackController($app->config, $app->users, $a->clients, $a->server, $a->flows, $a->store, $a->sessions, $app->audit, $app->clock, $a->html, $a->errors, static fn (): UpstreamProvider => $upstream, $link);
        $query = ['code' => 'c', 'state' => $state];
        $cookies = implode('; ', array_map(static fn (string $k, string $v): string => "$k=$v", array_keys($this->h->jar), $this->h->jar));
        $req = (new Psr17Factory())->createServerRequest('GET', OAuthHarness::BASE . '/oauth/callback?' . http_build_query($query), ['REMOTE_ADDR' => OAuthHarness::IP])
            ->withQueryParams($query)
            ->withHeader('Cookie', $cookies);
        $cb = $controller->callback($req);
        return [$cb->getStatusCode(), (string) $cb->getBody()];
    }

    /** A second callback of the same identity links the entry first: this one's link() finds nothing pending. */
    public function test_identity_linked_by_a_concurrent_callback_signs_in(): void
    {
        $this->addPending('race@example.org');
        $who = new Identity('github', '60', 'Racer', 'race@example.org', true);
        $app = $this->h->app;
        $calls = 0;
        $otherCallbackFirst = static function (Identity $w) use ($app, &$calls): bool {
            $calls++;
            // The other callback links the entry ...
            self::assertTrue((new UserLinker($app->users, $app->config, $app->audit, $app->clock))->link($w));
            // ... so this one finds no pending entry left.
            return false;
        };

        [$status, $body] = $this->callbackWithLinker($who, $otherCallbackFirst);

        self::assertSame(200, $status, $body);
        self::assertSame(1, $calls);
        self::assertSame('race@example.org', $app->users->findLinked('github', '60')?->email);
        self::assertCount(0, $app->audit->read(10, null, 'signin.denied'));
        self::assertCount(1, $app->audit->read(10, null, 'signin'));
    }

    public function test_nothing_linked_and_still_not_allowed_is_denied_once(): void
    {
        $this->addPending('someone@example.org');
        $calls = 0;
        $nothingLinked = static function () use (&$calls): bool {
            $calls++;
            return false;
        };

        [$status, $body] = $this->callbackWithLinker(new Identity('github', '61', 'Stranger', 'stranger@example.org', true), $nothingLinked);

        self::assertSame(403, $status, $body);
        self::assertSame(1, $calls);
        self::assertNull($this->h->app->users->findLinked('github', '61'));
        self::assertCount(1, $this->h->app->audit->read(10, null, 'signin.denied'));
        self::assertCount(0, $this->h->app->audit->read(10, null, 'signin'));
    }

    public function test_verified_email_links_and_signs_in(): void
    {
        $this->addPending('new@example.org');
        $t = $this->h->fullLogin(new Identity('github', '42', 'Newbie', 'new@example.org', true));
        self::assertNotEmpty($t['access_token']);

        $u = $this->h->app->users->findLinked('github', '42');
        self::assertNotNull($u);
        self::assertSame('new@example.org', $u->email);
        self::assertSame('Newbie', $u->name);
        self::assertSame('2026-12-03T10:00:00Z', $u->linkedAt);

        $rows = $this->h->app->audit->read(10, null, 'user.linked');
        self::assertCount(1, $rows);
        self::assertSame(['email' => 'new@example.org', 'id' => 'github:42'], $rows[0]['details']);
    }

    public function test_trusted_domain_links_unverified_email(): void
    {
        $this->h->reconfigure(static fn (array $c): array => $c + ['signin' => ['provider' => 'github', 'client_id' => 'x', 'client_secret' => 'y', 'trusted_email_domains' => ['example.com']]]);
        $this->addPending('pat@example.com');
        $this->h->fullLogin(new Identity('github', '43', 'Pat', 'pat@example.com', false));
        self::assertNotNull($this->h->app->users->findLinked('github', '43'));
    }

    public function test_untrusted_unverified_email_is_denied(): void
    {
        $this->addPending('new@example.org');
        [$status] = $this->callbackFor(new Identity('github', '44', 'Mallory', 'new@example.org', false));
        self::assertSame(403, $status);
        self::assertNull($this->h->app->users->findLinked('github', '44'));
        self::assertTrue($this->h->app->users->findByEmail('new@example.org')?->pending());
        self::assertCount(0, $this->h->app->audit->read(10, null, 'user.linked'));
        $denied = $this->h->app->audit->read(10, null, 'signin.denied');
        self::assertSame('email_not_trusted', $denied[0]['details']['reason'] ?? null);
        self::assertStringNotContainsString('new@example.org', json_encode($denied));
    }

    public function test_plain_denial_has_no_reason(): void
    {
        [$status] = $this->callbackFor(new Identity('github', '49', 'Nobody', 'nobody@example.org', false));
        self::assertSame(403, $status);
        $denied = $this->h->app->audit->read(10, null, 'signin.denied');
        self::assertArrayNotHasKey('reason', $denied[0]['details']);
    }

    public function test_identity_already_linked_does_not_take_a_second_entry(): void
    {
        $this->addPending('a@example.org');
        $this->h->fullLogin(new Identity('github', '50', 'Twice', 'a@example.org', true));
        $this->addPending('b@example.org');
        $linker = new \ChatCms\Users\UserLinker($this->h->app->users, $this->h->app->config, $this->h->app->audit, $this->h->app->clock);
        self::assertFalse($linker->link(new Identity('github', '50', 'Twice', 'b@example.org', true)));
        self::assertTrue($this->h->app->users->findByEmail('b@example.org')?->pending());
        self::assertSame('a@example.org', $this->h->app->users->findLinked('github', '50')?->email);
    }

    public function test_links_case_insensitively(): void
    {
        $this->addPending('New.Person@Example.org');
        $this->h->fullLogin(new Identity('github', '45', 'NP', 'NEW.person@EXAMPLE.org', true));
        self::assertNotNull($this->h->app->users->findLinked('github', '45'));
    }

    public function test_linked_entry_is_not_taken_by_another_account(): void
    {
        $this->addPending('new@example.org');
        $this->h->fullLogin(new Identity('github', '46', 'First', 'new@example.org', true));
        [$status] = $this->callbackFor(new Identity('github', '47', 'Second', 'new@example.org', true));
        self::assertSame(403, $status);
        self::assertNull($this->h->app->users->findLinked('github', '47'));
        self::assertNotNull($this->h->app->users->findLinked('github', '46'));
    }

    public function test_later_email_change_keeps_access(): void
    {
        $this->addPending('new@example.org');
        $this->h->fullLogin(new Identity('github', '48', 'First', 'new@example.org', true));
        $this->h->fullLogin(new Identity('github', '48', 'First', 'other@elsewhere.net', false));
        self::assertCount(1, $this->h->app->audit->read(10, null, 'user.linked'));
    }
}
