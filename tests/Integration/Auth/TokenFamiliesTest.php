<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Store\AuditLog;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class TokenFamiliesTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private AuthStore $store;
    private TokenFamilies $families;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->store = new AuthStore($this->site->paths, $this->clock);
        $this->families = new TokenFamilies($this->store, $this->clock, new AuditLog($this->site->paths, $this->clock));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** @return array{0:string, 1:string, 2:string} family id, jti, refresh id */
    private function family(string $user, string $client = 'c_000000000000000000000001'): array
    {
        $f = $this->families->start($user, $client, 'https://cms.example.com/mcp');
        $jti = bin2hex(random_bytes(8));
        $rid = bin2hex(random_bytes(8));
        $this->families->addAccessToken($f, $jti, $this->now() + 3600);
        $this->families->addRefreshToken($f, $rid, $this->now() + 30 * 86400);
        return [$f, $jti, $rid];
    }

    public function test_start_and_lookup(): void
    {
        [$f, $jti] = $this->family('github:7');
        self::assertMatchesRegularExpression('/^f_[0-9a-f]{24}$/D', $f);
        self::assertTrue($this->families->isAccessTokenActive($jti));
        self::assertSame(
            ['family_id' => $f, 'user_id' => 'github:7', 'client_id' => 'c_000000000000000000000001', 'resource' => 'https://cms.example.com/mcp', 'client_name' => null],
            $this->families->familyOfAccessToken($jti),
        );
        $named = $this->families->start('github:7', 'c_000000000000000000000002', 'https://cms.example.com/mcp', 'Claude');
        $this->families->addAccessToken($named, 'jti-named', $this->now() + 3600);
        self::assertSame('Claude', $this->families->familyOfAccessToken('jti-named')['client_name']);
        self::assertFalse($this->families->isAccessTokenActive('nope'));
        self::assertNull($this->families->familyOfAccessToken('nope'));
    }

    public function test_access_token_expires(): void
    {
        [, $jti] = $this->family('github:7');
        $this->clock->advance('+3599 seconds');
        self::assertTrue($this->families->isAccessTokenActive($jti));
        $this->clock->advance('+1 second');
        self::assertFalse($this->families->isAccessTokenActive($jti));
    }

    public function test_present_refresh_token_states(): void
    {
        [$f, $jti, $rid] = $this->family('github:7');
        self::assertSame('ok', $this->families->presentRefreshToken($rid));
        self::assertSame('unknown', $this->families->presentRefreshToken('never-seen'));

        $this->families->rotate($rid);
        self::assertSame('grace', $this->families->presentRefreshToken($rid));
        $this->clock->advance('+30 seconds');
        $this->families->rotate($rid); // a retry does not restart the window
        self::assertSame('grace', $this->families->presentRefreshToken($rid));
        $this->clock->advance('+1 second');
        self::assertSame('reused', $this->families->presentRefreshToken($rid));

        self::assertFalse($this->families->isAccessTokenActive($jti));
        self::assertSame('refresh token reuse', $this->store->get('oauth_families', $f)['reason']);
        $rows = (new AuditLog($this->site->paths, $this->clock))->read(10, null, 'oauth.refresh_reuse');
        self::assertCount(1, $rows);
        self::assertSame(['family_id' => $f, 'client_id' => 'c_000000000000000000000001', 'user_id' => 'github:7'], $rows[0]['details']);
    }

    public function test_refresh_token_of_revoked_family_or_expired_is_unknown(): void
    {
        [$f, , $rid] = $this->family('github:7');
        [, , $rid2] = $this->family('github:7');
        $this->families->revokeFamily($f, 'test');
        self::assertSame('unknown', $this->families->presentRefreshToken($rid));
        $this->clock->advance('P31D');
        self::assertSame('unknown', $this->families->presentRefreshToken($rid2));
    }

    public function test_family_lives_as_long_as_its_newest_refresh_token(): void
    {
        [$f, , $rid] = $this->family('github:7');
        $this->clock->advance('P20D');
        $this->families->rotate($rid);
        $rid2 = bin2hex(random_bytes(8));
        $this->families->addRefreshToken($f, $rid2, $this->now() + 30 * 86400);
        $this->clock->advance('P20D');
        self::assertSame('ok', $this->families->presentRefreshToken($rid2));
        self::assertNotNull($this->store->get('oauth_families', $f));
    }

    public function test_revoke_by_user(): void
    {
        [, $a] = $this->family('github:7');
        [, $b] = $this->family('github:7', 'c_000000000000000000000002');
        [, $c] = $this->family('github:8');

        self::assertSame(2, $this->families->revokeByUser('github:7'));
        self::assertFalse($this->families->isAccessTokenActive($a));
        self::assertFalse($this->families->isAccessTokenActive($b));
        self::assertTrue($this->families->isAccessTokenActive($c));
        self::assertSame(0, $this->families->revokeByUser('github:7'));
    }

    public function test_token_revoked_is_audited_once_per_family(): void
    {
        [, , $rid] = $this->family('github:7');
        $audit = new AuditLog($this->site->paths, $this->clock);
        $this->families->revokeToken($rid);
        $this->families->revokeToken($rid);
        $this->families->revokeToken('unknown-token');
        $rows = $audit->read(10, null, 'token.revoked');
        self::assertCount(1, $rows);
        self::assertSame(['client_id' => 'c_000000000000000000000001'], $rows[0]['details']);
    }

    public function test_revoke_token(): void
    {
        [, $jti1, $rid1] = $this->family('github:7');
        [, $jti2] = $this->family('github:7');
        [, $jti3] = $this->family('github:7');

        $this->families->revokeToken($rid1);
        $this->families->revokeToken($jti2);
        $this->families->revokeToken('unknown-token');

        self::assertFalse($this->families->isAccessTokenActive($jti1));
        self::assertFalse($this->families->isAccessTokenActive($jti2));
        self::assertTrue($this->families->isAccessTokenActive($jti3));
    }
}
