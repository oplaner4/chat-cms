<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Tests\Support\OAuthHarness;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class UserRevocationTest extends TestCase
{
    public function test_revoke_ends_tokens_and_sessions_and_audits(): void
    {
        $h = OAuthHarness::create();
        try {
            $bob = new Identity('github', '8', 'bob');
            $h->fullLogin($bob);
            $h->fullLogin($bob);
            $h->fullLogin(new Identity('github', '7', 'alice'));
            // The last sign-in left alice's session in the jar; two more browsers for bob.
            $h->auth->sessions->start(new Response(), $bob);
            $h->auth->sessions->start(new Response(), $bob);
            self::assertSame(3, $h->auth->store->count('sessions'));

            self::assertSame(['families' => 2, 'sessions' => 2], $h->auth->revokeUser('github:8'));
            self::assertSame(1, $h->auth->store->count('sessions'));
            $rows = $h->app->audit->read(10, null, 'user.revoked');
            self::assertCount(1, $rows);
            self::assertNull($rows[0]['userId']);
            self::assertSame(['user' => 'github:8', 'families' => 2, 'sessions' => 2], $rows[0]['details']);
        } finally {
            $h->destroy();
        }
    }
}
