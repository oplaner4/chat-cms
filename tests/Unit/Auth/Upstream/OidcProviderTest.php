<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Auth\Upstream\OidcProvider;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class OidcProviderTest extends TestCase
{
    private const URL = 'https://idp.test/.well-known/openid-configuration';
    private TempSite $site;
    /** @var list<array<string,mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private static function json(array $d): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($d, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string> */
    private static function doc(array $over = []): array
    {
        return $over + [
            'issuer' => 'https://idp.test',
            'authorization_endpoint' => 'https://idp.test/auth',
            'token_endpoint' => 'https://idp.test/token',
            'userinfo_endpoint' => 'https://idp.test/userinfo',
        ];
    }

    /** @param list<Response> $responses */
    private function provider(array $responses, bool $requireVerified = true): OidcProvider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $store = new AuthStore($this->site->paths, new FixedClock('2026-12-03T10:00:00Z'));
        return new OidcProvider(self::URL, 'cid', 'secret', $requireVerified, new Client(['handler' => $stack]), $store);
    }

    /** @return list<Response> */
    private static function flow(array $userinfo): array
    {
        return [self::json(self::doc()), self::json(['access_token' => 't', 'token_type' => 'Bearer']), self::json($userinfo)];
    }

    public function test_authorization_url(): void
    {
        $p = $this->provider([self::json(self::doc())]);
        $r = $p->authorizationUrl('st', 'https://cms.test/cb');
        self::assertStringStartsWith('https://idp.test/auth?', $r['url']);
        parse_str((string) parse_url($r['url'], PHP_URL_QUERY), $q);
        self::assertSame('openid email profile', $q['scope']);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame('st', $q['state']);
        self::assertSame('https://idp.test', $p->issuer());
    }

    public function test_unverified_email_refused_by_default(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'email' => 'a@x.test', 'email_verified' => false]));
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertSame('Your e-mail address is not verified with the sign-in provider.', $e->getMessage());
        }
    }

    public function test_string_true_is_not_verified(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'email_verified' => 'true']));
        $this->expectException(UpstreamFailed::class);
        $p->identity('c', 'v', 'https://cms.test/cb');
    }

    public function test_xms_edov_true_counts_as_verified(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'name' => 'Alice', 'email' => 'a@x.test', 'xms_edov' => true]));
        self::assertEquals(new Identity('oidc', 'u1', 'Alice', 'a@x.test', true), $p->identity('c', 'v', 'https://cms.test/cb'));
    }

    public function test_xms_edov_string_is_not_verified(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'email' => 'a@x.test', 'xms_edov' => 'true']), false);
        self::assertFalse($p->identity('c', 'v', 'https://cms.test/cb')->emailVerified);
    }

    public function test_verified_email_gives_identity(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'name' => 'Alice', 'email' => 'a@x.test', 'email_verified' => true]));
        self::assertEquals(new Identity('oidc', 'u1', 'Alice', 'a@x.test', true), $p->identity('c', 'ver', 'https://cms.test/cb'));
        parse_str((string) $this->history[1]['request']->getBody(), $body);
        self::assertSame('ver', $body['code_verifier']);
    }

    public function test_unverified_allowed_when_not_required_and_name_fallbacks(): void
    {
        $p = $this->provider(self::flow(['sub' => 'u1', 'preferred_username' => 'ali']), false);
        self::assertEquals(new Identity('oidc', 'u1', 'ali', null, false), $p->identity('c', 'v', 'https://cms.test/cb'));
        $p = $this->provider(array_slice(self::flow(['sub' => 'u2']), 1), false); // discovery is cached
        self::assertSame('u2', $p->identity('c', 'v', 'https://cms.test/cb')->displayName);
    }

    public function test_missing_sub_refused(): void
    {
        $p = $this->provider(self::flow(['sub' => '', 'email_verified' => true]));
        $this->expectException(UpstreamFailed::class);
        $p->identity('c', 'v', 'https://cms.test/cb');
    }

    private static function idToken(array $claims): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return $b64('{"alg":"RS256"}') . '.' . $b64(json_encode($claims, JSON_THROW_ON_ERROR)) . '.sig';
    }

    public function test_oidc_issuer_mismatch_refused(): void
    {
        // userinfo from another issuer
        $p = $this->provider(self::flow(['sub' => 'u1', 'iss' => 'https://evil.test', 'email_verified' => true]));
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed) {
            self::addToAssertionCount(1);
        }
        // ID token from another issuer (discovery is cached from here on)
        $p = $this->provider([
            self::json(['access_token' => 't', 'token_type' => 'Bearer', 'id_token' => self::idToken(['iss' => 'https://evil.test', 'sub' => 'u1'])]),
            self::json(['sub' => 'u1', 'email_verified' => true]),
        ]);
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed) {
            self::addToAssertionCount(1);
        }
        // The matching issuer (and an absent one) is accepted; the identity stays ('oidc', sub).
        $p = $this->provider([
            self::json(['access_token' => 't', 'token_type' => 'Bearer', 'id_token' => self::idToken(['iss' => 'https://idp.test', 'sub' => 'u1'])]),
            self::json(['sub' => 'u1', 'iss' => 'https://idp.test', 'name' => 'Alice', 'email_verified' => true]),
        ]);
        self::assertEquals(new Identity('oidc', 'u1', 'Alice', null, true), $p->identity('c', 'v', 'https://cms.test/cb'));
    }

    /** @return list<Response> discovery cached by an earlier call: token (with ID token) and userinfo */
    private static function tokenFlow(array $idClaims, array $userinfo): array
    {
        return [
            self::json(['access_token' => 't', 'token_type' => 'Bearer', 'id_token' => self::idToken($idClaims + ['iss' => 'https://idp.test'])]),
            self::json($userinfo),
        ];
    }

    public function test_verification_in_the_id_token_counts(): void
    {
        // Entra's userinfo has no email_verified and no xms_edov; only its ID token can carry them.
        $this->provider([self::json(self::doc())])->authorizationUrl('s', 'https://cms.test/cb');
        foreach (['xms_edov' => true, 'email_verified' => true] as $claim => $v) {
            $p = $this->provider(self::tokenFlow(['sub' => 'u1', 'email' => 'a@x.test', $claim => $v], ['sub' => 'u1', 'name' => 'Alice', 'email' => 'a@x.test']));
            self::assertEquals(new Identity('oidc', 'u1', 'Alice', 'a@x.test', true), $p->identity('c', 'v', 'https://cms.test/cb'), $claim);
        }
        // The e-mail of the ID token is used when userinfo has none.
        $p = $this->provider(self::tokenFlow(['sub' => 'u1', 'email' => 'a@x.test', 'xms_edov' => true], ['sub' => 'u1', 'name' => 'Alice']));
        self::assertEquals(new Identity('oidc', 'u1', 'Alice', 'a@x.test', true), $p->identity('c', 'v', 'https://cms.test/cb'));
    }

    public function test_id_token_verification_of_another_address_does_not_count(): void
    {
        $this->provider([self::json(self::doc())])->authorizationUrl('s', 'https://cms.test/cb');
        $p = $this->provider(self::tokenFlow(['sub' => 'u1', 'email' => 'a@x.test', 'xms_edov' => true], ['sub' => 'u1', 'email' => 'b@x.test']), false);
        $who = $p->identity('c', 'v', 'https://cms.test/cb');
        self::assertSame('b@x.test', $who->email);
        self::assertFalse($who->emailVerified);
        // Without an e-mail in the ID token its flag vouches for nothing.
        $p = $this->provider(self::tokenFlow(['sub' => 'u1', 'xms_edov' => true], ['sub' => 'u1', 'email' => 'a@x.test']), false);
        self::assertFalse($p->identity('c', 'v', 'https://cms.test/cb')->emailVerified);
    }

    public function test_userinfo_of_another_subject_is_refused(): void
    {
        $this->provider([self::json(self::doc())])->authorizationUrl('s', 'https://cms.test/cb');
        $p = $this->provider(self::tokenFlow(['sub' => 'u1'], ['sub' => 'u2', 'email_verified' => true]));
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertSame(UpstreamFailed::GENERIC, $e->getMessage());
            self::assertStringContainsString('subject', (string) $e->detail);
        }
    }

    public function test_failures_keep_their_cause_for_the_log(): void
    {
        // Token endpoint error: the provider's own description (Entra: AADSTS…), never shown to the person.
        $p = $this->provider([self::json(self::doc()), new Response(401, ['Content-Type' => 'application/json'], '{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret provided."}')]);
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertSame(UpstreamFailed::GENERIC, $e->getMessage());
            self::assertStringContainsString('invalid_client', (string) $e->detail);
            self::assertStringContainsString('AADSTS7000215', (string) $e->detail);
        }
        // Issuer mismatch names both issuers.
        $p = $this->provider([self::json(['access_token' => 't', 'token_type' => 'Bearer', 'id_token' => self::idToken(['iss' => 'https://other.test', 'sub' => 'u1'])]), self::json(['sub' => 'u1'])]);
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertStringContainsString('https://other.test', (string) $e->detail);
            self::assertStringContainsString('https://idp.test', (string) $e->detail);
        }
        // Discovery that cannot be read.
        $this->site->destroy();
        $this->site = TempSite::create();
        $p = $this->provider([new Response(404)]);
        try {
            $p->authorizationUrl('s', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertStringContainsString('discovery', (string) $e->detail);
        }
    }

    public function test_discovery_must_be_complete_and_https(): void
    {
        foreach ([self::doc(['userinfo_endpoint' => 'http://idp.test/userinfo']), array_diff_key(self::doc(), ['issuer' => 1])] as $bad) {
            $p = $this->provider([self::json($bad)]);
            try {
                $p->authorizationUrl('s', 'https://cms.test/cb');
                self::fail('expected UpstreamFailed');
            } catch (UpstreamFailed) {
                self::assertTrue(true);
            }
        }
    }

    public function test_discovery_is_cached_across_instances(): void
    {
        $this->provider([self::json(self::doc())])->authorizationUrl('s', 'https://cms.test/cb');
        $before = count($this->history);
        $this->provider([])->authorizationUrl('s', 'https://cms.test/cb');
        self::assertSame($before, count($this->history));
    }

    public function test_token_error_is_generic(): void
    {
        $p = $this->provider([self::json(self::doc()), new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant","error_description":"LEAK"}')]);
        try {
            $p->identity('c', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertSame(UpstreamFailed::GENERIC, $e->getMessage());
        }
    }
}
