<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\SecurityHeaders;
use ChatCms\Paths;
use PHPUnit\Framework\TestCase;

final class HtmlTest extends TestCase
{
    private function html(): Html
    {
        return new Html(new Paths(dirname(__DIR__, 4) . '/app', '/nonexistent', '/nonexistent'));
    }

    public function test_page_carries_security_headers(): void
    {
        $r = $this->html()->page('error.html.twig', ['title' => 'Oops', 'message' => 'Nope', 'incident_id' => 'abc123'], 500);
        self::assertSame(500, $r->getStatusCode());
        self::assertSame("default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $r->getHeaderLine('X-Frame-Options'));
        self::assertSame('no-referrer', $r->getHeaderLine('Referrer-Policy'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));
        self::assertStringContainsString('abc123', (string) $r->getBody());
    }

    public function test_form_action_origin_appended_and_validated(): void
    {
        $r = $this->html()->page('denied.html.twig', ['title' => 'T', 'message' => 'M'], 403, 'http://127.0.0.1:3000');
        self::assertStringContainsString("form-action 'self' http://127.0.0.1:3000;", $r->getHeaderLine('Content-Security-Policy'));
        $this->expectException(\InvalidArgumentException::class);
        $this->html()->page('denied.html.twig', ['title' => 'T', 'message' => 'M'], 403, "https://x.com; script-src *");
    }

    public function test_several_form_action_origins(): void
    {
        $r = $this->html()->page('denied.html.twig', ['title' => 'T', 'message' => 'M'], 200, ['https://github.com', 'http://127.0.0.1:3000', 'https://github.com']);
        self::assertStringContainsString("form-action 'self' https://github.com http://127.0.0.1:3000;", $r->getHeaderLine('Content-Security-Policy'));
        $this->expectException(\InvalidArgumentException::class);
        $this->html()->page('denied.html.twig', ['title' => 'T', 'message' => 'M'], 200, ['https://ok.example', 'https://x.com/path']);
    }

    public function test_context_is_escaped_and_error_incident_optional(): void
    {
        $body = (string) $this->html()->page('error.html.twig', ['title' => '<b>x</b>', 'message' => '<script>1</script>'])->getBody();
        self::assertStringNotContainsString('<script>1', $body);
        self::assertStringContainsString('&lt;b&gt;x', $body);
        self::assertStringNotContainsString('Incident', $body);
    }

    public function test_other_pages_get_no_extra_connect_source(): void
    {
        $plain = $this->html()->page('error.html.twig', ['title' => 'T', 'message' => 'M']);
        self::assertStringNotContainsString('connect-src', $plain->getHeaderLine('Content-Security-Policy'));
        $f = new \Nyholm\Psr7\Factory\Psr17Factory();
        $scripted = SecurityHeaders::apply($f->createResponse(200), null, ['x()']);
        self::assertStringContainsString("; connect-src 'self'; img-src blob:;", $scripted->getHeaderLine('Content-Security-Policy'));
        $connect = SecurityHeaders::apply($f->createResponse(200), null, ['x()'], ['https://b.s3.example.com', 'http://127.0.0.1:19000', 'https://b.s3.example.com']);
        self::assertStringContainsString("; connect-src 'self' https://b.s3.example.com http://127.0.0.1:19000; img-src blob:;", $connect->getHeaderLine('Content-Security-Policy'));
    }

    public function test_an_invalid_connect_origin_is_refused(): void
    {
        $f = new \Nyholm\Psr7\Factory\Psr17Factory();
        foreach (['https://x.com; script-src *', 'https://x.com/path', '*', "'self'", 'ftp://x.com', ''] as $bad) {
            try {
                SecurityHeaders::apply($f->createResponse(200), null, ['x()'], [$bad]);
                self::fail("accepted $bad");
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Invalid connect-src origin', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->html()->page('error.html.twig', ['title' => 'T', 'message' => 'M'], 200, null, [], ['https://x.com/path']);
    }
}
