<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /_tick: the address a cron service calls for the daily re-render. The answer is always the same and says nothing
 * about the site; the front controller does the work after it (see DailyRerender), and site_health reports how it went.
 */
final class TickController
{
    public const string PATH = '/_tick';

    public function tick(ServerRequestInterface $r): ResponseInterface
    {
        return (new Psr17Factory())->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }
}
