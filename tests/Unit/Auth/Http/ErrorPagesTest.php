<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\ErrorPages;
use ChatCms\Auth\Http\Html;
use ChatCms\Error\UpstreamFailed;
use ChatCms\Paths;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ErrorPagesTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_unexpected_upstream_failure_logs_its_cause_not_shows_it(): void
    {
        $html = new Html(new Paths(dirname(__DIR__, 4) . '/app', '/nonexistent', '/nonexistent'));
        $pages = new ErrorPages($html, $this->site->paths, new FixedClock('2026-12-08T10:00:00Z'));
        $res = $pages->unexpected(new UpstreamFailed(UpstreamFailed::GENERIC, 'discovery: Client error: 404'));
        self::assertSame(500, $res->getStatusCode());
        self::assertStringNotContainsString('discovery: Client error', (string) $res->getBody());
        $log = (string) file_get_contents($this->site->paths->data . '/logs/auth-errors.log');
        self::assertStringContainsString('"message":"discovery: Client error: 404"', $log);
    }
}
