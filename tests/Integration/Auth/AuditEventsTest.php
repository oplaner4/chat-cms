<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;

final class AuditEventsTest extends TestCase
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

    public function test_audit_events(): void
    {
        $alice = new Identity('github', '7', 'alice');
        $clientId = $this->h->registerClient(self::REDIRECT, 'Acme Chat');

        // consent approve -> consent.given
        $first = $this->h->authorizeAndContinue($clientId, self::REDIRECT, $alice);
        $rows = $this->h->app->audit->read(10, null, 'consent.given');
        self::assertCount(1, $rows);
        self::assertSame(['client_id' => $clientId, 'client_name' => 'Acme Chat'], $rows[0]['details']);

        // code used twice -> auth_code.reused (the second exchange fails)
        $ok = $this->h->exchange($clientId, self::REDIRECT, $first['code'], $first['verifier']);
        self::assertSame(200, $ok['status']);
        self::assertSame([], $this->h->app->audit->read(10, null, 'auth_code.reused'));
        $again = $this->h->exchange($clientId, self::REDIRECT, $first['code'], $first['verifier']);
        self::assertSame(400, $again['status']);
        $rows = $this->h->app->audit->read(10, null, 'auth_code.reused');
        self::assertCount(1, $rows);
        self::assertSame(['client_id' => $clientId], $rows[0]['details']);

        // a fresh login, then /oauth/revoke -> token.revoked
        $login = $this->h->fullLogin($alice);
        self::assertSame([], $this->h->app->audit->read(10, null, 'token.revoked'));
        $res = $this->h->request('POST', '/oauth/revoke', ['token' => $login['refresh_token']]);
        self::assertSame(200, $res->getStatusCode());
        $rows = $this->h->app->audit->read(10, null, 'token.revoked');
        self::assertCount(1, $rows);
        self::assertSame(['client_id' => $login['client_id']], $rows[0]['details']);

        // an unknown token revokes nothing and logs nothing
        $this->h->request('POST', '/oauth/revoke', ['token' => 'nonsense']);
        self::assertCount(1, $this->h->app->audit->read(10, null, 'token.revoked'));
    }
}
