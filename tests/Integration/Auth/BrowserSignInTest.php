<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Tests\Support\FakeUpstream;
use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class BrowserSignInTest extends TestCase
{
    /** @var list<OAuthHarness> */
    private array $harnesses = [];

    protected function tearDown(): void
    {
        foreach ($this->harnesses as $h) {
            $h->destroy();
        }
    }

    private function harness(array $config = [], bool $devAuth = false, bool $fake = true): OAuthHarness
    {
        return $this->harnesses[] = OAuthHarness::create($config, $devAuth, $fake);
    }

    private function dev(): OAuthHarness
    {
        return $this->harness(['signin' => ['provider' => 'dev']], true, false);
    }

    private static function bob(): Identity
    {
        return new Identity('github', '8', 'bob');
    }

    /** GET /signin?return=… → upstream → callback; returns the callback response. */
    private static function signIn(OAuthHarness $h, ?string $return, ?Identity $who = null): ResponseInterface
    {
        $res = $h->browse('GET', '/signin' . ($return === null ? '' : '?return=' . rawurlencode($return)));
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringStartsWith(FakeUpstream::ORIGIN . '/authorize?', $res->getHeaderLine('Location'));
        $q = OAuthHarness::query($res->getHeaderLine('Location'));
        self::assertSame(OAuthHarness::BASE . '/oauth/callback', $q['redirect_uri']);
        $h->signInAs($who ?? self::bob());
        return $h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $q['state']]));
    }

    /** The dev provider's page for the state in $location (a /signin/dev URL). */
    private static function devPage(OAuthHarness $h, string $location): array
    {
        self::assertStringStartsWith(OAuthHarness::BASE . '/signin/dev?state=', $location);
        $page = $h->browse('GET', $location);
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        return ['page' => $page, 'state' => OAuthHarness::query($location)['state'], 'csrf' => OAuthHarness::csrf($page)];
    }

    public function test_browser_signin_redirects_to_return(): void
    {
        $h = $this->harness();
        $res = $h->browse('GET', '/signin?return=' . rawurlencode('/_preview/about/'));
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertArrayHasKey('chatcms_flow', OAuthHarness::setCookies($res));
        $flows = iterator_to_array($h->auth->store->all('flows'), false);
        self::assertCount(1, $flows);
        self::assertSame('browser', $flows[0]['kind']);
        self::assertSame('/_preview/about/', $flows[0]['return']);
        self::assertArrayNotHasKey('client_id', $flows[0]);

        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $h->signInAs(self::bob());
        $res = $h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $state]));
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('/_preview/about/', $res->getHeaderLine('Location'));
        $cookies = OAuthHarness::setCookies($res);
        self::assertSame(0, $cookies['chatcms_flow'][1]);
        self::assertSame(8 * 3600, $cookies['chatcms_session'][1]);
        self::assertSame(0, $h->auth->store->count('flows'));
        self::assertSame(1, $h->auth->store->count('sessions'));

        $rows = $h->app->audit->read(10, null, 'signin');
        self::assertCount(1, $rows);
        self::assertSame(['provider' => 'github', 'uid' => '8', 'client_id' => null], $rows[0]['details']);
        self::assertSame('github:8', $rows[0]['userId']);

        // The state was single use.
        $again = $h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $state]));
        self::assertSame(400, $again->getStatusCode());
    }

    public function test_return_parameter_is_site_relative_only(): void
    {
        $cases = [
            'https://evil.example' => '/',
            '//evil.example' => '/',
            '//evil.example/_preview/' => '/',
            '/\\evil.example' => '/',
            '\\\\evil.example' => '/',
            'evil' => '/',
            'javascript:alert(1)' => '/',
            "/_preview/\x01" => '/',
            "/_preview/\r\nX: y" => '/',
            '' => '/',
            '/' . str_repeat('a', 2000) => '/',
            '/_preview/a/?x=1#top' => '/_preview/a/?x=1#top',
            '/' . str_repeat('a', 1999) => '/' . str_repeat('a', 1999),
        ];
        foreach ($cases as $return => $expected) {
            $h = $this->harness();
            $res = self::signIn($h, $return);
            self::assertSame(302, $res->getStatusCode(), $return);
            self::assertSame($expected, $res->getHeaderLine('Location'), $return);
        }
        // Without a return parameter the person lands on the signed-in page.
        $h = $this->harness();
        self::assertSame('/signin', self::signIn($h, null)->getHeaderLine('Location'));
        $res = $h->browse('GET', '/signin');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('Signed in as bob', (string) $res->getBody());
    }

    public function test_denied_identity_gets_no_session(): void
    {
        $h = $this->harness();
        $res = self::signIn($h, '/_preview/', new Identity('github', '99', 'mallory'));
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('not allowed', (string) $res->getBody());
        self::assertArrayNotHasKey('chatcms_session', OAuthHarness::setCookies($res));
        self::assertSame(0, $h->auth->store->count('sessions'));
        self::assertCount(0, $h->app->audit->read(10, null, 'signin'));
        self::assertSame('99', $h->app->audit->read(10, null, 'signin.denied')[0]['details']['uid']);
        self::assertSame(302, $h->browse('GET', '/_preview/')->getStatusCode());

        // Upstream failure: denied page, nothing issued.
        $h = $this->harness();
        $res = $h->browse('GET', '/signin');
        $h->signInAs(null);
        $res = $h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => OAuthHarness::query($res->getHeaderLine('Location'))['state']]));
        self::assertSame(403, $res->getStatusCode());
        self::assertSame(0, $h->auth->store->count('sessions'));
    }

    public function test_callback_needs_the_flow_of_this_browser(): void
    {
        $h = $this->harness();
        $res = $h->browse('GET', '/signin?return=/x');
        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $h->signInAs(self::bob());
        // Same state, another browser (no flow cookie): refused, and the state is spent.
        $res = $h->request('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $state]));
        self::assertSame(400, $res->getStatusCode());
        self::assertArrayNotHasKey('chatcms_session', OAuthHarness::setCookies($res));
        self::assertSame(400, $h->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $state]))->getStatusCode());
        self::assertSame(0, $h->auth->store->count('sessions'));
    }

    public function test_signin_is_rate_limited(): void
    {
        $h = $this->harness();
        for ($i = 0; $i < 60; $i++) {
            self::assertSame(302, $h->request('GET', '/signin')->getStatusCode());
        }
        $res = $h->request('GET', '/signin');
        self::assertSame(429, $res->getStatusCode());
        self::assertNotSame('', $res->getHeaderLine('Retry-After'));
    }

    public function test_signed_in_page(): void
    {
        $h = $this->harness();
        self::signIn($h, '/_preview/');
        $res = $h->browse('GET', '/signin');
        self::assertSame(200, $res->getStatusCode());
        $body = (string) $res->getBody();
        self::assertStringContainsString('Signed in as bob', $body);
        self::assertStringContainsString('action="/signout"', $body);
        self::assertStringContainsString('href="/_preview/"', $body);
        self::assertStringContainsString("frame-ancestors 'none'", $res->getHeaderLine('Content-Security-Policy'));
        self::assertSame(0, $h->auth->store->count('flows'));
        // Signed in already: a return parameter goes straight there, no new flow.
        $res = $h->browse('GET', '/signin?return=' . rawurlencode('/_preview/about/'));
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/_preview/about/', $res->getHeaderLine('Location'));
        self::assertSame(0, $h->auth->store->count('flows'));
    }

    public function test_signout(): void
    {
        $h = $this->harness();
        $h->app->preview->render();
        self::signIn($h, '/_preview/');
        self::assertSame(200, $h->browse('GET', '/_preview/')->getStatusCode());
        $page = $h->browse('GET', '/signin');
        $csrf = OAuthHarness::csrf($page);
        self::assertSame(1, $h->auth->store->count('csrf'));
        // The token is stable within the session (two tabs both work).
        self::assertSame($csrf, OAuthHarness::csrf($h->browse('GET', '/signin')));

        // Without or with a wrong CSRF token nothing happens.
        self::assertSame(400, $h->browse('POST', '/signout', [])->getStatusCode());
        self::assertSame(400, $h->browse('POST', '/signout', ['csrf' => str_repeat('0', 64)])->getStatusCode());
        self::assertSame(200, $h->browse('GET', '/_preview/')->getStatusCode());
        self::assertSame(405, $h->browse('GET', '/signout')->getStatusCode());

        $res = $h->browse('POST', '/signout', ['csrf' => $csrf]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringContainsString('Signed out', (string) $res->getBody());
        self::assertSame(0, OAuthHarness::setCookies($res)['chatcms_session'][1]);
        self::assertArrayNotHasKey('chatcms_session', $h->jar);
        self::assertSame(0, $h->auth->store->count('sessions'));
        self::assertSame(0, $h->auth->store->count('csrf'));
        $res = $h->browse('GET', '/_preview/');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/signin?return=%2F_preview%2F', $res->getHeaderLine('Location'));
    }

    public function test_new_signin_replaces_the_old_session(): void
    {
        $h = $this->harness();
        self::signIn($h, '/');
        $old = $h->jar['chatcms_session'];
        // bob leaves the allow-list; the browser still holds his session and signs in as alice.
        $h->reconfigure(static function (array $c): array {
            $c['users'] = array_values(array_filter($c['users'], static fn (array $u): bool => $u['name'] !== 'bob'));
            return $c;
        });
        self::signIn($h, '/', new Identity('github', '7', 'alice'));
        self::assertNotSame($old, $h->jar['chatcms_session']);
        self::assertSame(1, $h->auth->store->count('sessions'));
    }

    public function test_dev_page_is_404_unless_dev_provider_and_dev_auth(): void
    {
        $setups = [
            'no signin, fake upstream' => [[], false, true],
            'dev provider, dev auth off' => [['signin' => ['provider' => 'dev']], false, false],
            'github provider, dev auth on' => [['signin' => ['provider' => 'github', 'client_id' => 'x', 'client_secret' => 'y']], true, false],
        ];
        foreach ($setups as $label => [$config, $devAuth, $fake]) {
            $h = $this->harness($config, $devAuth, $fake);
            self::assertSame(404, $h->browse('GET', '/signin/dev?state=abc')->getStatusCode(), $label);
            self::assertSame(404, $h->browse('POST', '/signin/dev', ['state' => 'abc', 'csrf' => 'x', 'user' => 'github:7'])->getStatusCode(), $label);
            self::assertSame(0, $h->auth->store->count('dev_codes'), $label);
        }
    }

    public function test_dev_signin(): void
    {
        $h = $this->dev();
        $h->app->preview->render();
        $res = $h->browse('GET', '/signin?return=/_preview/');
        self::assertSame(302, $res->getStatusCode());
        $d = self::devPage($h, $res->getHeaderLine('Location'));
        $body = (string) $d['page']->getBody();
        self::assertStringContainsString('<form method="post" action="/signin/dev">', $body);
        self::assertStringContainsString('value="github:7"', $body);
        self::assertStringContainsString('value="github:8"', $body);
        self::assertStringContainsString('alice', $body);
        self::assertStringContainsString("frame-ancestors 'none'", $d['page']->getHeaderLine('Content-Security-Policy'));

        // Wrong CSRF, unknown user, unknown state, another browser: refused, no code minted.
        self::assertSame(400, $h->browse('POST', '/signin/dev', ['state' => $d['state'], 'csrf' => str_repeat('0', 64), 'user' => 'github:8'])->getStatusCode());
        self::assertSame(400, $h->browse('POST', '/signin/dev', ['state' => $d['state'], 'csrf' => $d['csrf'], 'user' => 'github:99'])->getStatusCode());
        self::assertSame(400, $h->browse('POST', '/signin/dev', ['state' => str_repeat('a', 64), 'csrf' => $d['csrf'], 'user' => 'github:8'])->getStatusCode());
        self::assertSame(400, $h->request('POST', '/signin/dev', ['state' => $d['state'], 'csrf' => $d['csrf'], 'user' => 'github:8'])->getStatusCode());
        self::assertSame(400, $h->request('GET', '/signin/dev?state=' . $d['state'])->getStatusCode());
        self::assertSame(0, $h->auth->store->count('dev_codes'));

        $res = $h->browse('POST', '/signin/dev', ['state' => $d['state'], 'csrf' => $d['csrf'], 'user' => 'github:8']);
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $location = $res->getHeaderLine('Location');
        self::assertStringStartsWith(OAuthHarness::BASE . '/oauth/callback?', $location);
        self::assertSame($d['state'], OAuthHarness::query($location)['state']);

        $res = $h->browse('GET', $location);
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('/_preview/', $res->getHeaderLine('Location'));
        self::assertSame(200, $h->browse('GET', '/_preview/')->getStatusCode());
        $rows = $h->app->audit->read(10, null, 'signin');
        self::assertSame(['provider' => 'github', 'uid' => '8', 'client_id' => null], $rows[0]['details']);
        // The code was single use.
        self::assertSame(0, $h->auth->store->count('dev_codes'));
    }

    public function test_dev_provider_drives_the_oauth_flow_too(): void
    {
        $h = $this->dev();
        $redirect = 'http://127.0.0.1:33418/cb';
        $clientId = $h->registerClient($redirect);
        [, $challenge] = OAuthHarness::pkce();
        $res = $h->browse('GET', OAuthHarness::authorizeUri($clientId, $redirect, $challenge));
        self::assertSame(200, $res->getStatusCode());
        $res = $h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($res), 'decision' => 'approve']);
        $d = self::devPage($h, $res->getHeaderLine('Location'));
        $res = $h->browse('POST', '/signin/dev', ['state' => $d['state'], 'csrf' => $d['csrf'], 'user' => 'github:7']);
        $issued = $h->browse('GET', $res->getHeaderLine('Location'));
        self::assertSame(200, $issued->getStatusCode(), (string) $issued->getBody());
        self::assertStringContainsString('Signed in as alice', (string) $issued->getBody());
        $res = $h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]);
        self::assertSame(302, $res->getStatusCode());
        self::assertArrayHasKey('code', OAuthHarness::query($res->getHeaderLine('Location')));
    }
}
