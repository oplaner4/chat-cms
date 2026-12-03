<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Upstream;

use ChatCms\Auth\Upstream\GitHubProvider;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Error\UpstreamFailed;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class GitHubProviderTest extends TestCase
{
    /** @var list<array<string,mixed>> */
    private array $history = [];

    /** @param list<Response> $responses */
    private function provider(array $responses): GitHubProvider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new GitHubProvider('cid', 'secret', new Client(['handler' => $stack]));
    }

    public function test_authorization_url_has_client_state_scope_and_pkce(): void
    {
        $r = $this->provider([])->authorizationUrl('st4te', 'https://cms.test/cb');
        parse_str((string) parse_url($r['url'], PHP_URL_QUERY), $q);
        self::assertSame('cid', $q['client_id']);
        self::assertSame('st4te', $q['state']);
        self::assertSame('read:user', $q['scope']);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $r['verifier'], true)), '+/', '-_'), '='), $q['code_challenge']);
    }

    public function test_identity_from_token_and_user(): void
    {
        $p = $this->provider([
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"t","token_type":"bearer"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1234567,"login":"alice","email":"a@example.com"}'),
        ]);
        $i = $p->identity('code', 'the-verifier', 'https://cms.test/cb');
        self::assertEquals(new Identity('github', '1234567', 'alice', 'a@example.com', null), $i);
        parse_str((string) $this->history[0]['request']->getBody(), $body);
        self::assertSame('the-verifier', $body['code_verifier']);
        self::assertCount(2, $this->history, 'no extra e-mail API call');
    }

    public function test_upstream_error_is_generic(): void
    {
        $p = $this->provider([new Response(200, ['Content-Type' => 'application/json'], '{"error":"bad_verification_code","error_description":"SECRET-DETAIL"}')]);
        try {
            $p->identity('code', 'v', 'https://cms.test/cb');
            self::fail('expected UpstreamFailed');
        } catch (UpstreamFailed $e) {
            self::assertSame(UpstreamFailed::GENERIC, $e->getMessage());
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    public function test_http_failure_on_user_call(): void
    {
        $p = $this->provider([
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"t","token_type":"bearer"}'),
            new Response(500, [], 'boom'),
        ]);
        $this->expectException(UpstreamFailed::class);
        $p->identity('code', 'v', 'https://cms.test/cb');
    }
}
