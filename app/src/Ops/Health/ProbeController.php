<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** GET /_health/auth: reports whether the web server handed the Authorization header to PHP (the self-probe's target). */
final class ProbeController
{
    public function auth(ServerRequestInterface $r): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($f->createStream(json_encode(['authorization_seen' => $r->getHeaderLine('Authorization') !== ''], JSON_THROW_ON_ERROR)));
    }
}
