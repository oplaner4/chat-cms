<?php

declare(strict_types=1);

namespace ChatCms\Ops\Export;

use ChatCms\Auth\Controllers\BrowserSignInController;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Role;
use ChatCms\Users\UserStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /export?t=… — the one-time download of a backup. Needs the browser session of the publisher who asked for
 * it (no session: 302 to /signin?return=…); another user, an expired or a used link: 410. HEAD (link checkers,
 * prefetchers, the Router's HEAD fallback) answers the same status and headers without using the link up.
 */
final class ExportController
{
    private const string GONE = 'This download link has expired, was already used or belongs to someone else. Ask for a new backup in the chat.';

    private readonly Psr17Factory $http;
    private readonly ActorResolver $resolver;

    public function __construct(private readonly SiteExporter $exporter, private readonly BrowserSessions $sessions, Config $config, UserStore $users)
    {
        $this->http = new Psr17Factory();
        $this->resolver = new ActorResolver($config, $users);
    }

    public function download(ServerRequestInterface $r): ResponseInterface
    {
        $session = $this->sessions->current($r);
        if ($session === null) {
            $query = $r->getUri()->getQuery();
            return $this->http->createResponse(302)
                ->withHeader('Location', '/signin?return=' . rawurlencode('/export' . ($query === '' ? '' : "?$query")))
                ->withHeader('Cache-Control', 'no-store');
        }
        // The identity must still be a publisher on the allow-list; the link itself is bound to the actor id.
        try {
            $actor = $this->resolver->resolve(['provider' => $session['provider'], 'uid' => $session['uid'], 'client' => BrowserSignInController::CLIENT]);
        } catch (NotAllowed) {
            return $this->gone();
        }
        $token = $r->getQueryParams()['t'] ?? null;
        if (!$actor->role->allows(Role::Publisher) || !is_string($token)) {
            return $this->gone();
        }
        $head = strtoupper($r->getMethod()) === 'HEAD';
        $file = $head ? $this->exporter->checkDownload($token, $actor->id) : $this->exporter->claimDownload($token, $actor->id);
        if ($file === null) {
            return $this->gone();
        }
        $response = $this->http->createResponse(200)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . basename($file) . '"')
            ->withHeader('Content-Length', (string) filesize($file))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if ($head) {
            return $response;
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the export file');
        }
        return $response->withBody($this->http->createStreamFromResource($handle));
    }

    private function gone(): ResponseInterface
    {
        return $this->http->createResponse(410)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->http->createStream(self::GONE));
    }
}
