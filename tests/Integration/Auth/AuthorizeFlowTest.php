<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Role;
use ChatCms\Users\ManagedUser;
use ChatCms\Tests\Support\FakeUpstream;
use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class AuthorizeFlowTest extends TestCase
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

    private static function alice(): Identity
    {
        return new Identity('github', '7', 'alice');
    }

    private function authorize(string $clientId, string $redirect = self::REDIRECT, array $overrides = []): ResponseInterface
    {
        [, $challenge] = OAuthHarness::pkce();
        return $this->h->browse('GET', OAuthHarness::authorizeUri($clientId, $redirect, $challenge, $overrides));
    }

    private static function assertErrorPage(ResponseInterface $res, int $status = 400): void
    {
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('', $res->getHeaderLine('Location'));
        self::assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
        self::assertStringContainsString("frame-ancestors 'none'", $res->getHeaderLine('Content-Security-Policy'));
        self::assertStringNotContainsString('code=', (string) $res->getBody());
    }

    private static function assertRedirectError(ResponseInterface $res, string $redirect, string $error): array
    {
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $loc = $res->getHeaderLine('Location');
        self::assertStringStartsWith($redirect . '?', $loc);
        $q = OAuthHarness::query($loc);
        self::assertSame($error, $q['error'] ?? null, $loc);
        self::assertSame(OAuthHarness::BASE, $q['iss'] ?? null);
        self::assertArrayNotHasKey('code', $q);
        return $q;
    }

    private function flows(): int
    {
        return $this->h->auth->store->count('flows');
    }

    public function test_full_login_issues_working_tokens(): void
    {
        $t = $this->h->fullLogin(self::alice());
        self::assertNotEmpty($t['access_token']);
        self::assertNotEmpty($t['refresh_token']);
        $jti = json_decode((string) base64_decode(strtr(explode('.', $t['access_token'])[1], '-_', '+/')), true)['jti'];
        self::assertTrue($this->h->auth->families->isAccessTokenActive($jti));
        $family = $this->h->auth->families->familyOfAccessToken($jti);
        self::assertSame('github:7', $family['user_id']);
        self::assertSame(OAuthHarness::RESOURCE, $family['resource']);

        $rows = $this->h->app->audit->read(10, null, 'signin');
        self::assertCount(1, $rows);
        self::assertSame(['provider' => 'github', 'uid' => '7', 'client_id' => $t['client_id']], $rows[0]['details']);
        self::assertSame('github:7', $rows[0]['userId']);
        self::assertSame(0, $this->flows(), 'flow deleted after continue');
        self::assertArrayNotHasKey('chatcms_flow', $this->h->jar);
        self::assertArrayHasKey('chatcms_session', $this->h->jar, 'browser session started');
        // The upstream exchange got the verifier from the flow and our callback URL.
        $ex = $this->h->upstream->exchanges[0];
        self::assertSame('upstream-code', $ex['code']);
        self::assertSame(OAuthHarness::BASE . '/oauth/callback', $ex['redirect_uri']);
        self::assertContains($ex['verifier'], $this->h->upstream->issued);
    }

    public function test_consent_page_shows_client_and_redirect(): void
    {
        $id = $this->h->registerClient(self::REDIRECT, 'Acme <Desktop>');
        $res = $this->authorize($id);
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('Acme &lt;Desktop&gt;', $html);
        self::assertStringContainsString('http://<strong>127.0.0.1</strong>:33418/cb', $html);
        self::assertStringContainsString('this computer', $html, 'loopback warning');
        self::assertStringContainsString("Edit this website's content. Your role comes from this site's allow-list.", str_replace('&#039;', "'", $html));
        self::assertStringContainsString('action="/oauth/consent"', $html);
        self::assertStringContainsString('value="approve"', $html);
        self::assertStringContainsString('value="deny"', $html);
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame('DENY', $res->getHeaderLine('X-Frame-Options'));
        $csp = $res->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString("form-action 'self'", $csp);
        // Chrome applies form-action to the redirect after the POST: upstream (approve) and client (deny).
        self::assertStringContainsString(FakeUpstream::ORIGIN, $csp);
        self::assertStringContainsString('http://127.0.0.1:33418', $csp);
        $cookies = OAuthHarness::setCookies($res);
        self::assertArrayHasKey('chatcms_flow', $cookies);
        self::assertSame(600, $cookies['chatcms_flow'][1]);
        self::assertSame(1, $this->flows());

        $https = $this->h->registerClient('https://app.example.org/oauth/cb', 'Web');
        $html = (string) $this->authorize($https, 'https://app.example.org/oauth/cb')->getBody();
        self::assertStringContainsString('https://<strong>app.example.org</strong>/oauth/cb', $html);
        self::assertStringNotContainsString('this computer', $html);
    }

    public function test_cimd_client_host_is_shown(): void
    {
        $url = 'https://client.example.net/oauth/meta.json';
        $this->h->auth->store->put('cimd', $url, ['client_id' => $url, 'client_name' => 'Meta Client', 'redirect_uris' => ['https://client.example.net/cb']], 3600);
        $res = $this->authorize($url, 'https://client.example.net/cb');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $html = (string) $res->getBody();
        self::assertStringContainsString('Meta Client', $html);
        self::assertStringContainsString('client.example.net', $html);
        self::assertStringContainsString('published by', $html);
    }

    public function test_no_code_without_consent(): void
    {
        $id = $this->h->registerClient();
        $consent = $this->authorize($id);
        self::assertSame(200, $consent->getStatusCode());
        $csrf = OAuthHarness::csrf($consent);

        // Skip the consent POST; forge the callback with any state.
        $this->h->signInAs(self::alice());
        self::assertErrorPage($this->h->browse('GET', '/oauth/callback?code=x&state=' . str_repeat('a', 64)));
        self::assertErrorPage($this->h->browse('GET', '/oauth/callback?code=x'));
        // Continue without a completed flow (consent page CSRF, no identity).
        self::assertErrorPage($this->h->browse('POST', '/oauth/continue', ['csrf' => $csrf]));
        self::assertSame([], $this->h->upstream->exchanges, 'upstream never asked');

        // A state issued for another browser's flow is refused in this one, even when this
        // browser's own flow was approved and waits for its callback (login CSRF).
        $victimUp = $this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']);
        self::assertSame(302, $victimUp->getStatusCode());
        $victimJar = $this->h->jar;
        $this->h->jar = [];
        $attacker = $this->authorize($id);
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($attacker), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->jar = $victimJar;
        self::assertErrorPage($this->h->browse('GET', '/oauth/callback?code=x&state=' . $state));
        self::assertSame([], $this->h->upstream->exchanges);
        // ... and the state is single use: the attacker cannot use it afterwards either.
        $res = $this->h->request('GET', '/oauth/callback?code=x&state=' . $state, [], ['chatcms_flow' => '']);
        self::assertErrorPage($res);
        self::assertSame(1, $this->h->auth->store->count('states'), 'only the victim\'s own state is left');
    }

    public function test_upstream_state_is_single_use(): void
    {
        $id = $this->h->registerClient();
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        self::assertSame(64, strlen($state));
        $this->h->signInAs(self::alice());
        self::assertSame(200, $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state)->getStatusCode());
        self::assertErrorPage($this->h->browse('GET', '/oauth/callback?code=x&state=' . $state));
    }

    public function test_consent_is_bound_to_client_and_redirect(): void
    {
        // Loopback ports do not count (RFC 8252 §7.3): another path is another redirect URI.
        $other = 'http://127.0.0.1:33418/other';
        $a = $this->h->auth->clients->register(['redirect_uris' => [self::REDIRECT, $other], 'client_name' => 'A'])->clientId;
        $b = $this->h->registerClient(self::REDIRECT, 'B');

        $this->h->authorizeAndContinue($a, self::REDIRECT, self::alice());
        self::assertArrayHasKey('chatcms_consent', $this->h->jar);

        // Client B in the same browser: consent page again.
        self::assertSame(200, $this->authorize($b)->getStatusCode());
        // Same client A, a different registered redirect URI: consent page again.
        self::assertSame(200, $this->authorize($a, $other)->getStatusCode());
        // Same A + same URI: straight to the upstream.
        $res = $this->authorize($a);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringStartsWith(FakeUpstream::ORIGIN . '/authorize?', $res->getHeaderLine('Location'));

        // A consent cookie that is not ours (unknown id) gives the consent page.
        $this->h->jar['chatcms_consent'] = str_repeat('b', 64);
        self::assertSame(200, $this->authorize($a)->getStatusCode());

        // Consent expires after 30 days.
        $this->h->jar = [];
        $this->h->authorizeAndContinue($a, self::REDIRECT, self::alice());
        $this->h->clock->advance('+31 days');
        self::assertSame(200, $this->authorize($a)->getStatusCode());
    }

    public function test_deny_redirects_access_denied(): void
    {
        $id = $this->h->registerClient();
        $res = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'deny']);
        $q = self::assertRedirectError($res, self::REDIRECT, 'access_denied');
        self::assertSame('st-123', $q['state']);
        self::assertSame(0, $this->flows());
        self::assertArrayNotHasKey('chatcms_consent', $this->h->jar);
        self::assertSame(0, $this->h->auth->store->count('states'));
    }

    public function test_csrf_and_flow_cookie_required(): void
    {
        $id = $this->h->registerClient();
        $csrf = OAuthHarness::csrf($this->authorize($id));
        self::assertErrorPage($this->h->browse('POST', '/oauth/consent', ['csrf' => str_repeat('0', 64), 'decision' => 'approve']));
        self::assertErrorPage($this->h->browse('POST', '/oauth/consent', ['decision' => 'approve']));
        self::assertErrorPage($this->h->request('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']));
        self::assertErrorPage($this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'maybe']));
        self::assertSame(0, $this->h->auth->store->count('states'));
        // the right one still works
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']);
        self::assertSame(302, $up->getStatusCode());

        // /oauth/continue needs the CSRF of the issued page.
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->signInAs(self::alice());
        $issued = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(200, $issued->getStatusCode());
        self::assertStringContainsString('http://127.0.0.1:33418', $issued->getHeaderLine('Content-Security-Policy'));
        self::assertErrorPage($this->h->browse('POST', '/oauth/continue', ['csrf' => $csrf]));
        self::assertErrorPage($this->h->request('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]));
        self::assertSame(302, $this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)])->getStatusCode());
        // single use
        self::assertErrorPage($this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]));
    }

    public function test_flow_expires_after_ten_minutes(): void
    {
        $id = $this->h->registerClient();
        $csrf = OAuthHarness::csrf($this->authorize($id));
        $this->h->clock->advance('+5 minutes');
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']);
        self::assertSame(302, $up->getStatusCode());
        // updating the flow does not extend it
        $this->h->clock->advance('+5 minutes');
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->signInAs(self::alice());
        self::assertErrorPage($this->h->browse('GET', '/oauth/callback?code=x&state=' . $state));
    }

    public function test_pkce_plain_and_missing_are_refused(): void
    {
        $id = $this->h->registerClient();
        [, $challenge] = OAuthHarness::pkce();
        $cases = [
            ['code_challenge_method' => 'plain'],
            ['code_challenge_method' => null],
            ['code_challenge' => null],
            ['code_challenge' => null, 'code_challenge_method' => null],
            ['code_challenge' => 'short'],
            ['code_challenge' => str_repeat('a', 42) . '+'],
        ];
        foreach ($cases as $o) {
            $res = $this->h->browse('GET', OAuthHarness::authorizeUri($id, self::REDIRECT, $challenge, $o));
            $q = self::assertRedirectError($res, self::REDIRECT, 'invalid_request');
            self::assertSame('st-123', $q['state']);
        }
        self::assertSame(0, $this->flows());
        self::assertArrayNotHasKey('chatcms_flow', $this->h->jar);
    }

    public function test_resource_must_be_this_server(): void
    {
        $id = $this->h->registerClient();
        foreach (['https://other/mcp', OAuthHarness::BASE, OAuthHarness::RESOURCE . '/', null] as $resource) {
            self::assertRedirectError($this->authorize($id, self::REDIRECT, ['resource' => $resource]), self::REDIRECT, 'invalid_target');
        }
        self::assertRedirectError($this->authorize($id, self::REDIRECT, ['response_type' => 'token']), self::REDIRECT, 'unsupported_response_type');
        // no state from the client: none in the response
        $q = self::assertRedirectError($this->authorize($id, self::REDIRECT, ['resource' => null, 'state' => null]), self::REDIRECT, 'invalid_target');
        self::assertArrayNotHasKey('state', $q);
        self::assertSame(0, $this->flows());
    }

    public function test_unknown_client_or_redirect_never_redirects(): void
    {
        $id = $this->h->registerClient();
        self::assertErrorPage($this->authorize('c_000000000000000000000000'));
        self::assertErrorPage($this->authorize('https://evil.example/x', 'https://evil.example/cb'));
        self::assertErrorPage($this->authorize($id, 'http://127.0.0.1:9999/other'), 400); // loopback path differs
        self::assertErrorPage($this->authorize($id, 'http://127.0.0.1:33418/cb/'));
        self::assertErrorPage($this->authorize($id, 'https://evil.example/cb'));
        self::assertErrorPage($this->authorize($id, self::REDIRECT, ['redirect_uri' => null]));
        self::assertErrorPage($this->authorize($id, self::REDIRECT, ['client_id' => null]));
        // even with bad PKCE as well, never a redirect
        self::assertErrorPage($this->authorize($id, 'https://evil.example/cb', ['code_challenge_method' => 'plain']));
        self::assertSame(0, $this->flows());
        $log = (string) file_get_contents($this->h->site->paths->data . '/logs/auth-errors.log');
        $line = json_decode(explode("\n", trim($log))[0], true);
        self::assertSame(['at', 'incident', 'class', 'message'], array_keys($line));
    }

    public function test_denied_identity_gets_nothing(): void
    {
        $id = $this->h->registerClient();
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];

        $this->h->signInAs(new Identity('github', '999', 'mallory'));
        $res = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('This account is not allowed to edit this site.', (string) $res->getBody());
        self::assertArrayNotHasKey('chatcms_session', OAuthHarness::setCookies($res));
        self::assertArrayNotHasKey('chatcms_session', $this->h->jar);
        self::assertSame(0, $this->h->auth->store->count('sessions'));
        $rows = $this->h->app->audit->read(10, null, 'signin.denied');
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['userId']);
        self::assertSame(['provider' => 'github', 'uid' => '999', 'display_name' => 'mallory'], $rows[0]['details']);
        self::assertSame([], $this->h->app->audit->read(10, null, 'signin'));
        // the flow cannot be continued
        self::assertErrorPage($this->h->browse('POST', '/oauth/continue', ['csrf' => str_repeat('0', 64)]));
        self::assertSame(0, $this->flows());

        // The upstream fails (unverified e-mail, error): denied page with its message.
        $this->h->jar = [];
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->upstream->willFail(new UpstreamFailed('Your e-mail address is not verified.'));
        $res = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('Your e-mail address is not verified.', (string) $res->getBody());
        self::assertArrayNotHasKey('chatcms_session', $this->h->jar);
        self::assertSame(0, $this->flows());
        self::assertCount(2, $this->h->app->audit->read(10, null, 'signin.denied'));

        // A failure with a cause: the person sees the generic message, the cause goes to the auth error log.
        $this->h->jar = [];
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->upstream->willFail(new UpstreamFailed(UpstreamFailed::GENERIC, 'token endpoint: invalid_client: AADSTS7000215'));
        $res = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(403, $res->getStatusCode());
        self::assertStringNotContainsString('AADSTS7000215', (string) $res->getBody());
        $log = (string) file_get_contents($this->h->site->paths->data . '/logs/auth-errors.log');
        self::assertStringContainsString('token endpoint: invalid_client: AADSTS7000215', $log);

        // The upstream reports an error itself (person cancelled): denied page, nothing exchanged.
        $this->h->jar = [];
        $before = count($this->h->upstream->exchanges);
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $res = $this->h->browse('GET', '/oauth/callback?error=access_denied&state=' . $state);
        self::assertSame(403, $res->getStatusCode());
        self::assertSame($before, count($this->h->upstream->exchanges));
        self::assertSame(0, $this->flows());
    }

    private function deniedPage(Identity $who): string
    {
        $this->h->jar = [];
        $id = $this->h->registerClient();
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $state = OAuthHarness::query($up->getHeaderLine('Location'))['state'];
        $this->h->signInAs($who);
        $res = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(403, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function test_denied_page_shows_the_account_only_while_there_is_no_admin(): void
    {
        // No admin anywhere (the harness has a publisher and an editor): the line to paste into config.php.
        $body = $this->deniedPage(new Identity('oidc', 'AAAA-sub-1', "O'Brien"));
        self::assertStringContainsString('No admin is set up yet', $body);
        self::assertStringContainsString(htmlspecialchars("['provider' => 'oidc', 'id' => 'AAAA-sub-1', 'name' => 'O\\'Brien', 'role' => 'admin'],", ENT_QUOTES), $body);

        // A pending chat admin is not an admin yet.
        $this->h->app->users->update(static fn (array $all): array => [[...$all, new ManagedUser('p@x.test', Role::Admin, null, null, null, 'github:7', '2026-12-03T10:00:00Z', null)], null]);
        self::assertStringContainsString('AAAA-sub-2', $this->deniedPage(new Identity('oidc', 'AAAA-sub-2', 'Eve')));

        // A linked chat admin is.
        $this->h->app->users->update(static fn (array $all): array => [[...$all, new ManagedUser('c@x.test', Role::Admin, 'Carol', 'github', '42', 'github:7', '2026-12-03T10:00:00Z', '2026-12-03T10:00:00Z')], null]);
        $body = $this->deniedPage(new Identity('oidc', 'AAAA-sub-3', 'Eve'));
        self::assertStringContainsString('This account is not allowed to edit this site.', $body);
        self::assertStringNotContainsString('AAAA-sub-3', $body);
        self::assertStringNotContainsString('No admin is set up yet', $body);
    }

    public function test_denied_page_hides_the_account_when_config_has_an_admin(): void
    {
        $this->h->reconfigure(static function (array $c): array {
            $c['users'][] = ['provider' => 'github', 'id' => 1, 'name' => 'root', 'role' => 'admin'];
            return $c;
        });
        $body = $this->deniedPage(new Identity('oidc', 'AAAA-sub-4', 'Eve'));
        self::assertStringContainsString('This account is not allowed to edit this site.', $body);
        self::assertStringNotContainsString('AAAA-sub-4', $body);
    }

    public function test_response_has_iss_and_state(): void
    {
        $id = $this->h->registerClient();
        $r = $this->h->authorizeAndContinue($id, self::REDIRECT, self::alice());
        self::assertStringStartsWith(self::REDIRECT . '?', $r['location']);
        $q = OAuthHarness::query($r['location']);
        self::assertSame('st-123', $q['state']);
        self::assertSame('http://localhost:8080', $q['iss']);
        self::assertNotEmpty($q['code']);

        // No client state: none in the response.
        $this->h->jar = [];
        [, $challenge] = OAuthHarness::pkce();
        $res = $this->h->browse('GET', OAuthHarness::authorizeUri($id, self::REDIRECT, $challenge, ['state' => null]));
        $res = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($res), 'decision' => 'approve']);
        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $issued = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertStringContainsString('alice', (string) $issued->getBody());
        self::assertStringContainsString('publisher', (string) $issued->getBody());
        self::assertStringContainsString('Test Client', (string) $issued->getBody());
        $res = $this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]);
        $q = OAuthHarness::query($res->getHeaderLine('Location'));
        self::assertArrayNotHasKey('state', $q);
        self::assertSame('http://localhost:8080', $q['iss']);
    }

    public function test_second_approve_is_refused_and_the_first_state_keeps_its_verifier(): void
    {
        $id = $this->h->registerClient();
        $csrf = OAuthHarness::csrf($this->authorize($id));
        $first = $this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']);
        self::assertSame(302, $first->getStatusCode());
        $state = OAuthHarness::query($first->getHeaderLine('Location'))['state'];

        // A second Approve (double click, back button) is refused and issues no second state.
        self::assertErrorPage($this->h->browse('POST', '/oauth/consent', ['csrf' => $csrf, 'decision' => 'approve']));
        self::assertSame(1, $this->h->auth->store->count('states'));

        // The first state still completes, with the verifier issued together with it.
        $this->h->signInAs(self::alice());
        $issued = $this->h->browse('GET', '/oauth/callback?code=x&state=' . $state);
        self::assertSame(200, $issued->getStatusCode(), (string) $issued->getBody());
        self::assertSame($this->h->upstream->issued[$state], $this->h->upstream->exchanges[0]['verifier']);
        self::assertSame(302, $this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)])->getStatusCode());
    }

    public function test_refusal_at_continue_is_audited_and_ends_the_session(): void
    {
        $id = $this->h->registerClient();
        $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($this->authorize($id)), 'decision' => 'approve']);
        $this->h->signInAs(self::alice());
        $issued = $this->h->browse('GET', '/oauth/callback?code=x&state=' . OAuthHarness::query($up->getHeaderLine('Location'))['state']);
        self::assertSame(200, $issued->getStatusCode());
        self::assertSame(1, $this->h->auth->store->count('sessions'));

        // alice is removed from the allow-list while the issued page is open.
        $this->h->reconfigure(static function (array $c): array {
            $c['users'] = array_values(array_filter($c['users'], static fn (array $u): bool => $u['id'] !== 7));
            return $c;
        });
        $res = $this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]);
        self::assertSame(403, $res->getStatusCode());
        self::assertSame('', $res->getHeaderLine('Location'));
        self::assertSame(0, $this->h->auth->store->count('sessions'));
        self::assertArrayNotHasKey('chatcms_session', $this->h->jar);
        $rows = $this->h->app->audit->read(10, null, 'signin.denied');
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['userId']);
        self::assertSame(['provider' => 'github', 'uid' => '7', 'display_name' => 'alice', 'client_id' => $id], $rows[0]['details']);
    }

    public function test_loopback_redirect_port_is_ignored(): void
    {
        $id = $this->h->registerClient('http://127.0.0.1:33418/cb');
        $asked = 'http://127.0.0.1:40000/cb';
        $r = $this->h->authorizeAndContinue($id, $asked, self::alice());
        self::assertStringStartsWith($asked . '?', $r['location']);
        $t = $this->h->exchange($id, $asked, $r['code'], $r['verifier']);
        self::assertSame(200, $t['status'], json_encode($t['json']));

        // Consent is remembered across loopback ports.
        $res = $this->authorize($id, 'http://127.0.0.1:50000/cb');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringStartsWith(FakeUpstream::ORIGIN . '/authorize?', $res->getHeaderLine('Location'));

        // localhost and [::1] too; scheme, host, path and query must still match.
        $this->h->jar = [];
        $local = $this->h->registerClient('http://localhost:33418/cb?x=1');
        self::assertSame(200, $this->authorize($local, 'http://localhost:40000/cb?x=1')->getStatusCode());
        self::assertErrorPage($this->authorize($local, 'http://localhost:40000/cb?x=2'));
        self::assertErrorPage($this->authorize($local, 'http://127.0.0.1:33418/cb?x=1'));
        $v6 = $this->h->registerClient('http://[::1]:33418/cb');
        self::assertSame(200, $this->authorize($v6, 'http://[::1]:40000/cb')->getStatusCode());
        self::assertErrorPage($this->authorize($id, 'http://127.0.0.1:40000/cb/'));
        self::assertErrorPage($this->authorize($id, 'http://127.0.0.1:40000/other'));

        // https stays exact.
        $web = $this->h->registerClient('https://app.example.org/cb');
        self::assertErrorPage($this->authorize($web, 'https://app.example.org:8443/cb'));
        $webPort = $this->h->registerClient('https://app.example.org:8443/cb');
        self::assertErrorPage($this->authorize($webPort, 'https://app.example.org:9443/cb'));
    }

    public function test_unknown_scopes_are_ignored(): void
    {
        $id = $this->h->registerClient();
        foreach (['site offline_access', 'openid', 'admin', ''] as $scope) {
            $this->h->jar = [];
            [$verifier, $challenge] = OAuthHarness::pkce();
            $res = $this->h->browse('GET', OAuthHarness::authorizeUri($id, self::REDIRECT, $challenge, ['scope' => $scope]));
            self::assertSame(200, $res->getStatusCode(), "scope '$scope': " . $res->getHeaderLine('Location'));
            $up = $this->h->browse('POST', '/oauth/consent', ['csrf' => OAuthHarness::csrf($res), 'decision' => 'approve']);
            $this->h->signInAs(self::alice());
            $issued = $this->h->browse('GET', '/oauth/callback?code=x&state=' . OAuthHarness::query($up->getHeaderLine('Location'))['state']);
            $res = $this->h->browse('POST', '/oauth/continue', ['csrf' => OAuthHarness::csrf($issued)]);
            $code = OAuthHarness::query($res->getHeaderLine('Location'))['code'];
            $t = $this->h->exchange($id, self::REDIRECT, $code, $verifier, ['scope' => $scope]);
            self::assertSame(200, $t['status'], json_encode($t['json']));
            $claims = json_decode((string) base64_decode(strtr(explode('.', $t['json']['access_token'])[1], '-_', '+/')), true);
            self::assertSame(['site'], $claims['scopes']);

            // Refresh asking for unknown scopes as well.
            $refresh = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $id, 'refresh_token' => $t['json']['refresh_token'], 'scope' => 'site offline_access']);
            self::assertSame(200, $refresh->getStatusCode(), (string) $refresh->getBody());
        }
    }

    public function test_rate_limits(): void
    {
        for ($i = 0; $i < 60; $i++) {
            self::assertSame(400, $this->h->request('GET', '/oauth/authorize?client_id=nope')->getStatusCode());
        }
        $res = $this->h->request('GET', '/oauth/authorize?client_id=nope');
        self::assertSame(429, $res->getStatusCode());
        self::assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        // another IP is unaffected
        $this->h->ip = '203.0.113.6';
        self::assertSame(400, $this->h->request('GET', '/oauth/authorize?client_id=nope')->getStatusCode());
    }
}
