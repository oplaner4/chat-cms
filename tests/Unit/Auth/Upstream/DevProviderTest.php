<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Upstream;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Upstream\DevProvider;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Auth\Upstream\UpstreamFactory;
use ChatCms\Config;
use ChatCms\Error\SchemaError;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class DevProviderTest extends TestCase
{
    private TempSite $site;
    private AuthStore $store;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->store = new AuthStore($this->site->paths, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function factory(?array $signin, bool $dev): UpstreamFactory
    {
        return new UpstreamFactory(new Config('https://cms.test', false, 30, [], [], $signin), $dev, $this->store);
    }

    public function test_refused_when_dev_auth_is_off(): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('The dev sign-in provider needs CHATCMS_DEV_AUTH=1');
        $this->factory(['provider' => 'dev'], false)->provider();
    }

    public function test_unconfigured_signin(): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('Sign-in is not configured');
        $this->factory(null, true)->provider();
    }

    public function test_factory_builds_each_provider(): void
    {
        self::assertSame('dev', $this->factory(['provider' => 'dev'], true)->provider()->name());
        self::assertSame('github', $this->factory(['provider' => 'github', 'client_id' => 'a', 'client_secret' => 'b'], false)->provider()->name());
        self::assertSame('oidc', $this->factory(['provider' => 'oidc', 'discovery_url' => 'https://i.test/d', 'client_id' => 'a', 'client_secret' => 'b'], false)->provider()->name());
    }

    public function test_authorization_url_points_at_dev_page(): void
    {
        $r = (new DevProvider($this->store, 'https://cms.test'))->authorizationUrl('a b', 'https://cms.test/cb');
        self::assertSame('https://cms.test/signin/dev?state=a%20b', $r['url']);
        self::assertNotSame('', $r['verifier']);
    }

    public function test_code_is_single_use(): void
    {
        $p = new DevProvider($this->store, 'https://cms.test');
        $code = $p->mintCode('github', '42', 'alice');
        self::assertEquals(new Identity('github', '42', 'alice'), $p->identity($code, 'x', 'y'));
        $this->expectException(UpstreamFailed::class);
        $p->identity($code, 'x', 'y');
    }

    public function test_unknown_code_refused(): void
    {
        $this->expectException(UpstreamFailed::class);
        (new DevProvider($this->store, 'https://cms.test'))->identity('nope', 'x', 'y');
    }

    public function test_code_expires_after_120_seconds(): void
    {
        $p = new DevProvider($this->store, 'https://cms.test');
        $code = $p->mintCode('dev', '1', 'a');
        $this->clock->advance('+121 seconds');
        $this->expectException(UpstreamFailed::class);
        $p->identity($code, 'x', 'y');
    }
}
