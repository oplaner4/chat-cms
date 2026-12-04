<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Config;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BrowserSessionsTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private BrowserSessions $b;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->b = new BrowserSessions(
            new AuthStore($this->site->paths, $this->clock),
            new Cookies(new Config('https://example.com', false, 20, [])),
            $this->clock,
        );
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function started(): ResponseInterface
    {
        return $this->b->start(new Response(), new Identity('github', '42', 'Ada', 'a@x.cz', true));
    }

    private function requestWith(ResponseInterface $r): ServerRequestInterface
    {
        preg_match('/^(__Host-chatcms_session=[^;]+)/', $r->getHeaderLine('Set-Cookie'), $m);
        return (new ServerRequest('GET', '/'))->withHeader('Cookie', $m[1]);
    }

    public function test_start_sets_cookie_and_current_returns_identity(): void
    {
        $r = $this->started();
        self::assertStringContainsString('Max-Age=28800', $r->getHeaderLine('Set-Cookie'));
        self::assertSame(['provider' => 'github', 'uid' => '42', 'name' => 'Ada'], $this->b->current($this->requestWith($r)));
    }

    public function test_session_id_is_not_stored_in_clear(): void
    {
        $r = $this->started();
        preg_match('/chatcms_session=([0-9a-f]{64})/', $r->getHeaderLine('Set-Cookie'), $m);
        self::assertSame([], glob($this->site->paths->data . '/auth/sessions/*' . $m[1] . '*'));
    }

    public function test_expires_after_eight_hours_without_renewal(): void
    {
        $req = $this->requestWith($this->started());
        $this->clock->advance('PT7H59M');
        self::assertNotNull($this->b->current($req));
        self::assertNotNull($this->b->current($req)); // reading does not extend
        $this->clock->advance('PT2M');
        self::assertNull($this->b->current($req));
    }

    public function test_forged_or_missing_cookie_finds_nothing(): void
    {
        $this->started();
        $forged = (new ServerRequest('GET', '/'))->withHeader('Cookie', '__Host-chatcms_session=' . str_repeat('a', 64));
        self::assertNull($this->b->current($forged));
        self::assertNull($this->b->current(new ServerRequest('GET', '/')));
    }

    public function test_end_all_for_ends_only_that_persons_sessions(): void
    {
        $a1 = $this->requestWith($this->started());
        $a2 = $this->requestWith($this->started());
        $bob = $this->requestWith($this->b->start(new Response(), new Identity('github', '43', 'Bob')));
        $other = $this->requestWith($this->b->start(new Response(), new Identity('oidc', '42', 'Other provider, same id')));
        self::assertSame(2, $this->b->endAllFor('github:42'));
        self::assertNull($this->b->current($a1));
        self::assertNull($this->b->current($a2));
        self::assertNotNull($this->b->current($bob));
        self::assertNotNull($this->b->current($other));
        self::assertSame(0, $this->b->endAllFor('github:42'));
    }

    public function test_end_deletes_record_and_clears_cookie(): void
    {
        $req = $this->requestWith($this->started());
        $out = $this->b->end($req, new Response());
        self::assertStringContainsString('Max-Age=0', $out->getHeaderLine('Set-Cookie'));
        self::assertNull($this->b->current($req));
        self::assertSame([], glob($this->site->paths->data . '/auth/sessions/*.json'));
    }
}
