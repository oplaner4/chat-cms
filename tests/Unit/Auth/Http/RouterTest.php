<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $f = new Psr17Factory();
        $r = new Router();
        $h = static fn (string $t) => static fn (ServerRequestInterface $q) => $f->createResponse(200)->withBody($f->createStream($t));
        $r->add('GET', '/oauth/token', $h('get'));
        $r->add('post', '/oauth/token', $h('post'));
        $r->add('GET', '/_preview/*', $h('preview'));
        $r->add('GET', '/_files/*', $h('files'));
        return $r;
    }

    private function body(string $method, string $path): array
    {
        $res = $this->router()->dispatch(new ServerRequest($method, $path));
        return [$res->getStatusCode(), (string) $res->getBody(), $res];
    }

    public function test_any_method_route_answers_only_what_nothing_else_handles(): void
    {
        $f = new Psr17Factory();
        $router = new Router();
        $router->add('GET', '/x/*', static fn () => $f->createResponse(200)->withBody($f->createStream('get')));
        $router->add('*', '/x/*', static fn () => $f->createResponse(405));
        $router->add('POST', '/y', static fn () => $f->createResponse(201));
        foreach (['GET' => 200, 'HEAD' => 200, 'TRACE' => 405, 'PROPFIND' => 405] as $method => $status) {
            self::assertSame($status, $router->dispatch(new ServerRequest($method, '/x/a'))->getStatusCode(), $method);
        }
        // Other paths keep their own behaviour.
        self::assertSame(405, $router->dispatch(new ServerRequest('GET', '/y'))->getStatusCode());
        self::assertSame(404, $router->dispatch(new ServerRequest('GET', '/z'))->getStatusCode());
    }

    public function test_exact_match_and_methods_uppercased(): void
    {
        self::assertSame([200, 'get'], array_slice($this->body('GET', '/oauth/token'), 0, 2));
        self::assertSame([200, 'post'], array_slice($this->body('POST', '/oauth/token'), 0, 2));
    }

    public function test_trailing_slash_is_not_normalised(): void
    {
        [$s, $b, $res] = $this->body('GET', '/oauth/token/');
        self::assertSame([404, 'Not found'], [$s, $b]);
        self::assertSame('text/plain; charset=utf-8', $res->getHeaderLine('Content-Type'));
    }

    public function test_405_lists_sorted_allow(): void
    {
        [$s, $b, $res] = $this->body('DELETE', '/oauth/token');
        self::assertSame([405, 'Method not allowed'], [$s, $b]);
        self::assertSame('GET, POST', $res->getHeaderLine('Allow'));
    }

    public function test_files_prefix(): void
    {
        self::assertSame([200, 'files'], array_slice($this->body('GET', '/_files/a/b'), 0, 2));
        self::assertSame(404, $this->body('GET', '/_filesx')[0]);
        self::assertSame(404, $this->body('GET', '/_files')[0]);
    }

    public function test_preview_prefix(): void
    {
        self::assertSame(200, $this->body('GET', '/_preview/')[0]);
        self::assertSame(200, $this->body('GET', '/_preview/a/b')[0]);
        self::assertSame(404, $this->body('GET', '/_preview')[0]);
        self::assertSame(404, $this->body('GET', '/_previewx')[0]);
        self::assertSame(405, $this->body('POST', '/_preview/x')[0]);
    }

    public function test_head_uses_get_handler_without_body(): void
    {
        [$status, $body, $res] = $this->body('HEAD', '/oauth/token');
        self::assertSame(200, $status);
        self::assertSame('', $body);
        self::assertSame('3', $res->getHeaderLine('Content-Length'));
        [$status, , $res] = $this->body('HEAD', '/_preview/x');
        self::assertSame([200, '7'], [$status, $res->getHeaderLine('Content-Length')]);
        self::assertSame(404, $this->body('HEAD', '/nope')[0]);
    }
}
