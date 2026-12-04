<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\ExchangeContext;
use ChatCms\Auth\Repositories\AuthCodeRepository;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Store\AuditLog;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class AuthCodeRepositoryTest extends TestCase
{
    public function test_second_presentation_is_audited_and_revokes_the_family(): void
    {
        $site = TempSite::create();
        try {
            $clock = new FixedClock('2026-12-03T10:00:00Z');
            $store = new AuthStore($site->paths, $clock);
            $audit = new AuditLog($site->paths, $clock);
            $families = new TokenFamilies($store, $clock, $audit);
            $repo = new AuthCodeRepository($store, $families, new ExchangeContext(null), $clock, audit: $audit);
            $family = $families->start('github:7', 'c_000000000000000000000001', 'https://cms.test/mcp');
            $store->put('oauth_codes', 'code1', [
                'client_id' => 'c_000000000000000000000001', 'user_id' => 'github:7', 'resource' => 'https://cms.test/mcp',
                'expires_at' => $clock->now()->getTimestamp() + 60, 'used' => false, 'family_id' => null,
            ], 60);

            self::assertFalse($repo->isAuthCodeRevoked('code1'));
            self::assertSame([], $audit->read(10, null, 'auth_code.reused'));
            $store->updateExisting('oauth_codes', 'code1', static fn (array $r): array => ['family_id' => $family] + $r, 60);
            self::assertTrue($repo->isAuthCodeRevoked('code1'));
            $rows = $audit->read(10, null, 'auth_code.reused');
            self::assertCount(1, $rows);
            self::assertSame(['client_id' => 'c_000000000000000000000001'], $rows[0]['details']);
            self::assertNotNull($store->get('oauth_families', $family)['revoked_at']);
        } finally {
            $site->destroy();
        }
    }
}
